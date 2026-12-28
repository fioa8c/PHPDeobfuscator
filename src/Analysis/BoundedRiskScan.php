<?php

namespace PHPDeobfuscator\Analysis;

use PhpParser\Node;

/** Scan existing ASTs without reparsing, resolving values, or following taint flows. */
final class BoundedRiskScan
{
    private const BATCH_NODES = 1024;
    private const MAX_NODES = 400000;

    /** Return whether a traversal limit left nodes uninspected. */
    public static function inspect(array $tree, callable $emit): bool
    {
        $visitor = new SecurityAnalysisVisitor(trackTaint: false);
        $pending = [self::nodes($tree)];
        $visited = 0;
        while ($pending) {
            $node = array_pop($pending);
            if (is_array($node)) {
                $visitor->leaveNode($node[0]);
                continue;
            }
            if ($node instanceof \Generator) {
                if (!$node->valid()) {
                    continue;
                }
                $siblings = $node;
                $node = $siblings->current();
                $siblings->next();
                if ($siblings->valid()) {
                    $pending[] = $siblings;
                }
            }
            if ($visited === self::MAX_NODES) {
                self::flush($visitor, $emit);
                return true;
            }
            $visitor->enterNode($node);
            if (++$visited % self::BATCH_NODES === 0) {
                self::flush($visitor, $emit);
            }
            // Only scope nodes need a leave marker. Deep expression chains keep
            // just the pending siblings rather than a traversal frame per node.
            if ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike
                || $node instanceof Node\Stmt\Namespace_) {
                $pending[] = [$node];
            }
            foreach (array_reverse($node->getSubNodeNames()) as $name) {
                $child = $node->$name;
                if ($child instanceof Node) {
                    $pending[] = $child;
                } elseif (is_array($child) && $child !== []) {
                    $pending[] = self::nodes($child);
                }
            }
        }
        self::flush($visitor, $emit);
        return false;
    }

    private static function flush(SecurityAnalysisVisitor $visitor, callable $emit): void
    {
        foreach ($visitor->takeFindings()->getSinks() as $finding) {
            $emit($finding);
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
