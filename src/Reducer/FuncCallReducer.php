<?php

namespace PHPDeobfuscator\Reducer;

use PhpParser\Node;

use PHPDeobfuscator\AttrName;
use PHPDeobfuscator\Analysis\StaticValues;
use PHPDeobfuscator\FunctionSandbox;
use PHPDeobfuscator\Reducer\EvalReducer;
use PHPDeobfuscator\Resolver;
use PHPDeobfuscator\Utils;
use PHPDeobfuscator\ValRef\ScalarValue;

class FuncCallReducer extends AbstractReducer
{
    private $funcCallMap = array();
    private $resolver;
    private $evalReducer;
    /**
     * Memo of user-function inlining outcomes (scalar result, or null when the
     * body could not be fully reduced), keyed by function name and the
     * serialized scalar argument list. Inlining re-parses and fully re-reduces
     * the body on every call site, which is prohibitively slow for obfuscators
     * that route thousands of calls through a few decoder helpers. The cache is
     * dropped whenever a new user function is registered, since that can turn
     * a previous failure into a success.
     */
    private array $inlineCache = [];
    private int $inlineCacheVersion = -1;
    /**
     * Upper bound on user-function inlinings per run. Junk-function droppers
     * define dozens of cross-calling functions; every call site re-analyses the
     * callee (and its callees), which without a cap runs for minutes.
     */
    const MAX_INLINE_ATTEMPTS = 4000;
    private int $inlineAttempts = 0;
    private ?StaticValues $staticValues = null;

    /** Optional real-execution fallback for provably pure user functions. */
    private ?\PHPDeobfuscator\PureFunction\PurityAnalyzer $purityAnalyzer = null;
    private ?\PHPDeobfuscator\PureFunction\PureFunctionExecutor $pureExecutor = null;
    /** Functions the sandbox refused; never retried. */
    private array $pureBlacklist = [];

    /**
     * Enables executing purity-verified user functions in a sandbox to resolve
     * calls the symbolic reducer cannot. Off unless the caller opts in.
     */
    public function enablePureExecution(
        \PHPDeobfuscator\PureFunction\PurityAnalyzer $analyzer,
        \PHPDeobfuscator\PureFunction\PureFunctionExecutor $executor
    ): void {
        $this->purityAnalyzer = $analyzer;
        $this->pureExecutor = $executor;
    }

    public function __construct(Resolver $resolver, EvalReducer $evalReducer)
    {
        $this->resolver = $resolver;
        $this->evalReducer = $evalReducer;
    }

    public function addReducer(FuncCallReducer\FunctionReducer $reducer)
    {
        foreach ($reducer->getSupportedNames() as $funcName) {
            if (isset($this->funcCallMap[$funcName])) {
                throw new \RuntimeException("Tried adding {$funcName} from reducer " . get_class($reducer)
                    . "but was already added from " . get_class($this->funcCallMap[$funcName]));
            }
            $this->funcCallMap[$funcName] = $reducer;
        }
    }

    public function reduceFunctionCall(Node\Expr\FuncCall $node)
    {
        if ($node->isFirstClassCallable()) {
            return null;
        }
        $replacement = null;
        try {
            return $replacement = $this->replaceFunctionCall($node);
        } finally {
            if ($replacement === null) {
                // The call stays: it may change variables when it runs.
                $this->resolver->forgetWrittenBy($node);
            }
        }
    }

    private function replaceFunctionCall(Node\Expr\FuncCall $node)
    {
        if (!Utils::hasPositionalArguments($node)) {
            return null;
        }
        if ($node->name instanceof Node\Name) {
            $name = Utils::resolvedFunctionName($node->name);
            if ($name === null || $name !== $node->name->toLowerString()) {
                return null;
            }
        } else {
            try {
                $name = Utils::getValue($node->name);
            } catch (\PHPDeobfuscator\Exceptions\BadValueException $e) {
                $replacement = $this->resolveGlobalsLiteralClosureCall($node);
                if ($replacement !== null) {
                    return $replacement;
                }
                $name = $this->resolveGlobalsLiteralName($node->name);
                if ($name === null) {
                    return;
                }
            }
            // The resolved value must be a usable function name. A variable can
            // hold an arbitrary string (e.g. 'echo 1;'); rewriting that into a
            // call name would emit invalid code, so leave the call untouched.
            if (!$this->isValidFunctionName($name)) {
                return;
            }
            // A callable string is absolute, independent of namespace and imports.
            $nameNode = $node->getAttribute(AttrName::FUNCTION_CONTEXT) || str_contains($name, '\\')
                ? new Node\Name\FullyQualified(ltrim($name, '\\'))
                : new Node\Name($name);
            // Special case for MetadataVisitor
            $nameNode->setAttribute('replaces', $node->name);
            $node->name = $nameNode;
        }
        // Normalise to lowercase - function names are case insensitive
        return $this->makeFunctionCall(strtolower(ltrim($name, '\\')), $node);
    }

