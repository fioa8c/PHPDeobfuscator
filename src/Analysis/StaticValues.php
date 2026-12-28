<?php

namespace PHPDeobfuscator\Analysis;

use PHPDeobfuscator\Exceptions\UnknownValueException;
use PHPDeobfuscator\Utils;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Small abstract interpreter for lookup helpers. It models selected AST nodes
 * over scalar values and arrays. Calls to unknown code have no model.
 */
final class StaticValues
{
    private const MAX_STEPS = 150000;
    private const MAX_STRING = 8192;
    private const MAX_ARRAY_ITEMS = 2048;
    private const STATIC_SLOTS = "\0static";
    private const HOST_VARIABLES = [...Utils::SUPERGLOBALS, 'this'];

    private array $declarations = [];
    private array $properties = [];
    private array $state = [];
    private array $writers = [];
    private bool $initializing = true;
    private int $steps = self::MAX_STEPS;
    private int $depth = 0;

    public function __construct(array $nodes)
    {
        foreach ($nodes as $node) {
            if ($node instanceof Stmt\Function_) {
                $this->register($node->name->toLowerString(), $node);
            } elseif ($node instanceof Stmt\Class_ && $node->name && !$node->extends
                && !$node->implements && !$node->getTraitUses()) {
                $class = $node->name->toLowerString();
                foreach ($node->getProperties() as $property) {
                    if ($property->isStatic() && $property->type === null) {
                        foreach ($property->props as $prop) {
                            $this->properties[$class . '::$' . $prop->name->name] = true;
                        }
                    }
                }
                foreach ($node->getMethods() as $method) {
                    if ($method->isStatic() && $method->isPublic() && !str_starts_with($method->name->name, '__')) {
                        $this->register($class . '::' . $method->name->toLowerString(), $method);
                    }
                }
            }
        }
        $locals = [];
        $remaining = $nodes;
        foreach ($nodes as $index => $node) {
            if ($node instanceof Stmt\ClassLike || $node instanceof Stmt\Function_ || $node instanceof Stmt\Nop) {
                continue;
            }
            if (!$node instanceof Stmt\Expression) {
                break;
            }
            $before = $this->state;
            try {
                $this->value($node->expr, $locals);
                unset($remaining[$index]);
            } catch (UnknownValueException | \ArithmeticError | \TypeError | \ValueError $error) {
                $this->state = $before;
                break;
            }
        }
        $this->initializing = false;
        $this->invalidateOverwrites($remaining);
    }

