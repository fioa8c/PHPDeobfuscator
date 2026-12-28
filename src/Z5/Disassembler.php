<?php

namespace PHPDeobfuscator\Z5;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Replaces functions that z5encrypt turned into a virtual machine with PHP
 * rebuilt from their bytecode. Nothing of the file is run: the bytecode and its
 * constants are read as bytes. A machine that is not fully understood is left
 * as written and gets a note.
 */
final class Disassembler
{
    private \PhpParser\Parser $parser;
    /** @var string[] */
    private array $notes = [];

    public function __construct()
    {
        $this->parser = (new \PhpParser\ParserFactory())->create(\PhpParser\ParserFactory::PREFER_PHP7);
    }

    /** @return string[] what the last rewrite() could not do */
    public function notes(): array
    {
        return $this->notes;
    }

    /** The file with its machines replaced; null if none was. The bytes must be those of the original file. */
    public function rewrite(string $source): ?string
    {
        $this->notes = [];
        // Every machine reads `$item['z']`, however the names around it look.
        if (!preg_match('/\[\s*[\'"]z[\'"]\s*\]/', $source)) {
            return null;
        }
        if (!function_exists('gzinflate')) {
            $this->notes[] = 'reading bytecode needs the zlib extension';
            return null;
        }
        try {
            $tree = $this->parser->parse($source);
        } catch (\PhpParser\Error $e) {
            return null;
        }
        $finder = new NodeFinder();
        $functions = $finder->find($tree, static fn(Node $n) => $n instanceof Stmt\Function_ || $n instanceof Stmt\ClassMethod);
        $pools = [];
        foreach ($functions as $function) {
            $pool = self::poolOf($function);
            if ($pool !== null) {
                $pools[strtolower((string) $function->name)] = $pool;
            }
        }
        $read = [];
        foreach ($functions as $function) {
            try {
                $machine = Machine::find($function, $pools, $this->parser);
                if ($machine !== null) {
                    $function->stmts = $this->body($function, $machine, $pools[$machine->poolFunction ?? ''] ?? '', $source);
                    $read[$machine->poolFunction ?? ''] = true;
                }
            } catch (\Throwable $e) {
                $reason = $e instanceof UnsupportedProgram ? $e->getMessage() : 'unexpected ' . get_class($e);
                $this->notes[] = "{$function->name}(): left as written, $reason";
            }
        }
        if (!$read) {
            return null;
        }
        $tree = $this->dropPools($tree, array_intersect_key($read, $pools));
        return (new \PHPDeobfuscator\ExtendedPrettyPrinter())->prettyPrintFile($tree) . "\n";
    }

    /** @return Stmt[] */
    private function body(Stmt\Function_|Stmt\ClassMethod $function, Machine $machine, string $pool, string $source): array
    {
        $stmts = (new Lifter($machine, $machine->program))->lift();
        if ($machine->code === null || !$this->assigns($stmts, $machine->code)) {
            return $stmts;
        }
        $bytes = (new Unlocker($source, $function))->unlock($stmts, $machine->code);
        $second = $bytes === null ? null : Program::read($bytes, $pool, $machine->tags, $this->parser);
        if ($second === null) {
            $this->notes[] = "{$function->name}(): only its first program is shown. The second one could not be decrypted; "
                . 'its key is made from the file, which must be the original, unchanged';
            return $stmts;
        }
        return (new Lifter($machine, $second))->lift();
    }

    /** @param Stmt[] $stmts */
    private function assigns(array $stmts, string $name): bool
    {
        return (new NodeFinder())->findFirst($stmts, static fn(Node $n) => ($n instanceof Expr\Assign && $n->var instanceof Expr\Variable && $n->var->name === $name)
            || ($n instanceof Expr\AssignRef && $n->expr instanceof Expr\Variable && $n->expr->name === $name)) !== null;
    }

    /** The text that a function returns, if it does nothing else. */
    private static function poolOf(Stmt\Function_|Stmt\ClassMethod $function): ?string
    {
        if (count($function->stmts ?? []) > 4 || $function->params) {
            return null;
        }
        $assigns = (new NodeFinder())->findInstanceOf($function->stmts ?? [], Expr\Assign::class);
        return count($assigns) === 1 ? Machine::text($assigns[0]->expr) : null;
    }

    /** Remove the functions that only held the constants, unless something still names them. */
    private function dropPools(array $tree, array $pools): array
    {
        $names = [];
        foreach ((new NodeFinder())->find($tree, static fn(Node $n) => $n instanceof Name || $n instanceof String_) as $node) {
            $names[strtolower($node instanceof Name ? $node->toString() : $node->value)] = true;
        }
        foreach ($this->notes as $note) {
            if (str_contains($note, 'left as written')) {
                return $tree; // it may use the same constants through its table
            }
        }
        $pools = array_diff_key($pools, $names);
        return array_values(array_filter($tree, static fn(Node $n) => !$n instanceof Stmt\Function_ || !isset($pools[strtolower((string) $n->name)])));
    }
}
