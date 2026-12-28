<?php

namespace PHPDeobfuscator\Z5;

use PhpParser\Node\Expr;

/**
 * One operand of an instruction: nothing, a register or a constant. It is a
 * fake expression so that it can stand for `$S[n]` while a handler is being
 * specialised; it never reaches the output.
 */
final class Operand extends Expr
{
    /**
     * @param string $payload the register name, or the text of a number
     * @param ?Expr $value the constant, null for a register
     */
    public function __construct(public bool $empty, public string $payload = '', public ?Expr $value = null)
    {
        parent::__construct([]);
    }

    public function getSubNodeNames(): array
    {
        return [];
    }

    public function getType(): string
    {
        return 'Expr_Z5Operand';
    }
}
