<?php

use PHPDeobfuscator\Pipeline;
use PHPDeobfuscator\Analysis\ReadableCode;
use PHPDeobfuscator\Analysis\CallFindings;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/report.php';

function analyzeSource(string $source, callable $emit): void
{
    try {
        if (!str_contains($source, '<?')) {
            $emit(['error' => 'no_php']);
            return;
        }
        [$tree, $code] = Pipeline::deobfuscate(
            $source,
            'sample.php',
            onStage: static function (string $stage) use ($emit): void {
                $emit(['stage' => $stage]);
            }
        );

        if (strlen($code) > 1024 * 1024 || substr_count($code, "\n") > 20000) {
            $emit(['error' => 'output_limit']);
            return;
        }

        $emit(['stage' => 'inspect']);
        $alerts = [];
        $calls = [];
        $behaviors = [];
        $readable = new ReadableCode($code);
        $limitedLocations = inspectView($code, $tree, 'decoded', $alerts, $calls, $behaviors, $readable);
        $limitedLocations = inspectView($source, null, 'original', $alerts, $calls, $behaviors) || $limitedLocations;
        $preview = $readable->render();
        if (strlen($preview['code']) <= 1024 * 1024) {
            $code = $preview['code'];
        } else {
            $preview['changes'] = [];
        }

        $context = array_filter($behaviors, static fn(array $group): bool =>
            in_array($group['kind'], CallFindings::CONTEXT_KINDS, true)
        );
        $behaviors = array_diff_key($behaviors, $context);
        $emit([
            'result' => [
                'code' => $code,
                'changes' => $preview['changes'],
                'alerts' => reportGroups($alerts),
                'calls' => reportGroups($calls),
                'callCount' => count($calls),
                'behaviors' => reportGroups($behaviors),
                'behaviorCount' => count($behaviors),
                'context' => reportGroups($context),
                'contextCount' => count($context),
                'alertCount' => count($alerts),
                'limitedLocations' => $limitedLocations,
            ],
        ]);
    } catch (PhpParser\Error $error) {
        $emit(['error' => 'syntax', 'line' => $error->getStartLine()]);
    } catch (Throwable $error) {
        $emit(['error' => 'analysis_failed']);
    }
}
