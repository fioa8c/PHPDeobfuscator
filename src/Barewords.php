<?php

namespace PHPDeobfuscator;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;

/**
 * Tells the two meanings of a constant that this file does not define apart:
 *
 * - text without quotes, which PHP 5 and 7 read as a string of its own name.
 *   Obfuscators rely on it: `'x' ^ Gsb9Nw`, `$f = strrev;`.
 * - a constant that the application defines elsewhere (`DB_HOST`, `ABSPATH`),
 *   whose value is not known here.
 */
class Barewords
{
    /** True once the file mixes unquoted text and string literals in `^`, `|`, `&` or `~`. */
    private bool $masksText = false;

    /** @var array<string, true> constants that this file defines, whatever their value */
    private array $defined = array();

    /** Learn from all the code in $nodes. */
    public function collect(array $nodes): void
    {
        $finder = new \PhpParser\NodeFinder();
        $finder->find($nodes, function (Node $node) {
            if ($node instanceof Stmt\Const_) {
                foreach ($node->consts as $const) {
                    $this->addDefined($const->name->toString());
                }
            } elseif ($node instanceof Expr\FuncCall && $node->name instanceof Node\Name
                && strtolower($node->name->toString()) === 'define'
                && isset($node->args[0]) && $node->args[0] instanceof Node\Arg
                && $node->args[0]->value instanceof String_) {
                $this->addDefined($node->args[0]->value->value);
            } elseif (!$this->masksText && self::isBitwise($node)) {
                $hasText = $hasName = false;
                self::scanOperands($node, $hasText, $hasName);
                $this->masksText = $hasText && $hasName;
            }
            return false;
        });
    }

    public function addDefined(string $name): void
    {
        $this->defined[$name] = true;
    }

    /** True if the constant $name, which has no known value, stands for the text of its name. */
    public function isText(string $name): bool
    {
        if (isset($this->defined[$name]) || strpos($name, '\\') !== false) {
            return false;
        }
        // Applications name their constants in capitals; in a file that masks
        // text, short random names (`EAJ`) are part of the masks.
        return $this->masksText || strtoupper($name) !== $name;
    }

    private static function isBitwise(Node $node): bool
    {
        return $node instanceof BinaryOp\BitwiseXor || $node instanceof BinaryOp\BitwiseOr
            || $node instanceof BinaryOp\BitwiseAnd || $node instanceof Expr\BitwiseNot;
    }

    /** Look for literals and names among the operands, through concatenations and nested masks only. */
    private static function scanOperands(Node $root, bool &$hasText, bool &$hasName): void
    {
        $pending = array($root);
        while ($pending) {
            $node = array_pop($pending);
            if ($node instanceof BinaryOp\Concat || (self::isBitwise($node) && $node instanceof BinaryOp)) {
                $pending[] = $node->left;
                $pending[] = $node->right;
            } elseif ($node instanceof Expr\BitwiseNot || $node instanceof Expr\ErrorSuppress) {
                $pending[] = $node->expr;
            } elseif ($node instanceof String_) {
                $hasText = true;
            } elseif ($node instanceof Expr\ConstFetch && !defined($node->name->toString())) {
                $hasName = true;
            }
        }
    }
}
