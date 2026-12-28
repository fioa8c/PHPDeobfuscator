<?php

namespace PHPDeobfuscator\Z5;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Rebuilds PHP from a program. There is no list of operations: the code of each
 * handler is specialised with the operands of the instruction, so what is left
 * is what the instruction does (`$R[$S[1]] = A . B` becomes `$r9 = $r5 . "!"`).
 * Only what belongs to the machine itself has rules here: its call stack, its
 * registers, its "no warnings" flag and its jumps. Anything else that is not
 * plain PHP throws UnsupportedProgram.
 *
 * Differences from the machine that are accepted: a read of an undefined
 * element no longer creates an empty array first, `$a[] = 1` is shown for what
 * the machine writes as `$a[count($a)] = 1`, a foreach over an object goes
 * through ArrayIterator, and where paths with and without warnings meet, the
 * first one decides on the `@`.
 */
final class Lifter
{
    /** @var list<int|Stmt> statements, and the number of an instruction where it starts */
    private array $out = [];
    /** @var array<string, Expr> variables of the handler being specialised */
    private array $locals = [];
    /** @var array<string, int> how often a local with side effects was read */
    private array $reads = [];
    /** @var list<Operand> */
    private array $operands = [];
    private string $prefix = 'r';
    private ?string $popped = null;
    private bool $stopped = false;
    private ?array $jump = null;

    // State along the path being followed.
    /** @var list<Expr\Array_> pending calls: callee, arguments and, for `new`, its target */
    private array $stack = [];
    private bool $quiet = false;
    private ?Expr $result = null;
    /**
     * Literals that registers hold: the machine keeps jump targets in registers
     * and hides jumps behind constant tests. False if not known; a register
     * that is missing here was never written, so it is null.
     * @var array<string, Expr|false>
     */
    private array $known = [];

    /** @var array<int, true> instructions visited in this pass */
    private array $done = [];
    /** @var array<int, true> */
    private array $labels = [];
    /** @var list<array{int, array, int}> places still to visit, each with its state and its label */
    private array $pending = [];
    private int $anchor = 0;
    /** @var array<int, array> state in which each instruction was first reached */
    private array $entries = [];
    /** @var array<int, array<string, true>> registers whose value depends on the way taken to an instruction */
    private array $merged = [];
    /** @var array<string, true> registers bound by reference: anything may write to them */
    private array $shared = [];
    /** @var array<string, true> registers that an array element refers to, as arguments do: calls may write to them */
    private array $elements = [];
    private const MAX_PASSES = 200;
    /** Instructions followed in all passes together. */
    private const MAX_STEPS = 100000;
    /** Register values remembered in one pass. */
    private const MAX_KNOWN = 2000000;
    private int $steps = 0;

    public function __construct(private Machine $machine, private Program $program)
    {
        foreach ($program->instructions as $instruction) {
            foreach ($instruction['operands'] as $operand) {
                if ($operand->value instanceof String_ && preg_match('/^r(\d|_)/', $operand->value->value)) {
                    $this->prefix = 'register_';
                }
            }
        }
    }

