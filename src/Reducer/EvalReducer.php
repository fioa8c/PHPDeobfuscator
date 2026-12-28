<?php

namespace PHPDeobfuscator\Reducer;

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

use PHPDeobfuscator\Deobfuscator;
use PHPDeobfuscator\EvalBlock;
use PHPDeobfuscator\Exceptions\BadValueException;
use PHPDeobfuscator\Resolver;
use PHPDeobfuscator\Utils;

class EvalReducer extends AbstractReducer
{
    private $deobfuscator;
    private Resolver $resolver;
    private $outputAsEvalStr;
    private int $depth = 0;
    private const MAX_DEPTH = 8;

    public function __construct(Deobfuscator $deobfuscator, Resolver $resolver, $outputAsEvalStr = false)
    {
        $this->deobfuscator = $deobfuscator;
        $this->resolver = $resolver;
        $this->outputAsEvalStr = $outputAsEvalStr;
    }

    public function reduceEval(Expr\Eval_ $node)
    {
        $code = $this->knownValue($node->expr);
        $result = is_string($code) ? $this->tryRunEval($code) : null;
        if ($result === null) {
            // Code that stays unseen may have written any variable in scope.
            $this->resolver->forgetVariables($node->expr);
        }
        return $result;
    }

    public function reduceInclude(Expr\Include_ $node)
    {
        $file = $this->knownValue($node->expr);
        $result = is_string($file) ? $this->tryRunInclude($node) : null;
        if ($result === null) {
            if (is_string($file) && strpos($file, '://') === false) {
                $this->resolver->forgetPlaceholders();
            } else {
                $this->resolver->forgetVariables($node->expr);
            }
        }
        return $result;
    }

    private function knownValue(Expr $expr)
    {
        try {
            return Utils::getValue($expr);
        } catch (BadValueException $e) {
            return null;
        }
    }

    private function tryRunInclude(Expr\Include_ $node)
    {
        // TODO $node->type
        // TODO should this replace the include with an eval or should it just export the symbols?
        // need to handle recursive includes
        // One of Include_::(TYPE_INCLUDE, TYPE_INCLUDE_ONCE, TYPE_REQUIRE, TYPE_REQUIRE_ONCE)
        $file = Utils::getValue($node->expr);
        $fileSystem = $this->deobfuscator->getFilesystem();
        if (!Utils::safeFileExists($fileSystem, $file)) {
            return;
        }
        try {
            $code = $fileSystem->read($file);
        } catch (\League\Flysystem\FilesystemException $e) {
            return;
        }
        return $this->tryRunEval($code);
    }

    private function tryRunEval($code)
    {
        try {
            return $this->runEval($code);
        } catch (\Throwable $e) {
            // The decoded eval() body is not reducible (e.g. it is not parseable
            // PHP, or a nested pass threw). Degrade per the robustness invariant:
            // leave the eval() call intact and never abort the whole file. A
            // stack trace here used to be dumped to STDOUT, corrupting the
            // deobfuscated output; keep a one-line breadcrumb on STDERR instead.
            $message = 'note: eval() layer left intact (' . $e->getMessage() . ')';
            if (defined('STDERR')) {
                fwrite(STDERR, $message . "\n");
            } else {
                error_log($message);
            }
            return null;
        }
    }

    public function runEval($code)
    {
        if ($this->depth >= self::MAX_DEPTH) {
            return null;
        }
        $this->depth++;
        try {
            $origTree = $this->parseCode($code);
            $tree = $this->deobfTree($origTree);
            // If it's just a single expression, return directly
            // XXX this is not semantically correct because eval does not return
            // anything by default
            if (count($tree) === 1 && $tree[0] instanceof Stmt\Expression) {
                return $tree[0]->expr;
            }
            if (count($tree) === 1 && $tree[0] instanceof Stmt\Return_) {
                return $tree[0]->expr;
            }
            if ($this->outputAsEvalStr) {
                $expr = new Expr\Eval_(new String_($this->deobfuscator->prettyPrint($tree, false), array(
                    'kind' => String_::KIND_NOWDOC, 'docLabel' => 'EVAL' . rand()
                ))) ;
            } else {
                $expr = new EvalBlock($tree, $origTree);
            }
            return $expr;
        } finally {
            $this->depth--;
        }
    }

    private function parseCode($code)
    {
        // eval()'d code runs starting in PHP mode. If it already carries an open
        // tag we parse it as-is; otherwise we prepend an open tag. A body that
        // begins with a close tag (immediately dropping to inline HTML, e.g. a
        // DOCTYPE-emitting shell) is valid PHP once the open tag is prepended, so
        // it must NOT be rewritten into an open tag itself — doing so turned the
        // close tag into a second open tag and produced unparseable input.
        $prefix = substr($code, 0, 2) === '<?' ? '' : '<?php ';
        return $this->deobfuscator->parse("{$prefix}{$code}");
    }

    private function deobfTree($tree)
    {
        return $this->deobfuscator->deobfuscate($tree);
    }

    /**
     * Like runEvalTree() but for statements that were built in memory (e.g. a
     * cloned function body) - skips the print/parse round trip.
     */
    public function runEvalStmts(array $stmts)
    {
        if ($this->depth >= self::MAX_DEPTH) {
            return [];
        }
        $this->depth++;
        try {
            return $this->deobfTree($stmts);
        } finally {
            $this->depth--;
        }
    }

    public function runEvalTree($code)
    {
        if ($this->depth >= self::MAX_DEPTH) {
            return [];
        }
        $this->depth++;
        try {
            return $this->deobfTree($this->parseCode($code));
        } finally {
            $this->depth--;
        }
    }

    /**
     * Reduce code that is evaluated as `return $code;`, if all of it is one
     * eval(). Null for anything else: only the first expression would run, so
     * the rest must not look as if it did.
     */
    public function runSingleEval(string $code): ?Expr
    {
        $tree = $this->parseCode("return $code;");
        $return = array_shift($tree);
        $expr = $return instanceof Stmt\Return_ ? $return->expr : null;
        if ($expr instanceof Expr\ErrorSuppress) {
            $expr = $expr->expr;
        }
        foreach ($tree as $stmt) {
            if (!($stmt instanceof Stmt\Nop)) {
                return null;
            }
        }
        if (!($expr instanceof Expr\Eval_)) {
            return null;
        }
        // Not counted as a level of depth: the eval inside counts itself.
        $opened = $this->deobfTree(array(new Stmt\Return_($expr)))[0]->expr ?? null;
        if ($opened === null || $opened instanceof EvalBlock || $opened instanceof Expr\Eval_) {
            return $opened;
        }
        // runEval() returns a body of one expression without its block. A constant says nothing.
        return $opened instanceof Scalar ? null : new EvalBlock(array(new Stmt\Expression($opened)));
    }

}
