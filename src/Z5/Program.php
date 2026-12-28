<?php

namespace PHPDeobfuscator\Z5;

use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar;
use PhpParser\Node\Stmt;

/**
 * The bytecode of one machine. Everything here is arithmetic on bytes: a
 * constant that holds PHP code is parsed, never run.
 *
 * A record is `size, next instruction, operation, operands`. An operand is a
 * register name or a constant, and "\v" plus an offset and a length points into
 * the pool. The first byte of a constant is its type; which byte means what is
 * read from the machine (Machine::$tags). Encrypted text carries its own key:
 * a digit n, n key bytes, then AES-128-ECB data; the key includes the digit.
 */
final class Program
{
    private const MAX_INSTRUCTIONS = 20000;
    public const MAX_BYTES = 33554432;

    /** @param list<array{next: int, op: int, operands: list<Operand>}> $instructions */
    private function __construct(public int $start, public array $instructions)
    {
    }

    /** Null if the bytes are not a program at all. */
    public static function read(string $bytes, string $pool, array $tags, \PhpParser\Parser $parser): ?self
    {
        if (preg_match('/^[A-Za-z0-9+\/]{4,}=*\x01(..)/s', $bytes, $match)) {
            $start = unpack('n', $match[1])[1];
            $bytes = substr($bytes, strlen($match[0]));
        } else {
            $bytes = (string) @gzinflate($bytes, self::MAX_BYTES);
            if (strlen($bytes) < 5) {
                return null;
            }
            [, $header, $start] = unpack('n2', $bytes);
            $bytes = substr($bytes, 4 + $header);
        }
        $records = self::split($bytes);
        if (!$records || !isset($records[$start])) {
            return null;
        }
        $instructions = [];
        foreach ($records as [$next, $op, $raw]) {
            $operands = [];
            foreach ($raw as $operand) {
                $operands[] = self::operand($operand, $pool, $tags, $parser);
            }
            $instructions[] = ['next' => $next, 'op' => $op, 'operands' => $operands];
        }
        return new self($start, $instructions);
    }

    /** @return ?list<array{int, int, list<string>}> null unless the records fill the bytes exactly */
    private static function split(string $bytes): ?array
    {
        $records = [];
        $length = strlen($bytes);
        for ($at = 0; $at < $length;) {
            if ($length - $at < 10 || count($records) >= self::MAX_INSTRUCTIONS) {
                return null;
            }
            ['size' => $size, 'next' => $next, 'op' => $op] = unpack('Nsize/nnext/Nop', $bytes, $at);
            $end = $at + 4 + $size;
            if ($size < 6 || $end > $length) {
                return null;
            }
            $operands = [];
            for ($at += 10; $at < $end;) {
                $size = $end - $at < 4 ? $length : unpack('N', $bytes, $at)[1];
                if ($size > $end - $at - 4) {
                    return null;
                }
                $operands[] = substr($bytes, $at + 4, $size);
                $at += 4 + $size;
            }
            $records[] = [$next, $op, $operands];
        }
        return $records;
    }

    private static function operand(string $raw, string $pool, array $tags, \PhpParser\Parser $parser): Operand
    {
        if ($raw === '') {
            return new Operand(true);
        }
        if ($raw[0] === "\v" && strlen($raw) === 9) {
            ['at' => $at, 'size' => $size] = unpack('Nat/Nsize', $raw, 1);
            $raw = substr($pool, $at, $size);
            if ($raw === '' || strlen($raw) !== $size) {
                throw new UnsupportedProgram('a constant lies outside the pool');
            }
        }
        $rest = substr($raw, 1);
        switch ($tags[$raw[0]] ?? null) {
            case 'int':
                return new Operand(false, $rest, new Scalar\LNumber((int) $rest));
            case 'float':
                return new Operand(false, $rest, new Scalar\DNumber((float) $rest));
            case 'true':
            case 'false':
                return new Operand(false, $rest, new Expr\ConstFetch(new Name($tags[$raw[0]])));
            case 'text':
                return new Operand(false, '', new Scalar\String_(self::decrypt($rest)));
            case 'code':
                return new Operand(false, '', self::expression(self::decrypt($rest), $parser));
        }
        if (ord($raw[0]) < 32) {
            return new Operand(false, '', new Expr\ConstFetch(new Name('null')));
        }
        return new Operand(false, $raw);
    }

    private static function decrypt(string $data): string
    {
        // The machine tests `$data[0] == 0`: old PHP takes any non-digit for 0 too.
        if ($data === '' || $data[0] === '0' || !ctype_digit($data[0])) {
            return substr($data, 1);
        }
        if (!function_exists('openssl_decrypt')) {
            throw new UnsupportedProgram('reading its constants needs the openssl extension');
        }
        $size = (int) $data[0] + 1;
        $text = @openssl_decrypt(substr($data, $size), 'AES-128-ECB', substr($data, 0, $size), OPENSSL_RAW_DATA);
        if ($text === false) {
            throw new UnsupportedProgram('a constant could not be decrypted');
        }
        return $text;
    }

    private static function expression(string $code, \PhpParser\Parser $parser): Expr
    {
        try {
            $stmts = $parser->parse("<?php return $code;");
        } catch (\PhpParser\Error $e) {
            $stmts = [];
        }
        if (count($stmts) !== 1 || !$stmts[0] instanceof Stmt\Return_ || $stmts[0]->expr === null) {
            throw new UnsupportedProgram('a constant is not an expression');
        }
        return $stmts[0]->expr;
    }
}
