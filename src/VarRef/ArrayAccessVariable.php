<?php

namespace PHPDeobfuscator\VarRef;

use PHPDeobfuscator\Exceptions\BadValueException;
use PHPDeobfuscator\Scope;
use PHPDeobfuscator\ValRef;
use PHPDeobfuscator\ValRef\ByReference;
use PHPDeobfuscator\ValRef\UnknownValRef;
use PHPDeobfuscator\VarRef;

class ArrayAccessVariable implements VarRef
{
    private $arr;
    private $dim;

    public function __construct(VarRef $array, $dim)
    {
        $this->arr = $array;
        $this->dim = $dim;
    }

    public function getValue(Scope $scope)
    {
        $arrVal = $this->arr->getValue($scope);
        if ($arrVal !== null && !$arrVal->isMutable()) {
            return $arrVal->arrayFetch($this->dim);
        }
        return null;
    }

    public function assignValue(Scope $scope, ValRef $valRef)
    {
        $arrVal = $this->arr->getValue($scope);
        if ($arrVal === null || $this->arr->getValue($scope) !== $arrVal) {
            // Either there is no container yet (`$a["x"]["y"] = 1` creates
            // $a["x"]), or it was built for this read and is not stored in the
            // variable. A write would be lost: the container is now unknown.
            return !($this->arr instanceof LiteralName)
                && $this->arr->assignValue($scope, UnknownValRef::$INSTANCE);
        }
        try {
            $arrVal->arrayAssign($this->dim, $valRef);
            return true;
        } catch (BadValueException | \TypeError $e) {
            // Can't model the write (e.g. string offset with a string key):
            // from here on the whole container is unknown, for every variable
            // that shares it (`global $t`).
            $arrVal->setMutable(true);
            if ($arrVal instanceof ByReference) {
                // Keep the reference itself: only what it points to changed.
                return true;
            }
            return $this->arr->assignValue($scope, UnknownValRef::$INSTANCE);
        }
    }

    public function unsetVar(Scope $scope)
    {
        $arrVal = $this->arr->getValue($scope);
        if ($arrVal !== null) {
            $arrVal->arrayUnset($this->dim);
        }
    }

    public function __toString()
    {
        return "{$this->arr}[{$this->dim}]";
    }
}
