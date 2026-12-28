<?php

namespace PHPDeobfuscator\Analysis;

use PHPDeobfuscator\Utils;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

class SecurityAnalysisVisitor extends \PhpParser\NodeVisitorAbstract
{
    private const SKIP = "\0SKIP";

    private Findings $findings;

    /** Stack of function-like frame names (empty => auto-exec context). */
    private array $frameStack = [];

    /**
     * Parallel to the scope stack: variable-name => set of taint labels (label
     * => true), one map per scope (index 0 is the file/global scope). Sets, not
     * joined strings: `$a .= $b; $b .= $a;` would double a string every line. A best-effort forward taint
     * pass that lets `$x = $_POST['c']; eval($x);` be reported as tainted even
     * though the source is one assignment removed from the sink.
     */
    private array $taintStack = [[]];

    /**
     * Return-value taint per free function: lowercased simple name => set of
     * source labels (used as a set) that the function's `return` expressions can
     * carry. Computed once in beforeTraverse() so a sink fed by such a function
     * is flagged no matter whether the function is defined before or after it.
     */
    private array $funcReturnTaint = [];

    /**
     * Stack used only by the beforeTraverse() pre-pass: the current function
     * name whose `return`s should be attributed, or null inside a
     * method/closure/arrow (whose returns are not keyed).
     */
    private array $returnFrameStack = [];

    /** @var array<string, Stmt\Function_|null> Unambiguous top-level functions. */
    private array $functions = [];

    /** @var array<string, array<string, array<string, true>>> Possible origins at direct call sites. */
    private array $parameterTaint = [];

    private array $branches = [];
    private array $nextBranches = [];

    private const PARAMETER = "\0parameter:";
    private const FILE_READ = "\0file-read:";
    private const PERSISTED = 'persisted file ';
    private const DYNAMIC_FILE = 'dynamic file ';
    private const HANDLE = "\0handle:";
    private const CONCAT_FILE = "\0concat-file:";
    private const CONCAT_PARTS = 24;
    private array $pathVersions = [[]];

    private const TEMP_SLOT = "\0temp-slot:";
    private const TEMP_FILE = "\0temp-file:";
    private const FILE_CONTENT = "\0file-content:";
    private const TRANSFER = 'file transfer ';
    private array $fileSwitches = [];
    private array $negatedTransfers = [];
    private array $fileTransferOrigins = [];
    private array $fileScopes = [0];
    private const MAX_PERSISTED_PATHS = 64;

    private bool $summarizing = false;
    private array $pathParameters = [];
    private array $fileReaders = [];
    private array $fileWriters = [];
    private array $persistedWrites = [];
    private bool $hasFileWrite = false;
    private bool $trackLocalFiles = true;

    /**
     * Stack of name-context entries pushed by Namespace_/Class_/Trait_/Interface_.
     * Each entry: ['kind' => 'namespace'|'class'|'trait'|'interface'|'anon_class', 'name' => string, 'line' => int].
     */
    private array $nameStack = [];

    private bool $flowLimited = false;

    public function __construct(private ?int $flowBudget = null, private bool $reportSources = true)
    {
        $this->findings = new Findings();
    }

    public function getFindings(): Findings
    {
        return $this->findings;
    }

    public function flowLimited(): bool
    {
        return $this->flowLimited;
    }

    public function takeFindings(): Findings
    {
        $findings = $this->findings;
        $this->findings = new Findings();
        return $findings;
    }