    /**
     * Whether $name is a syntactically valid (optionally namespaced) PHP
     * function name. Guards against rewriting a call when a variable callee
     * resolved to a string that is not a real identifier.
     */
    private function isValidFunctionName($name): bool
    {
        return is_string($name)
            && preg_match('/^\\\\?[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*(\\\\[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)*$/', $name) === 1;
    }

    private function makeFunctionCall($name, $node)
    {
        if(!isset($this->funcCallMap[$name])) {
            if ($node->getAttribute(AttrName::FUNCTION_CONTEXT)) {
                return null;
            }
            return $this->tryInlineUserFunction($name, $node);
        }
        if ($this->resolver->getGlobalEffects()->writtenArguments($node) !== []) {
            return; // `str_replace($a, $b, $c, $count)`: the write to $count would vanish
        }
        $args = array();
        foreach ($node->args as $arg) {
            $args[] = Utils::getValueRef($arg->value);
        }
        return $this->funcCallMap[$name]->execute($name, $args, $node);
    }

    /**
     * Targeted fallback: $GLOBALS["literal"](args) where the literal was
     * assigned a closure literal at global scope. Returns a fully-evaluated
     * scalar replacement node, or null to leave the call site untouched.
     *
     * Strategy: reduce the body with the call's arguments bound to the
     * closure's parameters (see runBoundBody). If the reduced body's last
     * stmt is a Return_ with a known scalar VALUE, return that scalar.
     */
    private function resolveGlobalsLiteralClosureCall(Node\Expr\FuncCall $node): ?Node
    {
        $expr = $node->name;
        if (!($expr instanceof Node\Expr\ArrayDimFetch)) {
            return null;
        }
        $var = $expr->var;
        if (!($var instanceof Node\Expr\Variable)
            || !is_string($var->name) || $var->name !== 'GLOBALS'
        ) {
            return null;
        }
        $dim = $expr->dim;
        if (!($dim instanceof Node\Scalar\String_)) {
            return null;
        }
        $closure = $this->resolver->getGlobalClosure($dim->value);
        if ($closure === null || $closure->getAttribute(AttrName::FUNCTION_CONTEXT)
            || $node->getAttribute(AttrName::FUNCTION_CONTEXT)
            || $this->resolver->getGlobalEffects()->writesGlobals($closure)) {
            return null; // the write would vanish along with the call
        }
        if (count($closure->params) !== count($node->args)) {
            return null;
        }
        try {
            $argNodes = [];
            foreach ($closure->params as $i => $param) {
                $paramName = $param->var->name;
                if (!is_string($paramName)) {
                    return null;
                }
                $argNodes[$paramName] = Utils::cloneAst($node->args[$i]->value);
            }
            $stmts = $this->runBoundBody($argNodes, $closure->stmts);
        } catch (\Throwable $e) {
            return null;
        }
        $value = $this->extractInlinedReturn($stmts);
        return $value === null ? null : Utils::scalarToNode($value);
    }

    /**
     * Reduce a function body with its parameters bound to the given arguments.
     *
     * The body runs in a synthetic parameter-less closure, which isolates its
     * locals from the caller's scope (the Resolver is shared with the outer
     * traversal). Arguments belong to the caller, though: in `f("one", $a)`
     * the `$a` is not f's own parameter `$a`. So every argument is evaluated
     * into a temporary before the first parameter exists; binding them one by
     * one would let a later argument read an earlier parameter and replace
     * attacker input with a constant. The NUL in the temporaries' names keeps
     * them apart from any variable written in the sample.
     *
     * The closure is built in memory: printing the body and parsing it back
     * cost more than the reduction itself on samples that call a decoder
     * thousands of times.
     *
     * @param array<string, Node\Expr> $argNodes parameter name => argument
     * @return Node\Stmt[] the reduced closure, for extractInlinedReturn()
     */
    private function runBoundBody(array $argNodes, array $body): array
    {
        $temporaries = [];
        $bindings = [];
        foreach ($argNodes as $paramName => $argNode) {
            if ($argNode instanceof Node\Scalar && !($argNode instanceof Node\Scalar\Encapsed)) {
                $value = $argNode; // a literal reads no variable, needs no temporary
            } else {
                $value = new Node\Expr\Variable("\0arg" . count($temporaries));
                $temporaries[] = new Node\Stmt\Expression(new Node\Expr\Assign($value, $argNode));
                $value = clone $value;
            }
            $bindings[] = new Node\Stmt\Expression(
                new Node\Expr\Assign(new Node\Expr\Variable((string) $paramName), $value));
        }
        $closure = new Node\Expr\Closure([
            'stmts' => array_merge($temporaries, $bindings, Utils::cloneAst($body)),
        ], [AttrName::INLINED_BODY => true]);
        return $this->evalReducer->runEvalStmts([new Node\Stmt\Expression($closure)]);
    }

