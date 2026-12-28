<?php

namespace PHPDeobfuscator\Analysis;

use PhpParser\Node;

/** Scan existing ASTs without reparsing, resolving values, or following taint flows. */
final class BoundedRiskScan
{
    private const BATCH_NODES = 1024;
    private const MAX_NODES = 250000;
    private const MAX_DEPTH = 256;

    /** Return whether a traversal limit left nodes uninspected. */
    public static function inspect(array $tree, callable $emit): bool
    {
        $visitor = new SecurityAnalysisVisitor(trackTaint: false);
        $stack = [[null, self::nodes($tree)]];
        $visited = 0;
        $limited = false;
        while ($stack) {
            [$parent, $children] = $stack[count($stack) - 1];
            if (!$children->valid()) {
                array_pop($stack);
                if ($parent !== null) {
                    $visitor->leaveNode($parent);
                }
                continue;
            }
            if ($visited === self::MAX_NODES) {
                $limited = true;
                break;
            }
            $node = $children->current();
            $children->next();
            $visitor->enterNode($node);
            if (++$visited % self::BATCH_NODES === 0) {
                self::flush($visitor, $emit);
            }
            $descendants = self::children($node);
            if (count($stack) === self::MAX_DEPTH) {
                $limited = $descendants->valid() || $limited;
                $visitor->leaveNode($node);
                continue;
            }
            $stack[] = [$node, $descendants];
        }
        self::flush($visitor, $emit);
        return $limited;
    }

    private static function flush(SecurityAnalysisVisitor $visitor, callable $emit): void
    {
        foreach ($visitor->takeFindings()->getSinks() as $finding) {
            $emit($finding);
        }
    }

    private static function children(Node $node): \Generator
    {
        foreach ($node->getSubNodeNames() as $name) {
            $child = $node->$name;
            if ($child instanceof Node) {
                yield $child;
            } elseif (is_array($child)) {
                yield from self::nodes($child);
            }
        }
    }

    private static function nodes(array $nodes): \Generator
    {
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                yield $node;
            }
        }
    }
}
