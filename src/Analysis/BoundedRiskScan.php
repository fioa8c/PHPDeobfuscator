<?php

namespace PHPDeobfuscator\Analysis;

use PhpParser\Node;

/** Scan and trace data flow directly on existing ASTs. */
final class BoundedRiskScan
{
    private const BATCH_NODES = 1024;
    private const MAX_NODES = 400000;
    private const FLOW_NODES = 2000000;

    /** @return array{nodesLimited: bool, flowLimited: bool} */
    public static function inspect(array $tree, callable $emit): array
    {
        $visitor = new SecurityAnalysisVisitor(flowBudget: self::FLOW_NODES, reportSources: false);
        $visitor->beforeTraverse($tree);
        $remaining = self::MAX_NODES;
        $visited = 0;
        $nodesLimited = AstWalk::walk($tree, static function (Node $node) use ($visitor, $emit, &$visited): void {
            $visitor->enterNode($node);
            if (++$visited % self::BATCH_NODES === 0) {
                self::flush($visitor, $emit);
            }
        }, $visitor->leaveNode(...), $remaining);
        self::flush($visitor, $emit);
        return ['nodesLimited' => $nodesLimited, 'flowLimited' => $visitor->flowLimited()];
    }

    private static function flush(SecurityAnalysisVisitor $visitor, callable $emit): void
    {
        foreach ($visitor->takeFindings()->getSinks() as $finding) {
            $emit($finding);
        }
    }
}
