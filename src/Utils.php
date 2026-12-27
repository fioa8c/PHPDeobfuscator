<?php

namespace PHPDeobfuscator;

use League\Flysystem\Filesystem;
use League\Flysystem\PathTraversalDetected;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;
use PhpParser\NodeFinder;

use PHPDeobfuscator\ValRef\ArrayVal;
use PHPDeobfuscator\ValRef\ByReference;
use PHPDeobfuscator\ValRef\ScalarValue;

class Utils
{
    public const SUPERGLOBALS = [
        'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE',
        '_SESSION', '_REQUEST', '_ENV',
    ];

    public static function scalarToNode($value, $attrs = array())
    {
        if (is_object($value) || is_resource($value)) {
            // Reducers catch BadValueException and leave the node untouched.
            throw new Exceptions\UnknownValueException("Cannot represent value as a literal node");
        }
        if (!is_array($value)) { // Do this for arrays later
            $attrs[AttrName::VALUE] = new ScalarValue($value);
        }
        if (is_int($value)) {
            return new Scalar\LNumber($value, $attrs);
        }
        if (is_float($value)) {
            return new Scalar\DNumber($value, $attrs);
        }
        if (is_string($value)) {
            return new Scalar\String_($value, array_merge(array('kind' => Scalar\String_::KIND_DOUBLE_QUOTED), $attrs));
        }
        if (is_null($value)) {
            return new Node\Expr\ConstFetch(new Node\Name('null'), $attrs);
        }
        if (is_bool($value)) {
            return new Node\Expr\ConstFetch(new Node\Name($value ? 'true' : 'false'), $attrs);
        }
        if (is_array($value)) {
            $items = array();
            $valArray = array();
            foreach ($value as $key => $val) {
                $valNode = self::scalarToNode($val);
                $keyNode = self::scalarToNode($key);
                $items[] = new Node\Expr\ArrayItem($valNode, $keyNode);
                $valArray[self::getValue($keyNode)] = self::getValueRef($valNode);
            }
            $attrs[AttrName::VALUE] = new ArrayVal($valArray);
            return new Node\Expr\Array_($items, $attrs);
        }
        throw new Exceptions\UnknownValueException("Unknown value type");
    }

    /**
     * Deep-clones a node (or list of nodes) and drops every attribute this
     * pipeline attached to it, so the copy can be re-analysed from scratch as
     * if it had just been parsed. Parser-level attributes (positions, string
     * kind, comments) are kept - the printer needs them.
     *
     * @param Node|Node[] $ast
     * @return Node|Node[]
     */
    public static function cloneAst($ast)
    {
        static $traverser = null;
        if ($traverser === null) {
            $traverser = new \PhpParser\NodeTraverser();
            $traverser->addVisitor(new \PhpParser\NodeVisitor\CloningVisitor());
            $traverser->addVisitor(new class extends \PhpParser\NodeVisitorAbstract {
                private const KEEP = [
                    'comments' => true, 'kind' => true, 'docLabel' => true, 'docIndentation' => true,
                    'rawValue' => true, 'startLine' => true, 'endLine' => true, 'startTokenPos' => true,
                    'endTokenPos' => true, 'startFilePos' => true, 'endFilePos' => true,
                ];
                public function leaveNode(Node $node)
                {
                    $node->setAttributes(array_intersect_key($node->getAttributes(), self::KEEP));
                    return null;
                }
            });
        }
        $isList = is_array($ast);
        $out = $traverser->traverse($isList ? $ast : [$ast]);
        return $isList ? $out : $out[0];
    }

    /** A direct function name, or null when PHP may fall back to the global namespace. */
    public static function resolvedFunctionName(Node\Name $name): ?string
    {
        return $name->getAttribute(AttrName::RESOLVED_FUNCTION, $name->toLowerString());
    }

    public static function hasPositionalArguments(Expr\CallLike $call): bool
    {
        foreach ($call->args as $arg) {
            if (!($arg instanceof Node\Arg) || $arg->name !== null || $arg->unpack || $arg->byRef) {
                return false;
            }
        }
        return true;
    }

    public static function getValueRef(Node $node)
    {
        $valRef = $node->getAttribute(AttrName::VALUE);
        if ($valRef === null) {
            throw new Exceptions\UnknownValueException("Cannot determine value of node");
        }
        return $valRef;
    }

    /**
     * What a by-value read of $val yields: PHP copies strings and arrays, reads
     * through references, and shares objects. Null if a reference is unknown.
     */
    public static function copyValue(?ValRef $val): ?ValRef
    {
        if ($val instanceof ByReference) {
            try {
                $val = $val->getTarget();
            } catch (Exceptions\UnknownValueException $e) {
                return null;
            }
        }
        if ($val instanceof ArrayVal) {
            return $val->copy();
        }
        return $val instanceof ScalarValue ? clone $val : $val;
    }

    public static function getValue(Node $node)
    {
        return self::getValueRef($node)->getValue();
    }

    /**
     * Like getValue(), but refuses objects. An operator applied to an object
     * (`"x" . $obj`, `(string) $obj`) throws a plain \Error that no reducer
     * can model as a value; treat the operand as unknown instead.
     */
    public static function getOperandValue(Node $node)
    {
        $value = self::getValue($node);
        if (is_object($value)) {
            throw new Exceptions\UnknownValueException("Object operand");
        }
        return $value;
    }

