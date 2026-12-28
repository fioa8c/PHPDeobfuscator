<?php

namespace PHPDeobfuscator;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\Node\Expr;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;

use PHPDeobfuscator\ValRef\ArrayVal;
use PHPDeobfuscator\ValRef\ByReference;
use PHPDeobfuscator\ValRef\GlobalVarArray;
use PHPDeobfuscator\ValRef\ScalarValue;
use PHPDeobfuscator\ValRef\UnknownValRef;
use PHPDeobfuscator\VarRef\ArrayAccessVariable;
use PHPDeobfuscator\VarRef\LiteralName;
use PHPDeobfuscator\VarRef\PropertyAccessVariable;
use PHPDeobfuscator\VarRef\UnknownVarRef;

class Resolver extends \PhpParser\NodeVisitorAbstract
{
    /**
     * Stands among mutated names for an eval or include (it is no variable
     * name). It matters at the start of a loop, whose body is visited once:
     * an eval late in it also changes what the next iteration sees.
     */
    private const RUNS_CODE = 'eval()';
    private const DEFINES_CONSTANT = 'define()';
    private const BINDS_REFERENCE = '=&';

    private DecodingUses $decodingUses;
    private Barewords $barewords;
    private GlobalEffects $globalEffects;
    private int $globalReads = 0;

    private $scope = null;
    private $globalScope;
    private $nameScope;
    private $constants;

    /** @var array<string, \PhpParser\Node\Expr\Closure> */
    private array $globalClosures = [];

    /**
     * Stack, one entry per enclosing `switch`: the names its cases may write
     * (so only those become uncertain at each `case` boundary), or null when
     * the switch mutates something unanalysable (variable-variable, a
     * `$GLOBALS[...]` write, extract/parse_str) — then every variable is marked
     * mutable, as before. Mirrors how loops/`if` narrow via branchMutatedNames.
     */
    private array $switchMutatedStack = [];

    /** @var \WeakMap<Expr, Expr|false> operand to its conditional, or false while skipping it */
    private \WeakMap $conditionalOperands;
    /** @var \WeakMap<Expr, array{?array, ?array}> variables written and bound to references */
    private \WeakMap $conditionalWrites;
    /** @var \WeakMap<Expr, array{string, array<string, ?ValRef>}> the visited operand of a conditional that runs code or writes, and the old values */
    private \WeakMap $conditionalCode;

    /** @var array<string, \PhpParser\Node\Stmt\Function_> */
    private array $userFunctions = [];
    /** Bumped on every registerUserFunction(); lets callers invalidate memoized inlining results. */
    private int $userFunctionVersion = 0;

    public function __construct()
    {
        // TODO This was in beforeTraverse but we want to share globals
        // between calls to eval so can't reset on each traversal.
        // Maybe make an option to share certain things in eval
        $this->decodingUses = new DecodingUses();
        $this->barewords = new Barewords();
        $this->globalEffects = new GlobalEffects();
        $this->conditionalOperands = new \WeakMap();
        $this->conditionalWrites = new \WeakMap();
        $this->conditionalCode = new \WeakMap();
        $this->scope = null;
        $this->newScope('global');
        $this->scope->setSuperGlobal('GLOBALS', new GlobalVarArray($this));
        $this->globalScope = $this->scope;
        $this->nameScope = array(
            'function' => '',
            'namespace' => '',
            'class' => '',
            'method' => '',
            'trait' => ''
        );
        $this->constants = array(
            'PHP_EOL' => "\n"
        );
    }

    public function enterNode(Node $node)
    {
        $conditional = $this->conditionalOperands[$node] ?? null;
        if ($conditional !== null) {
            unset($this->conditionalOperands[$node]);
            if ($this->skipConditionalOperand($conditional, $node)) {
                $this->conditionalOperands[$node] = false;
                return NodeTraverser::DONT_TRAVERSE_CURRENT_AND_CHILDREN;
            }
        }

        $mutableContext = $node->getAttribute('enterMutableContext');
        if ($mutableContext !== null) {
            // true => mark every variable mutable; an array => only those names.
            $this->setCurrentVarsMutable($mutableContext === true ? null : $mutableContext);
        }
        if ($node instanceof Stmt\Expression) {
            $call = $node->expr instanceof Expr\Assign ? $node->expr->expr : $node->expr;
            if ($call instanceof Expr\FuncCall) {
                $call->setAttribute(AttrName::STATEMENT_CALL, true);
            }
        }
        $this->globalEffects->enterNode($node);
        $this->updateNameScope($node, true);
        if ($this->changesScope($node)) {
            $this->newScope($this->nameForScope($node));
            $this->scope->setFunction($node);
            // Inherit variables from the use clause
            if ($node instanceof Expr\Closure) {
                foreach ($node->uses as $use) {
                    $var = new LiteralName($use->var->name);
                    $parentScope = $this->scope->getParent();
                    if ($use->byRef) {
                        $val = new ByReference($var, $parentScope);
                    } else {
                        $val = Utils::copyValue($var->getValue($parentScope));
                    }
                    // Only assign if variable is known
                    if ($val !== null) {
                        $var->assignValue($this->scope, $val);
                    }
                }
            }
        }
        // Transform AssignOp into the longer form BinaryOp
        if ($node instanceof Expr\AssignOp\Coalesce) {
            // Keep the single evaluation of the target, including its offset.
            $this->conditionalOperands[$node->expr] = $node;
        } elseif ($node instanceof Expr\AssignOp) {
            $op = str_replace('AssignOp', 'BinaryOp', get_class($node));
            $binOp = new $op($node->var, $node->expr);
            $binOp->setAttribute(AttrName::SELF_ASSIGN, true);
            return new Expr\Assign($node->var, $binOp);
        }

        if ($node instanceof Expr\Ternary) {
            if ($node->if !== null) {
                $this->conditionalOperands[$node->if] = $node;
            }
            $this->conditionalOperands[$node->else] = $node;
        } elseif ($node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\BooleanOr
            || $node instanceof Expr\BinaryOp\LogicalAnd || $node instanceof Expr\BinaryOp\LogicalOr
            || $node instanceof Expr\BinaryOp\Coalesce) {
            $this->conditionalOperands[$node->right] = $node;
        }

        $pattern = $node instanceof Expr\Assign ? $node->var
            : ($node instanceof Stmt\Foreach_ ? $node->valueVar : null);
        if ($pattern instanceof Expr\List_ || $pattern instanceof Expr\Array_) {
            $this->enterDestructuring($pattern);
        }

        if ($node instanceof Stmt\For_) {
            // Everything except the init expression. Only variables that the
            // loop may reassign become mutable inside it; loop-invariant ones
            // keep their value (see loopMutatedNames).
            $names = $this->loopMutatedNames($node);
            $this->setNodesInMutableContext($node->cond, $names);
            $this->setNodesInMutableContext($node->loop, $names);
            $this->setNodesInMutableContext($node->stmts, $names);
        }
        if ($node instanceof Stmt\Foreach_) {
            $this->setNodesInMutableContext($node->stmts, $this->loopMutatedNames($node));
        }
        if ($node instanceof Stmt\While_ || $node instanceof Stmt\Do_) {
            $this->setCurrentVarsMutable($this->loopMutatedNames($node));
        }
        if ($node instanceof Stmt\Switch_) {
            // Narrow which variables a `case` boundary makes uncertain to those
            // the switch may actually write (like If_/loops do via
            // branchMutatedNames). A `$GLOBALS[...]` write surfaces only as the
            // name 'GLOBALS', which does not identify the aliased global, so fall
            // back to "everything mutable" for that switch to stay sound.
            $names = $this->branchMutatedNames($node);
            if ($names !== null && in_array('GLOBALS', $names, true)) {
                $names = null;
            }
            $this->switchMutatedStack[] = $names;
        }
        if ($node instanceof Stmt\Case_) {
            // Conditional/fall-through execution: only variables the switch may
            // write become uncertain at each case boundary. Read-only variables
            // (and the $GLOBALS backing array) keep their value and stay reducible.
            $names = empty($this->switchMutatedStack) ? null : end($this->switchMutatedStack);
            $this->setCurrentVarsMutable($names);
        }
        if ($node instanceof Stmt\Label) {
            // A goto target is reachable from anywhere: any variable might differ.
            $this->setCurrentVarsMutable();
        }
    }

