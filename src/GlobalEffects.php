<?php

namespace PHPDeobfuscator;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Knows which globals the functions of a file import with `global $x` and
 * which of those they write, directly or through the functions they call.
 *
 * A function body is visited once, where it is declared, but it runs where it
 * is called. So declaring a function must not change any global, calling it
 * must (see writtenByCall()), and its body may only rely on a global that has
 * the same value whenever the function can run (see isStable()).
 *
 * Not covered: `$GLOBALS['x']`, `global $$x`, functions run by PHP itself
 * (destructors, autoloaders) and, for isStable(), calls and writes at the top
 * level whose name is only known at run time.
 */
class GlobalEffects
{
    /** Stands for every function: what a call to an unknown name may run. */
    private const ANY = '*';
    private const CLOSURE = '{closure}';
    /** Builtins that take a reference but at most move the array's internal pointer. */
    private const KEEPS_ARGUMENTS = array('end', 'reset', 'next', 'prev', 'each', 'current', 'key', 'extract');

    /** @var array<string, \stdClass[]> bodies by key: `name`, `::method` or CLOSURE */
    private array $bodies = array();

    /** @var array<string, true> every global some function writes */
    private array $written = array();

    /** @var array<string, array<string, true>> cache of reach() */
    private array $reachable = array();

    /** @var array<string, int> last top-level write to each variable of the file itself */
    private array $lastWrites = array();
    private bool $hasFile = false;
    /** How far the visitors have got in the file's top-level code. */
    private int $position = 0;

    /** State of one collect(): the body being walked, or null at the top level. */
    private ?\stdClass $body = null;
    private int $order = 0;
    private array $topWrites = array();
    private array $topCalls = array();
    /** Calls seen so far, as [call, body or null, order]: who is called is only known at the end. */
    private array $pendingCalls = array();

    /** Analyse a file, or code from an eval() that runs at the current position. */
    public function collect(array $nodes): void
    {
        $this->body = null;
        $this->order = 0;
        $this->topWrites = array();
        $this->topCalls = array();
        $this->pendingCalls = array();
        $new = array();
        $this->walkAll($nodes, $new);

        foreach ($new as $body) {
            $this->bodies[$body->key][] = $body;
        }
        foreach ($this->pendingCalls as list($call, $caller, $order)) {
            $written = $this->writtenArguments($call);
            if ($written === null) {
                if ($caller !== null) {
                    $caller->assigned += $caller->imports;
                } else {
                    $this->topWrites[self::ANY] = $order;
                }
                continue;
            }
            foreach ($written as $argument) {
                $name = $this->baseVariable($argument)->name;
                if (!is_string($name)) {
                    continue;
                }
                if ($caller !== null) {
                    $caller->assigned[$name] = true;
                } else {
                    $this->topWrites[$name] = max($order, $this->topWrites[$name] ?? 0);
                }
            }
        }
        $this->pendingCalls = array();
        $superglobals = array_fill_keys(Utils::SUPERGLOBALS, true);
        foreach ($new as $body) {
            $body->writes = array_intersect_key($body->assigned, $body->imports + $superglobals);
            $this->written += $body->writes;
        }
        $this->reachable = array();
        $firstCalls = $this->firstCalls();
        foreach ($new as $body) {
            $body->topWrites = $this->topWrites;
            $body->runsFrom = min($body->order, $firstCalls[$body->key] ?? PHP_INT_MAX);
            $body->position = $this->hasFile ? $this->position : PHP_INT_MAX;
        }
        if (!$this->hasFile) {
            $this->hasFile = true;
            $this->lastWrites = $this->topWrites;
        }
    }

    /** Called for every node entered, to follow the position in the file. */
    public function enterNode(Node $node): void
    {
        $this->position = $node->getAttribute(AttrName::GLOBAL_ORDER) ?? $this->position;
    }

    /**
     * Whether a global has one value whenever this function body runs. Only
     * then does its value at the declaration hold inside the body.
     */
    public function isStable(\stdClass $body, string $name): bool
    {
        return !isset($this->written[$name])
            && max($body->topWrites[$name] ?? 0, $body->topWrites[self::ANY] ?? 0) <= $body->runsFrom
            && max($this->lastWrites[$name] ?? 0, $this->lastWrites[self::ANY] ?? 0) <= $body->position;
    }

    /**
     * Globals that a call may write.
     *
     * @param ?string $name the function name, if the call's own is an expression
     * @return string[]
     */
    public function writtenByCall(Expr $call, ?string $name = null): array
    {
        if (!$this->written) {
            return array();
        }
        $names = array();
        foreach ($this->calledKeys($call, $name) as $key) {
            $names += $this->reach($key);
        }
        return array_map('strval', array_keys($names));
    }