    /** @return Stmt[] */
    public function lift(): array
    {
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $this->out = $this->labels = $this->done = $this->entries = [];
            $before = [$this->merged, $this->shared, $this->elements];
            $this->pass();
            // A path that came later may have changed what an earlier one relied on.
            if ([$this->merged, $this->shared, $this->elements] === $before) {
                return (new Tidier($this->prefix))->tidy($this->out, $this->labels);
            }
        }
        throw new UnsupportedProgram('its jumps are too complex');
    }

    /** Note where the state of a new path differs from the one an instruction was read with. */
    private function join(int $at): void
    {
        [$stack, $result, $known] = $this->entries[$at];
        if ($stack != $this->stack || $result != $this->result) {
            throw new UnsupportedProgram('two paths meet inside a call');
        }
        foreach ($known + $this->known as $name => $_) {
            if (!self::same($known[$name] ?? null, $this->known[$name] ?? null)) {
                $this->merged[$at][$name] = true;
            }
        }
    }

    private static function same(Expr|false|null $a, Expr|false|null $b): bool
    {
        return $a && $b ? get_class($a) === get_class($b) && self::literal($a) === self::literal($b) : $a === $b;
    }

    private function pass(): void
    {
        $count = count($this->program->instructions);
        $this->anchor = $count;
        $this->pending = [[$this->program->start, [[], false, null, []], $count]];
        $limit = min(self::MAX_STEPS, 60 * $count + 1000);
        $kept = 0;
        while ($this->pending) {
            [$at, $state, $this->out[]] = array_pop($this->pending);
            [$this->stack, $this->quiet, $this->result, $this->known] = $state;
            while (true) {
                if (++$this->steps > $limit) {
                    throw new UnsupportedProgram('its jumps take too many steps to follow');
                }
                if ($kept > self::MAX_KNOWN) {
                    throw new UnsupportedProgram('it keeps too many values in registers');
                }
                if (isset($this->done[$at])) {
                    $this->join($at);
                    $this->labels[$at] = true;
                    $this->out[] = self::goto($at);
                    break;
                }
                if (!isset($this->program->instructions[$at])) {
                    $this->out[] = new Stmt\Return_($this->result);
                    break;
                }
                $this->done[$at] = true;
                foreach ($this->merged[$at] ?? [] as $name => $_) {
                    $this->known[$name] = false;
                }
                $this->entries[$at] = [$this->copyStack(), $this->result, $this->known];
                $kept += count($this->known);
                $this->out[] = $at;
                $size = count($this->out);
                $jump = $this->step($this->program->instructions[$at]);
                if ($jump !== null && count($this->out) === $size && $this->known === $this->entries[$at][2] && $this->result === $this->entries[$at][1]) {
                    // Only a jump. All jumps of a program can go through one, which
                    // reads the real target from registers: follow it on each path
                    // separately instead of joining them here.
                    array_pop($this->out);
                    unset($this->done[$at], $this->entries[$at], $this->merged[$at]);
                }
                $next = $this->program->instructions[$at]['next'];
                if ($jump !== null) {
                    [$cond, $then, $else] = $jump;
                    $then ??= $next;
                    $else ??= $next;
                    if ($cond !== null && $then !== $else) {
                        if ($then === $next) {
                            [$cond, $then, $else] = [$cond instanceof Expr\BooleanNot ? $cond->expr : new Expr\BooleanNot($cond), $else, $then];
                        }
                        $this->jumpIf($cond, $then);
                        $then = $else;
                    }
                    $next = $then;
                }
                if ($this->end($this->out)) {
                    break;
                }
                $at = $next;
            }
        }
    }

    private function jumpIf(Expr $cond, int $to): void
    {
        if (!isset($this->program->instructions[$to])) {
            $this->out[] = new Stmt\If_($cond, ['stmts' => [new Stmt\Return_($this->result)]]);
            return;
        }
        // A label of its own, as $to may be read more than once: see pass().
        $anchor = ++$this->anchor;
        $this->labels[$anchor] = true;
        $this->out[] = new Stmt\If_($cond, ['stmts' => [self::goto($anchor)]]);
        $this->pending[] = [$to, [$this->copyStack(), $this->quiet, $this->result, $this->known], $anchor];
    }

    private static function goto(int $at): Stmt\Goto_
    {
        return new Stmt\Goto_('L' . $at);
    }

    private function end(array $out): bool
    {
        $last = end($out);
        return $last instanceof Stmt\Throw_ || ($last instanceof Stmt\Expression && $last->expr instanceof Expr\Exit_);
    }

    /** @return ?array{?Expr, ?int, ?int} condition, target if true, target if false; null targets mean "next" */
    private function step(array $instruction): ?array
    {
        $this->operands = $instruction['operands'];
        $this->locals = $this->reads = [];
        $this->popped = $this->jump = null;
        $this->stopped = false;
        $handler = $this->machine->handlers[$instruction['op']] ?? []; // no case: the machine does nothing
        if (!$this->stepForeach($handler)) {
            $this->run($handler);
        }
        foreach (array_keys($this->locals) as $name) {
            $this->drop($name);
        }
        return $this->jump;
    }

    /** @param Stmt[] $stmts */
    private function run(array $stmts): void
    {
        foreach ($stmts as $stmt) {
            if ($this->stopped) {
                return;
            }
            switch (true) {
                case $stmt instanceof Stmt\Nop:
                    break;
                case $stmt instanceof Stmt\Break_:
                    $this->stopped = true;
                    break;
                case $stmt instanceof Stmt\Expression:
                    $this->runExpression($stmt->expr);
                    break;
                case $stmt instanceof Stmt\Echo_:
                    $this->emit(new Stmt\Echo_(array_map(fn(Expr $e) => $this->value($e), $stmt->exprs)));
                    break;
                case $stmt instanceof Stmt\Throw_:
                    $this->emit(new Stmt\Throw_($this->value($stmt->expr)));
                    break;
                case $stmt instanceof Stmt\If_:
                    $this->runIf($stmt);
                    break;
                case $stmt instanceof Stmt\Unset_:
                    foreach ($stmt->vars as $var) {
                        if ($var instanceof Expr\Variable && is_string($var->name)) {
                            $this->drop($var->name);
                            continue;
                        }
                        $var = $this->value($var);
                        $this->emit(new Stmt\Unset_([$var]));
                        if ($this->isRegister($var)) {
                            $this->known[$var->name] = false;
                        }
                    }
                    break;
                case $stmt instanceof Stmt\Switch_:
                    $this->runCountSwitch($stmt);
                    break;
                case $stmt instanceof Stmt\While_ && $stmt->cond instanceof Expr\Instanceof_:
                    break; // unwraps an IteratorAggregate before a foreach
                default:
                    throw new UnsupportedProgram('an operation uses ' . $stmt->getType());
            }
        }
    }

    private function runExpression(Expr $expr): void
    {
        if (($expr instanceof Expr\PostInc || $expr instanceof Expr\PostDec) && $expr->var instanceof Expr\Variable
            && isset($this->machine->counters[$expr->var->name])) {
            return;
        }
        if (!$expr instanceof Expr\Assign && !$expr instanceof Expr\AssignRef) {
            $this->emit(new Stmt\Expression($this->value($expr)));
            return;
        }
        $to = $expr->var;
        if ($to instanceof Expr\Variable && is_string($to->name)) {
            $this->assignLocal($to->name, $expr->expr);
            return;
        }
        if ($to instanceof Expr\ArrayDimFetch && $this->machine->stack !== null) {
            for ($base = $to, $depth = 0; $base instanceof Expr\ArrayDimFetch; $base = $base->var) {
                $depth++;
            }
            if ($base instanceof Expr\Variable && $base->name === $this->machine->stack) {
                $value = $this->value($expr->expr);
                if ($depth === 1 && $to->dim === null && $value instanceof Expr\Array_) {
                    $this->stack[] = $value;
                    if (count($this->stack) > 200) {
                        throw new UnsupportedProgram('its calls are nested too deeply');
                    }
                } elseif ($depth === 3 && $to->dim === null && $this->stack) {
                    end($this->stack)->items[1]->value->items[] = new Expr\ArrayItem($value);
                } else {
                    throw new UnsupportedProgram('an operation changes the call stack in an unknown way');
                }
                return;
            }
        }
        $value = $this->value($expr->expr);
        $to = $this->value($to);
        if ($expr instanceof Expr\AssignRef) {
            if ($this->isRegister($to)) {
                // `return 1;` can be `$result = 1; $position = $end;` through the names of the machine's variables.
                $role = $value instanceof Expr\Variable && is_string($value->name) ? $this->role($value->name) : null;
                $this->known["bound {$to->name}"] = $role === null ? false : new String_($role);
                if ($role !== null) {
                    return;
                }
            }
            if ($value instanceof Expr\ArrayDimFetch && $value->var instanceof Expr\Variable && $value->var->name === 'GLOBALS'
                && $value->dim instanceof String_ && self::isName($value->dim->value)) {
                $value = new Expr\Variable($value->dim->value);
                $this->emit(new Stmt\Global_([$value]));
            }
            $this->emit(new Stmt\Expression(new Expr\AssignRef($to, $value)));
            foreach ([$to, $value] as $side) {
                if ($this->isRegister($side)) {
                    if ($to instanceof Expr\Variable) {
                        $this->shared[$side->name] = true;
                    } else {
                        $this->elements[$side->name] = true;
                    }
                    $this->known[$side->name] = false;
                }
            }
            return;
        }
        switch ($this->boundRole($to)) {
            case 'result':
                $this->result = $value;
                if (!self::isLiteral($value)) {
                    // Take the value now: the function returns later.
                    $this->result = $this->register('result');
                    $this->emit(new Stmt\Expression(new Expr\Assign($this->result, $value)));
                }
                return;
            case 'position':
                $this->jump = $this->target($value);
                return;
            case 'quiet':
                $this->quiet = self::truth($this->literalOf($value) ?? throw new UnsupportedProgram('the warnings flag is not constant'));
                return;
        }
        if ($value instanceof Expr\Array_ && count($value->items) === 6 && $to instanceof Expr\Variable) {
            // The state of a foreach: subject, keys, -, position, where to go at the end, kind.
            $exit = $expr->expr instanceof Expr\Array_ ? $this->value($expr->expr->items[4]->value) : null;
            if ($exit instanceof Operand) {
                // Kept with the known values, as the loop may be entered in several ways.
                $this->known["foreach {$to->name}"] = $exit->value ?? new String_($exit->payload);
            }
            $value =new Expr\New_(new Name('ArrayIterator'), [new Arg($value->items[0]->value)]);
        }
        $this->emit(new Stmt\Expression($this->assignment($to, $value)));
    }

    /** What a variable is to the machine, by name. */
    private function role(string $name): ?string
    {
        foreach (['result', 'position', 'end', 'quiet'] as $role) {
            if ($name === $this->machine->$role) {
                return $role;
            }
        }
        return null;
    }

    /** What the variable that a register is bound to is to the machine. */
    private function boundRole(Expr $expr): ?string
    {
        $role = $this->isRegister($expr) ? $this->known["bound {$expr->name}"] ?? false : false;
        return $role instanceof String_ ? $role->value : null;
    }

    /** `$to = $value`, remembering what registers hold. */
    private function assignment(Expr $to, Expr $value): Expr\Assign
    {
        for ($literal = $value; $literal instanceof Expr\Assign;) {
            $literal = $literal->expr;
        }
        $literal = $this->literalOf($literal);
        for ($base = $to; $base instanceof Expr\ArrayDimFetch;) {
            $base = $base->var;
        }
        if ($this->isRegister($base)) {
            $this->known[$base->name] = $base === $to && $literal !== null && !isset($this->shared[$base->name]) ? $literal : false;
        }
        return new Expr\Assign($to, $value);
    }

    /** The literal an expression is, or that the register it names holds. */
    private function literalOf(Expr $expr): ?Expr
    {
        if ($this->isRegister($expr) && !isset($this->shared[$expr->name])) {
            return array_key_exists($expr->name, $this->known) ? ($this->known[$expr->name] ?: null) : self::null();
        }
        return self::isLiteral($expr) ? $expr : null;
    }

    private function isRegister(Expr $expr): bool
    {
        return $expr instanceof Expr\Variable && is_string($expr->name) && Tidier::isRegister($expr->name, $this->prefix);
    }

    private function assignLocal(string $name, Expr $expr): void
    {
        $machine = $this->machine;
        if ($name === $machine->position) {
            $this->jump = $this->target($this->value($expr));
            return;
        }
        if ($expr instanceof Expr\FuncCall && $this->calls($expr, 'array_pop') && ($expr->args[0]->value->name ?? null) === $machine->stack) {
            if (!$this->stack) {
                throw new UnsupportedProgram('a call has no callee');
            }
            $this->drop($name);
            $this->locals[$name] = array_pop($this->stack);
            $this->popped = $name;
            return;
        }
        $value = $this->value($expr);
        if ($name === $machine->result) {
            $this->result = $value;
        } elseif ($name === $machine->quiet) {
            $this->quiet = self::truth($value) ?? throw new UnsupportedProgram('the warnings flag is not constant');
        } elseif ($name === $machine->registers || $name === $machine->stack || $name === $machine->operands || $name === $machine->end) {
            throw new UnsupportedProgram('an operation replaces a part of the machine');
        } else {
            $this->drop($name);
            $this->locals[$name] = $value;
        }
    }

    /** Forget a local; a call whose result nobody read still has to happen. */
    private function drop(string $name): void
    {
        $value = $this->locals[$name] ?? null;
        $reads = $this->reads[$name] ?? 0;
        unset($this->locals[$name], $this->reads[$name]);
        if ($name === $this->popped) {
            $this->popped = null; // a pending call is read in parts
            return;
        }
        if ($value instanceof Expr\New_ && $value->class instanceof Name && $value->class->toLowerString() === 'reflectionclass') {
            return; // how the machine makes objects: see methodCall()
        }
        if ($value !== null && $reads !== 1 && Tidier::hasCall($value)) {
            if ($reads > 1) {
                throw new UnsupportedProgram('the result of a call is used twice');
            }
            $this->emit(new Stmt\Expression($value));
        }
    }

    private function runIf(Stmt\If_ $if): void
    {
        $branches = [[$if->cond, $if->stmts]];
        foreach ($if->elseifs as $elseif) {
            $branches[] = [$elseif->cond, $elseif->stmts];
        }
        $branches[] = [null, $if->else->stmts ?? []];
        foreach ($branches as $i => [$test, $stmts]) {
            $cond = $test === null ? null : $this->value($test);
            $truth = $cond === null ? true : self::truth($cond);
            if ($truth === false) {
                continue;
            }
            if ($truth === true) {
                $this->run($stmts);
                return;
            }
            if ($this->runKnownIf($cond, $stmts, $branches[$i + 1][1])) {
                return;
            }
            $rest = $if->elseifs || $i > 0 ? null : ($if->else->stmts ?? []);
            if ($rest === null) {
                throw new UnsupportedProgram('an operation has several unknown conditions');
            }
            $this->emit(new Stmt\If_($cond, [
                'stmts' => $this->branch($stmts),
                'else' => $rest ? new Stmt\Else_($this->branch($rest)) : null,
            ]));
            return;
        }
    }

    /** Conditions with a shorter equivalent in the original program. */
    private function runKnownIf(Expr $cond, array $then, array $else): bool
    {
        $finder = new NodeFinder();
        if ($finder->findFirst([$cond], static fn(Node $n) => $n instanceof Expr\Instanceof_ && $n->class instanceof Name && $n->class->toLowerString() === 'arrayaccess')
            && count($then) === 1 && !$else) {
            return true; // turns an undefined variable into an array before reading from it
        }
        if ($cond instanceof Expr\Instanceof_ && $else) {
            $this->run($else); // foreach: both kinds become an iterator
            return true;
        }
        $test = $cond instanceof Expr\FuncCall && $cond->name instanceof Name ? $cond->name->toLowerString() : '';
        $assign = ($then[0] ?? null) instanceof Stmt\Expression && $then[0]->expr instanceof Expr\Assign ? $then[0]->expr : null;
        if ($test === 'defined' && $assign !== null && $assign->expr instanceof Expr\FuncCall && $this->calls($assign->expr, 'constant')) {
            // `if (defined($x)) $R = constant($x); elseif ... else $R = $x;` reads a constant.
            $name = ($cond->args[0] ?? null)?->value;
            if ($name instanceof String_ && self::isClassName($name->value)) {
                $this->emit(new Stmt\Expression($this->assignment($this->value($assign->var), new Expr\ConstFetch(new Name($name->value)))));
                return true;
            }
        }
        if ($test === 'is_null' && $else) {
            $this->run($else); // isset() and empty() need no test for null
            return true;
        }
        if ($cond instanceof Expr\BooleanNot && $cond->expr instanceof Expr\Isset_ && $cond->expr->vars[0] instanceof Expr\ArrayDimFetch
            && $cond->expr->vars[0]->var instanceof Expr\Variable && $cond->expr->vars[0]->var->name === 'GLOBALS') {
            return true; // `global $x` defines it
        }
        if ($cond instanceof Expr\BinaryOp\Identical && $cond->left instanceof Expr\Variable && self::isNull($cond->right)
            && count($else) === 1 && $else[0] instanceof Stmt\Expression && $else[0]->expr instanceof Expr\AssignRef
            && count($then) === 1 && $then[0] instanceof Stmt\Expression && $then[0]->expr instanceof Expr\Assign) {
            // The default value of a parameter.
            $default = $this->value($then[0]->expr->expr);
            if (!self::isNull($default)) {
                $this->emit(new Stmt\If_($cond, ['stmts' => [new Stmt\Expression(new Expr\Assign($cond->left, $default))]]));
            }
            $this->run($else);
            return true;
        }
        return false;
    }

    /** @return Stmt[] */
    private function branch(array $stmts): array
    {
        [$out, $locals, $stack, $jump, $known] = [$this->out, $this->locals, count($this->stack), $this->jump, $this->known];
        $this->out = [];
        $this->run($stmts);
        [$branch, $this->out, $this->locals] = [$this->out, $out, $locals];
        if (count($this->stack) !== $stack || $this->jump !== $jump) {
            throw new UnsupportedProgram('an operation calls or jumps under a condition');
        }
        foreach ($known + $this->known as $name => $_) {
            if (!self::same($known[$name] ?? null, $this->known[$name] ?? null)) {
                $this->known[$name] = false;
            }
        }
        $this->stopped = false;
        return $branch;
    }

    /** `switch (count($args)) { case 0: $x = f(); case 1: $x = f($args[0]); }` is a call. */
    private function runCountSwitch(Stmt\Switch_ $switch): void
    {
        $count = $switch->cond;
        $stmt = $switch->cases[0]->stmts[0] ?? null;
        if ($count instanceof Expr\FuncCall && $this->calls($count, 'count') && $stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Assign
            && $stmt->expr->var instanceof Expr\Variable && is_string($stmt->expr->var->name) && $stmt->expr->expr instanceof Expr\FuncCall) {
            $callee = $stmt->expr->expr->name;
            $callee = $callee instanceof Name ? new String_($callee->toString()) : $this->value($callee);
            $this->locals[$stmt->expr->var->name] = self::call($callee, $this->value($count->args[0]->value));
            return;
        }
        throw new UnsupportedProgram('an operation uses an unknown switch');
    }

    /** One step of a foreach: recognised by the position it keeps in `$state[3]++`. */
    private function stepForeach(array $handler): bool
    {
        $moves = (new NodeFinder())->findFirst($handler, static fn(Node $n) => $n instanceof Expr\PostInc
            && $n->var instanceof Expr\ArrayDimFetch && $n->var->dim instanceof LNumber && $n->var->dim->value === 3);
        if ($moves === null) {
            return false;
        }
        [$withKey, $state, $value, $key] = array_map(fn(int $n) => $this->operand($n), [1, 2, 3, 4]);
        $iterator = $this->register($state->payload);
        $method = static fn(string $name) => new Expr\MethodCall($iterator, new Identifier($name));
        $exit = $this->known["foreach {$iterator->name}"] ?? null;
        $target = $exit ? $this->number($exit instanceof String_ ? $this->register($exit->value) : $exit) : null;
        if ($target === null) {
            throw new UnsupportedProgram('the end of a foreach is not known');
        }
        $this->jumpIf(new Expr\BooleanNot($method('valid')), $target - 1);
        $this->emit(new Stmt\Expression($this->assignment($this->register($value->payload), $method('current'))));
        if (self::truth($this->constant($withKey)) !== false) {
            $this->emit(new Stmt\Expression($this->assignment($this->register($key->payload), $method('key'))));
        }
        $this->emit(new Stmt\Expression($method('next')));
        return true;
    }

    /** @return ?array{?Expr, ?int, ?int} */
    private function target(Expr $to): ?array
    {
        $less = 0;
        if ($to instanceof Expr\BinaryOp\Minus && $to->left instanceof Expr\Ternary && $to->right instanceof LNumber) {
            $less = $to->right->value;
            $to = $to->left;
        }
        if ($to instanceof Expr\Ternary && $to->if !== null) {
            $cond = $to->cond;
            for ($not = false; $cond instanceof Expr\BooleanNot || $cond instanceof Expr\Cast\Bool_; $cond = $cond->expr) {
                $not = $not !== $cond instanceof Expr\BooleanNot;
            }
            $literal = $this->literalOf($cond);
            if ($literal !== null) {
                return [null, $this->place(self::truth($literal) !== $not ? $to->if : $to->else, $less), null];
            }
            return [$not ? new Expr\BooleanNot($cond) : $cond, $this->place($to->if, $less), $this->place($to->else, $less)];
        }
        return [null, $this->place($to, 0), null];
    }

    /** The instruction an expression points to; null for the next one. */
    private function place(Expr $to, int $less): ?int
    {
        if ($to instanceof Expr\Variable && $to->name === $this->machine->position) {
            return null;
        }
        if (($to instanceof Expr\Variable && $to->name === $this->machine->end) || $this->boundRole($to) === 'end') {
            return count($this->program->instructions);
        }
        if ($to instanceof Expr\BinaryOp\Minus && $to->right instanceof LNumber) {
            $less += $to->right->value;
            $to = $to->left;
        }
        $number = $this->number($to);
        if ($number === null || $number - $less < 0) {
            throw new UnsupportedProgram('a jump goes to an unknown place');
        }
        return $number - $less;
    }

    private function number(Expr $expr): ?int
    {
        $literal = $this->literalOf($expr);
        return $literal instanceof LNumber ? $literal->value : null;
    }

    /** Specialise an expression of a handler. */
    private function value(Expr $expr): Expr
    {
        switch (true) {
            case $expr instanceof Expr\Variable:
                return $this->variable($expr);
            case $expr instanceof Expr\ArrayDimFetch:
                return $this->element($expr);
            case $expr instanceof Expr\Ternary:
                return $this->ternary($expr);
            case $expr instanceof Expr\FuncCall:
                return $this->functionCall($expr);
            case $expr instanceof Expr\MethodCall:
                return $this->methodCall($expr);
            case $expr instanceof Expr\Isset_:
                return $this->isset($expr);
            case $expr instanceof Expr\Assign:
                $value = $this->value($expr->expr);
                return $this->assignment($this->value($expr->var), $value);
            case $expr instanceof Expr\PropertyFetch:
                $name = $expr->name instanceof Expr ? $this->value($expr->name) : $expr->name;
                return new Expr\PropertyFetch($this->value($expr->var), $name instanceof String_ && self::isName($name->value) ? new Identifier($name->value) : $name);
            case $expr instanceof Expr\Array_:
                $items = [];
                foreach ($expr->items as $item) {
                    $value = $this->value($item->value);
                    // `array('new', $S[1])` keeps the name of the target register.
                    $items[] = new Expr\ArrayItem($value instanceof Operand ? new String_($value->payload) : $value, $item->key === null ? null : $this->value($item->key));
                }
                return new Expr\Array_($items);
            case $expr instanceof Expr\New_ && $expr->class instanceof Name:
                return new Expr\New_($expr->class, array_map(fn(Arg $arg) => new Arg($this->value($arg->value)), $expr->args));
            case $expr instanceof Expr\Instanceof_ && $expr->class instanceof Name:
                return new Expr\Instanceof_($this->value($expr->expr), $expr->class);
            case $expr instanceof Expr\BinaryOp:
                return $this->binary($expr);
            case $expr instanceof Expr\BooleanNot:
                $value = $this->value($expr->expr);
                $truth = self::truth($value);
                return $truth === null ? new Expr\BooleanNot($value) : self::bool(!$truth);
            case $expr instanceof Expr\Cast\Bool_:
                $value = $this->value($expr->expr);
                $truth = self::truth($value);
                return $truth === null ? new Expr\Cast\Bool_($value) : self::bool($truth);
            case $expr instanceof Expr\Cast || $expr instanceof Expr\ErrorSuppress || $expr instanceof Expr\Empty_ || $expr instanceof Expr\Eval_
                || $expr instanceof Expr\Include_ || $expr instanceof Expr\UnaryMinus || $expr instanceof Expr\UnaryPlus
                || $expr instanceof Expr\BitwiseNot || $expr instanceof Expr\Clone_ || $expr instanceof Expr\Print_:
                $copy = clone $expr;
                $copy->expr = $this->value($expr->expr);
                return $copy;
            case $expr instanceof Expr\Exit_:
                return new Expr\Exit_($expr->expr === null ? null : $this->value($expr->expr), $expr->getAttributes());
            case $expr instanceof Scalar\Encapsed:
                break;
            case $expr instanceof Scalar || $expr instanceof Expr\ConstFetch:
                return clone $expr;
        }
        throw new UnsupportedProgram('an operation uses ' . $expr->getType());
    }

    private function variable(Expr\Variable $var): Expr
    {
        $machine = $this->machine;
        if (!is_string($var->name)) {
            $name = $this->value($var->name);
            return new Expr\Variable($name instanceof String_ && self::isName($name->value) ? $name->value : $name);
        }
        if (isset($this->locals[$var->name])) {
            $this->reads[$var->name] = ($this->reads[$var->name] ?? 0) + 1;
            $value = $this->locals[$var->name];
            return $value instanceof Operand ? $value : clone $value;
        }
        if ($var->name === $machine->quiet) {
            return self::bool($this->quiet);
        }
        if ($var->name === 'this' || $var->name === 'GLOBALS') {
            return new Expr\Variable($var->name);
        }
        if ($var->name === $machine->position || $var->name === $machine->end) {
            return new Expr\Variable($var->name, ['z5' => true]); // see emit()
        }
        if (isset($machine->texts[$var->name])) {
            return new String_($machine->texts[$var->name]);
        }
        throw new UnsupportedProgram('an operation uses an unknown variable');
    }

    private function element(Expr\ArrayDimFetch $fetch): Expr
    {
        $machine = $this->machine;
        $dim = $fetch->dim === null ? null : $this->value($fetch->dim);
        $base = $fetch->var instanceof Expr\Variable && is_string($fetch->var->name) && !isset($this->locals[$fetch->var->name]) ? $fetch->var->name : null;
        if ($base !== null) {
            if ($base === $machine->operands) {
                return $dim instanceof LNumber ? $this->operand($dim->value) : throw new UnsupportedProgram('an operand number is not constant');
            }
            if ($base === $machine->registers) {
                $name = $dim instanceof Operand ? $dim->payload : self::literal($dim);
                return is_string($name) || is_int($name) ? $this->register((string) $name) : throw new UnsupportedProgram('a register name is not constant');
            }
            if (isset($machine->tables[$base])) {
                $entry = $dim === null ? null : $machine->tables[$base][self::literal($dim) ?? ''] ?? null;
                return $entry === null ? throw new UnsupportedProgram('a name is missing from the table') : new String_($entry);
            }
        }
        $var = $this->value($fetch->var);
        if ($var instanceof Operand) {
            return $dim instanceof LNumber && $dim->value === 1 ? new String_($var->payload) : throw new UnsupportedProgram('an operand is read in an unknown way');
        }
        if ($var instanceof Expr\Array_ && $dim instanceof LNumber) {
            return $var->items[$dim->value]->value ?? self::null();
        }
        if ($dim instanceof Expr\Ternary && $dim->cond instanceof Expr\FuncCall && $dim->cond->name instanceof Name && $dim->cond->name->toLowerString() === 'is_string') {
            $dim = null; // the length of the variable: `$x[] = ...`
        }
        return new Expr\ArrayDimFetch($var, $dim instanceof Operand ? $this->constant($dim) : $dim);
    }

    private function operand(int $number): Operand
    {
        return $this->operands[$number - 1] ?? new Operand(true);
    }

    /** What an operand stands for when the program reads it. */
    private function constant(Operand $operand): Expr
    {
        if ($operand->empty) {
            return new String_('');
        }
        return $operand->value === null ? $this->register($operand->payload) : clone $operand->value;
    }

    private function register(string $name): Expr\Variable
    {
        // A number, or anything else after an underscore: see Tidier::isRegister().
        $name = ctype_digit($name) ? $name : '_' . (preg_match('/^\w+$/D', $name) ? $name : 'x' . bin2hex($name));
        return new Expr\Variable($this->prefix . $name);
    }

    private function ternary(Expr\Ternary $ternary): Expr
    {
        $test = $ternary->cond;
        if ($test instanceof Expr\BinaryOp\Identical && $test->right instanceof String_ && $test->right->value === ''
            && ($test->left instanceof Expr\ArrayDimFetch || $test->left instanceof Expr\Variable)) {
            $operand = $this->value($test->left);
            if ($operand instanceof Operand) {
                return $this->constant($operand); // the code that decodes an operand
            }
        }
        $cond = $this->value($test);
        $truth = self::truth($cond);
        if ($truth !== null) {
            return $truth ? ($ternary->if === null ? $cond : $this->value($ternary->if)) : $this->value($ternary->else);
        }
        $if = $ternary->if === null ? null : $this->value($ternary->if);
        $else = $this->value($ternary->else);
        if ($cond instanceof Expr\Isset_ && count($cond->vars) === 1 && $if !== null) {
            if (self::isNull($else) && $if instanceof Expr\ArrayDimFetch && $if->var instanceof Expr\Variable && $if->var->name === 'GLOBALS') {
                return $if;
            }
            if (self::truth($else) === false && $if instanceof Expr\BinaryOp\NotIdentical && self::isNull($if->left)) {
                return $cond;
            }
        }
        return new Expr\Ternary($cond, $if, $else);
    }

    private function isset(Expr\Isset_ $isset): Expr
    {
        $vars = [];
        foreach ($isset->vars as $var) {
            $value = $this->value($var);
            if (self::isNull($value)) {
                return self::bool(false);
            }
            if ($value instanceof Expr\Variable || $value instanceof Expr\ArrayDimFetch || $value instanceof Expr\PropertyFetch) {
                $vars[] = $value;
            }
        }
        return $vars ? new Expr\Isset_($vars) : self::bool(true);
    }

    private function binary(Expr\BinaryOp $op): Expr
    {
        $left = $this->value($op->left);
        if ($op instanceof Expr\BinaryOp\BooleanAnd || $op instanceof Expr\BinaryOp\BooleanOr) {
            $truth = self::truth($left);
            if ($truth !== null && $truth === $op instanceof Expr\BinaryOp\BooleanOr) {
                return self::bool($truth);
            }
        }
        $right = $this->value($op->right);
        if ($left instanceof Operand) {
            // The bytes of an operand: nothing, or a name such as the `e` of an eval.
            $known = $right instanceof String_ && ($right->value === '' || $left->empty || $left->value === null);
            if ($known && ($op instanceof Expr\BinaryOp\Identical || $op instanceof Expr\BinaryOp\NotIdentical)) {
                $same = $left->empty || $right->value === '' ? $left->empty === ($right->value === '') : $left->payload === $right->value;
                return self::bool($same === $op instanceof Expr\BinaryOp\Identical);
            }
            throw new UnsupportedProgram('an operand is compared in an unknown way');
        }
        $known = self::isLiteral($left) && self::isLiteral($right);
        if ($known) {
            [$a, $b] = [self::literal($left), self::literal($right)];
            $result = match (true) {
                $op instanceof Expr\BinaryOp\Identical => $a === $b,
                $op instanceof Expr\BinaryOp\NotIdentical => $a !== $b,
                $op instanceof Expr\BinaryOp\Equal && !is_string($a) && !is_string($b) => $a == $b,
                $op instanceof Expr\BinaryOp\NotEqual && !is_string($a) && !is_string($b) => $a != $b,
                $op instanceof Expr\BinaryOp\Greater && is_int($a) && is_int($b) => $a > $b,
                default => null,
            };
            if ($result !== null) {
                return self::bool($result);
            }
            if ($op instanceof Expr\BinaryOp\Minus && is_int($a) && is_int($b) && is_int($a - $b) && $a >= $b) {
                return new LNumber($a - $b);
            }
            if ($op instanceof Expr\BinaryOp\Concat && is_string($a) && is_string($b)) {
                return new String_($a . $b);
            }
        }
        $copy = clone $op;
        [$copy->left, $copy->right] = [$left, $right];
        return $copy;
    }

    /** Whether a call in a handler, by name or through the table, is to this function. */
    private function calls(Expr\FuncCall $call, string $name): bool
    {
        $callee = $call->name instanceof Name ? $call->name->toString() : null;
        if ($callee === null && $call->name instanceof Expr\ArrayDimFetch && $call->name->var instanceof Expr\Variable
            && is_string($call->name->var->name) && $call->name->dim instanceof LNumber) {
            $callee = $this->machine->tables[$call->name->var->name][$call->name->dim->value] ?? '';
        }
        return strtolower((string) $callee) === $name;
    }

    private function functionCall(Expr\FuncCall $call): Expr
    {
        if ($this->calls($call, 'count') && ($call->args[0]->value->name ?? null) === $this->machine->operands) {
            return new LNumber(count($this->operands) + 1); // element 0 is unused
        }
        $callee = $call->name instanceof Name ? new String_($call->name->toString()) : $this->value($call->name);
        $args = [];
        foreach ($call->args as $arg) {
            $value = $arg instanceof Arg ? $this->value($arg->value) : throw new UnsupportedProgram('an operation passes unknown arguments');
            $args[] = new Expr\ArrayItem($value instanceof Operand ? new String_($value->payload) : $value);
        }
        $name = $callee instanceof String_ ? strtolower($callee->value) : '';
        if ($name === 'call_user_func_array' && count($args) === 2) {
            return self::call($args[0]->value, $args[1]->value);
        }
        if ($name === 'substr' || $name === 'strpos') {
            // The machine takes the name of an operation from an operand.
            $values = array_map(static fn($item) => self::isLiteral($item->value) ? self::literal($item->value) : null, $args);
            if (is_string($values[0]) && ($name === 'substr' ? is_int($values[1] ?? null) : is_string($values[1] ?? null)) && count($values) === 2) {
                $result = $name($values[0], $values[1]);
                return match (true) {
                    is_int($result) => new LNumber($result),
                    is_string($result) => new String_($result),
                    default => self::bool(false),
                };
            }
        }
        return self::call($callee, new Expr\Array_($args));
    }

    private function methodCall(Expr\MethodCall $call): Expr
    {
        $name = $call->name instanceof Expr ? $this->value($call->name) : $call->name;
        $name = $name instanceof String_ && self::isName($name->value) ? new Identifier($name->value) : $name;
        $var = $this->value($call->var);
        $args = array_map(fn(Arg $arg) => $this->value($arg->value), $call->args);
        if ($var instanceof Expr\New_ && $var->class instanceof Name && $var->class->toLowerString() === 'reflectionclass' && $name instanceof Identifier) {
            // The machine builds every object through reflection.
            $class = $var->args[0]->value;
            switch ($name->toLowerString()) {
                case 'hasmethod':
                    return self::bool(true);
                case 'newinstance':
                case 'newinstanceargs':
                    return new Expr\New_($class instanceof String_ && self::isClassName($class->value) ? new Name($class->value) : $class, self::arguments($args[0] ?? new Expr\Array_([])));
            }
        }
        return new Expr\MethodCall($var, $name, array_map(static fn(Expr $arg) => new Arg($arg), $args));
    }

    /** The call that call_user_func_array($callee, $args) makes. */
    public static function call(Expr $callee, Expr $args): Expr
    {
        $args = self::arguments($args);
        if ($callee instanceof Expr\Array_ && count($callee->items) === 2 && $callee->items[1]->value instanceof String_) {
            [$object, $method] = [$callee->items[0]->value, $callee->items[1]->value->value];
            if (stripos($method, 'parent::') === 0) {
                [$object, $method] = [new String_('parent'), substr($method, 8)];
            }
            if (self::isName($method)) {
                if ($object instanceof String_ && self::isClassName($object->value)) {
                    return new Expr\StaticCall(new Name($object->value), new Identifier($method), $args);
                }
                if ($object instanceof Scalar\MagicConst\Class_) {
                    return new Expr\StaticCall(new Name('self'), new Identifier($method), $args);
                }
                if (!$object instanceof Scalar) {
                    return new Expr\MethodCall($object, new Identifier($method), $args);
                }
            }
        }
        if ($callee instanceof String_) {
            [$class, $method] = explode('::', $callee->value, 2) + [1 => ''];
            if (self::isClassName($class) && self::isName($method)) {
                return new Expr\StaticCall(new Name($class), new Identifier($method), $args);
            }
            if (self::isClassName($callee->value)) {
                return new Expr\FuncCall(new Name($callee->value), $args);
            }
        }
        return new Expr\FuncCall($callee, $args);
    }

    /** @return Arg[] */
    private static function arguments(Expr $args): array
    {
        if ($args instanceof Expr\Array_) {
            return array_map(static fn($item) => new Arg($item->value), $args->items);
        }
        return [new Arg($args, false, true)];
    }

    private function emit(Stmt $stmt): void
    {
        $bad = (new NodeFinder())->findFirst([$stmt], fn(Node $n) => $n instanceof Operand
            || $n->getAttribute('z5') !== null || ($n instanceof Expr\Variable && $this->boundRole($n) !== null));
        if ($bad !== null) {
            throw new UnsupportedProgram('an operation keeps a part of the machine');
        }
        $this->out[] = $stmt;
        if ($this->elements && (new NodeFinder())->findFirst([$stmt], static fn(Node $n) => $n instanceof Expr\CallLike || $n instanceof Expr\Eval_
            || $n instanceof Expr\Include_ || ($n instanceof Expr\Assign && !$n->var instanceof Expr\Variable)) !== null) {
            foreach ($this->elements as $name => $_) {
                $this->known[$name] = false;
            }
        }
    }

    /** @return list<Expr\Array_> */
    private function copyStack(): array
    {
        $copy = [];
        foreach ($this->stack as $call) {
            $call = clone $call;
            $call->items = array_map(static fn($item) => clone $item, $call->items);
            $call->items[1]->value = clone $call->items[1]->value;
            $copy[] = $call;
        }
        return $copy;
    }

    private static function isName(string $name): bool
    {
        return preg_match('/^[A-Za-z_\x80-\xff][\w\x80-\xff]*$/D', $name) === 1;
    }

    private static function isClassName(string $name): bool
    {
        return preg_match('/^\\\\?[A-Za-z_\x80-\xff][\w\x80-\xff]*(\\\\[A-Za-z_\x80-\xff][\w\x80-\xff]*)*$/D', $name) === 1;
    }

    private static function bool(bool $value): Expr\ConstFetch
    {
        return new Expr\ConstFetch(new Name($value ? 'true' : 'false'));
    }

    private static function null(): Expr\ConstFetch
    {
        return new Expr\ConstFetch(new Name('null'));
    }

    private static function isNull(Expr $expr): bool
    {
        return $expr instanceof Expr\ConstFetch && $expr->name->toLowerString() === 'null';
    }

    private static function isLiteral(?Expr $expr): bool
    {
        return $expr instanceof String_ || $expr instanceof LNumber || $expr instanceof Scalar\DNumber
            || ($expr instanceof Expr\ConstFetch && in_array($expr->name->toLowerString(), ['true', 'false', 'null'], true));
    }

    /** The value of a literal; null also for anything else. */
    private static function literal(?Expr $expr): string|int|float|bool|null
    {
        if ($expr instanceof Expr\ConstFetch) {
            return ['true' => true, 'false' => false][$expr->name->toLowerString()] ?? null;
        }
        return self::isLiteral($expr) ? $expr->value : null;
    }

    private static function truth(Expr $expr): ?bool
    {
        return self::isLiteral($expr) ? (bool) self::literal($expr) : null;
    }
}