    private function setNodesInMutableContext(array $nodes, ?array $names = null)
    {
        foreach ($nodes as $node) {
            // true (null $names) => mark all mutable; an array => only those names.
            $node->setAttribute('enterMutableContext', $names === null ? true : $names);
            return;
        }
    }

    private function nodeCanBranch(Node $node)
    {
        return $node instanceof Stmt\If_
            || $node instanceof Stmt\For_
            || $node instanceof Stmt\Foreach_
            || $node instanceof Stmt\While_
            || $node instanceof Stmt\Do_
            || $node instanceof Stmt\Switch_;
    }

    public function leaveNode(Node $node)
    {
        if (($this->conditionalOperands[$node] ?? null) === false) {
            unset($this->conditionalOperands[$node]);
            return null;
        }
        $retNode = null;
        $this->updateNameScope($node, false);
        if ($this->changesScope($node)) {
            $this->leaveScope();
        }
        try {
            $retNode = $this->trackNode($node);
        } catch (Exceptions\BadValueException | \TypeError | \ValueError | \InvalidArgumentException $e) {
            // Value tracking hit something it cannot model. Losing precision is
            // acceptable; aborting the deobfuscation of the whole file is not.
            $this->setCurrentVarsMutable();
        }
        if ($node instanceof Stmt\Switch_) {
            array_pop($this->switchMutatedStack);
        }
        if ($this->nodeCanBranch($node)) {
            // After a branch/loop, only the variables it may have written are
            // uncertain. Read-only variables - including global-imported ones
            // that share their value object with the enclosing scope - keep
            // their value (null => unanalysable => mark every variable mutable).
            $this->setCurrentVarsMutable($this->branchMutatedNames($node));
        }
        if ($node instanceof Expr) {
            $this->forgetConditionalCode($node);
        }
        if (isset($this->conditionalWrites[$node])) {
            [$names, $aliases] = $this->conditionalWrites[$node];
            unset($this->conditionalWrites[$node]);
            $this->forgetConditionalWrites($names, $aliases);
        }
        return $retNode;
    }

    private function skipConditionalOperand(Expr $conditional, Expr $operand): bool
    {
        // The condition/left operand is already visited. An unreachable arm
        // must have no effect on tracking, even if its contents are known.
        $test = match (true) {
            $conditional instanceof Expr\Ternary => $conditional->cond,
            $conditional instanceof Expr\AssignOp\Coalesce => $conditional->var,
            default => $conditional->left,
        };
        try {
            $value = Utils::getOperandValue($test);
            $runs = match (true) {
                $conditional instanceof Expr\Ternary => (bool) $value === ($operand === $conditional->if),
                $conditional instanceof Expr\BinaryOp\Coalesce,
                $conditional instanceof Expr\AssignOp\Coalesce => $value === null,
                $conditional instanceof Expr\BinaryOp\BooleanAnd,
                $conditional instanceof Expr\BinaryOp\LogicalAnd => (bool) $value,
                default => !$value, // boolean or logical OR
            };
            if (!$runs) {
                return true;
            }
        } catch (Exceptions\BadValueException $e) {
            // This operand may run.
        }

        $this->forgetConditionalCode($conditional); // of the other arm
        // Preserve a possibly executed write in the source without treating
        // it as an assignment in the other arm or as a known value afterward.
        $names = [];
        $known = $this->collectMutations($operand, $names);
        $written = array_values(array_unique(array_diff($names, [self::RUNS_CODE])));
        if ($known && $this->canUndoWrites($written)) {
            if ($names) {
                // `$ok && eval(base64_decode(...))`: skipping it would hide the
                // payload. What the code writes is only known once it is open.
                $before = [];
                foreach ($written as $name) {
                    $value = $this->scope->getVariable($name);
                    $before[$name] = Utils::copyValue($value);
                    $value?->setMutable(true);
                }
                $this->conditionalCode[$conditional] = [match (true) {
                    $conditional instanceof Expr\Ternary => $operand === $conditional->if ? 'if' : 'else',
                    $conditional instanceof Expr\AssignOp\Coalesce => 'expr',
                    default => 'right',
                }, $before];
                [$previous, $previousAliases] = $this->conditionalWrites[$conditional] ?? [[], []];
                $this->conditionalWrites[$conditional] = [
                    $previous !== null ? array_merge($previous, $written) : null,
                    $previousAliases,
                ];
            }
            return false;
        }
        $aliases = (!$known || in_array(self::BINDS_REFERENCE, $names, true))
            ? $this->conditionalAliases($operand)
            : [];
        [$previous, $previousAliases] = $this->conditionalWrites[$conditional] ?? [[], []];
        $this->conditionalWrites[$conditional] = [
            $known && $previous !== null ? array_merge($previous, $names) : null,
            $aliases !== null && $previousAliases !== null ? array_merge($previousAliases, $aliases) : null,
        ];
        return true;
    }

    /**
     * Whether an operand that writes these variables can be visited and its
     * writes taken back afterwards. That needs plain variables: a write through
     * an array, an object or a reference may change others too.
     */
    private function canUndoWrites(array $names): bool
    {
        foreach ($names as $name) {
            if (in_array($name, [self::BINDS_REFERENCE, self::DEFINES_CONSTANT, 'GLOBALS', 'this'], true)
                || isset($this->scope->getSuperGlobals()[$name])) {
                return false;
            }
            $value = $this->scope->getVariable($name);
            if ($value !== null && !$value instanceof ValRef\ScalarValue && !$value instanceof ValRef\UnknownValRef) {
                return false;
            }
        }
        return true;
    }

    /**
     * The visited operand may not have run. Its variables get their old values
     * back, for the other arm (conditionalWrites makes them uncertain after the
     * whole expression); whatever else its code wrote is uncertain from here on.
     */
    private function forgetConditionalCode(Expr $conditional): void
    {
        if (!isset($this->conditionalCode[$conditional])) {
            return;
        }
        [$arm, $before] = $this->conditionalCode[$conditional];
        $operand = $conditional->$arm;
        unset($this->conditionalCode[$conditional]);
        foreach ($before as $name => $value) {
            if ($value === null) {
                $this->scope->unsetVariable($name);
            } else {
                $this->scope->setVariable($name, $value);
            }
        }
        $names = [];
        $known = $this->collectMutations($operand, $names);
        $names = array_filter($names, static fn($name) => !array_key_exists($name, $before));
        $aliases = (!$known || in_array(self::BINDS_REFERENCE, $names, true))
            ? $this->conditionalAliases($operand)
            : [];
        $this->forgetConditionalWrites($known ? $names : null, $aliases);
    }

    /** Names that may be bound to each other, or null for a dynamic reference target. */
    private function conditionalAliases(Expr $operand): ?array
    {
        $aliases = [];
        $bindings = (new NodeFinder())->find($operand, static function (Node $node): bool {
            return $node instanceof Expr\AssignRef || ($node instanceof Expr\ArrayItem && $node->byRef);
        });
        foreach ($bindings as $binding) {
            $source = $binding instanceof Expr\AssignRef ? $binding->expr : $binding->value;
            if (!$this->collectAssignTarget($source, $aliases)
                || ($binding instanceof Expr\AssignRef && !$this->collectAssignTarget($binding->var, $aliases))) {
                return null;
            }
        }
        return $aliases;
    }

