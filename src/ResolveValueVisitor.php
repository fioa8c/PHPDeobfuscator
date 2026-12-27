<?php

namespace PHPDeobfuscator;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

use PHPDeobfuscator\ValRef\ArrayVal;
use PHPDeobfuscator\ValRef\ByReference;
use PHPDeobfuscator\ValRef\ObjectVal;
use PHPDeobfuscator\ValRef\ScalarValue;
use PHPDeobfuscator\ValRef\UnknownValRef;

class ResolveValueVisitor extends \PhpParser\NodeVisitorAbstract
{
    private $resolver;

    public function __construct(Resolver $resolver)
    {
        $this->resolver = $resolver;
    }

    private function getConstant($name)
    {
        $lower = strtolower($name);
        if ($lower === 'null') {
            return new ScalarValue(null);
        }
        if ($lower === 'true') {
            return new ScalarValue(true);
        }
        if ($lower === 'false') {
            return new ScalarValue(false);
        }
        return $this->resolver->getConstant($name);
    }

    public function leaveNode(Node $node)
    {
        if ($node instanceof Expr) {
            try {
                $this->eagerSetValue($node);
            } catch (Exceptions\BadValueException $e) {
            }
        }
    }

    private function eagerSetValue(Expr $expr)
    {
        if ($expr->hasAttribute(AttrName::VALUE)) {
            return;
        }
        $value = null;
        if ($expr instanceof Expr\ConstFetch) {
            if (!$expr->name->getAttribute(AttrName::CONSTANT_CONTEXT)) {
                $value = $this->getConstant($expr->name->toString());
            }
        } elseif ($expr instanceof Expr\Array_) {
            $valArray = array();
            foreach ($expr->items as $item) {
                if ($item === null) {
                    // Only a destructuring pattern can have a hole: `[, $b] = ...`
                    throw new Exceptions\UnknownValueException("Not an array literal");
                }
                if ($item->unpack) {
                    // A spread can append any number of entries or overwrite string keys.
                    return;
                }
                try {
                    if ($item->byRef) {
                        $valRef = new ByReference($this->resolver->resolveVariable($item->value),
                            $this->resolver->getCurrentScope());
                    } else {
                        $valRef = Utils::getValueRef($item->value);
                    }
                    if (!$item->byRef && !($item->value instanceof Scalar)) {
                        $valRef = Utils::copyValue($valRef) ?? UnknownValRef::$INSTANCE;
                    }
                } catch (Exceptions\UnknownValueException $e) {
                    // Allow for partially known arrays (don't bomb out if
                    // there's an unknown, instead just mark as unknown)
                    $valRef = UnknownValRef::$INSTANCE;
                }
                if ($item->key === null) {
                    $valArray[] = $valRef;
                } else {
                    $valArray[Utils::arrayKey(Utils::getValue($item->key))] = $valRef;
                }
            }
            $value = new ArrayVal($valArray);
        } elseif ($expr instanceof Scalar\String_) {
            $value = new ScalarValue($expr->value);
        } elseif ($expr instanceof Scalar\DNumber) {
            $value = new ScalarValue($expr->value);
        } elseif ($expr instanceof Scalar\LNumber) {
            $value = new ScalarValue($expr->value);
        } elseif ($expr instanceof Expr\New_) {
            $class = null;
            if ($expr->class instanceof Expr) {
                $nameRef = Utils::getValueRef($expr->class);
                if ($nameRef !== null && !$nameRef->isMutable()) {
                    $name = $nameRef->getValue();
                }
            } elseif ($expr->class instanceof Node\Name) {
                $class = $expr->class->toString();
            }
            // else: an anonymous class (Stmt\Class_) — value unknown, leave $class null
            if ($class != null) {
                if (strtolower($class) === 'stdclass') {
                    $value = new ObjectVal();
                }
            }
        } elseif ($expr instanceof Expr\ErrorSuppress) {
            $value = Utils::getValueRef($expr->expr);
        } elseif ($expr instanceof Expr\ArrayDimFetch && $expr->var instanceof Expr\Array_
            && $expr->dim !== null && $expr->getAttribute(AttrName::LVALUE) !== true
            && Utils::isSideEffectFree($expr)) {
            $array = Utils::getValueRef($expr->var);
            if ($array instanceof ArrayVal) {
                // A different element can still cause a diagnostic on access
                // or evaluation. Require the entire temporary array to be known.
                $array->getValue();
                $value = $array->arrayFetch(Utils::arrayKey(Utils::getValue($expr->dim)));
            }
        }
        if ($value === null) {
            // Try resolving any variable references
            $varRef = $this->resolver->resolveVariable($expr);
            $value = $varRef->getValue($this->resolver->getCurrentScope());
        }
        if ($value !== null) {
            $expr->setAttribute(AttrName::VALUE, $value);
        }
    }

}
