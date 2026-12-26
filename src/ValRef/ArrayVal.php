<?php

namespace PHPDeobfuscator\ValRef;

use PHPDeobfuscator\Exceptions\UnknownValueException;
use PHPDeobfuscator\Utils;
use PHPDeobfuscator\ValRef;

class ArrayVal extends AbstractValRef
{
    /**
     * Most elements getValue() will expand, nested ones included. `$a = [$a, $a]`
     * shares its halves here, but its value doubles in size with every repeat.
     */
    private const MAX_EXPANDED = 500000;

    private $backingArray;

    /** True once copied: elements outside $own may belong to another array too. */
    private bool $shared = false;

    /** @var array<int|string, true> Elements known to belong to this array only. */
    private array $own = [];

    /**
     * Most elements that copies of one array may hold in total. Writing to a
     * copy makes PHP duplicate its table, so a few hundred one-line copies of a
     * huge array would exhaust memory.
     */
    private const MAX_COPIED = 10000000;

    /** Elements copied so far; one counter for an array and all its copies. */
    private ?\ArrayObject $copied = null;

    public function __construct(array $items = array())
    {
        $this->backingArray = $items;
    }

    protected function &backingArray()
    {
        return $this->backingArray;
    }

    protected function getValueImpl()
    {
        static $depth = 0;
        static $expanded = 0;
        if ($depth === 0) {
            $expanded = 0;
        }
        $depth++;
        try {
            $value = array();
            foreach ($this->backingArray() as $name => $ref) {
                if (++$expanded > self::MAX_EXPANDED) {
                    throw new UnknownValueException("Array value too large");
                }
                $value[$name] = $ref->getValue();
            }
            return $value;
        } finally {
            $depth--;
        }
    }

    public function arrayFetch($dim)
    {
        $this->checkMutable();
        if ($dim === null) {
            $dim = '';
        }
        if (!isset($this->backingArray()[$dim])) {
            return null;
        }
        $ref = $this->backingArray()[$dim];
        if ($this->shared && !isset($this->own[$dim])) {
            // The caller may modify the element in place: separate it first.
            // References and objects stay shared, as in a PHP array copy.
            if ($ref instanceof ArrayVal) {
                $ref = $ref->copy() ?? UnknownValRef::$INSTANCE;
            } elseif ($ref instanceof ScalarValue) {
                $ref = clone $ref;
            }
            $this->backingArray()[$dim] = $ref;
            $this->own[$dim] = true;
        }
        return $ref;
    }

    public function arrayAssign($dim, ValRef $valRef)
    {
        if ($dim === null) {
            $this->backingArray()[] = $valRef;
        } else {
            $this->backingArray()[$dim] = $valRef;
            if ($this->shared) {
                $this->own[$dim] = true;
            }
        }
    }

    /**
     * A copy with PHP's by-value semantics: writing to either array does not
     * change the other. Elements are only separated when fetched, so copying a
     * large or heavily shared array is cheap. Null once MAX_COPIED is exceeded.
     */
    public function copy(): ?ArrayVal
    {
        $this->copied ??= new \ArrayObject([0]);
        $this->copied[0] += count($this->backingArray);
        if ($this->copied[0] > self::MAX_COPIED) {
            return null;
        }
        $result = new ArrayVal($this->backingArray);
        $result->copied = $this->copied;
        $result->shared = true;
        $result->setMutable($this->isMutable());
        $this->shared = true;
        $this->own = [];
        return $result;
    }

    /**
     * Run array_push() or a similar builtin on this array. Elements are moved
     * around as they are, so they need not be known. Null if nothing was done.
     *
     * @param string $function one of push, pop, shift, unshift, splice
     * @return ?ValRef what the builtin returns
     */
    public function modify(string $function, array $args): ?ValRef
    {
        $this->checkMutable();
        if (static::class !== self::class) {
            return null;
        }
        if ($function !== 'push' && $function !== 'pop') {
            // These take time in proportion to the array.
            $this->copied ??= new \ArrayObject([0]);
            $this->copied[0] += count($this->backingArray) + count($args[2] ?? []);
            if ($this->copied[0] > self::MAX_COPIED) {
                return null;
            }
        }
        $result = ('array_' . $function)($this->backingArray, ...$args);
        // Positions have changed, and inserted or removed elements may belong
        // to another array too: separate each one when it is fetched.
        $this->shared = true;
        $this->own = [];
        if ($result instanceof ValRef) {
            return Utils::copyValue($result) ?? UnknownValRef::$INSTANCE;
        }
        if (is_array($result)) {
            $removed = new ArrayVal($result);
            $removed->copied = $this->copied;
            $removed->shared = true;
            return $removed;
        }
        return new ScalarValue($result);
    }

    /** @return ValRef[] the elements themselves, for modify() */
    public function getElements(): array
    {
        $this->checkMutable();
        $this->shared = true;
        $this->own = [];
        return $this->backingArray;
    }

    public function isEmpty(): bool
    {
        return !$this->backingArray();
    }

    public function arrayUnset($dim)
    {
        unset($this->backingArray()[$dim]);
    }

    public function __toString()
    {
        // Arrays can contain references to themselves; this is only used for
        // diagnostics, so cut the recursion short rather than overflow the stack.
        static $depth = 0;
        if ($depth >= 3) {
            return 'Array(...)';
        }
        $depth++;
        try {
            $arr = $this->backingArray();
            return 'Array(' . implode(', ', array_map(function ($key) use (&$arr) {
                return "$key => " . $arr[$key];
            }, array_keys($arr))) . ')';
        } finally {
            $depth--;
        }
    }

    public function __clone()
    {
        foreach($this->backingArray() as $name => &$ref) {
            $ref = clone $ref;
        }
        $this->shared = false;
        $this->own = [];
    }
}
