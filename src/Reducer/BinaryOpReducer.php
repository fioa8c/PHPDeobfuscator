<?php

namespace PHPDeobfuscator\Reducer;

use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Expr\BinaryOp;
use PHPDeobfuscator\AttrName;
use PHPDeobfuscator\Exceptions\BadValueException;
use PHPDeobfuscator\Utils;

class BinaryOpReducer extends AbstractReducer
{
    private function postProcess(BinaryOp $node, $result)
    {
        $attrs = array();
        if (is_string($result)) {
            $dbl = String_::KIND_DOUBLE_QUOTED;
            $lkind = $node->left instanceof String_ ? $node->left->getAttribute('kind', $dbl) : $dbl;
            $rkind = $node->right instanceof String_ ? $node->right->getAttribute('kind', $dbl) : $dbl;
            // Don't prefer single quotes
            if ($lkind === String_::KIND_SINGLE_QUOTED) {
                $kind = $rkind;
            } elseif ($rkind === String_::KIND_SINGLE_QUOTED) {
                $kind = $lkind;
            } else {
                $kind = $rkind;
            }
            $attrs['kind'] = $kind;
        }
        return Utils::scalarToNode($result, $attrs);
    }

    private function left(BinaryOp $node)
    {
        return Utils::getOperandValue($node->left);
    }

    private function right(BinaryOp $node)
    {
        return Utils::getOperandValue($node->right);
    }

    public function reduceBitwiseAnd(BinaryOp\BitwiseAnd $node)
    { return $this->postProcess($node, $this->left($node) & $this->right($node)); }

    public function reduceBitwiseOr(BinaryOp\BitwiseOr $node)
    { return $this->postProcess($node, $this->left($node) | $this->right($node)); }

    public function reduceBitwiseXor(BinaryOp\BitwiseXor $node)
    { return $this->postProcess($node, $this->left($node) ^ $this->right($node)); }

    public function reduceBooleanAnd(BinaryOp\BooleanAnd $node)
    { return $this->postProcess($node, $this->left($node) && $this->right($node)); }

    public function reduceBooleanOr(BinaryOp\BooleanOr $node)
    { return $this->postProcess($node, $this->left($node) || $this->right($node)); }

    public function reduceCoalesce(BinaryOp\Coalesce $node)
    { return $this->postProcess($node, $this->left($node) ?? $this->right($node)); }

    /** `$a .= x` results longer than this stay as `.=` (the value is still tracked). */
    const MAX_INLINE_SELF_CONCAT = 4096;

    /** Joined pieces longer than this stay apart, unless all of them are literals already. */
    const MAX_JOINED_PIECES = 4096;

    /**
     * `$unknown . $t[1] . $t[2]` is `($unknown . $t[1]) . $t[2]`: join the last
     * two operands when both are known, although the whole is not.
     */
    private function joinLastPieces(BinaryOp\Concat $node)
    {
        if (!($node->left instanceof BinaryOp\Concat)) {
            return null;
        }
        $pair = new BinaryOp\Concat($node->left->right, $node->right);
        $left = $this->left($pair);
        $right = $this->right($pair);
        if (is_array($left) || is_array($right)) {
            return null;
        }
        $result = $left . $right;
        if (strlen($result) > self::MAX_JOINED_PIECES
            && !($pair->left instanceof String_ && $pair->right instanceof String_)) {
            // A big value used on many lines would be copied into each of them.
            return null;
        }
        return new BinaryOp\Concat($node->left->left, $this->postProcess($pair, $result), $node->getAttributes());
    }

    public function reduceConcat(BinaryOp\Concat $node)
    {
        try {
            $left = $this->left($node);
        } catch (BadValueException $e) {
            return $this->joinLastPieces($node);
        }
        $right = $this->right($node);
        if (is_array($left) || is_array($right)) {
            return null;
        }
        $result = $left . $right;
        if ($node->getAttribute(AttrName::SELF_ASSIGN) === true
            && strlen($result) > self::MAX_INLINE_SELF_CONCAT) {
            // Thousands of `$out .= 'chunk';` lines would each be replaced by
            // the ever-growing accumulated literal - quadratic output and
            // memory. Keep the statement, publish the value for the Resolver
            // (which turns the node back into `.=`, dropping this attribute).
            $node->setAttribute(AttrName::VALUE, new \PHPDeobfuscator\ValRef\ScalarValue($result));
            return null;
        }
        return $this->postProcess($node, $result);
    }

    public function reduceDiv(BinaryOp\Div $node)
    {
        $left = $this->left($node);
        $right = $this->right($node);
        if ((float) $right == 0.0) {
            return null;
        }
        return $this->postProcess($node, $left / $right);
    }

    public function reduceEqual(BinaryOp\Equal $node)
    { return $this->postProcess($node, $this->left($node) == $this->right($node)); }

    public function reduceGreater(BinaryOp\Greater $node)
    { return $this->postProcess($node, $this->left($node) > $this->right($node)); }

    public function reduceGreaterOrEqual(BinaryOp\GreaterOrEqual $node)
    { return $this->postProcess($node, $this->left($node) >= $this->right($node)); }

    public function reduceIdentical(BinaryOp\Identical $node)
    { return $this->postProcess($node, $this->left($node) === $this->right($node)); }

    public function reduceLogicalAnd(BinaryOp\LogicalAnd $node)
    { return $this->postProcess($node, $this->left($node) and $this->right($node)); }

    public function reduceLogicalOr(BinaryOp\LogicalOr $node)
    { return $this->postProcess($node, $this->left($node) or $this->right($node)); }

    public function reduceLogicalXor(BinaryOp\LogicalXor $node)
    { return $this->postProcess($node, $this->left($node) xor $this->right($node)); }

    public function reduceMinus(BinaryOp\Minus $node)
    { return $this->postProcess($node, $this->left($node) - $this->right($node)); }

    public function reduceMod(BinaryOp\Mod $node)
    { return $this->postProcess($node, $this->left($node) % $this->right($node)); }

    public function reduceMul(BinaryOp\Mul $node)
    { return $this->postProcess($node, $this->left($node) * $this->right($node)); }

    public function reduceNotEqual(BinaryOp\NotEqual $node)
    { return $this->postProcess($node, $this->left($node) != $this->right($node)); }

    public function reduceNotIdentical(BinaryOp\NotIdentical $node)
    { return $this->postProcess($node, $this->left($node) !== $this->right($node)); }

    public function reducePlus(BinaryOp\Plus $node)
    { return $this->postProcess($node, $this->left($node) + $this->right($node)); }

    public function reducePow(BinaryOp\Pow $node)
    { return $this->postProcess($node, $this->left($node) ** $this->right($node)); }

    public function reduceShiftLeft(BinaryOp\ShiftLeft $node)
    { return $this->postProcess($node, $this->left($node) << $this->right($node)); }

    public function reduceShiftRight(BinaryOp\ShiftRight $node)
    { return $this->postProcess($node, $this->left($node) >> $this->right($node)); }

    public function reduceSmaller(BinaryOp\Smaller $node)
    { return $this->postProcess($node, $this->left($node) < $this->right($node)); }

    public function reduceSmallerOrEqual(BinaryOp\SmallerOrEqual $node)
    { return $this->postProcess($node, $this->left($node) <= $this->right($node)); }

    public function reduceSpaceship(BinaryOp\Spaceship $node)
    { return $this->postProcess($node, $this->left($node) <=> $this->right($node)); }

}
