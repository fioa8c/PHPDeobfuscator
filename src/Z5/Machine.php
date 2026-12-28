<?php

namespace PHPDeobfuscator\Z5;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Finds the parts of a z5encrypt virtual machine in a function. Variable names,
 * operation numbers and type bytes differ in every file, so each part is found
 * by the role it plays in the code.
 */
final class Machine
{
    private const MIN_CASES = 10;

    /** @var array<int, Stmt[]> operation number to the code of its handler */
    public array $handlers = [];
    /** @var array<string, array<int|string, ?string>> variables that hold a table of names */
    public array $tables = [];
    /** @var array<string, string> variables that hold one known text */
    public array $texts = [];
    /** @var array<string, string> first byte of a constant to its type, see Program */
    public array $tags = [];
    /** Name of the function that returns the pool of constants. */
    public ?string $poolFunction = null;
    public ?Program $program = null;
    /** Variable that holds the bytecode; a program that writes to it replaces itself. */
    public ?string $code = null;

    // Variable names by role.
    public string $operands = '';
    public string $position = '';
    public ?string $end = null;
    public ?string $result = null;
    public ?string $quiet = null;
    public ?string $registers = null;
    public ?string $stack = null;
    /** @var array<string, true> counters that only mirror the size of the stack */
    public array $counters = [];

    private function __construct(private \PhpParser\Parser $parser, private NodeFinder $finder)
    {
    }

    /**
     * @param array<string, string> $pools text returned by each function that only returns one
     * @return ?self null if the function is not a machine
     * @throws UnsupportedProgram if it is one that cannot be read
     */
    public static function find(Stmt\Function_|Stmt\ClassMethod $function, array $pools, \PhpParser\Parser $parser): ?self
    {
        $machine = new self($parser, new NodeFinder());
        $loop = $machine->findLoop($function);
        if ($loop === null) {
            return null;
        }
        $machine->findValues($function);
        $machine->findRoles($function, $loop);
        $machine->findTags($function);
        foreach ($machine->tables as $table) {
            foreach ($table as $name) {
                if ($name !== null && isset($pools[strtolower($name)])) {
                    $machine->poolFunction = strtolower($name);
                }
            }
        }
        $machine->program = $machine->findProgram($function, $pools[$machine->poolFunction ?? ''] ?? '');
        return $machine;
    }

    /** The loop that dispatches `$item['z']` and moves on to `$item['a']`. */
    private function findLoop(Node $function): ?Stmt\While_
    {
        foreach ($this->finder->findInstanceOf([$function], Stmt\While_::class) as $loop) {
            $switch = null;
            foreach ($loop->stmts as $stmt) {
                $switch = $stmt instanceof Stmt\Switch_ ? $stmt : $switch;
            }
            if ($switch === null || count($switch->cases) < self::MIN_CASES || !$switch->cond instanceof Expr\Variable) {
                continue;
            }
            $roles = [];
            foreach ($loop->stmts as $stmt) {
                $assign = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
                if ($assign instanceof Expr\Assign && $assign->var instanceof Expr\Variable && is_string($assign->var->name)
                    && $assign->expr instanceof Expr\ArrayDimFetch && $assign->expr->dim instanceof String_) {
                    $roles[$assign->expr->dim->value] = $assign->var->name;
                }
            }
            if (!isset($roles['s'], $roles['a'], $roles['z']) || $roles['z'] !== $switch->cond->name) {
                continue;
            }
            $this->operands = $roles['s'];
            $this->position = $roles['a'];
            $this->readHandlers($switch);
            return $loop;
        }
        return null;
    }

    private function readHandlers(Stmt\Switch_ $switch): void
    {
        $falling = [];
        foreach ($switch->cases as $case) {
            $last = end($case->stmts);
            $ends = $last instanceof Stmt\Break_ || $last instanceof Stmt\Return_ || $last instanceof Stmt\Throw_
                || ($last instanceof Stmt\Expression && $last->expr instanceof Expr\Exit_);
            if ($case->cond instanceof LNumber) {
                $falling[$case->cond->value] = [];
            }
            foreach ($falling as $op => $stmts) {
                $falling[$op] = array_merge($stmts, $case->stmts);
            }
            if ($ends) {
                $this->handlers += $falling;
                $falling = [];
            }
        }
        $this->handlers += $falling;
    }