    /**
     * Pre-pass: derive each free function's return-value taint before the main
     * traversal, so forward references (`eval(dec($x)); function dec(){...}`,
     * which PHP hoists) and transitive chains are caught. A bounded fixpoint:
     * each pass re-derives return taint consulting the previous pass's results,
     * so `function a(){return b();}` picks up b() on the next iteration. Labels
     * come from a finite set and only ever grow, so it converges well inside the
     * cap. Runs before ParentConnectingVisitor, so it must not touch anything
     * that depends on the `parent` attribute (it only uses recordTaint/collectTaint).
     */
    public function beforeTraverse(array $nodes)
    {
        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Namespace_ || $node instanceof Stmt\Use_ || $node instanceof Stmt\GroupUse) {
                $this->functions = [];
                $this->trackLocalFiles = false;
                break;
            }
            if ($node instanceof Stmt\Function_) {
                $name = $node->name->toLowerString();
                $this->functions[$name] = array_key_exists($name, $this->functions) ? null : $node;
            }
        }

        // Summarize intrinsic returns before propagating call arguments. A tainted
        // argument at one call site must not mark every return from that function.
        $reportBudget = $this->flowBudget;
        $this->propagateTaint($nodes, summarizeReturns: true);
        if ($this->parameterTaint || $this->fileWriters || $this->hasFileWrite) {
            $this->propagateTaint($nodes, summarizeReturns: false);
        }
        $this->summarizing = false;
        $this->flowBudget = $reportBudget;
        $this->resetTaintScopes();
        $this->frameStack = [];
        $this->nameStack = [];
        return null;
    }

    private function resetTaintScopes(): void
    {
        $this->taintStack = [[]];
        $this->returnFrameStack = [];
        $this->branches = [];
        $this->pathParameters = [];
        $this->fileScopes = [0];
        $this->pathVersions = [[]];
        $this->fileSwitches = [];
        $this->negatedTransfers = [];
        $this->nextBranches = [];
    }

    private function propagateTaint(array $nodes, bool $summarizeReturns): void
    {
        $this->summarizing = $summarizeReturns;
        for ($iter = 0; $iter < 8; $iter++) {
            $this->resetTaintScopes();
            $changed = false;
            $limited = AstWalk::walk($nodes, function (Node $node) use ($summarizeReturns, &$changed): void {
                if ($node instanceof Node\FunctionLike) {
                    $paths = $summarizeReturns ? $this->symbolicParameters($node) : [];
                    $this->pathParameters[] = $paths;
                    $this->fileScopes[] = spl_object_id($node);
                    $this->pathVersions[] = [];
                    $this->taintStack[] = $summarizeReturns
                        ? array_map(static fn(int $position): array => [self::PARAMETER . $position => true], $paths)
                        : $this->inputTaint($node);
                    $this->returnFrameStack[] = $node instanceof Stmt\Function_ ? $node->name->toLowerString() : null;
                }
                $this->recordTaint($node);
                if ($node instanceof Expr\FuncCall) {
                    $newInputs = $this->recordCallTaint($node);
                    $newFileFlow = $this->recordFileWrite($node);
                    $changed = $changed || $newFileFlow || (!$summarizeReturns && $newInputs);
                }
                if ($summarizeReturns && $node instanceof Stmt\Return_ && $node->expr !== null) {
                    $fn = end($this->returnFrameStack);
                    if (is_string($fn)) {
                        $labels = [];
                        $this->collectTaint($node->expr, $labels);
                        foreach ($labels as $label => $_) {
                            if (str_starts_with($label, self::FILE_READ)) {
                                $index = (int) substr($label, strlen(self::FILE_READ));
                                if (!isset($this->fileReaders[$fn][$index])) {
                                    $this->fileReaders[$fn][$index] = true;
                                    $changed = true;
                                }
                            }
                            if ($label[0] === "\0") {
                                unset($labels[$label]);
                            }
                        }
                        $previous = $this->funcReturnTaint[$fn] ?? [];
                        if (array_diff_key($labels, $previous)) {
                            $this->funcReturnTaint[$fn] = $previous + $labels;
                            $changed = true;
                        }
                    }
                }
            }, function (Node $node): void {
                $this->leaveTaintBranch($node);
                if ($node instanceof Node\FunctionLike) {
                    array_pop($this->taintStack);
                    array_pop($this->returnFrameStack);
                    array_pop($this->pathParameters);
                    array_pop($this->fileScopes);
                    array_pop($this->pathVersions);
                }
            }, $this->flowBudget);
            $this->flowLimited = $this->flowLimited || $limited;
            if ($limited || !$changed) {
                return;
            }
        }
        $this->flowLimited = true;
    }

    private function inputTaint(Node $node): array
    {
        if (!$node instanceof Stmt\Function_) {
            return [];
        }
        $name = $node->name->toLowerString();
        return ($this->functions[$name] ?? null) === $node ? ($this->parameterTaint[$name] ?? []) : [];
    }

    private function recordCallTaint(Expr\FuncCall $call): bool
    {
        if (!$call->name instanceof Node\Name || $call->name->isRelative() || count($call->name->parts) !== 1) {
            return false;
        }
        $name = $call->name->toLowerString();
        $function = $this->functions[$name] ?? null;
        if ($function === null || !Utils::hasPositionalArguments($call)) {
            return false;
        }
        $changed = false;
        foreach ($call->args as $index => $arg) {
            $param = $function->params[$index] ?? null;
            if ($param === null || $param->variadic) {
                break;
            }
            if ($param->byRef || !is_string($param->var->name)) {
                continue;
            }
            $variable = $param->var->name;
            $labels = [];
            $this->collectTaint($arg->value, $labels);
            $labels = array_filter($labels, static fn(string $label): bool => $label[0] !== "\0", ARRAY_FILTER_USE_KEY);
            $previous = $this->parameterTaint[$name][$variable] ?? [];
            if (array_diff_key($labels, $previous)) {
                $this->parameterTaint[$name][$variable] = $previous + $labels;
                $changed = true;
            }
        }
        return $changed;
    }

    private function symbolicParameters(Node\FunctionLike $node): array
    {
        if (!$this->trackLocalFiles || !$node instanceof Stmt\Function_
            || ($this->functions[$node->name->toLowerString()] ?? null) !== $node) {
            return [];
        }
        $parameters = [];
        foreach ($node->params as $position => $param) {
            if (!$param->byRef && !$param->variadic && is_string($param->var->name)) {
                $parameters[$param->var->name] = $position;
            }
        }
        return $parameters;
    }

    private function pathParameter(?Node $node): ?int
    {
        if ($node instanceof Expr\Variable && is_string($node->name) && $this->pathParameters) {
            return $this->pathParameters[count($this->pathParameters) - 1][$node->name] ?? null;
        }
        return null;
    }

    private function literalFile(?Node $node): ?string
    {
        return $node instanceof Node\Scalar\String_ ? $this->localPath($node->value) : null;
    }

    private function localPath(string $path): ?string
    {
        // Match ordinary paths, excluding stream schemes and traversal components.
        if (strlen($path) > 120 || !preg_match('~^(?:/|\./)?[a-z0-9_][a-z0-9_.-]*(?:/[a-z0-9_][a-z0-9_.-]*)*$~iD', $path)) {
            return null;
        }
        return str_starts_with($path, './') ? substr($path, 2) : $path;
    }

    private function composedFile(Expr\BinaryOp\Concat $path): ?string
    {
        $pending = [$path];
        $parts = [];
        $literal = '';
        $symbolic = false;
        $budget = self::CONCAT_PARTS;
        $versions = $this->pathVersions[count($this->pathVersions) - 1];
        while ($pending && $budget-- > 0) {
            $part = array_pop($pending);
            if ($part instanceof Expr\BinaryOp\Concat) {
                $pending[] = $part->right;
                $pending[] = $part->left;
                continue;
            }
            if ($part instanceof Node\Scalar\String_ && strlen($part->value) <= 120
                && preg_match('~^[a-z0-9_./-]*$~iD', $part->value)) {
                $literal .= $part->value;
                continue;
            }
            if ($part instanceof Expr\Variable && is_string($part->name)) {
                $base = $part->name;
                $key = null;
            } elseif ($part instanceof Expr\ArrayDimFetch && $part->var instanceof Expr\Variable
                && in_array($part->var->name, ['_GET', '_POST', '_SESSION', 'GLOBALS'], true)
                && $part->dim instanceof Node\Scalar\String_ && preg_match('/^[a-z0-9_]{1,60}$/iD', $part->dim->value)) {
                $base = $part->var->name;
                $key = $part->dim->value;
            } else {
                return null;
            }
            $symbolic = true;
            $parts[] = [$literal, $base, $key, $versions[$base] ?? 0];
            $literal = '';
        }
        if ($pending) {
            return null;
        }
        if (!$symbolic) {
            return $this->localPath($literal);
        }
        // Keep symbolic matches within one scope and invalidate them on reassignment.
        $parts[] = $literal;
        return self::CONCAT_FILE . serialize([end($this->fileScopes), $versions["\0cwd"] ?? 0, $parts]);
    }

    private function fileKey(?Node $path): ?string
    {
        if ($path instanceof Expr\BinaryOp\Concat) {
            return $this->composedFile($path);
        }
        if ($path instanceof Expr\ArrayDimFetch && $path->var instanceof Expr\Variable
            && in_array($path->var->name, ['_GET', '_POST'], true) && $path->dim instanceof Node\Scalar\String_
            && preg_match('/^[a-z0-9_]{1,60}$/iD', $path->dim->value)) {
            // Identical selectors in different functions may refer to unrelated files.
            return self::DYNAMIC_FILE . end($this->fileScopes) . ' $' . $path->var->name . '[' . $path->dim->value . ']';
        }
        if ($path instanceof Expr\Variable && is_string($path->name)) {
            $temporary = $this->currentTaint()[self::TEMP_SLOT . $path->name] ?? [];
            if (count($temporary) === 1) {
                return array_key_first($temporary);
            }
        }
        return $this->literalFile($path);
    }

    private function rememberTemporaryFile(string $variable, ?Node $value): void
    {
        if (!$this->trackLocalFiles) {
            return;
        }
        if ($value instanceof Expr\ErrorSuppress) {
            $value = $value->expr;
        }
        $aliases = [];
        if ($value instanceof Expr\Variable && is_string($value->name)) {
            $aliases = $this->currentTaint()[self::TEMP_SLOT . $value->name] ?? [];
        } elseif ($value instanceof Expr\FuncCall && $value->name instanceof Node\Name
            && !$value->name->isRelative() && $value->name->toLowerString() === 'tempnam'
            && Utils::hasPositionalArguments($value)) {
            $file = self::TEMP_FILE . spl_object_id($value);
            $aliases = [$file => true];
            $map =& $this->currentTaint();
            unset($map[self::FILE_CONTENT . $file]);
        }
        $map =& $this->currentTaint();
        $slot = self::TEMP_SLOT . $variable;
        if ($aliases) {
            $map[$slot] = $aliases;
        } else {
            unset($map[$slot]);
        }
    }

    private function rememberFileHandle(string $variable, ?Node $value): void
    {
        if (!$this->trackLocalFiles) {
            return;
        }
        $map =& $this->currentTaint();
        $slot = self::HANDLE . $variable;
        unset($map[$slot]);
        if ($value instanceof Expr\ErrorSuppress) {
            $value = $value->expr;
        }
        if (!$value instanceof Expr\FuncCall || !$value->name instanceof Node\Name
            || $value->name->isRelative() || $value->name->toLowerString() !== 'fopen'
            || !Utils::hasPositionalArguments($value)) {
            return;
        }
        $file = $this->fileKey($value->args[0]->value ?? null);
        $mode = $value->args[1]->value ?? null;
        if ($file !== null && $mode instanceof Node\Scalar\String_ && preg_match('/^[rwaxc][b+t]{0,3}$/D', $mode->value)) {
            $map[$slot] = [$mode->value . ' ' . $file => true];
        }
    }

    private function fileFromHandle(?Node $handle, bool $writing): ?string
    {
        if (!$handle instanceof Expr\Variable || !is_string($handle->name)) {
            return null;
        }
        $entries = $this->currentTaint()[self::HANDLE . $handle->name] ?? [];
        if (count($entries) !== 1) {
            return null;
        }
        [$mode, $file] = explode(' ', array_key_first($entries), 2);
        return str_contains($mode, '+') || (($mode[0] !== 'r') === $writing) ? $file : null;
    }

    private function addPersistedWrite(string $file, ?Node $data): bool
    {
        if (str_starts_with($file, self::TEMP_FILE) || str_starts_with($file, self::CONCAT_FILE)) {
            return false;
        }
        $labels = [];
        $this->collectTaint($data, $labels);
        $changed = false;
        foreach ($labels as $label => $_) {
            if ($label[0] === "\0" || str_starts_with($label, self::PERSISTED) || str_starts_with($label, self::DYNAMIC_FILE) || str_starts_with($label, self::TRANSFER)) {
                continue;
            }
            if (!isset($this->persistedWrites[$file]) && count($this->persistedWrites) >= self::MAX_PERSISTED_PATHS) {
                $this->flowLimited = true;
                break;
            }
            $pathLabel = str_starts_with($file, self::DYNAMIC_FILE)
                ? self::DYNAMIC_FILE . explode(' ', substr($file, strlen(self::DYNAMIC_FILE)), 2)[1]
                : self::PERSISTED . $file;
            $source = $pathLabel . ' from ' . $label;
            if (!isset($this->persistedWrites[$file][$source])) {
                $this->persistedWrites[$file][$source] = true;
                $changed = true;
            }
        }
        return $changed;
    }

    private function recordFileWrite(Expr\FuncCall $call): bool
    {
        if (!$this->trackLocalFiles || !$call->name instanceof Node\Name || $call->name->isRelative()
            || count($call->name->parts) !== 1) {
            return false;
        }
        $name = $call->name->toLowerString();
        if (in_array($name, ['fwrite', 'fputs'], true) && Utils::hasPositionalArguments($call)) {
            $file = $this->fileFromHandle($call->args[0]->value ?? null, writing: true);
            if ($file === null) {
                return false;
            }
            if ($this->summarizing) {
                $this->hasFileWrite = true;
                return false;
            }
            return $this->addPersistedWrite($file, $call->args[1]->value ?? null);
        }
        $native = $name === 'file_put_contents';
        $effects = $native ? [0 => [1 => true]] : ($this->fileWriters[$name] ?? []);
        if (!$effects || !Utils::hasPositionalArguments($call)) {
            return false;
        }

        $changed = false;
        foreach ($effects as $pathIndex => $dataIndexes) {
            $path = $call->args[$pathIndex]->value ?? null;
            if ($this->summarizing) {
                $this->hasFileWrite = $this->hasFileWrite || $this->fileKey($path) !== null;
                $parameter = $this->pathParameter($path);
                $helper = end($this->returnFrameStack);
                if ($parameter === null || !is_string($helper)) {
                    continue;
                }
                foreach ($dataIndexes as $dataIndex => $_) {
                    $labels = [];
                    $this->collectTaint($call->args[$dataIndex]->value ?? null, $labels);
                    foreach ($labels as $label => $_) {
                        if (str_starts_with($label, self::PARAMETER)) {
                            $position = (int) substr($label, strlen(self::PARAMETER));
                            if (!isset($this->fileWriters[$helper][$parameter][$position])) {
                                $this->fileWriters[$helper][$parameter][$position] = true;
                                $changed = true;
                            }
                        }
                    }
                }
                continue;
            }
            $file = $this->fileKey($path);
            if ($file !== null) {
                foreach ($dataIndexes as $dataIndex => $_) {
                    $changed = $this->addPersistedWrite($file, $call->args[$dataIndex]->value ?? null) || $changed;
                }
            }
        }
        return $changed;
    }

    private function fileContents(string $file): array
    {
        $map =& $this->currentTaint();
        return isset($map[self::FILE_CONTENT . $file]) ? $map[self::FILE_CONTENT . $file] : ($this->persistedWrites[$file] ?? []);
    }

    private function recordRequestFileEffect(Expr\FuncCall $call): void
    {
        if (!$this->trackLocalFiles || $this->summarizing || !$call->name instanceof Node\Name
            || $call->name->isRelative() || count($call->name->parts) !== 1 || !Utils::hasPositionalArguments($call)) {
            return;
        }
        $name = $call->name->toLowerString();
        if (!in_array($name, ['copy', 'rename', 'unlink', 'file_put_contents', 'fwrite', 'fputs'], true)) {
            return;
        }
        $first = $call->args[0]->value ?? null;
        $second = $call->args[1]->value ?? null;
        $file = in_array($name, ['fwrite', 'fputs'], true) ? $this->fileFromHandle($first, writing: true) : $this->fileKey($first);
        $map =& $this->currentTaint();
        if ($name === 'unlink') {
            if ($file !== null) {
                $map[self::FILE_CONTENT . $file] = [];
            }
            return;
        }
        if ($name === 'copy' || $name === 'rename') {
            $destination = $this->fileKey($second);
            if ($destination === $file) {
                return;
            }
            $labels = $file === null ? [] : $this->fileContents($file);
            if ($name === 'rename' && $file !== null) {
                $map[self::FILE_CONTENT . $file] = [];
            }
            if ($destination === null) {
                return;
            }
            if (!$labels && $name === 'copy' && ($file === null || str_starts_with($file, self::DYNAMIC_FILE)
                || str_starts_with($file, self::CONCAT_FILE))) {
                // A tainted pathname can select the source file. Its contents are
                // not the input bytes that selected it.
                $selectors = [];
                $this->collectTaint($first, $selectors);
                foreach (array_keys($selectors) as $selector) {
                    if (str_starts_with($selector, '$_')) {
                        $labels['request-selected file (' . $selector . ')'] = true;
                    }
                }
            }
            $origins = [];
            foreach ($labels as $label => $_) {
                // Keep the underlying origin without growing a label on each hop.
                if (preg_match('/^file transfer (?:copy|rename|write)(?: temporary)? from (.+)$/D', $label, $matches)) {
                    $label = $matches[1];
                }
                $temporary = str_starts_with($destination, self::TEMP_FILE) || ($file !== null && str_starts_with($file, self::TEMP_FILE));
                $origins[self::TRANSFER . $name . ($temporary ? ' temporary' : '') . ' from ' . $label] = true;
            }
            $map[self::FILE_CONTENT . $destination] = $origins;
            $this->fileTransferOrigins = $origins;
            return;
        }
        if ($file !== null && $second !== null) {
            $labels = [];
            $this->collectTaint($second, $labels);
            if (str_starts_with($file, self::TEMP_FILE)) {
                $origins = [];
                foreach ($labels as $label => $_) {
                    $origins[self::TRANSFER . 'write temporary from ' . $label] = true;
                }
                $map[self::FILE_CONTENT . $file] = $origins;
            } elseif (!str_starts_with($file, self::DYNAMIC_FILE)) {
                $map[self::FILE_CONTENT . $file] = $labels;
            }
        }
    }

    private function collectFileRead(Expr\FuncCall $call, string $name, array &$found): void
    {
        if (!$this->trackLocalFiles) {
            return;
        }
        if (in_array($name, ['fread', 'fgets', 'stream_get_contents'], true) && Utils::hasPositionalArguments($call)) {
            $file = $this->fileFromHandle($call->args[0]->value ?? null, writing: false);
            if ($file !== null && !$this->summarizing) {
                $found += $this->fileContents($file);
            }
            return;
        }
        $paths = $name === 'file_get_contents' ? [0 => true] : ($this->fileReaders[$name] ?? []);
        if (!$paths || !Utils::hasPositionalArguments($call)) {
            return;
        }
        foreach ($paths as $index => $_) {
            $path = $call->args[$index]->value ?? null;
            if ($this->summarizing) {
                $parameter = $this->pathParameter($path);
                if ($parameter !== null) {
                    $found[self::FILE_READ . $parameter] = true;
                }
            } else {
                $file = $this->fileKey($path);
                if ($file !== null) {
                    $found += $this->fileContents($file);
                }
            }
        }
    }

    public function enterNode(Node $node)
    {
        $this->fileTransferOrigins = [];
        if ($node instanceof Stmt\Namespace_) {
            $this->nameStack[] = ['kind' => 'namespace', 'name' => $node->name ? $node->name->toString() : '', 'line' => $node->getLine()];
        } elseif ($node instanceof Stmt\Class_) {
            $name = $node->name ? $node->name->toString() : null;
            $this->nameStack[] = $name === null
                ? ['kind' => 'anon_class', 'name' => 'class@line:' . $node->getLine(), 'line' => $node->getLine()]
                : ['kind' => 'class', 'name' => $name, 'line' => $node->getLine()];
        } elseif ($node instanceof Stmt\Trait_) {
            $this->nameStack[] = ['kind' => 'trait', 'name' => $node->name->toString(), 'line' => $node->getLine()];
        } elseif ($node instanceof Stmt\Interface_) {
            $this->nameStack[] = ['kind' => 'interface', 'name' => $node->name->toString(), 'line' => $node->getLine()];
        }

        if ($node instanceof Stmt\Function_) {
            $this->frameStack[] = $this->qualifyFreeFunction($node->name->toString());
        } elseif ($node instanceof Stmt\ClassMethod) {
            $this->frameStack[] = $this->qualifyMethod($node->name->toString());
        } elseif ($node instanceof Expr\Closure) {
            $this->frameStack[] = '{closure@line:' . $node->getLine() . '}';
        } elseif ($node instanceof Expr\ArrowFunction) {
            $this->frameStack[] = '{fn@line:' . $node->getLine() . '}';
        }
        if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod
            || $node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            $this->taintStack[] = $this->inputTaint($node);
            $this->fileScopes[] = spl_object_id($node);
            $this->pathVersions[] = [];
        }

        $this->recordTaint($node);
        if ($this->reportSources) {
            $this->detectSource($node);
        }
        $this->detectSink($node);
    }

    public function leaveNode(Node $node)
    {
        $this->leaveTaintBranch($node);
        if ($node instanceof Stmt\Function_
            || $node instanceof Stmt\ClassMethod
            || $node instanceof Expr\Closure
            || $node instanceof Expr\ArrowFunction
        ) {
            array_pop($this->frameStack);
            array_pop($this->taintStack);
            array_pop($this->fileScopes);
            array_pop($this->pathVersions);
        }
        if ($node instanceof Stmt\Namespace_
            || $node instanceof Stmt\Class_
            || $node instanceof Stmt\Trait_
            || $node instanceof Stmt\Interface_
        ) {
            array_pop($this->nameStack);
        }
    }

    /** Reference to the taint map for the current (innermost) scope. */
    private function &currentTaint(): array
    {
        return $this->taintStack[count($this->taintStack) - 1];
    }

    /**
     * Forward-propagate taint through a straight-line assignment so a later
     * sink that reads the variable can be flagged. Best-effort: it follows
     * traversal (document) order, merging the possible values at if branches.
     */
    private function versionPathInputs(Node $node): void
    {
        $index = count($this->pathVersions) - 1;
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && !$node->name->isRelative()
            && in_array($node->name->toLowerString(), ['chdir', 'chroot'], true)) {
            $this->pathVersions[$index]["\0cwd"] = spl_object_id($node);
        }
        $targets = match (true) {
            $node instanceof Expr\Assign, $node instanceof Expr\AssignOp, $node instanceof Expr\AssignRef,
            $node instanceof Expr\PreInc, $node instanceof Expr\PostInc,
            $node instanceof Expr\PreDec, $node instanceof Expr\PostDec => [$node->var],
            $node instanceof Stmt\Foreach_ => [$node->valueVar, $node->keyVar],
            $node instanceof Stmt\Unset_ => $node->vars,
            default => [],
        };
        foreach ($targets as $target) {
            while ($target instanceof Expr\ArrayDimFetch) {
                $target = $target->var;
            }
            if ($target instanceof Expr\Variable && is_string($target->name)) {
                $this->pathVersions[$index][$target->name] = spl_object_id($node);
            }
        }
    }

    private function recordTaint(Node $node): void
    {
        $this->enterTaintBranch($node);
        $this->versionPathInputs($node);
        if ($node instanceof Expr\BooleanNot) {
            $operand = $node->expr instanceof Expr\ErrorSuppress ? $node->expr->expr : $node->expr;
            if ($operand instanceof Expr\FuncCall) {
                $this->negatedTransfers[spl_object_id($operand)] = true;
            }
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name
            && !$node->name->isRelative() && $node->name->toLowerString() === 'fclose') {
            $handle = $node->args[0]->value ?? null;
            if ($handle instanceof Expr\Variable && is_string($handle->name)) {
                $this->rememberFileHandle($handle->name, null);
            }
        }
        if ($node instanceof Expr\FuncCall) {
            $id = spl_object_id($node);
            if (!isset($this->negatedTransfers[$id])) {
                $this->recordRequestFileEffect($node);
            }
            unset($this->negatedTransfers[$id]);
        }
        if ($node instanceof Stmt\Foreach_) {
            $target = $node->valueVar;
            $value = $node->expr;
        } elseif ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp) {
            $target = $node->var;
            $value = $node->expr;
        } else {
            return;
        }

        $element = $target instanceof Expr\ArrayDimFetch;
        if ($element) {
            $target = $target->var;
        }
        if (!$target instanceof Expr\Variable || !is_string($target->name)) {
            return;
        }
        if (!$element) {
            $assigned = $node instanceof Expr\Assign ? $value : null;
            $this->rememberFileHandle($target->name, $assigned);
            $this->rememberTemporaryFile($target->name, $assigned);
        }
        $labels = [];
        $this->collectTaint($value, $labels);
        if ($this->pathParameters) {
            unset($this->pathParameters[count($this->pathParameters) - 1][$target->name]);
        }
        $map =& $this->currentTaint();
        if ($element || $node instanceof Expr\AssignOp) {
            // An element write or compound assignment preserves existing origins.
            $labels += $map[$target->name] ?? [];
        }
        if ($labels) {
            $map[$target->name] = $labels;
        } else {
            unset($map[$target->name]);
        }
    }

    private function enterTaintBranch(Node $node): void
    {
        if ($node instanceof Stmt\Switch_) {
            $this->fileSwitches[] = $this->requestFileState();
        } elseif ($node instanceof Stmt\Case_ && $this->fileSwitches) {
            $this->restoreRequestFiles(end($this->fileSwitches));
        }
        if ($node instanceof Stmt\If_) {
            $id = spl_object_id($node);
            $this->branches[$id] = [
                'entry' => $this->currentTaint(), 'joined' => [],
                'exits' => self::endsFlow($node->stmts), 'hasElse' => $node->else !== null,
            ];
            foreach ($node->elseifs as $alternative) {
                $this->nextBranches[spl_object_id($alternative)] = $id;
            }
            if ($node->else !== null) {
                $this->nextBranches[spl_object_id($node->else)] = $id;
            }
        } elseif ($node instanceof Stmt\ElseIf_ || $node instanceof Stmt\Else_) {
            $alternative = spl_object_id($node);
            $id = $this->nextBranches[$alternative] ?? null;
            if ($id !== null) {
                $branch =& $this->branches[$id];
                $map =& $this->currentTaint();
                if (!$branch['exits']) {
                    self::joinOrigins($branch['joined'], $map);
                }
                $map = $branch['entry'];
                $branch['exits'] = self::endsFlow($node->stmts);
                unset($this->nextBranches[$alternative]);
            }
        }
    }

    private function leaveTaintBranch(Node $node): void
    {
        if ($node instanceof Stmt\Switch_) {
            $this->restoreRequestFiles(array_pop($this->fileSwitches));
        }
        if (!$node instanceof Stmt\If_) {
            return;
        }
        $id = spl_object_id($node);
        $branch = $this->branches[$id];
        $map =& $this->currentTaint();
        if (!$branch['exits']) {
            self::joinOrigins($branch['joined'], $map);
        }
        if (!$branch['hasElse']) {
            self::joinOrigins($branch['joined'], $branch['entry']);
        }
        $map = $branch['joined'];
        unset($this->branches[$id]);
    }

    private function requestFileState(): array
    {
        return array_filter($this->currentTaint(), static fn(string $key): bool =>
            str_starts_with($key, self::FILE_CONTENT) || str_starts_with($key, self::TEMP_SLOT), ARRAY_FILTER_USE_KEY);
    }

    private function restoreRequestFiles(array $files): void
    {
        $map =& $this->currentTaint();
        $map = $files + array_diff_key($map, $this->requestFileState());
    }

    private static function endsFlow(array $body): bool
    {
        $last = $body[count($body) - 1] ?? null;
        return $last instanceof Stmt\Return_ || ($last instanceof Stmt\Expression && $last->expr instanceof Expr\Exit_);
    }

    private static function joinOrigins(array &$target, array $source): void
    {
        foreach ($source as $variable => $labels) {
            $target[$variable] = ($target[$variable] ?? []) + $labels;
        }
    }

    /**
     * Collect attacker-controlled / remote taint labels reachable in $node's
     * subtree into $found (used as a set). Does not descend into nested
     * function-like bodies, which have their own scope.
     */
    private function collectTaint(?Node $node, array &$found): void
    {
        $limited = AstWalk::walk([$node], function (Node $child) use (&$found): bool {
            return $this->collectNodeTaint($child, $found);
        }, remaining: $this->flowBudget);
        $this->flowLimited = $this->flowLimited || $limited;
    }

    private function collectNodeTaint(Node $node, array &$found): bool
    {
        if ($node instanceof Expr\Variable && is_string($node->name)) {
            static $superglobals = [
                '_GET' => '$_GET', '_POST' => '$_POST', '_REQUEST' => '$_REQUEST',
                '_COOKIE' => '$_COOKIE', '_FILES' => '$_FILES', '_SERVER' => '$_SERVER',
                '_ENV' => '$_ENV', 'GLOBALS' => '$GLOBALS',
            ];
            if (isset($superglobals[$node->name])) {
                $found[$superglobals[$node->name]] = true;
                return false;
            }
            $found += $this->currentTaint()[$node->name] ?? [];
            return false;
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name) {
            $fn = strtolower($node->name->toString());
            if ($fn === 'getenv') {
                $found['getenv()'] = true;
            } elseif (in_array($fn, ['curl_exec', 'curl_multi_exec'], true)) {
                $found['remote (curl)'] = true;
            } elseif (in_array($fn, ['file_get_contents', 'fopen', 'readfile', 'file', 'stream_get_contents', 'get_headers'], true)) {
                $arg0 = $node->args[0]->value ?? null;
                if ($arg0 instanceof Node\Scalar\String_) {
                    if (preg_match('#^\s*(https?|ftps?)://#i', $arg0->value)) {
                        $found['remote URL'] = true;
                    } elseif (preg_match('#^\s*php://(input|stdin)#i', $arg0->value)) {
                        $found['request body (php://input)'] = true;
                    }
                }
            }
            if (!$node->name->isRelative() && count($node->name->parts) === 1) {
                $this->collectFileRead($node, $fn, $found);
            }
            // A user function whose body derives its return value from a source
            // (computed in beforeTraverse()) taints its result even when called
            // with clean arguments. Additive: we still recurse into the args
            // below, so a tainted argument is also picked up.
            if (isset($this->funcReturnTaint[$fn])) {
                foreach ($this->funcReturnTaint[$fn] as $label => $_) {
                    $found[$label] = true;
                }
            }
        }
        // Nested function-like bodies have their own scope.
        return !($node instanceof Node\FunctionLike);
    }

    /**
     * A note fragment naming the attacker/remote sources feeding $exprs, or null
     * when none reach them. Merged into the sink finding's note so a report
     * shows "eval ... (tainted by $_POST)".
     *
     * @param Node ...$exprs
     */
    private function taintNote(...$exprs): ?string
    {
        return $this->taintNoteWith([], $exprs);
    }

    private function taintNoteWith(array $found, array $exprs): ?string
    {
        foreach ($exprs as $e) {
            if ($e instanceof Node) {
                $this->collectTaint($e, $found);
            }
        }
        if (!$found) {
            return null;
        }
        return 'tainted by ' . implode(', ', array_keys($found));
    }

    /** Merge a base note and a taint note into one note string (or null). */
    private static function mergeNote(?string $base, ?string $taint): ?string
    {
        $parts = array_filter([$base, $taint], fn($x) => $x !== null && $x !== '');
        return $parts ? implode('; ', $parts) : null;
    }

    private function detectSource(Node $node): void
    {
        if ($node instanceof Expr\Variable && is_string($node->name)) {
            static $globals = ['_GET', '_POST', '_REQUEST', '_COOKIE', '_FILES', '_SERVER', '_ENV', 'GLOBALS'];
            if (in_array($node->name, $globals, true)) {
                $this->findings->addSource(new Finding(
                    'source',
                    'superglobal',
                    $this->labelForVariable($node),
                    $node->getLine(),
                    $this->currentContext()
                ));
            }
        }

        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && !$node->isFirstClassCallable()) {
            $name = strtolower($node->name->toString());
            if (in_array($name, ['file_get_contents', 'fopen', 'stream_get_contents'], true)) {
                $first = $node->args[0]->value ?? null;
                if ($first instanceof Node\Scalar\String_) {
                    $val = $first->value;
                    if (strpos($val, 'php://input') === 0 || strpos($val, 'php://stdin') === 0) {
                        $stream = (strpos($val, 'php://input') === 0) ? 'php://input' : 'php://stdin';
                        $this->findings->addSource(new Finding(
                            'source',
                            'pseudo_stream',
                            $name . "('" . $stream . "')",
                            $node->getLine(),
                            $this->currentContext()
                        ));
                    }
                }
            }
        }
    }

    private function detectSink(Node $node): void
    {
        if ($node instanceof Expr\Eval_) {
            $this->findings->addSink(new Finding(
                'sink',
                'code_exec',
                'eval',
                $node->getLine(),
                $this->currentContext(),
                $this->taintNote($node->expr)
            ));
            return;
        }
        if ($node instanceof Expr\ShellExec) {
            $this->findings->addSink(new Finding(
                'sink',
                'os_exec',
                'shell_exec',
                $node->getLine(),
                $this->currentContext(),
                self::mergeNote('backticks', $this->taintNote($node))
            ));
            return;
        }
        if ($node instanceof Expr\Include_) {
            if ($node->expr instanceof Node\Scalar\String_) {
                return; // static include — uninteresting
            }
            static $kindLabels = [
                Expr\Include_::TYPE_INCLUDE      => 'include',
                Expr\Include_::TYPE_INCLUDE_ONCE => 'include_once',
                Expr\Include_::TYPE_REQUIRE      => 'require',
                Expr\Include_::TYPE_REQUIRE_ONCE => 'require_once',
            ];
            $label = $kindLabels[$node->type] ?? 'include';
            $this->findings->addSink(new Finding(
                'sink',
                'dynamic_inc',
                $label,
                $node->getLine(),
                $this->currentContext(),
                self::mergeNote('non-literal arg', $this->taintNote($node->expr))
            ));
            return;
        }
        if ($node instanceof Expr\FuncCall && !($node->name instanceof Node\Name)) {
            $this->findings->addSink(new Finding(
                'sink', 'dispatch', '$variable()', $node->getLine(), $this->currentContext(),
                self::mergeNote('variable function', $this->taintNote($node->name))
            ));
            return;
        }
        if ($node instanceof Expr\MethodCall && !($node->name instanceof Node\Identifier)) {
            $this->findings->addSink(new Finding(
                'sink', 'dispatch', '$obj->$method()', $node->getLine(), $this->currentContext(),
                self::mergeNote('variable method', $this->taintNote($node->name))
            ));
            return;
        }
        if ($node instanceof Expr\NullsafeMethodCall && !($node->name instanceof Node\Identifier)) {
            $this->findings->addSink(new Finding(
                'sink', 'dispatch', '$obj?->$method()', $node->getLine(), $this->currentContext(), 'variable method (nullsafe)'
            ));
            return;
        }
        if ($node instanceof Expr\StaticCall) {
            $variableClass = !($node->class instanceof Node\Name);
            $variableMethod = !($node->name instanceof Node\Identifier);
            if ($variableClass || $variableMethod) {
                if ($variableClass && $variableMethod) {
                    $note = 'variable static method (variable class)';
                } elseif ($variableMethod) {
                    $note = 'variable static method';
                } else {
                    $note = 'variable static class';
                }
                $this->findings->addSink(new Finding(
                    'sink', 'dispatch', 'Class::$$method()', $node->getLine(), $this->currentContext(), $note
                ));
                return;
            }
        }
        // Only flag `new $expr` (variable class). Exclude `new ClassName` (Name)
        // and `new class { ... }` (Stmt\Class_, anonymous-class definition).
        if ($node instanceof Expr\New_ && $node->class instanceof Expr) {
            $this->findings->addSink(new Finding(
                'sink', 'dispatch', 'new $variable', $node->getLine(), $this->currentContext(),
                self::mergeNote('variable class', $this->taintNote($node->class))
            ));
            return;
        }
        if ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name && !$node->isFirstClassCallable()) {
            $name = strtolower($node->name->toString());
            if (in_array($name, ['fread', 'fgets', 'file_get_contents', 'stream_get_contents'], true)
                && !$node->name->isRelative()) {
                $origins = [];
                $this->collectFileRead($node, $name, $origins);
                $dynamic = array_filter(array_keys($origins), static fn(string $origin): bool =>
                    str_starts_with($origin, self::DYNAMIC_FILE) || str_starts_with($origin, self::TRANSFER));
                if ($dynamic) {
                    $this->findings->addSink(new Finding('sink', 'file_readback', $name, $node->getLine(),
                        $this->currentContext(), 'tainted by ' . implode(', ', $dynamic)));
                }
            }
            $category = DangerousCatalog::lookup($name);
            if ($category !== null) {
                $note = $this->predicateNote($name, $node);
                if ($note === self::SKIP) {
                    return;
                }
                $argExprs = array_map(fn($a) => $a->value, $node->args);
                if ($this->trackLocalFiles && in_array($name, ['copy', 'rename'], true)
                    && !$node->name->isRelative() && Utils::hasPositionalArguments($node)) {
                    $source = $argExprs[0] ?? null;
                    $destination = $argExprs[1] ?? null;
                    if ($source instanceof Expr\BinaryOp\Concat && $destination instanceof Expr\BinaryOp\Concat
                        && $this->composedFile($source) !== null && $this->composedFile($destination) !== null) {
                        $note = self::mergeNote($note, 'source and destination use concatenated paths');
                    }
                }
                $note = self::mergeNote($note, $this->taintNoteWith($this->fileTransferOrigins, $argExprs));
                $this->findings->addSink(new Finding(
                    'sink',
                    $category,
                    $name,
                    $node->getLine(),
                    $this->currentContext(),
                    $note
                ));
            }
        }
    }

    /** Returns null (flag, no note), self::SKIP (don't flag), or a string (flag with note). */
    private function predicateNote(string $name, Expr\FuncCall $node): ?string
    {
        $args = $node->args;
        if ($name === 'header') {
            $first = $args[0]->value ?? null;
            if ($first instanceof Node\Scalar\String_) return self::SKIP;
            return 'non-literal arg';
        }
        if ($name === 'preg_replace' || $name === 'preg_filter') {
            $first = $args[0]->value ?? null;
            if ($first instanceof Node\Scalar\String_) {
                $pattern = $first->value;
                $delim = $pattern[0] ?? '';
                // PHP allows paired bracket delimiters; the closer is what we
                // search for to find the modifier suffix.
                static $pairs = ['(' => ')', '{' => '}', '[' => ']', '<' => '>'];
                $close = $pairs[$delim] ?? $delim;
                $end = strrpos($pattern, $close);
                if ($end === false || $end === 0) {
                    return self::SKIP; // malformed — don't flag
                }
                $modifiers = substr($pattern, $end + 1);
                if (strpos($modifiers, 'e') !== false) {
                    return 'e modifier';
                }
                return self::SKIP;
            }
            return 'non-literal pattern';
        }
        return null;
    }

    private function labelForVariable(Expr\Variable $node): string
    {
        $base = '$' . $node->name;
        $parent = $node->getAttribute('parent');
        if ($parent instanceof Expr\ArrayDimFetch && $parent->var === $node && $parent->dim instanceof Node\Scalar\String_) {
            return $base . "['" . $parent->dim->value . "']";
        }
        return $base;
    }

    private function currentContext(): string
    {
        if (empty($this->frameStack)) return 'auto-exec';
        return 'in-function:' . end($this->frameStack);
    }

    private function qualifyFreeFunction(string $name): string
    {
        $ns = $this->currentNamespace();
        return $ns === '' ? $name : ($ns . '\\' . $name);
    }

    private function qualifyMethod(string $name): string
    {
        // Scan inward (innermost first) for the nearest enclosing class/trait/interface.
        for ($i = count($this->nameStack) - 1; $i >= 0; $i--) {
            $entry = $this->nameStack[$i];
            if (in_array($entry['kind'], ['class', 'trait', 'interface', 'anon_class'], true)) {
                $owner = $entry['kind'] === 'anon_class' ? $entry['name'] : $this->qualifyTypeName($entry['name']);
                return $owner . '::' . $name;
            }
        }
        // No enclosing class — shouldn't happen for ClassMethod, but be safe.
        return $name;
    }

    private function qualifyTypeName(string $name): string
    {
        $ns = $this->currentNamespace();
        return $ns === '' ? $name : ($ns . '\\' . $name);
    }

    private function currentNamespace(): string
    {
        // PHP forbids nested namespace declarations, so at most one entry exists.
        foreach ($this->nameStack as $entry) {
            if ($entry['kind'] === 'namespace') return $entry['name'];
        }
        return '';
    }
}