    /** Read a known operand whose evaluation can be removed from the output. */
    public static function getFoldableOperandValue(Expr $expr)
    {
        if (!self::isSideEffectFree($expr)) {
            throw new Exceptions\UnknownValueException("Operand may have side effects");
        }
        $value = self::getOperandValue($expr);
        $unsafeAccess = (new NodeFinder())->findFirst($expr, static function (Node $node): bool {
            if ($node instanceof Expr\ArrayItem && $node->key !== null) {
                $key = self::getOperandValue($node->key);
                return is_float($key) && (float) (int) $key !== $key;
            }
            if ($node instanceof Expr\ArrayDimFetch) {
                if ($node->dim === null) {
                    return true;
                }
                $key = self::getOperandValue($node->dim);
                if (!is_int($key) && !is_string($key)) {
                    return true; // PHP can diagnose an implicit offset cast.
                }
                $base = self::getValueRef($node->var);
                if ($base instanceof ArrayVal) {
                    return $base->arrayFetch($key) === null;
                }
                $baseValue = $base->getValue();
                return !is_string($baseValue) || !isset($baseValue[$key]);
            }
            return false;
        });
        if ($unsafeAccess !== null) {
            throw new Exceptions\UnknownValueException("Operand may emit an offset diagnostic");
        }
        return $value;
    }

    /**
     * The key PHP uses for `$arr[$value]`. Converts explicitly, because letting
     * PHP do it raises deprecations on stdout, and refuses values that are not
     * legal keys: a sample may use an array or object as an offset on purpose.
     *
     * @return int|string
     */
    public static function arrayKey($value)
    {
        if (is_int($value) || is_string($value)) {
            return $value;
        }
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return (int) $value;
        }
        // Outside this range the conversion depends on the platform.
        if (is_float($value) && abs($value) < 2 ** 53) {
            return (int) $value;
        }
        throw new Exceptions\UnknownValueException("Not a usable array key");
    }

    /** The name PHP uses for `$$value` or `$obj->$value`; see arrayKey(). */
    public static function dynamicName($value): string
    {
        if (is_scalar($value) || $value === null) {
            return (string) $value;
        }
        throw new Exceptions\UnknownValueException("Not a usable name");
    }

    public static function refsToValues(array $refs)
    {
        $values = array();
        foreach ($refs as $ref) {
            $values[] = $ref->getValue();
        }
        return $values;
    }

    public static function safeFileExists(Filesystem $fileSystem, $path)
    {
        if (!is_string($path) || $path === '' || strpos($path, "\0") !== false) {
            return false;
        }
        try {
            return $fileSystem->fileExists($path);
        } catch (\League\Flysystem\FilesystemException | \InvalidArgumentException | \ValueError $e) {
            // PathTraversalDetected, CorruptedPathDetected, UnableToCheckExistence, ...
            return false;
        }
    }

    /**
     * True when evaluating $expr cannot have any observable effect: it reads
     * only literals, variables, constants and pure operators. Anything that
     * could call code (FuncCall, New_, MethodCall, Eval_, Include_, ShellExec,
     * a nested assignment, inc/dec, closure, match, …) is rejected - such a
     * value is kept even if the variable is unread.
     */
    public static function isSideEffectFree(Node $expr): bool
    {
        static $pure = [
            Expr\ConstFetch::class, Expr\ClassConstFetch::class, Node\Scalar\String_::class,
            Node\Scalar\LNumber::class, Node\Scalar\DNumber::class, Node\Scalar\Encapsed::class,
            Node\Scalar\EncapsedStringPart::class, Node\Scalar\MagicConst::class,
            Expr\BinaryOp::class, Expr\UnaryMinus::class, Expr\UnaryPlus::class,
            Expr\BooleanNot::class, Expr\BitwiseNot::class,
            Expr\Cast\Int_::class, Expr\Cast\Double::class, Expr\Cast\String_::class,
            Expr\Cast\Bool_::class, Expr\Cast\Array_::class, Expr\Cast\Object_::class,
            Expr\Ternary::class, Expr\ArrayDimFetch::class, Expr\ConstFetch::class,
        ];
        if ($expr instanceof Expr\Variable) {
            return is_string($expr->name);
        }
        if ($expr instanceof Expr\Array_) {
            foreach ($expr->items as $item) {
                if ($item === null) {
                    continue;
                }
                if ($item->byRef) {
                    return false;
                }
                if ($item->key !== null && !self::isSideEffectFree($item->key)) {
                    return false;
                }
                if (!self::isSideEffectFree($item->value)) {
                    return false;
                }
            }
            return true;
        }
        $ok = false;
        foreach ($pure as $class) {
            if ($expr instanceof $class) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            return false;
        }
        // All sub-expressions must also be pure (e.g. both sides of a BinaryOp).
        foreach ($expr->getSubNodeNames() as $sub) {
            $child = $expr->$sub;
            if ($child instanceof Expr && !self::isSideEffectFree($child)) {
                return false;
            }
            if (is_array($child)) {
                foreach ($child as $c) {
                    if ($c instanceof Expr && !self::isSideEffectFree($c)) {
                        return false;
                    }
                }
            }
        }
        return true;
    }
}
