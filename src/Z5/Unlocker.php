<?php

namespace PHPDeobfuscator\Z5;

use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

/**
 * Works out the bytecode that a first program decrypts and puts in its own
 * place. Its key is a hash of the lines of its function in the original file.
 *
 * This is a small calculator, not an interpreter: only the functions in PURE
 * are computed, on values that are known; everything else is unknown.
 */
final class Unlocker
{
    private const PURE = [
        'array_slice', 'base64_decode', 'count', 'hash_hmac', 'hex2bin', 'implode', 'join', 'intval', 'ltrim', 'md5',
        'openssl_decrypt', 'rtrim', 'sha1', 'str_replace', 'str_rot13', 'strlen', 'strpos', 'strrev', 'substr', 'trim', 'urldecode',
    ];
    private const SELF = "\0this file";
    private const MAX_STEPS = 50000;
    private const MAX_WAYS = 64;
    /** Bytes in one value, and read or made in all. */
    private const MAX_RESULT = 16777216;
    private const MAX_TOTAL = 134217728;

    private object $unknown;
    private int $steps = 0;
    private int $ways = 0;
    private int $bytes = 0;

    public function __construct(private string $source, private Stmt\Function_|Stmt\ClassMethod $function)
    {
        $this->unknown = new \stdClass();
    }

