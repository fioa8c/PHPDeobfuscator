<?php

namespace PHPDeobfuscator;

use PhpParser\Node;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Scalar;
use PhpParser\PrettyPrinter\Standard;

class ExtendedPrettyPrinter extends Standard
{
    protected function pExpr_EvalBlock(EvalBlock $block)
    {
        return 'eval /* PHPDeobfuscator eval output */ {' . $this->pStmts($block->stmts) . $this->nl . "}";
    }

    /**
     * The parent class follows PHP 7, where `.` binds as tightly as `+` and `-`
     * and tighter than shifts. PHP 8 reads `$a . "1" + 1` as `$a . ("1" + 1)`,
     * so the grouping that the parser found is written out for both versions.
     */
    protected function pInfixOp(string $class, Node $leftNode, string $operatorString, Node $rightNode): string
    {
        $concatBindsLess = in_array($class, [
            BinaryOp\Plus::class, BinaryOp\Minus::class, BinaryOp\ShiftLeft::class, BinaryOp\ShiftRight::class,
        ], true);
        [$precedence, $associativity] = $this->precedenceMap[$class];
        // A reduced operand can be a negative number, and `-3 ** $x` is `-(3 ** $x)`.
        $left = ($concatBindsLess && $leftNode instanceof BinaryOp\Concat)
            || ($class === BinaryOp\Pow::class && $this->isNegativeNumber($leftNode))
            ? '(' . $this->p($leftNode) . ')'
            : $this->pPrec($leftNode, $precedence, $associativity, -1);
        $right = $concatBindsLess && $rightNode instanceof BinaryOp\Concat
            ? '(' . $this->p($rightNode) . ')'
            : $this->pPrec($rightNode, $precedence, $associativity, 1);
        return $left . $operatorString . $right;
    }

    private function isNegativeNumber(Node $node): bool
    {
        if ($node instanceof Scalar\DNumber && $node->value === 0.0) {
            return fdiv(1.0, $node->value) < 0;
        }
        return ($node instanceof Scalar\LNumber || $node instanceof Scalar\DNumber) && $node->value < 0;
    }

    // Escape all non-printable characters
    // The parent printer already handles the 00-1F range
    protected function escapeString($string, $quote) {
        return preg_replace_callback('/([\x7F\x80-\xFF])/', function ($matches) {
            return '\\x' . bin2hex($matches[1]);
        }, parent::escapeString($string, $quote));
    }


}
