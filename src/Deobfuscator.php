<?php

namespace PHPDeobfuscator;

use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;

class Deobfuscator
{
    private $parser;
    private $prettyPrinter;

    private $commentStrip;
    private $firstPass;
    private $closurePrepass;
    private $secondPass;

    private $fileSystem;
    private $filename;

    private $metaVisitor;

    /** Dead-store removal pass (only when constructed with $removeDeadCode). */
    private ?DeadCodeEliminator $deadCode = null;

    /** Evidence-driven variable renaming (only when constructed with $renameVars). */
    private ?VariableRenamer $renamer = null;

    /** Sandbox worker, kept alive for the lifetime of this deobfuscator. */
    private ?PureFunction\PureFunctionExecutor $pureExecutor = null;

    public function __construct($dumpOrig = false, $annotateReductions = false, $stripComments = false, $executePureFunctions = false, ?int $maxInlineFileBytes = null, $removeDeadCode = false, $renameVars = false, ?int $maxBuiltinResultBytes = null, ?int $maxBuiltinResultItems = null)
    {
        if ($removeDeadCode) {
            $this->deadCode = new DeadCodeEliminator();
        }
        if ($renameVars) {
            $this->renamer = new VariableRenamer();
        }
        $this->parser = (new \PhpParser\ParserFactory())->create(\PhpParser\ParserFactory::PREFER_PHP7);
        $this->prettyPrinter = new ExtendedPrettyPrinter();

        $this->commentStrip = null;
        if ($stripComments) {
            $this->commentStrip = new \PhpParser\NodeTraverser;
            $this->commentStrip->addVisitor(new CommentStripVisitor());
        }

        $this->firstPass = new \PhpParser\NodeTraverser;
        $this->closurePrepass = new \PhpParser\NodeTraverser;
        $this->secondPass = new \PhpParser\NodeTraverser;

        $resolver = new Resolver();

        $this->firstPass->addVisitor(new ControlFlowVisitor());
        $this->closurePrepass->addVisitor(new ClosureRegistryPrepass($resolver));
        $this->closurePrepass->addVisitor(new UserFunctionPrepass($resolver));

        if ($dumpOrig) {
            $this->secondPass->addVisitor(new AddOriginalVisitor($this));
        }
        $this->secondPass->addVisitor($resolver);
        $this->secondPass->addVisitor(new ResolveValueVisitor($resolver));

        $this->fileSystem = new Filesystem(new InMemoryFilesystemAdapter());

        $evalReducer = new Reducer\EvalReducer($this, $resolver);

        $funcCallReducer = new Reducer\FuncCallReducer($resolver, $evalReducer);
        $funcCallReducer->addReducer(new Reducer\FuncCallReducer\FunctionSandbox());
        $funcCallReducer->addReducer(new Reducer\FuncCallReducer\FileSystemCall($this->fileSystem, $maxInlineFileBytes));
        $funcCallReducer->addReducer(new Reducer\FuncCallReducer\MiscFunctions($evalReducer, $resolver));
        $funcCallReducer->addReducer(new Reducer\FuncCallReducer\PassThrough($maxBuiltinResultBytes, $maxBuiltinResultItems));

        if ($executePureFunctions) {
            $this->pureExecutor = new PureFunction\PureFunctionExecutor();
            $funcCallReducer->enablePureExecution(
                new PureFunction\PurityAnalyzer($resolver),
                $this->pureExecutor
            );
        }

        $reducer = new ReducerVisitor();
        $reducer->addReducer(new Reducer\BinaryOpReducer());
        $reducer->addReducer($evalReducer);
        $reducer->addReducer($funcCallReducer);
        $reducer->addReducer(new Reducer\MagicReducer($this, $resolver));
        $reducer->addReducer(new Reducer\UnaryReducer($resolver));
        $reducer->addReducer(new Reducer\MiscReducer());

        $this->secondPass->addVisitor($reducer);

        if ($annotateReductions) {
            $this->metaVisitor = new MetadataVisitor($this);
            $this->secondPass->addVisitor($this->metaVisitor);
        } else {
            $this->metaVisitor = null;
        }
    }

    public function __destruct()
    {
        if ($this->pureExecutor !== null) {
            $this->pureExecutor->shutdown();
        }
    }

    public function getFilesystem()
    {
        return $this->fileSystem;
    }

    public function getCurrentFilename()
    {
        return $this->filename;
    }

    public function setCurrentFilename($filename)
    {
        $this->filename = $filename;
    }

    public function parse($phpCode)
    {
        return $this->parser->parse($this->normalizeShortOpenTags($phpCode));
    }