    private function forgetConditionalWrites(?array $names, ?array $aliases): void
    {
        $containerWrite = false;
        foreach ($names ?? [] as $name) {
            $value = $this->scope->getVariable($name);
            try {
                if ($value instanceof ByReference) {
                    $value = $value->getTarget();
                }
            } catch (Exceptions\BadValueException $e) {
                continue;
            }
            if ($value instanceof ArrayVal || $value instanceof ValRef\ObjectVal) {
                // A write through a container can change another variable
                // through a reference stored in one of its elements.
                $containerWrite = true;
                break;
            }
        }
        $this->setCurrentVarsMutable($names);
        if ($containerWrite) {
            $this->setCurrentVarsMutable();
        }

        // Later assignments cannot make these values known: a write to
        // either of the possible aliases may still change the other one.
        foreach ($aliases ?? array_keys($this->scope->getVariables()) as $name) {
            $scope = $this->scope;
            if ($name === 'GLOBALS') {
                $scope = $this->getGlobalScope();
                foreach ($scope->getVariables() as $key => $value) {
                    $scope->setVariable($key, new ByReference(UnknownVarRef::$ANY, $scope));
                }
                continue;
            }
            $scope->setVariable($name, new ByReference(UnknownVarRef::$ANY, $scope));
        }
    }

    /** Scope/value bookkeeping for a node on the way out; may return a replacement node. */
    private function trackNode(Node $node)
    {
        $retNode = null;
        if ($node instanceof Expr\Assign) {
            $this->onAssign($node);
            // Try to transform BinaryOp back into AssignOp
            if ($node->expr instanceof Expr\BinaryOp) {
                $op = str_replace('BinaryOp', 'AssignOp', get_class($node->expr));
                if (class_exists($op)) {
                    $varRef = $this->resolveVariable($node->var);
                    $leftVar = $this->resolveVariable($node->expr->left);
                    $isVarRef = !($leftVar instanceof UnknownVarRef) || !$leftVar->notAVarRef();
                    // If they are the same reference then we can combine
                    if ($isVarRef && $varRef == $leftVar) {
                        $retNode = new $op($node->expr->left, $node->expr->right);
                    }
                }
            }
        }
        if ($node instanceof Expr\AssignRef) {
            $this->onAssignRef($node);
        }
        if ($node instanceof Expr\AssignOp\Coalesce) {
            try {
                $existing = Utils::getOperandValue($node->var);
                if ($existing === null) {
                    $this->onAssign(new Expr\Assign($node->var, $node->expr));
                }
            } catch (Exceptions\BadValueException $e) {
                // An unknown target may be assigned, even if the RHS is known.
                $this->assign($this->resolveVariable($node->var), null);
            }
        }
        if (($node instanceof Expr\PreInc || $node instanceof Expr\PreDec
                || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec)
            && $this->resolveValue($node->var) === null) {
            // UnaryReducer tracks known operands; `$a[1]++` also creates $a[1].
            // `$$unknown++` is left alone: forgetting every variable over a
            // counter costs far more than the write it could reveal.
            $varRef = $this->resolveVariable($node->var);
            if ($varRef !== UnknownVarRef::$ANY) {
                $this->assign($varRef, null);
            }
        }
        if ($node instanceof Stmt\Unset_) {
            $this->onUnset($node);
        }
        if ($node instanceof Stmt\Global_) {
            $this->onGlobal($node);
        }
        if ($node instanceof Expr\FuncCall) {
            $this->onFuncCall($node);
        }
        if ($this->isCall($node) && !($node instanceof Expr\FuncCall)) {
            // FuncCallReducer does this for function calls it cannot replace.
            $this->forgetWrittenBy($node);
        }
        return $retNode;
    }

    private function isCall(Node $node): bool
    {
        return $node instanceof Expr\FuncCall
            || $node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall
            || $node instanceof Expr\StaticCall
            || $node instanceof Expr\New_;
    }

    /**
     * Bind names to globals. The function gets a copy of each value: its body is
     * visited where it is declared, and must not change the globals there. A
     * call does that, see forgetWrittenBy().
     */
    private function onGlobal(Stmt\Global_ $node): void
    {
        if ($this->scope->getParent() === null) {
            return; // no effect at the top level
        }
        $this->globalReads++;
        foreach ($node->vars as $var) {
            $var = $this->resolveVariable($var);
            $val = null;
            if ($var instanceof LiteralName) {
                $this->scope->bindGlobal((string) $var->name);
                if ($this->isGlobalStable((string) $var->name)) {
                    $val = Utils::copyValue($var->getValue($this->getGlobalScope()));
                }
            }
            $this->assign($var, $val !== null && $val->isMutable() ? null : $val);
        }
    }

    /**
     * Whether the value a global has now is the one the current code will see.
     * It is at the top level and in a call being reduced there; in the body of
     * a declared function, only if nothing changes the global later.
     */
    private function isGlobalStable(string $name): bool
    {
        $function = $this->declaredFunction();
        if ($function === null) {
            return true;
        }
        $body = $function->getAttribute(AttrName::GLOBAL_EFFECTS);
        return $body !== null && $this->globalEffects->isStable($body, $name);
    }

    /**
     * The declared function whose body is being visited, looking through calls
     * being reduced; null at the top level.
     */
    private function declaredFunction(): ?Node
    {
        for ($scope = $this->scope; $scope->getParent() !== null; $scope = $scope->getParent()) {
            if ($scope->getFunction()->getAttribute(AttrName::INLINED_BODY) !== true) {
                return $scope->getFunction();
            }
        }
        return null;
    }

    /** Identifies declaredFunction(): the globals its body trusts never change in it. */
    public function getDeclaredBodyId(): ?int
    {
        $function = $this->declaredFunction();
        $body = $function === null ? null : $function->getAttribute(AttrName::GLOBAL_EFFECTS);
        return $body === null ? null : spl_object_id($body); // GlobalEffects keeps it alive
    }

    /**
     * The argument that a call runs as code in the current scope, as old PHP
     * does for assert($string) and preg_replace('/x/e', $code, ...). Null if it
     * runs none, or if the pattern is unknown.
     */
    private function codeRunBy(Expr\FuncCall $call, ?string $callee): ?Expr
    {
        $name = $call->name instanceof Node\Name ? Utils::resolvedFunctionName($call->name)
            : strtolower(ltrim((string) $callee, '\\'));
        if (!in_array($name, ['assert', 'preg_replace', 'preg_filter'], true)
            || !$call->args || !Utils::hasPositionalArguments($call)) {
            return null;
        }
        $first = $call->args[0]->value;
        if ($name === 'assert') {
            return $this->isTest($first) ? null : $first;
        }
        $pattern = $first instanceof Node\Scalar\String_ ? $first->value : null;
        try {
            $pattern = $pattern ?? Utils::getValue($first);
        } catch (Exceptions\BadValueException $e) {
            return null;
        }
        return isset($call->args[1]) && $this->hasEvalModifier($pattern) ? $call->args[1]->value : null;
    }

