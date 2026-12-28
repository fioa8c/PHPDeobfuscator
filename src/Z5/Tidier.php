<?php

namespace PHPDeobfuscator\Z5;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;

/**
 * Turns the raw statements of a program into something people can read: names
 * registers after the variables they are bound to, puts arguments back into
 * calls, puts values used once where they are used, and drops values nobody
 * reads. Registers bound by reference are left alone.
 */
final class Tidier
{
    private const MAX_STATEMENTS = 5000;
    private const MAX_PASSES = 200;
    /** Do not build expressions larger than this. */
    private const MAX_NODES = 200;

    /** @var list<Stmt> */
    private array $stmts = [];
    /** @var array<string, true> */
    private array $shared = [];
    private NodeFinder $finder;

    public function __construct(private string $prefix)
    {
        $this->finder = new NodeFinder();
    }

    public static function isRegister(string $name, string $prefix): bool
    {
        return preg_match('/^' . $prefix . '(\d+$|_)/D', $name) === 1;
    }

    /** Whether evaluating the expression can do something, not just give a value. */
    public static function hasCall(Node $node): bool
    {
        return (new NodeFinder())->findFirst([$node], static fn(Node $n) => $n instanceof Expr\CallLike || $n instanceof Expr\Eval_
            || $n instanceof Expr\Include_ || $n instanceof Expr\Exit_ || $n instanceof Expr\Print_ || $n instanceof Expr\Assign
            || $n instanceof Expr\AssignRef || $n instanceof Expr\Clone_ || $n instanceof Expr\ShellExec) !== null;
    }

    /**
     * @param list<int|Stmt> $out statements, and the number of an instruction where it starts
     * @param array<int, true> $labels instructions that are jumped to
     * @return Stmt[]
     */
    public function tidy(array $out, array $labels): array
    {
        foreach ($out as $stmt) {
            if ($stmt instanceof Stmt) {
                $this->add($stmt);
            } elseif (isset($labels[$stmt])) {
                $this->stmts[] = new Stmt\Label('L' . $stmt);
            }
        }
        $this->threadJumps();
        if (count($this->stmts) <= self::MAX_STATEMENTS) {
            $this->nameRegisters();
            for ($pass = 0; $pass < self::MAX_PASSES && $this->simplify(); $pass++);
            $this->threadJumps(); // some blocks may be empty now
        }
        return $this->stmts;
    }