    private function invalidateOverwrites(array $nodes): void
    {
        if (!$this->writers) {
            return;
        }
        $changed = [];
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($nodes, Expr\CallLike::class) as $call) {
            $name = self::directName($call);
            if ($name !== null && isset($this->writers[$name]) && !$call->isFirstClassCallable()
                && $this->infer($call) === null) {
                $changed += $this->writers[$name];
            }
        }
        $this->state = array_diff_key($this->state, $changed);
    }

    private static function directName(Expr\CallLike $call): ?string
    {
        if ($call instanceof Expr\StaticCall && $call->class instanceof Node\Name
            && $call->name instanceof Node\Identifier) {
            return $call->class->toLowerString() . '::' . $call->name->toLowerString();
        }
        if ($call instanceof Expr\FuncCall && $call->name instanceof Node\Name) {
            return $call->name->toLowerString();
        }
        return null;
    }

    public function isDeclaredHelper(Expr\CallLike $call): bool
    {
        return isset($this->declarations[self::directName($call) ?? '']);
    }

    private function register(string $name, Node\FunctionLike $declaration): void
    {
        $this->declarations[$name] = array_key_exists($name, $this->declarations) ? null : $declaration;
        if (!$declaration instanceof Stmt\ClassMethod) {
            return;
        }
        $finder = new NodeFinder();
        $writes = $finder->find($declaration->getStmts() ?? [], static function (Node $node): bool {
            return $node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\AssignRef
                || $node instanceof Expr\PreInc || $node instanceof Expr\PreDec
                || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec;
        });
        foreach ($writes as $write) {
            $target = $write->var;
            while ($target instanceof Expr\ArrayDimFetch) {
                $target = $target->var;
            }
            $slot = $target instanceof Expr\StaticPropertyFetch ? $this->slot($target, $name, []) : null;
            if ($slot !== null) {
                $this->writers[$name][$slot] = true;
            }
        }
    }

    /** A null result means the expression did not yield a non-null constant. */
    public function infer(Expr $expr)
    {
        $locals = [];
        try {
            return $this->value($expr, $locals);
        } catch (UnknownValueException | \ArithmeticError | \TypeError | \ValueError $error) {
            return null;
        }
    }

    /** Evaluate a standalone helper against already resolved argument values. */
    public function inferFunction(Stmt\Function_ $function, array $args)
    {
        $name = $function->name->toLowerString();
        $declarations = $this->declarations;
        $this->declarations = [$name => $function];
        try {
            foreach ($args as $arg) {
                $this->checkArgumentSize($arg);
            }
            return $this->declaredCall($function, $name, $args);
        } catch (UnknownValueException | \ArithmeticError | \TypeError | \ValueError $error) {
            return null;
        } finally {
            $this->declarations = $declarations;
        }
    }

    private function checkArgumentSize($value): void
    {
        $this->tick();
        if (is_string($value)) {
            $this->boundedString($value);
        } elseif (is_array($value)) {
            if (count($value) > self::MAX_ARRAY_ITEMS) {
                throw new UnknownValueException();
            }
            foreach ($value as $item) {
                $this->checkArgumentSize($item);
            }
        }
    }

    private function tick(): void
    {
        if (--$this->steps < 0) {
            throw new UnknownValueException();
        }
    }

    private function value(Expr $node, array &$locals, string $owner = '')
    {
        $this->tick();
        if ($node instanceof Scalar\String_) {
            return $this->boundedString($node->value);
        }
        if ($node instanceof Scalar\LNumber) {
            return $node->value;
        }
        if ($node instanceof Expr\ConstFetch) {
            return match ($node->name->toLowerString()) {
                'true' => true, 'false' => false, 'null' => null,
                default => throw new UnknownValueException(),
            };
        }
        $slot = $this->slot($node, $owner, $locals);
        if ($slot !== null) {
            return $this->read($slot, $locals);
        }
        if ($node instanceof Expr\Array_) {
            if (count($node->items) > self::MAX_ARRAY_ITEMS) {
                throw new UnknownValueException();
            }
            $array = [];
            foreach ($node->items as $item) {
                if ($item === null || $item->byRef || $item->unpack) {
                    throw new UnknownValueException();
                }
                $value = $this->value($item->value, $locals, $owner);
                if ($item->key === null) {
                    $array[] = $value;
                } else {
                    $key = $this->value($item->key, $locals, $owner);
                    if (!is_int($key) && !is_string($key)) {
                        throw new UnknownValueException();
                    }
                    $array[$key] = $value;
                }
            }
            return $array;
        }
        if ($node instanceof Expr\ArrayDimFetch && $node->dim !== null) {
            $array = $this->value($node->var, $locals, $owner);
            $key = $this->value($node->dim, $locals, $owner);
            if (is_array($array) && (is_int($key) || is_string($key)) && array_key_exists($key, $array)) {
                return $array[$key];
            }
            if (is_string($array) && is_int($key) && isset($array[$key])) {
                return $array[$key];
            }
            throw new UnknownValueException();
        }
        if ($node instanceof Expr\Isset_ && count($node->vars) === 1
            && $node->vars[0] instanceof Expr\ArrayDimFetch && $node->vars[0]->dim !== null) {
            $access = $node->vars[0];
            $array = $this->value($access->var, $locals, $owner);
            $key = $this->value($access->dim, $locals, $owner);
            if (is_array($array) && (is_int($key) || is_string($key))) {
                return isset($array[$key]);
            }
            throw new UnknownValueException();
        }
        if ($node instanceof Expr\Ternary && $node->if !== null) {
            $arm = $this->value($node->cond, $locals, $owner) ? $node->if : $node->else;
            return $this->value($arm, $locals, $owner);
        }
        if ($node instanceof Expr\ErrorSuppress) {
            return $this->value($node->expr, $locals, $owner);
        }
        if ($node instanceof BinaryOp) {
            $left = $this->value($node->left, $locals, $owner);
            $right = $this->value($node->right, $locals, $owner);
            return $this->binary($node, $left, $right);
        }
        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp\Concat
            || $node instanceof Expr\AssignOp\Plus || $node instanceof Expr\AssignOp\Minus
            || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec
            || $node instanceof Expr\PreInc || $node instanceof Expr\PreDec) {
            return $this->assign($node, $locals, $owner);
        }
        if ($node instanceof Expr\FuncCall || $node instanceof Expr\StaticCall) {
            return $this->call($node, $locals, $owner);
        }
        throw new UnknownValueException();
    }

    private function binary(BinaryOp $node, $left, $right)
    {
        if ($node instanceof BinaryOp\Concat && is_string($left) && is_string($right)) {
            return $this->boundedString($left . $right);
        }
        if (!is_int($left) || !is_int($right)) {
            throw new UnknownValueException();
        }
        return match (true) {
            $node instanceof BinaryOp\Minus => $left - $right,
            $node instanceof BinaryOp\Plus => $left + $right,
            $node instanceof BinaryOp\Mod => $left % $right,
            $node instanceof BinaryOp\BitwiseXor => $left ^ $right,
            $node instanceof BinaryOp\Smaller => $left < $right,
            $node instanceof BinaryOp\Greater => $left > $right,
            $node instanceof BinaryOp\SmallerOrEqual => $left <= $right,
            $node instanceof BinaryOp\GreaterOrEqual => $left >= $right,
            default => throw new UnknownValueException(),
        };
    }

    private function boundedString(string $value): string
    {
        if (strlen($value) > self::MAX_STRING) {
            throw new UnknownValueException();
        }
        return $value;
    }

    // A slot is either a local variable or a static property of this class.
    private function slot(Expr $node, string $owner, array $locals): ?string
    {
        if ($node instanceof Expr\Variable && is_string($node->name)
            && !in_array($node->name, self::HOST_VARIABLES, true)) {
            return $locals[self::STATIC_SLOTS][$node->name] ?? $node->name;
        }
        if ($node instanceof Expr\StaticPropertyFetch && str_contains($owner, '::')
            && $node->class instanceof Node\Name && $node->class->toLowerString() === 'self'
            && $node->name instanceof Node\VarLikeIdentifier) {
            $slot = strstr($owner, '::', true) . '::$' . $node->name->name;
            return isset($this->properties[$slot]) ? $slot : null;
        }
        return null;
    }

    private function read(string $slot, array $locals)
    {
        $values = str_contains($slot, '::') ? $this->state : $locals;
        if (!array_key_exists($slot, $values)) {
            throw new UnknownValueException();
        }
        return $values[$slot];
    }

    private function assign(Expr $node, array &$locals, string $owner)
    {
        if ($owner === '' && !$this->initializing) {
            throw new UnknownValueException();
        }
        if ($node instanceof Expr\Assign && $node->var instanceof Expr\ArrayDimFetch) {
            return $this->assignLocalStringByte($node, $locals, $owner);
        }
        $slot = $this->slot($node->var, $owner, $locals);
        if ($slot === null) {
            throw new UnknownValueException();
        }
        if ($node instanceof Expr\Assign) {
            $value = $this->value($node->expr, $locals, $owner);
        } else {
            $old = $this->read($slot, $locals);
            if ($node instanceof Expr\AssignOp\Concat) {
                $suffix = $this->value($node->expr, $locals, $owner);
                if (!is_string($old) || !is_string($suffix)) {
                    throw new UnknownValueException();
                }
                $value = $this->boundedString($old . $suffix);
            } elseif (is_int($old)) {
                if ($node instanceof Expr\AssignOp) {
                    $step = $this->value($node->expr, $locals, $owner);
                    if (!is_int($step)) {
                        throw new UnknownValueException();
                    }
                    $value = $node instanceof Expr\AssignOp\Plus ? $old + $step : $old - $step;
                } else {
                    $value = $old + ($node instanceof Expr\PostInc || $node instanceof Expr\PreInc ? 1 : -1);
                }
            } else {
                throw new UnknownValueException();
            }
        }
        if (str_contains($slot, '::')) {
            $this->writeState($slot, $value, $owner);
        } else {
            $locals[$slot] = $value;
        }
        return $node instanceof Expr\PostInc || $node instanceof Expr\PostDec ? $old : $value;
    }

    private function assignLocalStringByte(Expr\Assign $node, array &$locals, string $owner): string
    {
        $target = $node->var;
        if ($owner === '' || !$target->var instanceof Expr\Variable || $target->dim === null) {
            throw new UnknownValueException();
        }
        $slot = $this->slot($target->var, $owner, $locals);
        $text = $slot === null ? null : ($locals[$slot] ?? null);
        if (!is_string($text)) {
            throw new UnknownValueException();
        }
        $index = $this->value($target->dim, $locals, $owner);
        $byte = $this->value($node->expr, $locals, $owner);
        // Model only replacement of an existing byte, avoiding coercion,
        // implicit growth and changes to the target during operand evaluation.
        if (!is_int($index) || $index < 0 || $index >= strlen($text)
            || !is_string($byte) || strlen($byte) !== 1 || ($locals[$slot] ?? null) !== $text) {
            throw new UnknownValueException();
        }
        $text[$index] = $byte;
        $locals[$slot] = $text;
        return $byte;
    }

    private function writeState(string $slot, $value, string $owner): void
    {
        if (!$this->initializing) {
            throw new UnknownValueException();
        }
        $this->state[$slot] = $value;
        $this->writers[$owner][$slot] = true;
    }

    private function call(Expr $node, array &$locals, string $owner)
    {
        if (!Utils::hasPositionalArguments($node) || $node->isFirstClassCallable()) {
            throw new UnknownValueException();
        }
        $name = self::directName($node);
        if ($name === null) {
            $target = $node instanceof Expr\FuncCall ? $this->value($node->name, $locals, $owner) : null;
            if (!is_string($target)) {
                throw new UnknownValueException();
            }
            $name = strtolower(ltrim($target, '\\'));
        }
        $args = [];
        foreach ($node->args as $arg) {
            $args[] = $this->value($arg->value, $locals, $owner);
        }
        if (!array_key_exists($name, $this->declarations)) {
            return $this->builtin($name, $args);
        }
        return $this->declaredCall($this->declarations[$name], $name, $args);
    }

    private function declaredCall(?Node\FunctionLike $declaration, string $name, array $args)
    {
        if ($declaration === null || $declaration->returnsByRef() || $declaration->getReturnType() !== null
            || count($args) > count($declaration->getParams())
            || $declaration->getStmts() === null || $this->depth >= 12) {
            throw new UnknownValueException();
        }

        $this->depth++;
        try {
            $parameters = [];
            foreach ($declaration->getParams() as $index => $param) {
                if ($param->byRef || $param->variadic || $param->type !== null || !is_string($param->var->name)
                    || in_array($param->var->name, self::HOST_VARIABLES, true)) {
                    throw new UnknownValueException();
                }
                $parameters[$param->var->name] = array_key_exists($index, $args) ? $args[$index]
                    : ($param->default === null ? throw new UnknownValueException() : $this->value($param->default, $parameters));
            }
            return $this->statements($declaration->getStmts(), $parameters, $name)[0] ?? null;
        } finally {
            $this->depth--;
        }
    }

    private function builtin(string $name, array $args)
    {
        // Explicit signatures keep even malformed inputs inside this model.
        if (count($args) === 1) {
            $arg = $args[0];
            return match (true) {
                $name === 'strlen' && is_string($arg) => strlen($arg),
                $name === 'ord' && is_string($arg) && $arg !== '' => ord($arg),
                $name === 'chr' && is_int($arg) => chr($arg),
                $name === 'is_array' => is_array($arg),
                $name === 'strrev' && is_string($arg) => strrev($arg),
                $name === 'str_rot13' && is_string($arg) => str_rot13($arg),
                $name === 'base64_decode' && is_string($arg) => base64_decode($arg),
                $name === 'hexdec' && is_string($arg) && ctype_xdigit($arg) => hexdec($arg),
                $name === 'str_split' && is_string($arg) && strlen($arg) <= self::MAX_ARRAY_ITEMS => str_split($arg),
                default => throw new UnknownValueException(),
            };
        }
        if ($name === 'substr' && count($args) === 3 && is_string($args[0])
            && is_int($args[1]) && is_int($args[2])) {
            return substr($args[0], $args[1], $args[2]);
        }
        if (count($args) === 2) {
            [$left, $right] = $args;
            if ($name === 'explode' && is_string($left) && $left !== '' && is_string($right)) {
                $pieces = explode($left, $right, self::MAX_ARRAY_ITEMS + 1);
                if (count($pieces) <= self::MAX_ARRAY_ITEMS) {
                    return $pieces;
                }
            }
            if ($name === 'array_combine' && is_array($left) && is_array($right)
                && count($left) === count($right)) {
                foreach ($left as $key) {
                    if (!is_string($key) && !is_int($key)) {
                        throw new UnknownValueException();
                    }
                }
                return array_combine($left, $right);
            }
        }
        throw new UnknownValueException();
    }

    /** A one-element result denotes a return, including an explicit null. */
    private function statements(array $nodes, array &$locals, string $owner): ?array
    {
        foreach ($nodes as $node) {
            $this->tick();
            if ($node instanceof Stmt\Return_) {
                return [$node->expr === null ? null : $this->value($node->expr, $locals, $owner)];
            }
            if ($node instanceof Stmt\Static_) {
                foreach ($node->vars as $var) {
                    $name = $var->var->name;
                    if (!is_string($name) || $var->default !== null) {
                        throw new UnknownValueException();
                    }
                    $slot = $owner . '::static:$' . $name;
                    $locals[self::STATIC_SLOTS][$name] = $slot;
                    if (!array_key_exists($slot, $this->state) && $this->initializing) {
                        $this->writeState($slot, null, $owner);
                    }
                }
                continue;
            }
            if ($node instanceof Stmt\Expression) {
                $this->value($node->expr, $locals, $owner);
                continue;
            }
            if ($node instanceof Stmt\If_ && !$node->elseifs) {
                $branch = $this->value($node->cond, $locals, $owner) ? $node->stmts : ($node->else->stmts ?? []);
                $result = $this->statements($branch, $locals, $owner);
                if ($result !== null) {
                    return $result;
                }
                continue;
            }
            if ($node instanceof Stmt\While_ || ($node instanceof Stmt\For_ && count($node->cond) === 1)) {
                $condition = $node instanceof Stmt\While_ ? $node->cond : $node->cond[0];
                $result = $this->conditionalLoop($node, $condition, $locals, $owner);
            } elseif ($node instanceof Stmt\Foreach_) {
                $result = $this->arrayLoop($node, $locals, $owner);
            } else {
                throw new UnknownValueException();
            }
            if ($result !== null) {
                return $result;
            }
        }
        return null;
    }

    private function conditionalLoop(Stmt $loop, Expr $condition, array &$locals, string $owner): ?array
    {
        foreach ($loop->init ?? [] as $init) {
            $this->value($init, $locals, $owner);
        }
        while ($this->value($condition, $locals, $owner)) {
            $result = $this->statements($loop->stmts, $locals, $owner);
            if ($result !== null) {
                return $result;
            }
            foreach ($loop->loop ?? [] as $step) {
                $this->value($step, $locals, $owner);
            }
        }
        return null;
    }

    private function arrayLoop(Stmt\Foreach_ $loop, array &$locals, string $owner): ?array
    {
        if ($loop->byRef) {
            throw new UnknownValueException();
        }
        foreach (array_filter([$loop->keyVar, $loop->valueVar]) as $target) {
            if (!$target instanceof Expr\Variable || !is_string($target->name)
                || in_array($target->name, self::HOST_VARIABLES, true)
                || isset($locals[self::STATIC_SLOTS][$target->name])) {
                throw new UnknownValueException();
            }
        }
        $array = $this->value($loop->expr, $locals, $owner);
        if (!is_array($array) || count($array) > self::MAX_ARRAY_ITEMS) {
            throw new UnknownValueException();
        }
        foreach ($array as $key => $value) {
            $this->tick();
            if ($loop->keyVar !== null) {
                $locals[$loop->keyVar->name] = $key;
            }
            $locals[$loop->valueVar->name] = $value;
            $result = $this->statements($loop->stmts, $locals, $owner);
            if ($result !== null) {
                return $result;
            }
        }
        return null;
    }
}