    /** Variables whose text or list of texts is written in the function. */
    private function findValues(Node $function): void
    {
        foreach ($this->finder->findInstanceOf([$function], Expr\Assign::class) as $assign) {
            $name = $assign->var instanceof Expr\Variable && is_string($assign->var->name) ? $assign->var->name : null;
            if ($name === null || isset($this->tables[$name])) {
                continue;
            }
            $expr = $assign->expr;
            if ($expr instanceof Expr\Eval_ && ($code = self::text($expr->expr)) !== null) {
                try {
                    $stmts = $this->parser->parse('<?php ' . $code);
                } catch (\PhpParser\Error $e) {
                    continue;
                }
                $expr = ($stmts[0] ?? null) instanceof Stmt\Return_ ? $stmts[0]->expr : null;
            }
            if ($expr instanceof Expr\Array_ && count($expr->items) > 1) {
                $table = $this->readTable($expr);
                if ($table !== null) {
                    $this->tables[$name] = $table;
                }
            } elseif ($expr !== null && ($text = self::text($expr) ?? $this->entry($expr)) !== null) {
                $this->texts[$name] ??= $text;
            }
        }
    }

    /** @return ?array<int|string, ?string> */
    private function readTable(Expr\Array_ $array): ?array
    {
        $table = [];
        foreach ($array->items as $item) {
            if ($item === null || $item->byRef || $item->unpack) {
                return null;
            }
            $value = self::text($item->value) ?? $this->entry($item->value);
            if ($value === null && !$item->value instanceof Expr\ConstFetch) {
                return null;
            }
            if ($item->key === null) {
                $table[] = $value;
            } elseif ($item->key instanceof LNumber || $item->key instanceof String_) {
                $table[$item->key->value] = $value;
            } else {
                return null;
            }
        }
        return $table;
    }

    /** `$table[3]` of a known table. */
    private function entry(Expr $expr): ?string
    {
        return $expr instanceof Expr\ArrayDimFetch && $expr->var instanceof Expr\Variable && is_string($expr->var->name)
            && $expr->dim instanceof LNumber ? $this->tables[$expr->var->name][$expr->dim->value] ?? null : null;
    }

    private function findRoles(Node $function, Stmt\While_ $loop): void
    {
        $cond = $loop->cond;
        if ($cond instanceof Expr\BinaryOp\Smaller && $cond->left instanceof Expr\Variable && $cond->left->name === $this->position
            && $cond->right instanceof Expr\Variable && is_string($cond->right->name)) {
            $this->end = $cond->right->name;
        }
        foreach ($function->stmts ?? [] as $stmt) {
            if ($stmt instanceof Stmt\Return_ && $stmt->expr instanceof Expr\Variable && is_string($stmt->expr->name)) {
                $this->result = $stmt->expr->name;
            }
        }
        $registers = [];
        foreach ($this->handlers as $stmts) {
            foreach ($this->finder->find($stmts, static fn(Node $n) => $n instanceof Expr\Assign || $n instanceof Expr\AssignRef) as $assign) {
                $to = $assign->var;
                if (!$to instanceof Expr\ArrayDimFetch || !$to->var instanceof Expr\Variable || !is_string($to->var->name)) {
                    continue;
                }
                if ($to->dim !== null && $this->isOperand($to->dim)) {
                    $registers[$to->var->name] = ($registers[$to->var->name] ?? 0) + 1;
                } elseif ($to->dim === null && $assign->expr instanceof Expr\Array_ && count($assign->expr->items) >= 2
                    && $assign->expr->items[1]?->value instanceof Expr\Array_ && !$assign->expr->items[1]->value->items) {
                    $this->stack = $to->var->name;
                }
            }
            foreach ($this->finder->findInstanceOf($stmts, Stmt\If_::class) as $if) {
                if ($if->cond instanceof Expr\Variable && is_string($if->cond->name)
                    && $this->finder->findFirstInstanceOf($if->stmts, Expr\ErrorSuppress::class) !== null) {
                    $this->quiet = $if->cond->name;
                }
            }
            foreach ($stmts as $stmt) {
                $expr = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
                if (($expr instanceof Expr\PostInc || $expr instanceof Expr\PostDec) && $expr->var instanceof Expr\Variable && is_string($expr->var->name)) {
                    $this->counters[$expr->var->name] = true;
                }
            }
        }
        if (!$registers) {
            throw new UnsupportedProgram('the registers were not found');
        }
        arsort($registers);
        $this->registers = (string) array_key_first($registers);
    }

    /** `$S[n]` or `$S[n][1]` */
    private function isOperand(Expr $expr): bool
    {
        if ($expr instanceof Expr\ArrayDimFetch && $expr->var instanceof Expr\ArrayDimFetch) {
            $expr = $expr->var;
        }
        return $expr instanceof Expr\ArrayDimFetch && $expr->var instanceof Expr\Variable && $expr->var->name === $this->operands;
    }

