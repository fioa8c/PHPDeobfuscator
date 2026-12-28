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

$operations = <<<'SOURCE'
<?php
$handle = curl_init($url);
curl_setopt_array($handle, [CURLOPT_CUSTOMREQUEST => 'POST']);
if ($includeBody) {
    curl_setopt($handle, CURLOPT_POSTFIELDS, $data);
}
curl_exec($handle);
$file = fopen($path, 'a');
fwrite($file, $data);
file_put_contents($path, $data, LOCK_EX | FILE_APPEND);
if ($reset) {
    $handle = curl_init('https://example.test/');
}
curl_exec($handle);
add_action('init', 'register_settings');
get_option('color');
add_filter('all_plugins', 'remove_entry');
function remove_entry($plugins) {
    unset($plugins['example']);
    return $plugins;
}
add_filter('site_transient_update_plugins', static function ($updates) {
    unset($updates->response['example']);
    return $updates;
});
SOURCE;
$operationFacts = (new CallFindings())->inspect($analyzer->parse($operations))['behaviors'];
$byKind = [];
foreach ($operationFacts as $fact) {
    $byKind[$fact['kind']][] = $fact;
}
$requests = $byKind['curl_transfer'] ?? [];
$stream = $byKind['stream_write'][0] ?? [];
$write = $byKind['file_write'][0] ?? [];

$deepSource = "<?php\nfunction deep_fixture() {\n    file_put_contents('test.txt', \$_POST['body']"
    . str_repeat(" . 'x'", 512) . ");\n}\nunlink('test.txt');";
$deepAlerts = [];
$deepLimited = inspectRiskParts($analyzer->parse($deepSource), 'original', $deepAlerts);
$deepAlerts = reportGroups($deepAlerts);

$argumentFlow = <<<'PHP'
<?php
$body = file_get_contents('php://input');
$cache = [];
if ($save) {
    foreach (explode(',', $body) as $item) {
        $cache[] = $item;
        store_fixture(serialize($cache));
    }
    exit;
} else {
    header('X-Items: ' . count($cache));
}
file_put_contents('local.txt', identity_fixture('literal'));
dispatch_fixture($_SERVER['REMOTE_ADDR']);
function store_fixture($data) { file_put_contents('stored.txt', $data); }
function identity_fixture($data) { return $data; }
function dispatch_fixture($data) { format_fixture($data); }
function format_fixture($data) { pack('C', $data); }
identity_fixture($body);
PHP;
$argumentAlerts = [];
$argumentCoverage = inspectRiskParts($analyzer->parse($argumentFlow), 'original', $argumentAlerts);
$argumentAlerts = reportGroups($argumentAlerts);

$dynamicFileSource = <<<'PHP'
<?php
function file_fixture($save) {
    if ($save) {
        $handle = @fopen($_POST['path'], 'w');
        fwrite($handle, $_POST['value']);
        fclose($handle);
    }
    $handle = fopen($_POST['path'], 'r');
    fread($handle, 32);
    fclose($handle);
    fread($handle, 32);
    file_get_contents($_POST['other']);
}
function unrelated_fixture() {
    file_get_contents($_POST['path']);
}
PHP;
$dynamicFileAlerts = [];
$dynamicFileCoverage = inspectRiskParts($analyzer->parse($dynamicFileSource), 'original', $dynamicFileAlerts);
$dynamicReadbacks = array_values(array_filter(reportGroups($dynamicFileAlerts), static fn(array $alert): bool =>
    $alert['category'] === 'file_readback'
));

$transferSource = <<<'PHP'
<?php
$temporary = @tempnam('/tmp', 'fixture');
$alias = $temporary;
if (@copy($_POST['source'], $temporary)) {
    file_get_contents($alias);
    rename($alias, 'moved.txt');
    file_get_contents('moved.txt');
    file_get_contents($temporary);
    unlink('moved.txt');
    file_get_contents('moved.txt');
} else {
    file_get_contents($alias);
}
PHP;
$transferAlerts = [];
$transferCoverage = inspectRiskParts($analyzer->parse($transferSource), 'original', $transferAlerts);
$transferReadbacks = [];
foreach (reportGroups($transferAlerts) as $alert) {
    if ($alert['category'] === 'file_readback') {
        foreach ($alert['locations'] as $location) {
            $transferReadbacks[$location['line']] = $alert['note'];
        }
    }
}

$concatSource = <<<'PHP'
<?php
function path_fixture($base, $name, $other) {
    file_put_contents($base . ($name . '.txt'), $_POST['body']);
    copy(($base . $name) . '.txt', $base . '/copy.txt');
    rename($base . '/copy.txt', $base . '/moved.txt');
    file_get_contents($base . '/moved.txt');
    file_get_contents($base . '/copy.txt');
    $base = $other;
    file_get_contents($base . '/moved.txt');
    $out = fopen('cache' . '/literal.txt', 'w');
    fwrite($out, $_POST['body']);
    rename('cache/literal.txt', $base . '/second.txt');
    file_get_contents($base . '/second.txt');
}
PHP;
$concatAlerts = [];
$concatCoverage = inspectRiskParts($analyzer->parse($concatSource), 'original', $concatAlerts);
$concatReads = [];
foreach (reportGroups($concatAlerts) as $alert) {
    if ($alert['category'] === 'file_readback') {
        array_push($concatReads, ...array_column($alert['locations'], 'line'));
    }
}
sort($concatReads);