    /**
     * Arguments that a call takes by reference, and so may write: `$z` in
     * `sort($z)`. Only those that name a variable, an element or a property.
     *
     * Not covered: methods of classes that the file does not declare, and
     * functions whose name is not known (only the file's closures are considered).
     *
     * @param ?string $name the function name, if the call's own is an expression
     * @return Expr[]|null null when unpacking can pass an unknown reference
     */
    public function writtenArguments(Expr $call, ?string $name = null): ?array
    {
        $mayCallBuiltin = false;
        if (!($call instanceof Expr\FuncCall)) {
            $key = $this->calledKeys($call)[0];
        } else {
            if ($call->isFirstClassCallable()) {
                return [];
            }
            if ($call->name instanceof Node\Name) {
                $name = Utils::resolvedFunctionName($call->name) ?? $call->name->toString();
            }
            $key = $name === null ? self::CLOSURE : $this->functionKey($name);
            $mayCallBuiltin = $name !== null && !str_contains(ltrim($name, '\\'), '\\');
        }
        $parameters = array();
        foreach ($this->bodies[$key] ?? array() as $body) {
            array_push($parameters, ...$body->byRef);
        }
        if ($mayCallBuiltin && !in_array($key, self::KEEPS_ARGUMENTS, true)) {
            array_push($parameters, ...self::builtinParameters($key)['byRef']);
        }
        $written = array();
        foreach ($parameters ? $call->args : array() as $position => $arg) {
            if (!($arg instanceof Node\Arg)) {
                continue;
            }
            if ($arg->unpack) {
                // An unpack can supply a by-reference argument from an alias
                // stored in an array, and shifts the positions that follow it.
                return null;
            }
            if ($this->baseVariable($arg->value) === null) {
                continue;
            }
            foreach ($parameters as list($index, $parameter, $variadic)) {
                if ($arg->name !== null ? $variadic || $arg->name->name === $parameter
                    : $position === $index || ($variadic && $position > $index)) {
                    $written[] = $arg->value;
                    break;
                }
            }
        }
        return $written;
    }

    /** The variable that holds an element or property; null if it is not in one. */
    private function baseVariable(Expr $target): ?Expr\Variable
    {
        while ($target instanceof Expr\ArrayDimFetch || $target instanceof Expr\PropertyFetch) {
            $target = $target->var;
        }
        return $target instanceof Expr\Variable ? $target : null;
    }

    /**
     * Whether this function's own body writes a global. The functions it calls
     * do not count: a call is only replaced by its result when no other call
     * is left in the body.
     */
    public function writesGlobals(Node\FunctionLike $function): bool
    {
        $body = $function->getAttribute(AttrName::GLOBAL_EFFECTS);
        return $body === null || $body->writes;
    }

    /** Globals the bodies behind $key write, following their calls. */
    private function reach(string $key): array
    {
        if (isset($this->reachable[$key])) {
            return $this->reachable[$key];
        }
        $writes = array();
        $seen = array($key => true);
        $queue = array($key);
        while ($queue) {
            $next = array_pop($queue);
            $bodies = $next === self::ANY ? array_merge(...array_values($this->bodies)) : $this->bodies[$next] ?? array();
            foreach ($bodies as $body) {
                $writes += $body->writes;
                foreach ($body->calls as $called => $_) {
                    if (!isset($seen[$called])) {
                        $seen[$called] = true;
                        $queue[] = (string) $called;
                    }
                }
            }
        }
        return $this->reachable[$key] = $writes;
    }

    /** Where each function can first run, by key. */
    private function firstCalls(): array
    {
        $first = array();
        foreach ($this->topCalls as list($key, $order)) {
            $queue = array($key);
            while ($queue) {
                $next = array_pop($queue);
                if (isset($first[$next]) || $next === self::ANY) {
                    continue;
                }
                $first[$next] = $order;
                foreach ($this->bodies[$next] ?? array() as $body) {
                    array_push($queue, ...array_map('strval', array_keys($body->calls)));
                }
            }
        }
        return $first;
    }

    private function functionKey(string $name): string
    {
        $separator = strrpos($name, '\\');
        return strtolower($separator === false ? $name : substr($name, $separator + 1));
    }

    /** @return string[] keys of the bodies that a call may run */
    private function calledKeys(Expr $call, ?string $name = null): array
    {
        if ($call instanceof Expr\New_) {
            return array('::__construct');
        }
        if (!($call instanceof Expr\FuncCall)) {
            return $call->name instanceof Node\Identifier
                ? array('::' . $call->name->toLowerString()) : array(self::ANY);
        }
        if ($call->isFirstClassCallable()) {
            return [];
        }
        if ($call->name instanceof Node\Name) {
            $name = Utils::resolvedFunctionName($call->name) ?? $call->name->toString();
        }
        if ($name === null || strpos($name, ':') !== false) {
            return array(self::ANY);
        }
        $key = $this->functionKey($name);
        $keys = array($key);
        foreach (self::builtinParameters($key)['callable'] as $position) {
            $callback = isset($call->args[$position]) ? $call->args[$position]->value : null;
            if ($callback instanceof String_ && strpos($callback->value, ':') === false) {
                $keys[] = $this->functionKey($callback->value);
            } elseif ($callback !== null) {
                $keys[] = self::ANY;
            }
        }
        return $keys;
    }