    /** `$a = $b = 1` becomes two statements, so that each can be dropped. */
    private function add(Stmt $stmt): void
    {
        if ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign && $stmt->expr->expr instanceof Expr\Assign
            && $this->register($stmt->expr->var) !== null && $this->register($stmt->expr->expr->var) !== null && !self::hasCall($stmt->expr->expr->expr)) {
            $this->add(new Stmt\Expression($stmt->expr->expr));
            $stmt = new Stmt\Expression(new Expr\Assign($stmt->expr->var, clone $stmt->expr->expr->expr));
        }
        $this->stmts[] = $stmt;
    }

    private function register(?Node $node): ?string
    {
        return $node instanceof Expr\Variable && is_string($node->name) && self::isRegister($node->name, $this->prefix) ? $node->name : null;
    }

    /** @return array<string, int> registers in the code, with how often each appears */
    private function mentions(Node $node): array
    {
        $names = [];
        foreach ($this->finder->findInstanceOf([$node], Expr\Variable::class) as $var) {
            if (($name = $this->register($var)) !== null) {
                $names[$name] = ($names[$name] ?? 0) + 1;
            }
        }
        return $names;
    }

    /** @return array<int, list<int>> which statements can follow each one */
    private function successors(): array
    {
        $places = [];
        foreach ($this->stmts as $i => $stmt) {
            if ($stmt instanceof Stmt\Label) {
                $places[$stmt->name->name] = $i;
            }
        }
        $next = [];
        foreach ($this->stmts as $i => $stmt) {
            $next[$i] = [];
            foreach ($stmt instanceof Stmt\If_ ? $stmt->stmts : [$stmt] as $inner) {
                if ($inner instanceof Stmt\Goto_ && isset($places[$inner->name->name])) {
                    $next[$i][] = $places[$inner->name->name];
                }
            }
            $ends = $stmt instanceof Stmt\Goto_ || $stmt instanceof Stmt\Return_ || $stmt instanceof Stmt\Throw_
                || ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Exit_);
            if (!$ends && isset($this->stmts[$i + 1])) {
                $next[$i][] = $i + 1;
            }
        }
        return $next;
    }

    /** Use `$name` for a register bound with `$r5 =& $name`, if it is always bound before it is used. */
    private function nameRegisters(): void
    {
        $bound = $places = $not = [];
        foreach ($this->stmts as $i => $stmt) {
            $expr = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
            $register = $expr instanceof Expr\AssignRef ? $this->register($expr->var) : null;
            if ($register !== null) {
                $name = $expr->expr instanceof Expr\Variable && is_string($expr->expr->name) && $this->register($expr->expr) === null ? $expr->expr->name : null;
                if ($name === null || ($bound[$register] ?? $name) !== $name) {
                    $not[$register] = true;
                }
                $bound[$register] = $name;
                $places[$register][$i] = true;
            } elseif ($stmt instanceof Stmt\Unset_ && ($register = $this->register($stmt->vars[0])) !== null) {
                $not[$register] = true;
            }
        }
        $bound = array_diff_key($bound, $not);
        $next = $this->successors();
        $names = []; // statement => registers to name in it
        foreach ($bound as $register => $name) {
            // The register may have had another use before: it must not mix with this one.
            $before = $this->reachable([0], $next, $places[$register]);
            $after = $this->reachable(array_merge(...array_map(static fn(int $i) => $next[$i], array_keys($places[$register]))), $next, []);
            $uses = [];
            foreach ($after as $i => $_) {
                if (!isset($places[$register][$i]) && isset($this->mentions($this->stmts[$i])[$register])) {
                    if (isset($before[$i])) {
                        continue 2;
                    }
                    $uses[$i][$register] = $name;
                }
            }
            foreach ($uses as $i => $use) {
                $names[$i] = ($names[$i] ?? []) + $use;
            }
            foreach ($places[$register] as $i => $_) {
                $this->stmts[$i] = new Stmt\Nop();
            }
        }
        foreach ($names as $i => $use) {
            [$this->stmts[$i]] = $this->replace([$this->stmts[$i]], static fn(string $name) => isset($use[$name]) ? new Expr\Variable($use[$name]) : null);
        }
    }

    /** @return array<int, true> statements that can run after these, without passing the ones in $stop */
    private function reachable(array $from, array $next, array $stop): array
    {
        $seen = [];
        while ($from) {
            $i = array_pop($from);
            if (!isset($seen[$i]) && !isset($stop[$i]) && isset($this->stmts[$i])) {
                $seen[$i] = true;
                array_push($from, ...$next[$i]);
            }
        }
        return $seen;
    }

    /** @return Node[] the code with registers replaced; calls through an array become method calls */
    private function replace(array $nodes, callable $replacement): array
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new class($replacement) extends NodeVisitorAbstract {
            public function __construct(private $replacement)
            {
            }

            public function leaveNode(Node $node)
            {
                if ($node instanceof Expr\Variable && is_string($node->name)) {
                    return ($this->replacement)($node->name);
                }
                if ($node instanceof Expr\FuncCall && ($node->name instanceof Expr\Array_ || $node->name instanceof Scalar\String_)) {
                    $call = Lifter::call($node->name, new Expr\Array_([]));
                    $call->args = $node->args;
                    return $call;
                }
                if ($node instanceof Expr\BooleanNot && $node->expr instanceof Expr\Cast\Bool_) {
                    return new Expr\BooleanNot($node->expr->expr);
                }
                if ($node instanceof Stmt\If_ && $node->cond instanceof Expr\BooleanNot && $node->cond->expr instanceof Expr\BooleanNot) {
                    $node->cond = $node->cond->expr->expr;
                }
                return null;
            }
        });
        return $traverser->traverse($nodes);
    }

    /** One pass over the statements. False when there is nothing left to do. */
    private function simplify(): bool
    {
        $this->shared = [];
        foreach ($this->stmts as $stmt) {
            foreach ($this->finder->findInstanceOf([$stmt], Expr\AssignRef::class) as $assign) {
                // `$args[] =& $r5` only matters while the call is not put together.
                $this->shared += $this->mentions($assign);
            }
        }
        $live = $this->liveAfter();
        $touched = [];
        $changed = false;
        foreach ($this->stmts as $i => $stmt) {
            $assign = $stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign ? $stmt->expr : null;
            $name = $assign === null ? null : $this->register($assign->var);
            if ($name === null || isset($touched[$name])) {
                continue;
            }
            if ($assign->expr instanceof Expr\Array_ && !$assign->expr->items) {
                $used = $this->foldArguments($i, $name, $live);
            } elseif (isset($this->shared[$name])) {
                continue;
            } elseif (!isset($live[$i][$name])) {
                $used = $this->mentions($assign->expr);
                $this->stmts[$i] = self::hasCall($assign->expr) ? new Stmt\Expression($assign->expr) : new Stmt\Nop();
            } else {
                $used = $this->inline($i, $name, $assign->expr, $live);
            }
            if ($used !== null) {
                // What was moved is now read later than $live says.
                $touched += $used;
                $changed = true;
            }
        }
        $this->stmts = array_values(array_filter($this->stmts, static fn(Stmt $stmt) => !$stmt instanceof Stmt\Nop));
        return $changed;
    }

    /** @return array<int, array<string, true>> registers that may still be read after each statement */
    private function liveAfter(): array
    {
        $next = $this->successors();
        $reads = $writes = $before = [];
        foreach ($this->stmts as $i => $stmt) {
            $reads[$i] = $this->mentions($stmt);
            $written = $this->written($stmt);
            if ($written !== null) {
                $writes[$i] = $written;
                if (--$reads[$i][$written] === 0) {
                    unset($reads[$i][$written]);
                }
            }
            $reads[$i] = array_fill_keys(array_keys($reads[$i]), true);
            $before[$i] = [];
        }
        $after = [];
        do {
            $stable = true;
            for ($i = count($this->stmts) - 1; $i >= 0; $i--) {
                $live = [];
                foreach ($next[$i] as $j) {
                    $live += $before[$j];
                }
                $after[$i] = $live;
                if (isset($writes[$i])) {
                    unset($live[$writes[$i]]);
                }
                $live += $reads[$i];
                if (count($live) !== count($before[$i])) {
                    $before[$i] = $live;
                    $stable = false;
                }
            }
        } while (!$stable);
        return $after;
    }

    /** The register a statement replaces as a whole. */
    private function written(Stmt $stmt): ?string
    {
        return $stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign ? $this->register($stmt->expr->var) : null;
    }

    private function isStraight(Stmt $stmt): bool
    {
        return $stmt instanceof Stmt\Expression || $stmt instanceof Stmt\Echo_ || $stmt instanceof Stmt\Global_ || $stmt instanceof Stmt\Nop;
    }

    /** Whether a statement may change one of the variables: it assigns to it or passes it to a call. */
    private function changes(Stmt $stmt, array $names): bool
    {
        if (!$names) {
            return false;
        }
        foreach ($this->finder->find([$stmt], static fn(Node $n) => $n instanceof Expr\Assign || $n instanceof Expr\AssignRef || $n instanceof Arg) as $node) {
            $places = $node instanceof Arg ? [$node->value] : ($node instanceof Expr\AssignRef ? [$node->var, $node->expr] : [$node->var]);
            foreach ($places as $place) {
                while ($place instanceof Expr\ArrayDimFetch || $place instanceof Expr\PropertyFetch) {
                    $place = $place->var;
                }
                if ($place instanceof Expr\Variable && (!is_string($place->name) || isset($names[$place->name]))) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return ?array<string, true> variables of a value that does not depend on when it is read; null for others */
    private function movable(Expr $expr): ?array
    {
        $names = [];
        foreach ($this->finder->find([$expr], static fn(Node $n) => $n instanceof Expr) as $node) {
            if ($node instanceof Expr\Variable && is_string($node->name)) {
                $names[$node->name] = true;
            } elseif (!$node instanceof Scalar && !$node instanceof Expr\ConstFetch && !$node instanceof Expr\Array_ && !$node instanceof Expr\ArrayItem) {
                return null;
            }
        }
        return $names;
    }

    /** `$a = array(); $a[] = X; f(...$a)` is `f(X)`. */
    private function foldArguments(int $at, string $name, array $live): ?array
    {
        $args = $pushes = $copied = [];
        for ($i = $at + 1; isset($this->stmts[$i]); $i++) {
            $stmt = $this->stmts[$i];
            $count = $this->mentions($stmt)[$name] ?? 0;
            $expr = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
            if ($count === 0) {
                if (!$this->isStraight($stmt) || $this->changes($stmt, $copied)) {
                    return null;
                }
                continue;
            }
            if ($count === 1 && ($expr instanceof Expr\Assign || $expr instanceof Expr\AssignRef) && $expr->var instanceof Expr\ArrayDimFetch
                && $expr->var->dim === null && $this->register($expr->var->var) === $name) {
                $names = $this->movable($expr->expr);
                if ($names === null && $expr instanceof Expr\Assign) {
                    return null;
                }
                $copied += $expr instanceof Expr\Assign ? $names : [];
                $args[] = new Arg($expr->expr);
                $pushes[] = $i;
                continue;
            }
            $gone = !isset($live[$i][$name]) || $this->written($stmt) === $name;
            $read = $this->finder->findFirst([$stmt], fn(Node $n) => $n instanceof Expr\ArrayDimFetch && $this->register($n->var) === $name
                && $n->dim instanceof Scalar\LNumber);
            if ($read !== null && $count === 1 && $gone && isset($args[$read->dim->value]) && $this->canTake($stmt, $name, true)) {
                // `f($a[0])` is `f(X)`.
                $value = $args[$read->dim->value]->value;
                $done = [$at, ...$pushes];
                if ($this->movable($value) === null || array_filter($args, static fn(Arg $arg) => self::hasCall($arg->value))) {
                    return null;
                }
                $traverser = new NodeTraverser();
                $traverser->addVisitor(new class($read, $value) extends NodeVisitorAbstract {
                    public function __construct(private Node $from, private Node $to)
                    {
                    }

                    public function leaveNode(Node $node)
                    {
                        return $node === $this->from ? $this->to : null;
                    }
                });
                [$this->stmts[$i]] = $traverser->traverse([$stmt]);
                foreach ($done as $j) {
                    $this->stmts[$j] = new Stmt\Nop();
                }
                return $this->mentions($value) + [$name => true];
            }
            $call = $this->finder->findFirst([$stmt], fn(Node $n) => $n instanceof Expr\CallLike && count($n->getRawArgs()) === 1
                && $n->getRawArgs()[0] instanceof Arg && $n->getRawArgs()[0]->unpack && $this->register($n->getRawArgs()[0]->value) === $name);
            if ($call === null || $count > 1 + (int) ($this->written($stmt) === $name)
                || (isset($live[$i][$name]) && $this->written($stmt) !== $name) || !$this->isStraight($stmt)) {
                return null;
            }
            $call->args = $args;
            foreach ([$at, ...$pushes] as $done) {
                $this->stmts[$done] = new Stmt\Nop();
            }
            return array_fill_keys(array_keys($this->mentions($stmt)), true);
        }
        return null;
    }

    /** Put a value where it is used, if that is the only place. */
    private function inline(int $at, string $name, Expr $value, array $live): ?array
    {
        $names = $this->movable($value);
        if (count($this->finder->find([$value], static fn() => true)) > self::MAX_NODES) {
            return null;
        }
        for ($i = $at + 1; isset($this->stmts[$i]); $i++) {
            $stmt = $this->stmts[$i];
            if ($stmt instanceof Stmt\Nop) {
                continue;
            }
            $writes = $this->written($stmt) === $name;
            $count = ($this->mentions($stmt)[$name] ?? 0) - (int) $writes;
            if ($count === 0 && !$writes && $names !== null && $this->isStraight($stmt) && !$this->changes($stmt, $names)) {
                continue;
            }
            if ($count !== 1 || (!$writes && isset($live[$i][$name])) || !$this->canTake($stmt, $name, $names !== null)) {
                return null;
            }
            $target = $writes ? $stmt->expr->var : null;
            [$this->stmts[$i]] = $this->replace([$stmt], static fn(string $n) => $n === $name ? $value : null);
            if ($target !== null) {
                $this->stmts[$i]->expr->var = $target;
            }
            $this->stmts[$at] = new Stmt\Nop();
            return $this->mentions($value) + [$name => true];
        }
        return null;
    }

    /** Whether the one read of a register in a statement can be replaced by an expression. */
    private function canTake(Stmt $stmt, string $name, bool $movable): bool
    {
        if ($stmt instanceof Stmt\If_) {
            foreach (array_merge($stmt->stmts, $stmt->else->stmts ?? []) as $inner) {
                if (isset($this->mentions($inner)[$name])) {
                    return false;
                }
            }
            $root = $stmt->cond;
        } elseif ($stmt instanceof Stmt\Expression) {
            $root = $stmt->expr;
        } elseif ($stmt instanceof Stmt\Return_ || ($stmt instanceof Stmt\Echo_ && count($stmt->exprs) === 1)) {
            $root = $stmt instanceof Stmt\Echo_ ? $stmt->exprs[0] : $stmt->expr;
        } else {
            return false;
        }
        return $root !== null && $this->reach($root, $name, $movable) === true;
    }

    /** @return ?bool true if the register is reached and can be replaced, false if not, null if it is not in here */
    private function reach(Node $node, string $name, bool $movable): ?bool
    {
        if ($this->register($node) === $name) {
            return true;
        }
        if (!isset($this->mentions($node)[$name])) {
            // Evaluated before the value: it must not matter which comes first.
            return !$movable && self::hasCall($node) ? false : null;
        }
        if ($node instanceof Expr\Isset_ || $node instanceof Expr\Empty_ || $node instanceof Expr\AssignRef || $node instanceof Expr\PreInc
            || $node instanceof Expr\PreDec || $node instanceof Expr\PostInc || $node instanceof Expr\PostDec || $node instanceof Expr\AssignOp) {
            return false;
        }
        if ($node instanceof Expr\Assign) {
            if ($this->register($node->var) !== $name && isset($this->mentions($node->var)[$name])) {
                // `$r5['x'] = 1` writes to the register; `$a[$r5] = 1` reads it.
                $place = $node->var;
                for ($base = $place; $base instanceof Expr\ArrayDimFetch || $base instanceof Expr\PropertyFetch;) {
                    $base = $base->var;
                }
                return $this->register($base) === $name ? false : $movable;
            }
            return $this->register($node->var) !== $name && !$movable && self::hasCall($node->var) ? false : $this->reach($node->expr, $name, $movable);
        }
        if (!$movable && ($node instanceof Expr\Ternary || $node instanceof Expr\BinaryOp\BooleanAnd || $node instanceof Expr\BinaryOp\BooleanOr
            || $node instanceof Expr\BinaryOp\LogicalAnd || $node instanceof Expr\BinaryOp\LogicalOr || $node instanceof Expr\BinaryOp\Coalesce)) {
            return $this->reach($node instanceof Expr\Ternary ? $node->cond : $node->left, $name, $movable) ?? false;
        }
        foreach ($node->getSubNodeNames() as $key) {
            foreach (is_array($node->$key) ? $node->$key : [$node->$key] as $child) {
                $found = $child instanceof Node ? $this->reach($child, $name, $movable) : null;
                if ($found !== null) {
                    return $found;
                }
            }
        }
        return null;
    }

    /** Let jumps to jumps go straight to the end, and drop code and labels that are not reached. */
    private function threadJumps(): void
    {
        $goes = $names = [];
        foreach ($this->stmts as $stmt) {
            if ($stmt instanceof Stmt\Label) {
                $names[] = $stmt->name->name;
                continue;
            }
            foreach ($names as $name) {
                // Labels in a row are one place.
                $goes[$name] = $stmt instanceof Stmt\Goto_ ? $stmt->name->name : end($names);
            }
            $names = [];
        }
        foreach ($this->finder->findInstanceOf($this->stmts, Stmt\Goto_::class) as $goto) {
            $name = $goto->name->name;
            for ($seen = []; isset($goes[$name]) && $goes[$name] !== $name && !isset($seen[$name]); $name = $goes[$name]) {
                $seen[$name] = true;
            }
            $goto->name = new Node\Identifier($name);
        }
        $this->stmts = array_values(array_intersect_key($this->stmts, $this->reachable([0], $this->successors(), [])));
        $stmts = [];
        foreach ($this->stmts as $stmt) {
            $last = end($stmts);
            if ($stmt instanceof Stmt\Label && $last instanceof Stmt\Goto_ && $last->name->name === $stmt->name->name) {
                array_pop($stmts);
            }
            $stmts[] = $stmt;
        }
        $used = [];
        foreach ($this->finder->findInstanceOf($stmts, Stmt\Goto_::class) as $goto) {
            $used[$goto->name->name] ??= 'L' . (count($used) + 1);
        }
        foreach ($this->finder->find($stmts, static fn(Node $n) => $n instanceof Stmt\Goto_ || $n instanceof Stmt\Label) as $node) {
            $node->name = new Node\Identifier($used[$node->name->name] ?? '');
        }
        $used = array_flip($used);
        $this->stmts = array_values(array_filter($stmts, static fn(Stmt $stmt) => !$stmt instanceof Stmt\Label || isset($used[$stmt->name->name])));
    }
}
