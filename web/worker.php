<?php

use PHPDeobfuscator\Pipeline;
use PHPDeobfuscator\Analysis\ReadableCode;

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/report.php';

function emitEvent(array $event): void
{
    echo json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";
    flush();
}

try {
    $source = stream_get_contents(STDIN);
    if (!str_contains($source, '<?')) {
        emitEvent(['error' => 'no_php']);
        exit;
    }
    [$tree, $code] = Pipeline::deobfuscate(
        $source,
        'sample.php',
        onStage: static function (string $stage): void {
            emitEvent(['stage' => $stage]);
        }
    );

    if (strlen($code) > 1024 * 1024 || substr_count($code, "\n") > 20000) {
        emitEvent(['error' => 'output_limit']);
        exit;
    }

    emitEvent(['stage' => 'inspect']);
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

    emitEvent([
        'result' => [
            'code' => $code,
            'changes' => $preview['changes'],
            'alerts' => reportGroups($alerts),
            'calls' => reportGroups($calls),
            'callCount' => count($calls),
            'behaviors' => reportGroups($behaviors),
            'behaviorCount' => count($behaviors),
            'alertCount' => count($alerts),
            'limitedLocations' => $limitedLocations,
        ],
    ]);
} catch (PhpParser\Error $error) {
    emitEvent(['error' => 'syntax', 'line' => $error->getStartLine()]);
} catch (Throwable $error) {
    emitEvent(['error' => 'analysis_failed']);
}