    /**
     * @param Stmt[] $stmts the first program
     * @param string $code variable that holds the bytecode
     */
    public function unlock(array $stmts, string $code): ?string
    {
        $places = [];
        foreach ($stmts as $i => $stmt) {
            if ($stmt instanceof Stmt\Label) {
                $places[$stmt->name->name] = $i;
            }
        }
        // Where a test is not known, try both ways: one of them is the debugger check failing.
        $todo = [[0, []]];
        while ($todo && $this->ways++ < self::MAX_WAYS) {
            [$i, $vars] = array_pop($todo);
            for (; isset($stmts[$i]) && $this->steps++ < self::MAX_STEPS; $i++) {
                $stmt = $stmts[$i];
                if ($stmt instanceof Stmt\If_) {
                    $test = $this->value($stmt->cond, $vars);
                    $jump = $stmt->stmts[0] ?? null;
                    $to = $jump instanceof Stmt\Goto_ ? $places[$jump->name->name] ?? null : null;
                    if ($test === $this->unknown && $to !== null) {
                        $todo[] = [$to, $vars];
                    } elseif ($test !== $this->unknown && $test) {
                        if ($to === null) {
                            break;
                        }
                        $i = $to;
                    }
                } elseif ($stmt instanceof Stmt\Goto_) {
                    $i = $places[$stmt->name->name] ?? count($stmts);
                } elseif ($stmt instanceof Stmt\Return_ || $stmt instanceof Stmt\Throw_
                    || ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Expr\Exit_)) {
                    break;
                } elseif ($stmt instanceof Stmt\Expression) {
                    $this->value($stmt->expr, $vars);
                }
            }
            if (is_string($vars[$code] ?? null)) {
                return $vars[$code];
            }
        }
        return null;
    }

    /** @param array<string, mixed> $vars */
    private function value(Expr $expr, array &$vars): mixed
    {
        switch (true) {
            case $expr instanceof Scalar\String_ || $expr instanceof Scalar\LNumber || $expr instanceof Scalar\DNumber:
                return $expr->value;
            case $expr instanceof Scalar\MagicConst\File:
                return self::SELF;
            case $expr instanceof Scalar\MagicConst\Function_:
                return (string) $this->function->name;
            case $expr instanceof Expr\ConstFetch:
                return match ($expr->name->toLowerString()) {
                    'true' => true,
                    'false' => false,
                    'null' => null,
                    'openssl_raw_data' => 1,
                    default => $this->unknown,
                };
            case $expr instanceof Expr\Variable:
                return is_string($expr->name) ? $vars[$expr->name] ?? $this->unknown : $this->unknown;
            case $expr instanceof Expr\Assign:
                $value = $this->value($expr->expr, $vars);
                if ($expr->var instanceof Expr\Variable && is_string($expr->var->name)) {
                    $vars[$expr->var->name] = $value;
                } elseif ($expr->var instanceof Expr\ArrayDimFetch) {
                    $this->forget($expr->var, $vars);
                }
                return $value;
            case $expr instanceof Expr\AssignRef:
                $this->forget($expr->var, $vars);
                $this->forget($expr->expr, $vars);
                return $this->unknown;
            case $expr instanceof Expr\ErrorSuppress:
                return $this->value($expr->expr, $vars);
            case $expr instanceof Expr\BooleanNot:
                $value = $this->value($expr->expr, $vars);
                return $value === $this->unknown ? $value : !$value;
            case $expr instanceof Expr\Cast\Bool_:
                $value = $this->value($expr->expr, $vars);
                return $value === $this->unknown ? $value : (bool) $value;
            case $expr instanceof Expr\BinaryOp:
                return $this->binary($expr, $vars);
            case $expr instanceof Expr\Array_:
                $values = [];
                foreach ($expr->items as $item) {
                    if ($item === null || $item->key !== null || $item->byRef || $item->unpack) {
                        return $this->unknown;
                    }
                    $values[] = $this->value($item->value, $vars);
                }
                return in_array($this->unknown, $values, true) ? $this->unknown : $values;
            case $expr instanceof Expr\FuncCall && $expr->name instanceof Name:
                return $this->call($expr->name->toLowerString(), $this->arguments($expr->args, $vars));
            case $expr instanceof Expr\New_ && $expr->class instanceof Name
                && in_array($expr->class->toLowerString(), ['reflectionfunction', 'reflectionmethod'], true):
                // The function itself stands for a reflection of it.
                $args = $this->arguments($expr->args, $vars);
                return $args && is_string(end($args)) && strcasecmp(preg_replace('/^.*::/', '', end($args)), (string) $this->function->name) === 0
                    ? $this->function : $this->unknown;
            case $expr instanceof Expr\MethodCall && $expr->name instanceof Identifier:
                return $this->reflect($expr, $vars);
        }
        return $this->unknown;
    }

    private function forget(Expr $place, array &$vars): void
    {
        while ($place instanceof Expr\ArrayDimFetch || $place instanceof Expr\PropertyFetch) {
            $place = $place->var;
        }
        if ($place instanceof Expr\Variable && is_string($place->name)) {
            $vars[$place->name] = $this->unknown;
        }
    }

    private function binary(Expr\BinaryOp $op, array &$vars): mixed
    {
        $left = $this->value($op->left, $vars);
        $right = $this->value($op->right, $vars);
        if (!is_scalar($left) || !is_scalar($right)) {
            return $this->unknown;
        }
        if ($op instanceof Expr\BinaryOp\Concat) {
            $size = strlen((string) $left) + strlen((string) $right);
            return $size <= self::MAX_RESULT && $this->spend($size) ? $left . $right : $this->unknown;
        }
        if (!is_int($left) || !is_int($right)) {
            return $this->unknown;
        }
        return match (true) {
            $op instanceof Expr\BinaryOp\Plus => $left + $right,
            $op instanceof Expr\BinaryOp\Minus => $left - $right,
            default => $this->unknown,
        };
    }

    /** @return ?list<mixed> null if an argument is not known */
    private function arguments(array $args, array &$vars): ?array
    {
        $values = [];
        foreach ($args as $arg) {
            $value = $arg instanceof Arg && !$arg->unpack ? $this->value($arg->value, $vars) : $this->unknown;
            if ($value === $this->unknown) {
                return null;
            }
            $values[] = $value;
        }
        return $values;
    }

    private function call(string $name, ?array $args): mixed
    {
        if ($args === null) {
            return $this->unknown;
        }
        if ($name === 'file' || $name === 'file_get_contents') {
            // As file() splits it, on "\n" only.
            return $args !== [self::SELF] || !$this->spend(strlen($this->source)) ? $this->unknown : ($name === 'file' ? preg_split('/(?<=\n)(?!\z)/', $this->source) : $this->source);
        }
        if (!in_array($name, [...self::PURE, 'gzinflate'], true) || !function_exists($name) || !$this->affordable($name, $args)) {
            return $this->unknown;
        }
        try {
            $value = $name === 'gzinflate' ? @gzinflate((string) $args[0], self::MAX_RESULT) : @$name(...$args);
        } catch (\Throwable $e) {
            return $this->unknown;
        }
        return $this->spend(self::size($value)) ? $value : $this->unknown;
    }

    /** Checked before the call: a result can be far bigger than what it is made from. */
    private function affordable(string $name, array $args): bool
    {
        $size = array_sum(array_map(static fn($arg) => self::size($arg), $args));
        if ($name === 'str_replace') {
            if (count($args) !== 3 || array_filter($args, 'is_array')) {
                return false;
            }
            $size += strlen((string) $args[2]) * strlen((string) $args[1]);
        } elseif ($name === 'implode' || $name === 'join') {
            foreach ($args as $i => $arg) {
                $other = $args[1 - $i] ?? '';
                $size += is_array($arg) ? count($arg) * self::size($other) : 0;
            }
        }
        return $size <= self::MAX_RESULT && $this->spend($size);
    }

    /** Takes some bytes from what this function may use in all. */
    private function spend(int $bytes): bool
    {
        $this->bytes += $bytes;
        return $this->bytes <= self::MAX_TOTAL;
    }

    private static function size(mixed $value): int
    {
        return match (true) {
            is_string($value) => strlen($value),
            is_array($value) => count($value) + array_sum(array_map(static fn($item) => is_string($item) ? strlen($item) : 1, $value)),
            default => 1,
        };
    }

    /** `(new ReflectionFunction('f'))->getStartLine()` and the like, about this function. */
    private function reflect(Expr\MethodCall $call, array &$vars): mixed
    {
        if ($this->value($call->var, $vars) !== $this->function) {
            return $this->unknown;
        }
        return match ($call->name->toLowerString()) {
            'getfilename' => self::SELF,
            'getstartline' => $this->function->getStartLine(),
            'getendline' => $this->function->getEndLine(),
            default => $this->unknown,
        };
    }
}