    private function normalizeShortOpenTags(string $code): string
    {
        if (ini_get('short_open_tag')) {
            return $code;
        }

        // Let the tokenizer recognize candidate tags even with short_open_tag
        // disabled. Only copy edits for actual opening tag tokens back into the
        // source, so strings, comments and other tokens retain their bytes.
        $candidates = [];
        $lexable = preg_replace_callback(
            '/<\?(?!=|php(?=[ \t\r\n]|\z))/i',
            static function (array $match) use (&$candidates): string {
                $originalOffset = $match[0][1];
                // Each earlier replacement added four bytes to the lexed copy.
                $candidates[$originalOffset + 4 * count($candidates)] = $originalOffset;
                return '<?php ';
            },
            $code,
            flags: PREG_OFFSET_CAPTURE
        );
        if ($candidates === []) {
            return $code;
        }

        $normalized = '';
        $offset = 0;
        foreach (\PhpToken::tokenize($lexable) as $token) {
            if ($token->id !== T_OPEN_TAG || !isset($candidates[$token->pos])) {
                continue;
            }
            $start = $candidates[$token->pos];
            $normalized .= substr($code, $offset, $start - $offset) . '<?php ';
            $offset = $start + 2;
        }
        return $normalized . substr($code, $offset);
    }

    public function prettyPrint(array $tree, $file = true)
    {
        if ($file) {
            return $this->prettyPrinter->prettyPrintFile($tree);
        } else {
            return $this->prettyPrinter->prettyPrint($tree);
        }
    }

    public function analyze(string $deobfuscatedCode, ?array $fallbackTree = null): Analysis\Findings
    {
        $tree = null;
        $reparseError = null;
        try {
            $tree = $this->parser->parse($deobfuscatedCode);
            if ($tree === null) {
                $reparseError = 'parser returned null';
            }
        } catch (\Throwable $e) {
            $reparseError = $e->getMessage();
        }

        if ($tree === null) {
            // Re-parse failed (e.g. EvalBlock or other custom-printer output isn't
            // valid PHP). Fall back to the in-memory deobfuscated tree if the
            // caller provided one. Line numbers in findings will then come from
            // the original-input parse rather than matching the printed output —
            // best-effort, but better than dropping the analysis entirely.
            if ($fallbackTree !== null) {
                $tree = $fallbackTree;
            } else {
                error_log('PHPDeobfuscator analyze() re-parse error: ' . $reparseError);
                $findings = new Analysis\Findings();
                $findings->addSink(new Analysis\Finding(
                    'meta',
                    'analysis_aborted',
                    $reparseError,
                    0,
                    'auto-exec'
                ));
                return $findings;
            }
        }

        try {
            $visitor = new Analysis\SecurityAnalysisVisitor();
            $traverser = new \PhpParser\NodeTraverser();
            $traverser->addVisitor(new \PhpParser\NodeVisitor\ParentConnectingVisitor());
            $traverser->addVisitor($visitor);
            $traverser->traverse($tree);
            $findings = $visitor->getFindings();
            if ($reparseError !== null) {
                error_log('PHPDeobfuscator analyze() re-parse fell back to in-memory tree: ' . $reparseError);
                $findings->addSink(new Analysis\Finding(
                    'meta',
                    'reparse_fallback',
                    'fell back to in-memory tree (line numbers may not match printed output)',
                    0,
                    'auto-exec'
                ));
            }
            return $findings;
        } catch (\Throwable $e) {
            error_log('PHPDeobfuscator analyze() traverse error: ' . $e->getMessage());
            $findings = new Analysis\Findings();
            $findings->addSink(new Analysis\Finding(
                'meta',
                'analysis_aborted',
                $e->getMessage(),
                0,
                'auto-exec'
            ));
            return $findings;
        }
    }

    public function printFileReductions(array $stmts)
    {
        if ($this->metaVisitor === null) {
            throw new \LogicException("annotateReductions was not set on construction");
        }
        return $this->metaVisitor->printFileReductions($stmts);
    }

    public function deobfuscate(array $tree)
    {
        if ($this->commentStrip !== null) {
            // Strip the input's comments before any pass so the -o / -a
            // annotation comments, added downstream, are preserved.
            $tree = $this->commentStrip->traverse($tree);
        }
        // The goto/label rewrite throws on control-flow shapes it cannot model.
        // It mutates the tree as it goes, so keep a pristine copy and fall back
        // to it: the second pass still runs, with the goto code left as written.
        // Every such throw originates in label/goto handling, so a tree without
        // either needs no copy (the clone costs ~25% on a 30 MB sample).
        $pristine = null;
        if ((new \PhpParser\NodeFinder())->findFirst($tree, static function (\PhpParser\Node $n) {
            return $n instanceof \PhpParser\Node\Stmt\Label || $n instanceof \PhpParser\Node\Stmt\Goto_;
        }) !== null) {
            $pristine = Utils::cloneAst($tree);
        }
        try {
            $tree = $this->firstPass->traverse($tree);
        } catch (\Throwable $e) {
            if ($pristine === null) {
                throw $e; // not a goto-shape failure: a genuine bug, surface it
            }
            error_log('PHPDeobfuscator: goto rewrite skipped (' . $e->getMessage() . ')');
            $tree = $pristine;
        }
        unset($pristine);
        $tree = $this->closurePrepass->traverse($tree);
        $tree = $this->secondPass->traverse($tree);
        if ($this->deadCode !== null) {
            // Final readability pass: drop assignments to variables the reduced
            // code no longer reads (decoder scaffolding left behind).
            $tree = $this->deadCode->run($tree);
        }
        if ($this->renamer !== null) {
            // Give evidence-backed names to variables the payload still uses,
            // after dead scaffolding is gone (fewer names, clearer evidence).
            $tree = $this->renamer->run($tree);
        }
        return $tree;
    }

}