    /** Read which first byte marks which type from the code that decodes a constant. */
    private function findTags(Node $function): void
    {
        $trees = [$function];
        foreach ($this->finder->findInstanceOf([$function], Expr\Eval_::class) as $eval) {
            $name = $eval->expr instanceof Expr\Variable && is_string($eval->expr->name) ? $eval->expr->name : '';
            if (isset($this->texts[$name]) && !isset($trees[$name])) {
                try {
                    $trees[$name] = new Stmt\If_(new Expr\ConstFetch(new Node\Name('true')), ['stmts' => $this->parser->parse('<?php ' . $this->texts[$name])]);
                } catch (\PhpParser\Error $e) {
                    // Not the decoder.
                }
            }
        }
        $encrypted = [];
        foreach ($this->finder->find(array_values($trees), static fn(Node $n) => $n instanceof Expr\Ternary
            || $n instanceof Stmt\If_ || $n instanceof Stmt\ElseIf_ || $n instanceof Expr\BinaryOp\BooleanOr || $n instanceof Expr\BinaryOp\LogicalOr) as $test) {
            if ($test instanceof Expr\BinaryOp) {
                // `... && $tag === "\x06" || $tag === "\t"`: the two encrypted types.
                $left = $test->left instanceof Expr\BinaryOp\BooleanAnd ? $test->left->right : $test->left;
                if (($a = self::tag($left)) !== null && ($b = self::tag($test->right)) !== null) {
                    $encrypted[$a] = $encrypted[$b] = 'code';
                }
                continue;
            }
            $tag = self::tag($test->cond);
            if ($tag === null) {
                continue;
            }
            if ($test instanceof Expr\Ternary) {
                $value = $test->if;
                if ($test->else instanceof Expr\Eval_) {
                    $this->tags[$tag] = 'text';
                    continue;
                }
            } else {
                $value = ($test->stmts[0] ?? null) instanceof Stmt\Expression && $test->stmts[0]->expr instanceof Expr\Assign ? $test->stmts[0]->expr->expr : null;
                $value = $value instanceof Expr\Array_ && count($value->items) === 2 ? $value->items[1]?->value : null;
            }
            $type = match (true) {
                $value instanceof Expr\Cast\Int_ => 'int',
                $value instanceof Expr\Cast\Double => 'float',
                $value instanceof Expr\ConstFetch && in_array($value->name->toLowerString(), ['true', 'false'], true) => $value->name->toLowerString(),
                default => null,
            };
            if ($type !== null) {
                $this->tags[$tag] = $type;
            }
        }
        $this->tags += $encrypted;
        if (!in_array('text', $this->tags, true)) {
            throw new UnsupportedProgram('the decoder of its constants was not found');
        }
    }

    /** The byte in `$x === "\x06"`. */
    private static function tag(?Expr $test): ?string
    {
        return $test instanceof Expr\BinaryOp\Identical && $test->right instanceof String_ && strlen($test->right->value) === 1
            && ord($test->right->value) < 32 ? $test->right->value : null;
    }

    private function findProgram(Node $function, string $pool): Program
    {
        foreach ($function->stmts ?? [] as $stmt) {
            $assign = $stmt instanceof Stmt\Expression ? $stmt->expr : null;
            if ($assign instanceof Expr\Assign && ($bytes = self::text($assign->expr)) !== null && strlen($bytes) > 10) {
                $program = Program::read($bytes, $pool, $this->tags, $this->parser);
                if ($program !== null) {
                    $this->code = $assign->var instanceof Expr\Variable && is_string($assign->var->name) ? $assign->var->name : null;
                    return $program;
                }
            }
        }
        throw new UnsupportedProgram('its bytecode was not found');
    }

    /** The text of a literal, possibly in pieces or compressed. */
    public static function text(?Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }
        if ($expr instanceof Expr\BinaryOp\Concat) {
            // Long literals are split at every NUL byte: do not recurse once per piece.
            $pieces = [];
            for (; $expr instanceof Expr\BinaryOp\Concat; $expr = $expr->left) {
                $pieces[] = self::text($expr->right);
            }
            $pieces[] = self::text($expr);
            return in_array(null, $pieces, true) ? null : implode('', array_reverse($pieces));
        }
        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Node\Name && count($expr->args) === 1 && $expr->args[0] instanceof Node\Arg) {
            $name = $expr->name->toLowerString();
            $data = $name === 'gzinflate' || $name === 'base64_decode' ? self::text($expr->args[0]->value) : null;
            if ($data !== null) {
                $data = $name === 'gzinflate' ? @gzinflate($data, Program::MAX_BYTES) : base64_decode($data);
                return is_string($data) ? $data : null;
            }
        }
        return null;
    }
}
