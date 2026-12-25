<?php

namespace PHPDeobfuscator;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\EncapsedStringPart;
use PhpParser\Node\Scalar\String_;

/**
 * Finds the variables a file decodes itself with: alphabets and lookup tables
 * (`$t[3] . $t[62]`), hidden function names (`$f(...)`), variable names
 * (`$$n`) and the blobs passed to decoders.
 *
 * Code that is not known (`eval($_POST['c'])`) could overwrite any variable,
 * but malware goes on decoding with these right after it, and forgetting them
 * would hide the rest of the file. See Resolver::forgetVariables().
 */
class DecodingUses
{
    private const DECODERS = array(
        'base64_decode', 'gzinflate', 'gzuncompress', 'gzdecode', 'str_rot13', 'strrev', 'hex2bin', 'bin2hex',
        'hexdec', 'bindec', 'octdec', 'base_convert', 'pack', 'unpack', 'convert_uudecode', 'urldecode', 'rawurldecode', 'strtr', 'str_replace', 'str_ireplace',
        'substr', 'str_split', 'explode', 'implode', 'join', 'chr', 'ord', 'openssl_decrypt', 'create_function',
        'call_user_func', 'call_user_func_array', 'array_map', 'array_walk', 'array_filter', 'usort', 'assert',
        'preg_replace', 'preg_replace_callback', 'unserialize', 'html_entity_decode', 'stripslashes',
    );

    /** @var array<string, true> */
    private array $names = array();

    /** True once a `$GLOBALS[...]` used for decoding does not say which global it is. */
    private bool $anyGlobal = false;

    /** Add the variables used for decoding anywhere in $nodes. */
    public function collect(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                $this->walk($node, false);
            }
        }
    }

    public function contains(string $name, bool $isGlobal): bool
    {
        return isset($this->names[$name]) || ($isGlobal && $this->anyGlobal);
    }

    /** Names of variables that the literal parts of a piece of code write to. */
    public static function writtenByCode(Node $code): array
    {
        // `$x =`, `$x['k'] .=`, `$x++`, `global $x`, `as $x` - but not `$x ==` or `$x(...)`.
        $name = '\$\{?[\'"]?([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)[\'"]?\}?';
        $write = '/' . $name . '\s*(?:\[[^\]]*\]\s*)*(?:(?:[.+\-*\/%&|^]|\*\*|<<|>>|\?\?)?=(?![=>])|\+\+|--)'
            . '|\b(?:global|as)\s+' . $name . '/i';
        $names = array();
        $isText = function (Node $n) {
            return $n instanceof String_ || $n instanceof EncapsedStringPart;
        };
        foreach ((new \PhpParser\NodeFinder())->find($code, $isText) as $text) {
            if (preg_match_all($write, $text->value, $m)) {
                array_push($names, ...array_filter(array_merge($m[1], $m[2]), 'strlen'));
            }
        }
        return $names;
    }

    private function walk(Node $node, bool $decoding): void
    {
        if ($decoding) {
            $this->add($node);
        }
        if ($node instanceof Expr\BinaryOp\Concat) {
            $left = $node->left instanceof Expr\BinaryOp\Concat ? $node->left->right : $node->left;
            $this->addFragments(array($left, $node->right));
        } elseif ($node instanceof Node\Scalar\Encapsed) {
            $this->addFragments($node->parts);
        }
        $whole = $decoding
            || $node instanceof Expr\Eval_
            || $node instanceof Expr\BinaryOp\BitwiseXor
            || $node instanceof Expr\BinaryOp\BitwiseAnd
            || $node instanceof Expr\BinaryOp\BitwiseOr
            || ($node instanceof Expr\FuncCall && $this->decodesArguments($node));
        foreach ($node->getSubNodeNames() as $subName) {
            // `$f(...)`, `$$n`, `new $c`, `$o->$m()`: the name is the secret.
            $inside = $whole || ($subName === 'name' && ($node instanceof Expr\FuncCall
                    || $node instanceof Expr\Variable || $node instanceof Expr\MethodCall
                    || $node instanceof Expr\StaticCall))
                || ($subName === 'class' && ($node instanceof Expr\New_ || $node instanceof Expr\StaticCall));
            $sub = $node->$subName;
            if ($sub instanceof Node) {
                if ($subName === 'var' && $node instanceof Expr\ArrayDimFetch) {
                    $this->add($sub);
                }
                $this->walk($sub, $inside);
            } elseif (is_array($sub)) {
                foreach ($sub as $child) {
                    if ($child instanceof Node) {
                        $this->walk($child, $inside);
                    }
                }
            }
        }
    }

    /** Record `$x` or `$GLOBALS['x']`. */
    private function add(Node $node): void
    {
        if ($node instanceof Expr\Variable && is_string($node->name)) {
            $this->names[$node->name] = true;
        } elseif ($node instanceof Expr\ArrayDimFetch
            && $node->var instanceof Expr\Variable && $node->var->name === 'GLOBALS') {
            if ($node->dim instanceof String_) {
                $this->names[$node->dim->value] = true;
            } else {
                $this->anyGlobal = true;
            }
        }
    }

    /**
     * `$a . $b` or "$a$b", with no text between the variables, puts together
     * the pieces of a hidden string.
     */
    private function addFragments(array $parts): void
    {
        $previous = null;
        foreach ($parts as $part) {
            if (!($part instanceof Expr\Variable || $part instanceof Expr\ArrayDimFetch)) {
                $previous = null;
                continue;
            }
            if ($previous !== null) {
                $this->add($previous);
                $this->add($part);
            }
            $previous = $part;
        }
    }

    private function decodesArguments(Expr\FuncCall $call): bool
    {
        if (!($call->name instanceof Node\Name)) {
            return true; // hidden function name
        }
        $name = strtolower($call->name->toString());
        // A function of the sample's own may be its decoder.
        return in_array($name, self::DECODERS, true) || !function_exists($name);
    }
}