    /**
     * Targeted fallback for the obfuscation pattern $GLOBALS["literal"](...).
     *
     * Bypasses the ValRef mutability check which defeats the normal
     * ResolveValueVisitor path on real-world samples (any branching
     * statement in the global scope flips Resolver::setCurrentVarsMutable
     * and marks every top-level ScalarValue mutable). Only fires for the
     * exact shape $GLOBALS[<string literal>] and only returns a value
     * that looks like a valid PHP function identifier.
     *
     * Closure caveat: the lookup uses whatever value the Resolver had
     * recorded by the time the closure literal was visited, not the value
     * at PHP-runtime call time. Acceptable for deobfuscation readability;
     * obfuscators don't reassign their function-name globals.
     */
    private function resolveGlobalsLiteralName(Node $expr)
    {
        if (!($expr instanceof Node\Expr\ArrayDimFetch)) {
            return null;
        }
        $var = $expr->var;
        if (!($var instanceof Node\Expr\Variable)) {
            return null;
        }
        if (!is_string($var->name) || $var->name !== 'GLOBALS') {
            return null;
        }
        $dim = $expr->dim;
        if (!($dim instanceof Node\Scalar\String_)) {
            return null;
        }
        $valRef = $this->resolver->getGlobalScope()->getVariable($dim->value);
        if (!($valRef instanceof ScalarValue)) {
            return null;
        }
        // Bypass the mutability check intentionally — that's the whole
        // point of this fallback. Toggle isMutable off for the read and
        // restore it after, so we don't perturb the rest of the pipeline.
        $wasMutable = $valRef->isMutable();
        $valRef->setMutable(false);
        try {
            $name = $valRef->getValue();
        } finally {
            $valRef->setMutable($wasMutable);
        }
        if (!is_string($name)) {
            return null;
        }
        if (!preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $name)) {
            return null;
        }
        return $name;
    }

    /**
     * Fallback for calls to user-defined functions registered by
     * UserFunctionPrepass. Mirrors resolveGlobalsLiteralClosureCall: reduces
     * the body with the arguments bound to the parameters (see runBoundBody)
     * and returns the scalar result if the body reduces fully.
     */
    private function tryInlineUserFunction(string $name, Node\Expr\FuncCall $node): ?Node
    {
        $func = $this->resolver->getUserFunction($name);
        if ($func === null || $this->resolver->getGlobalEffects()->writesGlobals($func)) {
            return null; // a write to a global would vanish along with the call
        }
        // Direct sandbox execution for calls the symbolic binder cannot model -
        // array arguments (array_map("chr", $table) decoders) or variadic
        // functions - but whose arguments are all fully known. The symbolic
        // path below only handles scalar args bound one-to-one to params.
        $directValues = $this->fullyKnownArgValues($node);
        if ($directValues !== null) {
            $paramsSimple = count($func->params) === count($node->args);
            foreach ($func->params as $param) {
                if ($param->byRef || $param->variadic) {
                    $paramsSimple = false;
                }
            }
            $anyArrayArg = false;
            foreach ($directValues as $v) {
                if (is_array($v)) {
                    $anyArrayArg = true;
                }
            }
            if (!$paramsSimple || $anyArrayArg) {
                if (++$this->inlineAttempts > self::MAX_INLINE_ATTEMPTS) {
                    return null;
                }
                $value = $this->tryStaticHelper($func, $node, $directValues)
                    ?? $this->tryExecutePure($name, $directValues);
                return $value === null ? null : Utils::scalarToNode($value);
            }
        }

        if (count($func->params) !== count($node->args)) {
            return null; // symbolic binding needs one arg per param
        }
        foreach ($func->params as $param) {
            if ($param->byRef || $param->variadic) {
                return null;
            }
        }
        if (++$this->inlineAttempts > self::MAX_INLINE_ATTEMPTS) {
            return null;
        }

        try {
            $argNodes = [];
            $argValues = [];
            $cacheable = true;
            foreach ($func->params as $i => $param) {
                $paramName = $param->var->name;
                if (!is_string($paramName)) {
                    return null;
                }
                try {
                    $argVal = Utils::getValue($node->args[$i]->value);
                    if (is_array($argVal) || is_object($argVal) || is_resource($argVal)) {
                        return null;
                    }
                    $argNode = Utils::scalarToNode($argVal);
                    $argValues[] = $argVal;
                } catch (\PHPDeobfuscator\Exceptions\BadValueException $e) {
                    $argNode = Utils::cloneAst($node->args[$i]->value);
                    $cacheable = false;
                }
                $argNodes[$paramName] = $argNode;
            }
            // Unknown arguments: the result is only worth caching when it was a
            // failure - a function that could not be reduced with opaque inputs
            // will not reduce at the next call site with opaque inputs either.
            $cacheKey = $cacheable ? strtolower($name) . ':' . serialize($argValues) : strtolower($name) . ':?';
            if ($cacheKey !== null) {
                $version = $this->resolver->getUserFunctionVersion();
                if ($version !== $this->inlineCacheVersion) {
                    $this->inlineCache = [];
                    $this->inlineCacheVersion = $version;
                }
                $bodyId = $this->resolver->getDeclaredBodyId();
                $bodyCacheKey = $bodyId === null ? null : $bodyId . '@' . $cacheKey;
                foreach ([$cacheKey, $bodyCacheKey] as $key) {
                    if ($key !== null && array_key_exists($key, $this->inlineCache)) {
                        $cached = $this->inlineCache[$key];
                        return $cached === null ? null : Utils::scalarToNode($cached);
                    }
                }
            }
            $globalReads = $this->resolver->getGlobalReads();
            $stmts = $this->runBoundBody($argNodes, $func->stmts);
        } catch (\Throwable $e) {
            return null;
        }
        $value = $this->extractInlinedReturn($stmts);
        if ($value === null && $cacheable) {
            $value = $this->tryStaticHelper($func, $node, $argValues)
                ?? $this->tryExecutePure($name, $argValues);
        }
        // Only record if no function was registered while reducing the body;
        // otherwise a later attempt might legitimately do better. A result that
        // depends on a global only holds in the same function body.
        if ($this->resolver->getGlobalReads() !== $globalReads) {
            $cacheKey = $bodyCacheKey;
        }
        if ($cacheKey !== null && $this->resolver->getUserFunctionVersion() === $this->inlineCacheVersion
            && ($cacheable || $value === null)) {
            $this->inlineCache[$cacheKey] = $value;
        }
        return $value === null ? null : Utils::scalarToNode($value);
    }

    private function tryStaticHelper(Node\Stmt\Function_ $function, Node\Expr\FuncCall $node, array $args)
    {
        foreach ($node->args as $arg) {
            if (!Utils::isSideEffectFree($arg->value)) {
                return null;
            }
        }
        $this->staticValues ??= new StaticValues([]);
        $value = $this->staticValues->inferFunction($function, $args);
        return is_scalar($value) ? $value : null;
    }

    /**
     * Last-resort resolution for calls the symbolic reducer could not reduce:
     * if the function and its whole call graph pass the purity analysis, run it
     * for real in the sandbox and use the value it produces.
     *
     * Returns null on any doubt - unverified function, sandbox error,
     * non-scalar or null result.
     *
     * @param scalar[] $argValues
     * @return scalar|null
     */
    /**
     * Argument values for a call when every argument is a fully-known scalar or
     * a (bounded) array of scalars; null if any argument is unknown or holds an
     * object/resource. Used to feed the sandbox for array/variadic calls.
     *
     * @return array<int, scalar|array|null>|null
     */
    private function fullyKnownArgValues(Node\Expr\FuncCall $node): ?array
    {
        $vals = [];
        foreach ($node->args as $arg) {
            try {
                $v = Utils::getValue($arg->value);
            } catch (\PHPDeobfuscator\Exceptions\BadValueException $e) {
                return null;
            }
            if (!$this->isScalarOrScalarArray($v)) {
                return null;
            }
            $vals[] = $v;
        }
        return $vals;
    }

    private function isScalarOrScalarArray($v, int $depth = 0): bool
    {
        if ($v === null || is_scalar($v)) {
            return true;
        }
        if (is_array($v) && $depth < 8) {
            foreach ($v as $x) {
                if (!$this->isScalarOrScalarArray($x, $depth + 1)) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    private function tryExecutePure(string $name, array $argValues)
    {
        if ($this->purityAnalyzer === null || $this->pureExecutor === null) {
            return null;
        }
        $key = strtolower($name);
        if (isset($this->pureBlacklist[$key])) {
            return null;
        }
        if (!$this->purityAnalyzer->isPure($key)) {
            $this->pureBlacklist[$key] = true;
            return null;
        }
        $printer = new \PHPDeobfuscator\ExtendedPrettyPrinter();
        $defs = [];
        try {
            foreach ($this->purityAnalyzer->getDependencies() as $dep) {
                $func = $this->resolver->getUserFunction($dep);
                if ($func === null) {
                    $this->pureBlacklist[$key] = true;
                    return null;
                }
                $defs[strtolower($dep)] = $printer->prettyPrint([$func]);
            }
        } catch (\Throwable $e) {
            $this->pureBlacklist[$key] = true;
            return null;
        }
        if (!$defs) {
            $this->pureBlacklist[$key] = true;
            return null;
        }
        $result = $this->pureExecutor->call($defs, $key, $argValues);
        if (empty($result['ok'])) {
            // Only stop retrying when the refusal is a property of the function
            // itself (non-deterministic, produced output, failed to define).
            // A per-call refusal may not apply to other arguments, and a
            // transient sandbox failure says nothing about the function -
            // blacklisting on either would cascade to every dependent decoder.
            if (($result['kind'] ?? 'function') === 'function') {
                $this->pureBlacklist[$key] = true;
            }
            return null;
        }
        $value = $result['value'] ?? null;
        if ($value === null || !is_scalar($value)) {
            return null;
        }
        return $value;
    }

    /**
     * Returns the scalar an inlined closure body returns, or null when the body
     * did not reduce to a closure ending in a single provable scalar `return`.
     *
     * Replacing the call with that scalar deletes every other statement of the
     * body from the program, so each of them must be provably inert: the
     * parameter bindings and other `$var = <pure expr>;` stores, bare pure
     * expression statements, `global` imports and no-ops. Anything else - a
     * residual call (`file_put_contents(...)`, `mail(...)`), `echo`, an `if`
     * holding an earlier `return` - means the call has effects (or a value)
     * the last `return` does not capture, and the call stays as written. This
     * also keeps the `-a` report honest: a sink inlined away would otherwise be
     * reported as dormant.
     */
    private function extractInlinedReturn(array $stmts)
    {
        if (count($stmts) !== 1 || !($stmts[0] instanceof Node\Stmt\Expression)) {
            return null;
        }
        $reducedClosure = $stmts[0]->expr;
        if (!($reducedClosure instanceof Node\Expr\Closure)) {
            return null;
        }
        $bodyStmts = $reducedClosure->stmts;
        if (empty($bodyStmts)) {
            return null;
        }
        $last = end($bodyStmts);
        if (!($last instanceof Node\Stmt\Return_) || $last->expr === null) {
            return null;
        }
        for ($i = 0, $n = count($bodyStmts) - 1; $i < $n; $i++) {
            if (!$this->isInertStatement($bodyStmts[$i])) {
                return null;
            }
        }
        try {
            $value = Utils::getValue($last->expr);
        } catch (\PHPDeobfuscator\Exceptions\BadValueException $e) {
            return null;
        }
        if (is_array($value) || is_object($value) || is_resource($value)) {
            return null;
        }
        return $value;
    }

    /** A statement whose removal from an inlined body cannot change behaviour. */
    private function isInertStatement(Node $stmt): bool
    {
        if ($stmt instanceof Node\Stmt\Nop || $stmt instanceof Node\Stmt\Global_) {
            return true;
        }
        if (!($stmt instanceof Node\Stmt\Expression)) {
            return false;
        }
        $expr = $stmt->expr;
        if ($expr instanceof Node\Expr\Assign) {
            return $expr->var instanceof Node\Expr\Variable && is_string($expr->var->name)
                && (Utils::isSideEffectFree($expr->expr) || $this->isComputedArrayCall($expr->expr));
        }
        return Utils::isSideEffectFree($expr) || $this->isComputedArrayCall($expr);
    }

    /** `array_push($local, ...)` whose effect the Resolver computed: it only changes a local. */
    private function isComputedArrayCall(Node $expr): bool
    {
        if (!($expr instanceof Node\Expr\FuncCall) || $expr->getAttribute(AttrName::CALL_RESULT) === null
            || !($expr->args[0]->value instanceof Node\Expr\Variable)) {
            return false;
        }
        foreach ($expr->args as $arg) {
            if (!Utils::isSideEffectFree($arg->value)) {
                return false;
            }
        }
        return true;
    }

}