$persistentSource = <<<'PHP'
<?php
$stored = load_fixture('shared.txt');
if ($stored === false) {
    $stored = [];
} else {
    $stored = unserialize($stored);
}
redirect_fixture($stored);
unserialize(load_fixture('unrelated.txt'));
if ($save) {
    save_fixture('shared.txt', $_POST['value']);
    exit;
}
function save_fixture($path, $payload) { file_put_contents($path, trim($payload)); }
function load_fixture($path) { $response = file_get_contents($path); return trim($response); }
function redirect_fixture($value) { header($value); }
PHP;
$persistentAlerts = [];
$persistentCoverage = inspectRiskParts($analyzer->parse($persistentSource), 'original', $persistentAlerts);
$persistentByLine = [];
foreach (reportGroups($persistentAlerts) as $alert) {
    foreach ($alert['locations'] as $location) {
        $persistentByLine[$location['line']] = $alert['note'];
    }
}

return [
    'partial risk scan matches concatenated paths and invalidates reassigned components' =>
        $concatCoverage === ['nodesLimited' => false, 'flowLimited' => false] && $concatReads === [6, 13],
    'partial risk scan follows copied and renamed temporary content without retaining removed paths' =>
        $transferCoverage === ['nodesLimited' => false, 'flowLimited' => false] && $transferReadbacks === [
            5 => 'tainted by file transfer copy temporary from request-selected file ($_POST)',
            7 => 'tainted by file transfer rename temporary from request-selected file ($_POST)',
        ],
    'partial risk scan correlates dynamic file handles without matching closed handles, other paths or scopes' =>
        $dynamicFileCoverage === ['nodesLimited' => false, 'flowLimited' => false]
        && count($dynamicReadbacks) === 1 && $dynamicReadbacks[0]['label'] === 'fread'
        && $dynamicReadbacks[0]['note'] === 'tainted by dynamic file $_POST[path] from $_POST'
        && array_column($dynamicReadbacks[0]['locations'], 'line') === [9],
    'partial risk scan links matching files across branches and leaves unrelated reads alone' =>
        $persistentCoverage === ['nodesLimited' => false, 'flowLimited' => false]
        && ($persistentByLine[6] ?? null) === 'tainted by persisted file shared.txt from $_POST'
        && array_key_exists(9, $persistentByLine) && $persistentByLine[9] === null
        && ($persistentByLine[16] ?? null) === 'non-literal arg; tainted by persisted file shared.txt from $_POST',
    'partial risk scan follows foreach values, element writes and direct calls without leaking exiting branches' =>
        $argumentCoverage === ['nodesLimited' => false, 'flowLimited' => false]
        && array_map(static fn(array $alert): array => [$alert['label'], $alert['note']], $argumentAlerts) === [
            ['header', 'non-literal arg'],
            ['file_put_contents', null],
            ['file_put_contents', 'tainted by request body (php://input)'],
            ['pack', 'tainted by $_SERVER'],
        ],
    'partial risk scan traces deep expressions and preserves scope' => $deepLimited === ['nodesLimited' => false, 'flowLimited' => false]
        && array_column($deepAlerts, 'label') === ['file_put_contents', 'unlink']
        && $deepAlerts[0]['note'] === 'tainted by $_POST'
        && array_column(array_column($deepAlerts, 'locations'), 0) === [
            ['panel' => 'original', 'line' => 3, 'context' => 'in-function:deep_fixture'],
            ['panel' => 'original', 'line' => 5, 'context' => 'auto-exec'],
        ],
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
    'curl configuration and conditional body evidence' => ($requests[0]['method'] ?? null) === 'POST'
        && $requests[0]['destination'] === 'dynamic' && $requests[0]['conditional_body']
        && array_column($requests[0]['evidence'], 'line') === [2, 3, 5],
    'curl handles are forgotten after a conditional replacement' => ($requests[1]['destination'] ?? null) === 'unknown'
        && !isset($requests[1]['method']),
    'file behavior includes append and open evidence' => ($stream['mode'] ?? null) === 'append'
        && $stream['destination'] === 'dynamic' && $stream['evidence'][0]['line'] === 8
        && ($write['mode'] ?? null) === 'append',
    'named callback and update removal have evidence' => isset($byKind['plugin_list_remove'][0]['evidence'][0])
        && isset($byKind['plugin_updates_remove'][0]['evidence'][0]),
    'generic hooks and option reads are contextual' => isset($byKind['hook'], $byKind['option_read'])
        && in_array('hook', CallFindings::CONTEXT_KINDS, true)
        && in_array('option_read', CallFindings::CONTEXT_KINDS, true)
        && !in_array('plugin_list_remove', CallFindings::CONTEXT_KINDS, true),
];
