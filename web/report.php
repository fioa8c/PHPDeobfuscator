<?php

use PHPDeobfuscator\Analysis\CallFindings;
use PHPDeobfuscator\Analysis\BoundedRiskScan;
use PHPDeobfuscator\Analysis\DangerousCatalog;
use PHPDeobfuscator\Analysis\Finding;
use PHPDeobfuscator\Analysis\ReportFormatter;
use PHPDeobfuscator\Analysis\ReadableCode;
use PHPDeobfuscator\Deobfuscator;

/** Group equivalent findings while retaining each distinct, navigable location. */
function addOccurrence(array &$groups, array $finding, ?string $panel, int $line, ?string $context = null, array $evidence = [], ?int $maxLocations = null): void
{
    $key = serialize($finding);
    if (!isset($groups[$key])) {
        $groups[$key] = $finding + ['locations' => [], 'views' => []];
    }
    if ($panel !== null && $line > 0) {
        $location = ['panel' => $panel, 'line' => $line, 'context' => $context];
        $locationKey = serialize($location);
        if ($maxLocations === null || count($groups[$key]['locations']) < $maxLocations || isset($groups[$key]['locations'][$locationKey])) {
            $groups[$key]['locations'][$locationKey] = $location;
        } else {
            $groups[$key]['omittedLocations'] = ($groups[$key]['omittedLocations'] ?? 0) + 1;
        }
        foreach ($evidence as $entry) {
            if ($entry['line'] > 0 && $entry['line'] !== $line) {
                $location = $entry + ['panel' => $panel, 'context' => $context];
                $groups[$key]['locations'][serialize($location)] = $location;
            }
        }
    }
    $view = $panel ?? 'unlocated';
    $groups[$key]['views'][$view] = ($groups[$key]['views'][$view] ?? 0) + 1;
}

/** @return array{nodesLimited: bool, flowLimited: bool} */
function inspectRiskParts(array $tree, ?string $panel, array &$alerts): array
{
    return BoundedRiskScan::inspect($tree, static function (Finding $finding) use ($panel, &$alerts): void {
        addOccurrence($alerts, [
            'category' => $finding->category,
            'label' => $finding->label,
            'note' => $finding->note,
            'inferred' => false,
        ], $panel, $finding->line, substr($finding->context, 0, 160), maxLocations: 50);
    });
}

function inspectView(
    string $source,
    ?array $fallbackTree,
    string $panel,
    array &$alerts,
    array &$calls,
    array &$behaviors,
    ?ReadableCode $readable = null
): bool {
    $analyzer = new Deobfuscator();
    $report = (new ReportFormatter())->formatArray($analyzer->analyze($source, $fallbackTree));
    $location = $report['errors'] ? null : $panel;
    $resolvedAt = [];
    try {
        $parsed = $readable === null ? ($analyzer->parse($source) ?? []) : $readable->parse();
        $facts = (new CallFindings())->inspect($parsed, $readable);
    } catch (PhpParser\Error $error) {
        $facts = (new CallFindings())->inspect($fallbackTree ?? []);
        $location = null;
    }
    foreach ($facts['calls'] as $target => $lines) {
        $category = DangerousCatalog::lookup($target);
        foreach ($lines as $line) {
            $resolvedAt[$line] = ($resolvedAt[$line] ?? 0) + 1;
            addOccurrence($calls, ['target' => $target], $location, $line);
            // These primitives need argument-specific checks. Finding their name
            // alone is enough for the call list but not for a risk alert.
            if ($category !== null && !in_array($target, ['preg_replace', 'preg_filter', 'header'], true)) {
                addOccurrence($alerts, ['category' => $category, 'label' => $target, 'note' => null, 'inferred' => true], $location, $line);
            }
        }
    }
    foreach ($facts['behaviors'] as $entry) {
        $line = $entry['line'];
        $evidence = $entry['evidence'] ?? [];
        unset($entry['line'], $entry['evidence']);
        addOccurrence($behaviors, $entry, $location, $line, evidence: $evidence);
    }
    foreach ($report['sinks'] as $finding) {
        $line = $finding['line'];
        if ($finding['category'] === 'dispatch' && $finding['label'] === '$variable()'
            && ($resolvedAt[$line] ?? 0) > 0 && $finding['note'] === 'variable function') {
            $resolvedAt[$line]--;
            continue;
        }
        $data = ['category' => $finding['category'], 'label' => $finding['label'], 'note' => $finding['note'], 'inferred' => false];
        addOccurrence($alerts, $data, $location, $line, $finding['context']);
    }
    return (bool) $report['errors'];
}

function reportGroups(array $groups): array
{
    return array_map(static function (array $group): array {
        $locations = array_values($group['locations']);
        usort($locations, static fn(array $a, array $b): int => [$a['panel'], $a['line']] <=> [$b['panel'], $b['line']]);
        $group['locations'] = array_slice($locations, 0, 200);
        $group['omittedLocations'] = ($group['omittedLocations'] ?? 0) + count($locations) - count($group['locations']);
        return $group;
    }, array_values(array_slice($groups, 0, 200)));
}
