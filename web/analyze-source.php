<?php

use PHPDeobfuscator\Pipeline;
use PHPDeobfuscator\Analysis\ReadableCode;
use PHPDeobfuscator\Analysis\CallFindings;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/report.php';

const MAX_PREVIEW_BYTES = 1024 * 1024;
const MAX_PREVIEW_LINES = 20000;
const MAX_INSPECT_SOURCE_BYTES = 256 * 1024;

function analyzeSource(string $source, callable $emit): void
{
    try {
        if (!str_contains($source, '<?')) {
            $emit(['error' => 'no_php']);
            return;
        }
        $originalAlerts = [];
        $originalCoverage = [];
        [$tree, $code] = Pipeline::deobfuscate(
            $source,
            'sample.php',
            onStage: static function (string $stage) use ($emit): void {
                $emit(['stage' => $stage]);
            },
            onParsed: static function (array $tree) use (&$originalAlerts, &$originalCoverage): void {
                $originalCoverage = inspectRiskParts($tree, 'original', $originalAlerts);
            }
        );

        $outputBytes = strlen($code);
        $outputLines = substr_count($code, "\n") + 1;
        $codeTruncated = $outputBytes > MAX_PREVIEW_BYTES || $outputLines > MAX_PREVIEW_LINES;
        // Reuse both ASTs when reparsing the complete views would be too expensive.
        $inspectionPartial = $codeTruncated || strlen($source) > MAX_INSPECT_SOURCE_BYTES;
        $inspectionBudgetReached = false;
        $inspectionFlowLimited = false;
        $alerts = [];
        $calls = [];
        $behaviors = [];
        $changes = [];
        $emit(['stage' => 'inspect']);
        if ($inspectionPartial) {
            $alerts = $originalAlerts;
            // Decoded AST attributes still refer to input positions, not the printed preview.
            $decodedCoverage = inspectRiskParts($tree, null, $alerts);
            $inspectionBudgetReached = $decodedCoverage['nodesLimited'] || $originalCoverage['nodesLimited'];
            $inspectionFlowLimited = $decodedCoverage['flowLimited'] || $originalCoverage['flowLimited'];
            $limitedLocations = true;
        } else {
            unset($originalAlerts);
            $readable = new ReadableCode($code);
            $limitedLocations = inspectView($code, $tree, 'decoded', $alerts, $calls, $behaviors, $readable);
            $limitedLocations = inspectView($source, null, 'original', $alerts, $calls, $behaviors) || $limitedLocations;
            $preview = $readable->render();
            if (strlen($preview['code']) <= MAX_PREVIEW_BYTES && substr_count($preview['code'], "\n") < MAX_PREVIEW_LINES) {
                $code = $preview['code'];
                $changes = $preview['changes'];
            }
        }
        if ($codeTruncated) {
            $code = substr($code, 0, MAX_PREVIEW_BYTES);
            $lines = explode("\n", $code, MAX_PREVIEW_LINES + 1);
            if (count($lines) > MAX_PREVIEW_LINES) {
                array_pop($lines);
                $code = implode("\n", $lines);
            }
        }

        $context = array_filter($behaviors, static fn(array $group): bool =>
            in_array($group['kind'], CallFindings::CONTEXT_KINDS, true)
        );
        $behaviors = array_diff_key($behaviors, $context);
        $emit([
            'result' => [
                'code' => $code,
                'changes' => $changes,
                'alerts' => reportGroups($alerts),
                'calls' => reportGroups($calls),
                'callCount' => count($calls),
                'behaviors' => reportGroups($behaviors),
                'behaviorCount' => count($behaviors),
                'context' => reportGroups($context),
                'contextCount' => count($context),
                'alertCount' => count($alerts),
                'limitedLocations' => $limitedLocations,
                'codeTruncated' => $codeTruncated,
                'inspectionSkipped' => false,
                'inspectionPartial' => $inspectionPartial,
                'inspectionBudgetReached' => $inspectionBudgetReached,
                'inspectionFlowLimited' => $inspectionFlowLimited,
            ],
        ]);
    } catch (PhpParser\Error $error) {
        $emit(['error' => 'syntax', 'line' => $error->getStartLine()]);
    } catch (Throwable $error) {
        $emit(['error' => 'analysis_failed']);
    }
}