    /** An expression that is never a string, such as the condition of an ordinary assert(). */
    private function isTest(Expr $expr): bool
    {
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name) {
            return preg_match('/^(is_\w+|in_array|\w+_exists)$/D', $expr->name->toLowerString()) === 1;
        }
        return $expr instanceof Expr\BooleanNot || $expr instanceof Expr\Isset_ || $expr instanceof Expr\Empty_
            || $expr instanceof Expr\Instanceof_ || $expr instanceof Expr\Cast\Bool_
            || ($expr instanceof Expr\ConstFetch && in_array($expr->name->toLowerString(), ['true', 'false', 'null'], true))
            || ($expr instanceof Expr\BinaryOp && in_array($expr->getOperatorSigil(), [
                '==', '!=', '===', '!==', '<', '<=', '>', '>=', '&&', '||', 'and', 'or', 'xor',
            ], true));
    }

    /** @param mixed $pattern a pattern, or an array of them */
    private function hasEvalModifier($pattern): bool
    {
        foreach (is_array($pattern) ? $pattern : [$pattern] as $regex) {
            $regex = is_string($regex) ? ltrim($regex) : '';
            if ($regex === '') {
                continue;
            }
            $close = ['(' => ')', '[' => ']', '{' => '}', '<' => '>'][$regex[0]] ?? $regex[0];
            $end = strrpos($regex, $close);
            if ($end !== false && $end > 0 && strpos($regex, 'e', $end + 1) !== false) {
                return true;
            }
        }
        return false;
    }

    /**
     * A call that stays in the output may write its by-reference arguments
     * (`sort($z)`) and the globals of the functions it runs: their old values
     * are gone.
     */
    public function forgetWrittenBy(Expr $call): void
    {
        if ($call instanceof Expr\FuncCall && ($this->trackLiteralCapture($call) || $this->modifyArray($call))) {
            return; // the new value is known
        }
        $callee = null;
        if ($call instanceof Expr\FuncCall && $call->name instanceof Expr) {
            $callee = $this->functionName($this->resolveValue($call->name));
        }
        $code = $call instanceof Expr\FuncCall ? $this->codeRunBy($call, $callee) : null;
        if ($code !== null) {
            $this->forgetVariables($code);
        }
        $written = $this->globalEffects->writtenArguments($call, $callee);
        if ($written === null) {
            $this->setCurrentVarsMutable();
        }
        foreach ($written ?? [] as $argument) {
            try {
                $this->assign($this->resolveVariable($argument), null);
            } catch (Exceptions\BadValueException $e) {
                $this->setCurrentVarsMutable();
            }
        }
        $this->forgetGlobalsWrittenBy($call, $callee);
    }

    /**
     * Track the output of a single capture between fixed delimiters. Keep the
     * call itself so it still sets the match variable and PCRE's runtime state.
     */
    private function trackLiteralCapture(Expr\FuncCall $call): bool
    {
        if ($call->getAttribute(AttrName::STATEMENT_CALL) !== true
            || !$call->name instanceof Node\Name || Utils::resolvedFunctionName($call->name) !== 'preg_match'
            || $this->getUserFunction('preg_match') !== null || count($call->args) !== 3
            || !Utils::hasPositionalArguments($call)) {
            return false;
        }
        [$pattern, $subject, $output] = array_map(static fn(Node\Arg $arg) => $arg->value, $call->args);
        if (!$output instanceof Expr\Variable || !is_string($output->name)) {
            return false;
        }
        try {
            $pattern = Utils::getValue($pattern);
            $subject = Utils::getValue($subject);
            if (!is_string($pattern) || !is_string($subject) || strlen($subject) > 16384
                || !$this->isLiteralCapturePattern($pattern)) {
                return false;
            }
            if (@preg_match($pattern, $subject, $matches) !== 1) {
                return false;
            }
            $this->assign($this->resolveVariable($output), Utils::getValueRef(Utils::scalarToNode($matches)));
        } catch (Exceptions\BadValueException $error) {
            return false;
        }
        return true;
    }

    private function isLiteralCapturePattern(string $pattern): bool
    {
        $length = strlen($pattern);
        if ($length < 8 || $length > 256 || !str_contains('#/~%!', $pattern[0])
            || $pattern[$length - 1] !== $pattern[0]) {
            return false;
        }
        $parts = explode('(.*)', substr($pattern, 1, -1));
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return false;
        }
        $literal = implode($parts);
        return strcspn($literal, '.^$|()[]{}*+?\\' . $pattern[0] . "\0") === strlen($literal);
    }

    /**
     * Apply array_push(), array_splice() and the like to a known array. The
     * call stays in the output; false if its effect cannot be computed.
     */
    private function modifyArray(Expr\FuncCall $call): bool
    {
        $name = $call->name instanceof Node\Name ? Utils::resolvedFunctionName($call->name) : null;
        if ($call->getAttribute(AttrName::STATEMENT_CALL) !== true || $name === null
            || !preg_match('/^array_(push|pop|shift|unshift|splice)$/D', $name, $match)
            || $this->getUserFunction($name) !== null || !Utils::hasPositionalArguments($call)) {
            return false;
        }
        $body = $this->scope->getFunction();
        foreach ($body instanceof Expr\Closure ? $body->uses : array() as $use) {
            if ($use->byRef) {
                return false; // visited where it is declared, not each time it runs
            }
        }
        $function = $match[1];
        $args = array();
        foreach ($call->args as $position => $arg) {
            if ($position > 0) {
                $val = $this->resolveValue($arg->value);
                $args[] = $val === null || $val->isMutable() ? UnknownValRef::$INSTANCE
                    : Utils::copyValue($val) ?? UnknownValRef::$INSTANCE;
            }
        }
        if (!$call->args || (($function === 'pop' || $function === 'shift') && $args)) {
            return false;
        }
        if ($function !== 'push') {
            // `$r =& $z[0]` is tracked by position, which this may change.
            foreach ($this->scope->getVariables() as $var) {
                if ($var instanceof ByReference && $var->getVariable() instanceof ArrayAccessVariable) {
                    return false;
                }
            }
        }
        try {
            if ($function === 'splice') {
                $args = $this->spliceArguments($args);
            }
            $varRef = $this->resolveVariable($call->args[0]->value);
            $array = $varRef->getValue($this->scope);
            if ($array === null || $varRef->getValue($this->scope) !== $array) {
                return false; // unknown, or built for this read only
            }
            if ($array instanceof ByReference) {
                $array = $array->getTarget();
            }
            $result = $array instanceof ArrayVal && $args !== null ? $array->modify($function, $args) : null;
        } catch (Exceptions\BadValueException $e) {
            return false;
        }
        if ($result === null) {
            return false;
        }
        $call->setAttribute(AttrName::CALL_RESULT, $result);
        return true;
    }

    /** Offset, length and replacement elements for array_splice(); null if they are not known. */
    private function spliceArguments(array $args): ?array
    {
        if (!$args || count($args) > 3) {
            return null;
        }
        $offset = $args[0]->getValue();
        $length = isset($args[1]) ? $args[1]->getValue() : null;
        if (!is_int($offset) || ($length !== null && !is_int($length))) {
            return null;
        }
        $replacement = array();
        if (isset($args[2])) {
            if ($args[2] instanceof ArrayVal) {
                $replacement = $args[2]->getElements();
            } elseif ($args[2] instanceof ScalarValue) {
                $replacement = $args[2]->getValue() === null ? array() : array($args[2]);
            } else {
                return null;
            }
        }
        return array($offset, $length, $replacement);
    }

    private function functionName(?ValRef $value): ?string
    {
        if ($value instanceof ByReference) {
            try {
                $value = $value->getTarget();
            } catch (Exceptions\BadValueException $e) {
                return null;
            }
        }
        return $value instanceof ScalarValue && !$value->isMutable() ? (string) $value->getValue() : null;
    }

    private function forgetGlobalsWrittenBy(Expr $call, ?string $callee): void
    {
        $names = $this->globalEffects->writtenByCall($call, $callee);
        if (!$names) {
            return;
        }
        for ($scope = $this->scope; $scope !== null; $scope = $scope->getParent()) {
            foreach ($names as $name) {
                $val = $scope->isGlobalName($name) ? $scope->getVariable($name) : null;
                if ($val !== null) {
                    $val->setMutable(true);
                }
            }
            $function = $scope->getFunction();
            if ($function !== null && $function->getAttribute(AttrName::INLINED_BODY) !== true) {
                return; // only declared here: whoever calls it is affected
            }
        }
    }

    public function getGlobalEffects(): GlobalEffects
    {
        return $this->globalEffects;
    }

    /** Grows with every `global $x` visited: tells whether a body read a global. */
    public function getGlobalReads(): int
    {
        return $this->globalReads;
    }

    /**
     * Mark variables in the current scope mutable. With $names === null every
     * variable is marked (the conservative default); otherwise only the named
     * ones are, leaving loop-invariant variables reducible.
     */
    private function setCurrentVarsMutable(?array $names = null)
    {
        foreach ($this->scope->getVariables() as $name => $var) {
            if ($names === null || in_array($name, $names, true)) {
                $var->setMutable(true);
            }
        }
        // A `$GLOBALS[...]` write surfaces only as the name 'GLOBALS', which
        // is a superglobal, not an entry of any scope's variable map, and does
        // not identify the aliased global: every global may have changed.
        if ($names !== null && in_array('GLOBALS', $names, true)) {
            foreach ($this->getGlobalScope()->getVariables() as $var) {
                $var->setMutable(true);
            }
        }
        if ($names !== null && in_array(self::RUNS_CODE, $names, true)) {
            $this->forgetUnlessDecoding();
        }
    }

    /**
     * Unknown code runs here (an eval or include whose code is not known), and
     * may write any variable in scope. Globals are left alone inside a function,
     * except those it imports: being visited does not mean that it was called.
     *
     * This deliberately stops short of forgetting everything. Malware runs
     * `eval($_POST['c'])` and then keeps decoding itself with the same table, so
     * a non-empty value used for decoding is kept - unless the visible part of the code writes to it.
     */
    public function forgetVariables(Expr $code): void
    {
        $this->setCurrentVarsMutable(DecodingUses::writtenByCode($code));
        $this->forgetUnlessDecoding();
    }

    /** A file that is known but not at hand was included: it may fill in placeholders. */
    public function forgetPlaceholders(): void
    {
        foreach ($this->scope->getVariables() as $var) {
            if ($this->isEmptyValue($var)) {
                $var->setMutable(true);
            }
        }
    }

    private function forgetUnlessDecoding(): void
    {
        $this->forgetPlaceholders();
        $isGlobal = $this->scope === $this->getGlobalScope();
        foreach ($this->scope->getVariables() as $name => $var) {
            if (!$this->decodingUses->contains((string)$name, $isGlobal)) {
                $var->setMutable(true);
            }
        }
    }

    /** Null, '', 0, false and [] are placeholders, there for something to fill in. */
    private function isEmptyValue(ValRef $val): bool
    {
        try {
            if ($val instanceof ByReference) {
                $val = $val->getTarget();
            }
            return $val instanceof ArrayVal ? $val->isEmpty()
                : $val instanceof ScalarValue && !$val->getValue();
        } catch (Exceptions\BadValueException $e) {
            return true;
        }
    }

    /** Runs for the file, and again for every eval body and inlined function. */
    public function beforeTraverse(array $nodes)
    {
        $this->decodingUses->collect($nodes);
        $this->barewords->collect($nodes);
        $first = $nodes[0] ?? null;
        if (!($first instanceof Stmt\Expression && $first->expr->getAttribute(AttrName::INLINED_BODY))) {
            $this->globalEffects->collect($nodes); // an inlined body is a copy of a known one
        }
        return null;
    }

    /**
     * Names of local variables that may be reassigned within one iteration of a
     * loop, or null if the body contains an unanalysable mutation (variable
     * variables, extract/parse_str) - in which case the caller must treat every
     * variable as mutable. See spec 2026-06-10-loop-invariant-resolution-design.
     */
    /**
     * Names of variables possibly written anywhere inside a branch/loop
     * construct (its body and any nested branches/loops), or null if it
     * contains an unanalysable mutation. Unlike loopMutatedNames this covers
     * the whole subtree (e.g. a For_'s init too) and applies to If_/Switch_ -
     * it is used on leave to decide which variables become uncertain afterward.
     */
    private function branchMutatedNames(Node $node): ?array
    {
        $names = array();
        if (!$this->collectMutations($node, $names)) {
            return null;
        }
        // EvalReducer deals with an eval or include when it visits it, which is
        // enough here: only the start of a loop must look ahead for one.
        return array_values(array_diff(array_unique($names), array(self::RUNS_CODE)));
    }

    private function loopMutatedNames(Node $loop): ?array
    {
        $names = array();
        $roots = array();
        if ($loop instanceof Stmt\Foreach_) {
            if (!$this->collectForeachTargets($loop, $names)) {
                return null;
            }
            $roots = $loop->stmts;
        } elseif ($loop instanceof Stmt\For_) {
            $roots = array_merge($loop->cond, $loop->loop, $loop->stmts);
        } elseif ($loop instanceof Stmt\While_) {
            $roots = $loop->stmts;
            $roots[] = $loop->cond;
        } elseif ($loop instanceof Stmt\Do_) {
            $roots = $loop->stmts;
            $roots[] = $loop->cond;
        } else {
            return null;
        }
        foreach ($roots as $root) {
            if ($root !== null && !$this->collectMutations($root, $names)) {
                return null;
            }
        }
        return array_values(array_unique($names));
    }

    /**
     * Walk a subtree collecting the base names of assignment targets into
     * $names. Returns false if an unanalysable mutation is found. Does not
     * descend into nested function/closure/class bodies (separate scope), but
     * records variables a closure captures by reference.
     */
    private function collectMutations(Node $node, array &$names): bool
    {
        // Every enclosing branch re-walks its subtree on leave; without a cache
        // that is O(n * nesting) over a 500 KB webshell. The cache is only
        // ever a superset of the truth (reductions remove writes), so it is
        // safe to keep across the reducer's rewrites.
        $cached = $node->getAttribute(AttrName::MUTATED_NAMES);
        if ($cached !== null) {
            if ($cached === false) {
                return false;
            }
            foreach ($cached as $n) {
                $names[] = $n;
            }
            return true;
        }
        if (!$this->nodeCanBranch($node)) {
            return $this->collectMutationsUncached($node, $names);
        }
        $local = array();
        $ok = $this->collectMutationsUncached($node, $local);
        $local = array_values(array_unique($local));
        $node->setAttribute(AttrName::MUTATED_NAMES, $ok ? $local : false);
        if (!$ok) {
            return false;
        }
        foreach ($local as $n) {
            $names[] = $n;
        }
        return true;
    }

    private function collectMutationsUncached(Node $node, array &$names): bool
    {
        if ($node instanceof Expr\AssignRef || ($node instanceof Expr\ArrayItem && $node->byRef)) {
            $names[] = self::BINDS_REFERENCE;
        }
        if ($node instanceof Expr\Closure) {
            foreach ($node->uses as $use) {
                if ($use->byRef && is_string($use->var->name)) {
                    $names[] = $use->var->name;
                }
            }
            return true;
        }
        if ($node instanceof Expr\ArrowFunction
            || $node instanceof Stmt\Function_
            || $node instanceof Stmt\ClassMethod
            || $node instanceof Stmt\ClassLike) {
            return true;
        }

        if ($node instanceof Expr\Assign
            || $node instanceof Expr\AssignRef
            || $node instanceof Expr\AssignOp) {
            if (!$this->collectAssignTarget($node->var, $names)) {
                return false;
            }
            // Walk both sides for embedded assignments / unanalysable calls
            // (e.g. assignments inside an array-dimension expression).
            return $this->collectMutations($node->var, $names)
                && $this->collectMutations($node->expr, $names);
        }
        if ($node instanceof Expr\PreInc || $node instanceof Expr\PreDec
            || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec) {
            return $this->collectAssignTarget($node->var, $names);
        }
        if ($node instanceof Stmt\Unset_) {
            foreach ($node->vars as $var) {
                if (!$this->collectAssignTarget($var, $names)) {
                    return false;
                }
            }
            return true;
        }
        if ($node instanceof Stmt\Global_) {
            foreach ($node->vars as $var) {
                if (!($var instanceof Expr\Variable) || !is_string($var->name)) {
                    return false;
                }
                $names[] = $var->name;
            }
            return true;
        }
        if ($node instanceof Stmt\Static_) {
            foreach ($node->vars as $staticVar) {
                if (!is_string($staticVar->var->name)) {
                    return false;
                }
                $names[] = $staticVar->var->name;
            }
            return true;
        }
        if ($node instanceof Expr\Eval_ || $node instanceof Expr\Include_) {
            array_push($names, self::RUNS_CODE, ...DecodingUses::writtenByCode($node->expr));
            // Falls through: the operand may contain assignments.
        }
        if ($this->isCall($node)) {
            $callee = null;
            if ($node instanceof Expr\FuncCall && $node->name instanceof Expr\Variable && is_string($node->name->name)) {
                // Not visited yet when looking ahead: use the variable itself.
                $callee = $this->functionName($this->scope->getVariable($node->name->name));
            }
            $code = $node instanceof Expr\FuncCall ? $this->codeRunBy($node, $callee) : null;
            if ($code !== null) {
                array_push($names, self::RUNS_CODE, ...DecodingUses::writtenByCode($code));
            }
            $written = $this->globalEffects->writtenArguments($node, $callee);
            if ($written === null) {
                return false;
            }
            foreach ($written as $argument) {
                if (!$this->collectAssignTarget($argument, $names)) {
                    return false;
                }
            }
            foreach ($this->globalEffects->writtenByCall($node) as $name) {
                if ($this->scope->isGlobalName($name)) {
                    $names[] = $name;
                }
            }
            // Falls through to the arguments.
        }
        if ($node instanceof Expr\FuncCall) {
            $fn = $node->name instanceof Node\Name
                ? Utils::resolvedFunctionName($node->name) ?? $node->name->toLowerString()
                : strtolower($callee ?? '');
            if ($fn === 'define') {
                // A conditional definition must not enter the constant table.
                $names[] = self::DEFINES_CONSTANT;
            }
            // These create arbitrary locals from runtime data we cannot see.
            if ($fn === 'extract'
                || (($fn === 'parse_str' || $fn === 'mb_parse_str') && count($node->args) < 2)) {
                return false;
            }
        }
        if ($node instanceof Stmt\Foreach_) {
            // Nested-loop targets are reassigned each iteration too.
            if (!$this->collectForeachTargets($node, $names)) {
                return false;
            }
            // Fall through to walk the iterated expression and body.
        }

        foreach ($node->getSubNodeNames() as $subName) {
            $sub = $node->$subName;
            if ($sub instanceof Node) {
                if (!$this->collectMutations($sub, $names)) {
                    return false;
                }
            } elseif (is_array($sub)) {
                foreach ($sub as $child) {
                    if ($child instanceof Node && !$this->collectMutations($child, $names)) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    /**
     * Record what the header of a foreach writes. `foreach ($a as &$x)` makes
     * $x an alias of each element, so $a may change whenever $x does, also
     * after the loop. Taking $a for unknown from here on covers that: it only
     * gets a value again once it is replaced, and then $x is no alias of it.
     */
    private function collectForeachTargets(Stmt\Foreach_ $loop, array &$names): bool
    {
        $targets = array($loop->keyVar, $loop->valueVar);
        if ($loop->byRef && ($loop->expr instanceof Expr\Variable
            || $loop->expr instanceof Expr\ArrayDimFetch || $loop->expr instanceof Expr\PropertyFetch)) {
            $targets[] = $loop->expr;
        }
        foreach ($targets as $target) {
            if ($target !== null && !$this->collectAssignTarget($target, $names)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Record the base local variable name(s) written by an assignment target.
     * Returns false if the target is unanalysable (variable-variable, dynamic
     * property/name, or an unrecognised shape).
     */
    private function collectAssignTarget(Expr $target, array &$names): bool
    {
        if ($target instanceof Expr\Variable) {
            if (!is_string($target->name)) {
                return false; // $$x - variable variable
            }
            $names[] = $target->name;
            return true;
        }
        if ($target instanceof Expr\ArrayDimFetch
            || $target instanceof Expr\PropertyFetch
            || $target instanceof Expr\NullsafePropertyFetch) {
            return $this->collectAssignTarget($target->var, $names);
        }
        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item === null) {
                    continue;
                }
                // A by-reference target aliases an element of the source, so
                // later writes to it change a variable this cannot name.
                if ($item->byRef || !$this->collectAssignTarget($item->value, $names)) {
                    return false;
                }
            }
            return true;
        }
        if ($target instanceof Expr\StaticPropertyFetch) {
            return true; // class static, not a local variable
        }
        return false; // unknown target shape - be safe
    }

    private function changesScope(Node $node)
    {
        // ArrowFunction pushes a fresh scope so params don't leak. Auto-capture
        // by value is intentionally not modelled — outer scalar vars appear
        // unknown inside the body. See spec 2026-04-29-arrow-function-scope-design.
        return $node instanceof Stmt\Function_
            || $node instanceof Stmt\ClassMethod
            || $node instanceof Expr\Closure
            || $node instanceof Expr\ArrowFunction;
    }

    private function nameForScope(Node $node)
    {
        if ($node instanceof Stmt\Function_ || $node instanceof Stmt\ClassMethod) {
            return $this->nameScope['function'];
        }
        if ($node instanceof Expr\Closure) {
            return 'closure';
        }
        return $node->getType();
    }

    private function newScope($name)
    {
        $this->scope = new Scope($name, $this->scope);
    }

    private function updateNameScope(Node $node, $isEnter)
    {
        $key = null;
        if ($node instanceof Stmt\Namespace_) {
            $key = 'namespace';
        } elseif ($node instanceof Stmt\Function_) {
            $key = 'function';
        } elseif ($node instanceof Stmt\Class_) {
            $key = 'class';
        } elseif ($node instanceof Stmt\ClassMethod) {
            $key = 'method';
        } elseif ($node instanceof Stmt\Trait_) {
            $key = 'trait';
        } else {
            return;
        }
        if ($isEnter) {
            // name is either Name or Identifier, both have toString
            $name = $node->name ? $node->name->toString() : '';
            if ($key == 'method') {
                // function is set to the name of the method
                $this->nameScope['function'] = $name;
                $parentName = $this->nameScope['class'] . $this->nameScope['trait'];
                if ($parentName) {
                    $name = $parentName . '::' . $name;
                }
            }
            // If we've entered into a trait, the class can't be known
            if ($key == 'trait') {
                $this->nameScope['class'] = null;
            }
            if (in_array($key, array('class', 'trait', 'function')) && $this->nameScope['namespace']) {
                $name = $this->nameScope['namespace'] . '\\' . $name;
            }
            if ($key == 'function') {
                $this->nameScope['method'] = $name;
            }
            $this->nameScope[$key] = $name;
        } else {
            $this->nameScope[$key] = '';
            if ($key == 'method') {
                $this->nameScope['function'] = '';
            }
            if ($key == 'function') {
                $this->nameScope['method'] = '';
            }
            if ($key == 'trait') {
                $this->nameScope['class'] = '';
            }
        }
    }

    private function leaveScope()
    {
        $this->scope = $this->scope->getParent();
    }

    public function getConstant($name)
    {
        if (isset($this->constants[$name])) {
            return new ScalarValue($this->constants[$name]);
        }
        // A defined PHP builtin (E_ALL, PHP_EOL, DIRECTORY_SEPARATOR, ...) has a
        // stable real value - use it so `error_reporting(E_ERROR | E_WARNING)`
        // folds to an int rather than garbage.
        $bare = ltrim($name, '\\');
        if (defined($bare) && !$this->isHostConstant($bare)) {
            // Reading a deprecated constant (MHASH_* since PHP 8.5) raises a
            // diagnostic; the value is still right and the noise is ours to drop.
            set_error_handler(static function () { return true; }, E_DEPRECATED);
            try {
                $value = constant($bare);
            } finally {
                restore_error_handler();
            }
            if (is_scalar($value) || $value === null) {
                return new ScalarValue($value);
            }
        }
        if (!defined($bare) && $this->barewords->isText($bare)) {
            return new ScalarValue($bare);
        }
        return null; // defined by the application, or by PHP on the host
    }

    /**
     * True for constants that exist in this deobfuscator's own PHP process but
     * mean something different (or nothing) in the analysed sample's host, so
     * their local value must not be substituted.
     */
    private function isHostConstant(string $name): bool
    {
        // Versions of the libraries that PHP was built with (PCRE_VERSION, OPENSSL_VERSION_TEXT).
        if (preg_match('/^(?:PCRE|LIBXML|OPENSSL|ZLIB|GD|GMP|ICONV|INTL_ICU|MB_ONIGURUMA|PGSQL_LIBPQ'
            . '|SODIUM_LIBRARY|LIBE?XSLT)_(?:[A-Z]+_)*VERSION(?:_(?:TEXT|NUMBER|MAJOR|MINOR|STR))?$/', $name)) {
            return true;
        }
        // The PHP version and system: `PHP_OS === 'WIN'` must not become `false`.
        // Path/PHP-build constants leak this machine's paths into the output.
        // DIRECTORY_SEPARATOR, PHP_EOL and PHP_INT_* are kept: decoders and
        // paths need them, and they are the same on any usual server.
        static $host = [
            'PHP_OS' => true, 'PHP_OS_FAMILY' => true, 'PHP_VERSION' => true, 'PHP_VERSION_ID' => true,
            'PHP_MAJOR_VERSION' => true, 'PHP_MINOR_VERSION' => true, 'PHP_RELEASE_VERSION' => true,
            'PHP_EXTRA_VERSION' => true, 'PHP_ZTS' => true, 'PHP_DEBUG' => true, 'ZEND_THREAD_SAFE' => true,
            'ZEND_DEBUG_BUILD' => true, 'PHP_MAXPATHLEN' => true, 'PHP_FD_SETSIZE' => true,
            'PHP_SHLIB_SUFFIX' => true, 'PHP_SBINDIR' => true, 'PEAR_INSTALL_DIR' => true,
            'PEAR_EXTENSION_DIR' => true, 'PHP_CLI_PROCESS_TITLE' => true, 'ICONV_IMPL' => true,
            'PHP_BINARY' => true, 'PHP_BINDIR' => true, '__DIR__' => true, '__FILE__' => true,
            'DEFAULT_INCLUDE_PATH' => true, 'PHP_CONFIG_FILE_PATH' => true, 'PHP_CONFIG_FILE_SCAN_DIR' => true,
            'PHP_EXTENSION_DIR' => true, 'PHP_PREFIX' => true, 'PHP_SYSCONFDIR' => true, 'PHP_LOCALSTATEDIR' => true,
            'PHP_DATADIR' => true, 'PHP_LIBDIR' => true, 'PHP_MANDIR' => true, 'PHP_SAPI' => true,
        ];
        return isset($host[$name]);
    }

    public function getCurrentScope()
    {
        return $this->scope;
    }

    public function getGlobalScope()
    {
        return $this->globalScope;
    }

    public function registerGlobalClosure(string $name, Expr\Closure $closure): void
    {
        $this->globalClosures[$name] = $closure;
    }

    public function getGlobalClosure(string $name): ?Expr\Closure
    {
        return $this->globalClosures[$name] ?? null;
    }

    public function registerUserFunction(string $name, Stmt\Function_ $func): void
    {
        // PHP function names are case-insensitive; normalise to lowercase.
        $this->userFunctions[strtolower($name)] = $func;
        $this->userFunctionVersion++;
    }

    public function getUserFunctionVersion(): int
    {
        return $this->userFunctionVersion;
    }

    public function getUserFunction(string $name): ?Stmt\Function_
    {
        return $this->userFunctions[strtolower($name)] ?? null;
    }

    public function cloneScope()
    {
        // TODO nameScope and constants
        return clone $this->scope;
    }

    public function resetScope(Scope $scope)
    {
        $this->scope = clone $scope;
        // Reset globalScope to ensure correct reference
        do {
            $this->globalScope = $scope;
            $scope = $scope->getParent();
        } while ($scope != null);
    }

    public function currentClass()
    {
        return $this->nameScope['class'];
    }

    public function currentFunction()
    {
        return $this->nameScope['function'];
    }

    public function currentMethod()
    {
        return $this->nameScope['method'];
    }

    public function currentNamespace()
    {
        return $this->nameScope['namespace'];
    }

    public function currentTrait()
    {
        return $this->nameScope['trait'];
    }

    private function onFuncCall(Expr\FuncCall $expr)
    {
        if ($expr->isFirstClassCallable()) {
            return;
        }
        $name = null;
        $resolved = true;
        if ($expr->name instanceof Node\Name) {
            $absoluteName = Utils::resolvedFunctionName($expr->name);
            $resolved = $absoluteName !== null;
            $name = $absoluteName ?? $expr->name->toLowerString();
        } else {
            $nameRef = $this->resolveValue($expr->name);
            if ($nameRef !== null && !$nameRef->isMutable()) {
                $name = $nameRef->getValue();
            }
        }
        if ($name === null) {
            return;
        }
        $argCount = count($expr->args);
        // Should set vars mutable here if name is null due to the chance that
        // it's really parse_str or extract, but that's unlikely so don't ruin all variables
        // for something very unlikely
        switch ($name) {
        case 'parse_str':
            if ($argCount > 1) {
                break;
            }
        case 'extract':
            $this->setCurrentVarsMutable();
            break;
        case 'define':
            if ($resolved && $argCount >= 2 && Utils::hasPositionalArguments($expr)) {
                $this->onDefine($expr->args[0]->value, $expr->args[1]->value);
            }
            break;
        }
    }

    private function onDefine(Expr $name, Expr $value)
    {
        $nameRef = $this->resolveValue($name);
        if ($nameRef === null || $nameRef->isMutable()) {
            return;
        }
        $constName = $nameRef->getValue();
        if (!is_string($constName)) {
            return;
        }
        $this->barewords->addDefined($constName);
        $valRef = $this->resolveValue($value);
        if ($valRef === null || $valRef->isMutable() || !($valRef instanceof ScalarValue)) {
            return;
        }
        if (array_key_exists($constName, $this->constants)) {
            return; // PHP won't override existing constants
        }
        $this->constants[$constName] = $valRef->getValue();
    }

    private function onAssign(Expr\Assign $expr)
    {
        $valRef = $this->resolveValue($expr->expr) ?? $expr->expr->getAttribute(AttrName::CALL_RESULT);
        if ($expr->var instanceof Expr\List_ || $expr->var instanceof Expr\Array_) {
            $this->assignDestructured($expr->var, $valRef);
            return;
        }
        $this->assign($this->resolveVariable($expr->var), Utils::copyValue($valRef));
    }

    /**
     * Runs before the parts of a destructuring pattern are visited.
     *
     * PHP 7+ assigns targets left to right and PHP 5 right to left, and the
     * sample may be written for either. So in `list($i, $a[$i]) = ...` it is not
     * known which $i the second target sees. The visitors would resolve (and
     * rewrite) `$a[$i]` with the old value: make $i uncertain first.
     */
    private function enterDestructuring(Expr $pattern)
    {
        $reads = array();
        $writes = array();
        foreach ($this->patternItems($pattern) as $position => $item) {
            $reads[$position] = $this->namesReadByTarget($item);
            if ($item->value instanceof Expr\List_ || $item->value instanceof Expr\Array_) {
                continue; // its targets are items of their own
            }
            $names = array();
            if ($this->collectAssignTarget($item->value, $names)) {
                $writes[$position] = $names[0] ?? null;
            } else {
                $writes[$position] = false; // `$$x`: may write any variable
            }
        }
        $writers = array_count_values(array_filter($writes, 'is_string'));
        $unknownWriters = count(array_keys($writes, false, true));
        $reread = array();
        foreach ($reads as $position => $names) {
            $write = $writes[$position] ?? null;
            foreach ($names as $name) {
                $others = ($writers[$name] ?? 0) - ($write === $name ? 1 : 0)
                    + $unknownWriters - ($write === false ? 1 : 0);
                if ($others > 0) {
                    $reread[] = $name;
                }
            }
        }
        if ($reread) {
            $this->setCurrentVarsMutable($reread);
        }
        $this->bindReferenceTargets($pattern);
    }

    /** Assign each target of a list()/[...] pattern; a null $source is unknown. */
    private function assignDestructured(Expr $pattern, ?ValRef $source)
    {
        if ($this->bindReferenceTargets($pattern)) {
            return;
        }
        // Read every element before writing any: a target may be the source.
        $pending = array();
        $this->matchPattern($pattern, $source, $pending);
        $written = array();
        $wroteAnything = false;
        foreach ($pending as list($target, $val)) {
            $varRef = $this->resolveVariable($target);
            if ($varRef === UnknownVarRef::$ANY) {
                $wroteAnything = true;
            }
            $this->collectAssignTarget($target, $written);
            $this->assign($varRef, $val->isMutable() ? null : $val);
        }
        // Where targets overlap, the result depends on the assignment order,
        // which differs between PHP 5 and 7 (see enterDestructuring).
        if ($wroteAnything) {
            $this->setCurrentVarsMutable();
        } else {
            $repeated = array_filter(array_count_values($written), function ($count) {
                return $count > 1;
            });
            $this->setCurrentVarsMutable(array_map('strval', array_keys($repeated)));
        }
    }

    /** Append a [target, value] pair to $pending for every leaf of a pattern. */
    private function matchPattern(Expr $pattern, ?ValRef $source, array &$pending)
    {
        foreach ($pattern->items as $position => $item) {
            if ($item === null) {
                continue;
            }
            $val = null;
            if ($source instanceof ArrayVal && !$source->isMutable()) {
                try {
                    $key = $item->key === null ? $position : Utils::arrayKey(Utils::getValue($item->key));
                    $val = $source->arrayFetch($key);
                } catch (Exceptions\BadValueException $e) {
                    // Unknown key: the element is unknown.
                }
            }
            $val = Utils::copyValue($val) ?? UnknownValRef::$INSTANCE;
            if ($item->value instanceof Expr\List_ || $item->value instanceof Expr\Array_) {
                $this->matchPattern($item->value, $val, $pending);
            } else {
                $pending[] = array($item->value, $val);
            }
        }
    }

    /**
     * Handle a pattern with by-reference targets (`[&$x] = $a`); returns false
     * if it has none. Which element $x aliases is not modelled: it becomes a
     * reference to an unknown variable, so reading it never yields a value and
     * writing to it makes every variable uncertain.
     */
    private function bindReferenceTargets(Expr $pattern): bool
    {
        $found = false;
        foreach ($this->patternItems($pattern) as $item) {
            if (!$item->byRef) {
                continue;
            }
            $found = true;
            $target = $this->resolveVariable($item->value);
            if ($target instanceof LiteralName) {
                $target->assignValue($this->scope, new ByReference(UnknownVarRef::$ANY, $this->scope));
            }
        }
        if ($found) {
            $this->setCurrentVarsMutable();
        }
        return $found;
    }

    /** Every item of a destructuring pattern, outer before nested, left to right. */
    private function patternItems(Expr $pattern): array
    {
        $items = array();
        foreach ($pattern->items as $item) {
            if ($item === null) {
                continue;
            }
            $items[] = $item;
            if ($item->value instanceof Expr\List_ || $item->value instanceof Expr\Array_) {
                array_push($items, ...$this->patternItems($item->value));
            }
        }
        return $items;
    }

    /** Variables whose value decides where a pattern item reads from or writes to. */
    private function namesReadByTarget(Expr\ArrayItem $item): array
    {
        $exprs = array($item->key);
        $target = $item->value;
        while ($target instanceof Expr\ArrayDimFetch || $target instanceof Expr\PropertyFetch) {
            $exprs[] = $target instanceof Expr\ArrayDimFetch ? $target->dim : $target->name;
            $target = $target->var;
        }
        if ($target instanceof Expr\Variable) {
            $exprs[] = $target->name;
        }
        $exprs = array_filter($exprs, function ($expr) {
            return $expr instanceof Expr;
        });
        $names = array();
        foreach ((new NodeFinder())->findInstanceOf($exprs, Expr\Variable::class) as $var) {
            if (is_string($var->name)) {
                $names[] = $var->name;
            }
        }
        return $names;
    }

    private function onAssignRef(Expr\AssignRef $expr)
    {
        $var = $this->resolveVariable($expr->var);
        $ref = $this->resolveVariable($expr->expr);
        if (!($ref instanceof UnknownVarRef) || !$ref->notAVarRef()) {
            $val = new ByReference($ref, $this->scope);
        } else {
            // Possible assignment to a non-variable - just a normal assignment
            $val = $this->resolveValue($expr->expr);
        }
        $this->assign($var, $val);
    }

    private function assign(VarRef $var, ?ValRef $val = null)
    {
        $didAssign = false;
        if ($val === null) {
            // By-reference captures share the value with another scope: the old
            // value must stop being trusted there too.
            $oldValue = $var->getValue($this->scope);
            if ($oldValue !== null) {
                $oldValue->setMutable(true);
            }
        }
        $hops = 0;
        while (($oldValue = $var->getValue($this->scope)) instanceof ByReference) {
            $var = $oldValue->getVariable();
            if (++$hops > 32) {
                if ($val === null) {
                    return; // already marked above
                }
                throw new Exceptions\UnknownValueException("Reference cycle");
            }
        }
        if ($val === null && ($var instanceof ArrayAccessVariable || $var instanceof PropertyAccessVariable)) {
            // The element may not exist yet, so there may be no old value to
            // mark: record it as unknown, or its container looks unchanged.
            $val = UnknownValRef::$INSTANCE;
        }
        if ($val !== null) {
            $didAssign = $var->assignValue($this->scope, $val);
        }
        if (!$didAssign) {
            if ($var instanceof UnknownVarRef) {
                if ($var->getContext() === null) {
                    // If this was an unknown variable assignment with no parent context, all bets are off
                    $this->setCurrentVarsMutable();
                } else {
                    // Otherwise, only the parent needs to be set mutable
                    $var = $var->getContext();
                }
            }
            $oldValue = $var->getValue($this->scope);
            if ($oldValue !== null) {
                $oldValue->setMutable(true);
            }
        }
    }

    private function onUnset(Stmt\Unset_ $stmt)
    {
        foreach ($stmt->vars as $expr) {
            $var = $this->resolveVariable($expr);
            $var->unsetVar($this->scope);
        }
    }

    private function resolveValue(Expr $expr)
    {
        try {
            return Utils::getValueRef($expr);
        } catch (Exceptions\UnknownValueException $e) {
            return null;
        }
    }

    public function resolveVariable(Expr $var)
    {
        if ($var instanceof Expr\Variable) {
            $varName = $var->name;
            if (is_string($varName)) {
                return new LiteralName($varName);
            } else {
                $nameRef = $this->resolveValue($varName);
                if ($nameRef !== null && !$nameRef->isMutable()) {
                    try {
                        $name = Utils::dynamicName($nameRef->getValue());
                    } catch (Exceptions\UnknownValueException $e) {
                        return UnknownVarRef::$ANY;
                    }
                    if (preg_match('/^[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/D', $name)) {
                        // Replace name in tree, unless it cannot be written as
                        // a plain variable: `$n = 5; $$n` must not become `$5`.
                        $var->name = $name;
                    }
                    return new LiteralName($name);
                }
                return UnknownVarRef::$ANY;
            }
        } elseif ($var instanceof Expr\ArrayDimFetch) {
            $arrVar = $this->resolveVariable($var->var);
            if ($arrVar instanceof UnknownVarRef) {
                return $arrVar;
            }
            if ($var->dim === null) { // e.g. $arr[] = 1;
                return new ArrayAccessVariable($arrVar, null);
            }
            $dim = $this->resolveValue($var->dim);
            if ($dim !== null && !$dim->isMutable()) {
                try {
                    return new ArrayAccessVariable($arrVar, Utils::arrayKey($dim->getValue()));
                } catch (Exceptions\UnknownValueException $e) {
                    // Falls through: some unknown element of $arrVar.
                }
            }
            return new UnknownVarRef($arrVar);
        } elseif ($var instanceof Expr\PropertyFetch) {
            $objVar = $this->resolveVariable($var->var);
            if ($objVar instanceof UnknownVarRef) {
                return $objVar;
            }
            if ($var->name instanceof Expr) {
                $nameVal = $this->resolveValue($var->name);
                $name = null;
                if ($nameVal !== null && !$nameVal->isMutable()) {
                    try {
                        $name = Utils::dynamicName($nameVal->getValue());
                    } catch (Exceptions\UnknownValueException $e) {
                        // Falls through: some unknown property of $objVar.
                    }
                }
            } else {
                $name = $var->name->name;
            }
            if ($name !== null) {
                return new PropertyAccessVariable($objVar, $name);
            }
            return new UnknownVarRef($objVar);
        } elseif ($var instanceof Expr\StaticPropertyFetch) {
            // TODO
        }
        return UnknownVarRef::$NOT_A_VAR_REF;
    }
}
