<?php

namespace PHPDeobfuscator\Analysis;

use PhpParser\Node;

/** Iterative preorder traversal. The enter callback can return false to prune a subtree. */
final class AstWalk
{
    /** Return true if the node budget prevented a visit. */
    public static function walk(array $tree, callable $enter, ?callable $leave = null, ?int &$remaining = null): bool
    {
        $pending = [self::nodes($tree)];
        while ($pending) {
            $node = array_pop($pending);
            if (is_array($node)) {
                $leave($node[0]);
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
            if ($remaining === 0) {
                return true;
            }
            if ($remaining !== null) {
                $remaining--;
            }
            $descend = $enter($node) !== false;
            // Deep expression chains keep only pending siblings, not a frame per node.
            if ($leave !== null && ($node instanceof Node\FunctionLike || $node instanceof Node\Stmt\ClassLike
                || $node instanceof Node\Stmt\Namespace_ || $node instanceof Node\Stmt\If_
                || $node instanceof Node\Stmt\Switch_)) {
                $pending[] = [$node];
            }
            if (!$descend) {
                continue;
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
        return false;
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
