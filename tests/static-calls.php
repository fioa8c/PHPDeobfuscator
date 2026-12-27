<?php

use PHPDeobfuscator\Analysis\CallFindings;
use PHPDeobfuscator\Analysis\ReadableCode;
use PHPDeobfuscator\Deobfuscator;

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/web/report.php';

$source = <<<'SOURCE'
<?php
class LookupText {
    private static $prefix;

    static function setup($prefix) { self::$prefix = $prefix; }

    static function build($text) {
        $output = self::$prefix;
        for ($i = 0; $i < strlen($text); $i++) {
            $output .= $text[$i];
        }
        return $output;
    }
}

function label($key) {
    static $map;
    if (is_array($key)) {
        $map = $key;
        return;
    }
    return isset($map[$key]) ? $map[$key] : '';
}

LookupText::setup('wp_');
label(array_combine(str_split('ab'), explode('|', LookupText::build('remote_get|_helper'))));
(label('a'))($url);
(label('a'))($other);
function unsupported() { unknown_helper(); return 'wp_remote_get'; }
(unsupported())($url);
echo LookupText::build('name');
SOURCE;

$analyzer = new Deobfuscator();
$facts = (new CallFindings())->inspect($analyzer->parse($source));
$alerts = $calls = $behaviors = [];
inspectView($source, null, 'original', $alerts, $calls, $behaviors);
$alerts = reportGroups($alerts);
$resolved = $alerts[0] ?? [];
$unresolved = $alerts[1] ?? [];

$readable = new ReadableCode($source);
(new CallFindings())->inspect($readable->parse(), $readable);
$rendered = $readable->render();
$ambiguous = $source . "\nif (\$flag) label(['a' => 'other']);\n(label('a'))(\$url);";
$reconfigured = new ReadableCode($ambiguous);
(new CallFindings())->inspect($reconfigured->parse(), $reconfigured);
$multiline = "<?php\n(('str'\n . 'len'))('abc');\n(\$callee = 'strlen')('abc');";
$multilineCode = new ReadableCode($multiline);
(new CallFindings())->inspect($multilineCode->parse(), $multilineCode);
$multilineView = $multilineCode->render();

return [
    'static call targets' => count($facts['calls']) === 1
        && count($facts['calls']['wp_remote_get'] ?? []) === 2,
    'network behavior' => array_column($facts['behaviors'], 'kind') === ['remote_get', 'remote_get'],
    'grouped evidence' => ($resolved['label'] ?? null) === 'wp_remote_get'
        && ($resolved['views']['original'] ?? null) === 2 && count($resolved['locations']) === 2,
    'unsupported callee' => ($unresolved['label'] ?? null) === '$variable()'
        && ($unresolved['views']['original'] ?? null) === 1,
    'readable call targets' => substr_count($rendered['code'], '\\wp_remote_get(') === 2
        && str_contains($rendered['code'], '(unsupported())($url);'),
    'readable helper values' => str_contains($rendered['code'], 'echo "wp_name";')
        && array_count_values(array_column($rendered['changes'], 'kind')) === ['value' => 2, 'call' => 2],
    'late table changes' => !str_contains($reconfigured->render()['code'], '\\wp_remote_get('),
    'multiline call and side effects' => str_contains($multilineView['code'], "\\strlen\n('abc');")
        && str_contains($multilineView['code'], '($callee = ')
        && substr_count($multiline, "\n") === substr_count($multilineView['code'], "\n"),
];