    /** Positions of a builtin's by-reference and callable parameters. */
    private static function builtinParameters(string $name): array
    {
        static $cache = array();
        if (isset($cache[$name])) {
            return $cache[$name];
        }
        $result = array('byRef' => array(), 'callable' => array());
        if (function_exists($name) && ($function = new \ReflectionFunction($name))->isInternal()) {
            foreach ($function->getParameters() as $position => $parameter) {
                if ($parameter->isPassedByReference()) {
                    $result['byRef'][] = array($position, $parameter->getName(), $parameter->isVariadic());
                }
                if (strpos((string) $parameter->getType(), 'callable') !== false
                    || strpos($parameter->getName(), 'callback') !== false) {
                    $result['callable'][] = $position;
                }
            }
        }
        return $cache[$name] = $result;
    }

    private function walkAll(array $nodes, array &$new): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                $this->walk($node, $new);
            } elseif (is_array($node)) {
                $this->walkAll($node, $new);
            }
        }
    }

    private function walk(Node $node, array &$new): void
    {
        if ($this->body === null && !$this->hasFile && $node instanceof Stmt) {
            $node->setAttribute(AttrName::GLOBAL_ORDER, $this->order);
        }
        $outer = $this->body;
        if ($node instanceof Node\FunctionLike) {
            $this->body = $this->newBody($node);
            $node->setAttribute(AttrName::GLOBAL_EFFECTS, $this->body);
            $new[] = $this->body;
        }
        foreach ($node->getSubNodeNames() as $subName) {
            $sub = $node->$subName;
            if ($sub instanceof Node) {
                $this->walk($sub, $new);
            } elseif (is_array($sub)) {
                $this->walkAll($sub, $new);
            }
        }
        $this->body = $outer;
        // After the operands: `$x = f()` calls f() first.
        $this->record($node);
    }

    private function newBody(Node\FunctionLike $node): \stdClass
    {
        $key = self::CLOSURE;
        if ($node instanceof Stmt\Function_) {
            $key = $node->name->toLowerString();
        } elseif ($node instanceof Stmt\ClassMethod) {
            $key = '::' . $node->name->toLowerString();
        }
        $byRef = array();
        foreach ($node->getParams() as $position => $param) {
            if ($param->byRef) {
                $name = $param->var instanceof Expr\Variable ? $param->var->name : null;
                $byRef[] = array($position, $name, $param->variadic);
            }
        }
        return (object) array(
            'key' => $key,
            'byRef' => $byRef,
            'order' => $this->order,
            'imports' => array(),
            'assigned' => array(),
            'calls' => array(),
        );
    }

    /** Note what one node imports, writes or calls. */
    private function record(Node $node): void
    {
        if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp || $node instanceof Expr\AssignRef
            || $node instanceof Expr\PreInc || $node instanceof Expr\PreDec
            || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec) {
            $this->recordWrite($node->var);
            if ($node instanceof Expr\AssignRef) {
                $this->recordWrite($node->expr, true);
            }
        } elseif ($node instanceof Stmt\Foreach_) {
            $this->recordWrite($node->valueVar);
            if ($node->keyVar !== null) {
                $this->recordWrite($node->keyVar);
            }
            if ($node->byRef) {
                $this->recordWrite($node->expr, true);
            }
        } elseif ($node instanceof Stmt\Unset_ && $this->body === null) {
            array_map(array($this, 'recordWrite'), $node->vars);
        } elseif ($node instanceof Stmt\Unset_) {
            // In a function, `unset($x)` only drops the local name of a global.
            foreach ($node->vars as $var) {
                if (!($var instanceof Expr\Variable)) {
                    $this->recordWrite($var);
                }
            }
        } elseif ($node instanceof Stmt\Global_ && $this->body !== null) {
            foreach ($node->vars as $var) {
                if ($var instanceof Expr\Variable && is_string($var->name)) {
                    $this->body->imports[$var->name] = true;
                }
            }
        } elseif ($node instanceof Expr\FuncCall || $node instanceof Expr\MethodCall
            || $node instanceof Expr\NullsafeMethodCall || $node instanceof Expr\StaticCall
            || $node instanceof Expr\New_) {
            $this->recordCall($node);
        }
    }

    private function recordCall(Expr $node): void
    {
        if ($node->args) {
            $this->pendingCalls[] = array($node, $this->body, $this->body === null ? ++$this->order : 0);
        }
        foreach ($this->calledKeys($node) as $key) {
            if ($this->body !== null) {
                $this->body->calls[$key] = true;
            } else {
                $this->topCalls[] = array($key, ++$this->order);
            }
        }
    }

    /** @param bool $aliased the variable got another name: it may be written at any time */
    private function recordWrite(Expr $target, bool $aliased = false): void
    {
        while ($target instanceof Expr\ArrayDimFetch || $target instanceof Expr\PropertyFetch) {
            $target = $target->var;
        }
        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->recordWrite($item->value);
                }
            }
        } elseif ($target instanceof Expr\Variable && is_string($target->name)) {
            if ($this->body !== null) {
                $this->body->assigned[$target->name] = true;
            } else {
                $this->topWrites[$target->name] = $aliased ? PHP_INT_MAX
                    : max(++$this->order, $this->topWrites[$target->name] ?? 0);
            }
        }
    }
}
