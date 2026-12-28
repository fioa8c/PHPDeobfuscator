<?php

// Run the web worker on synthetic inputs and inspect its output as text.
function webAnalysis(string $code): array
{
    $process = proc_open(
        [PHP_BINARY, __DIR__ . '/../web/worker.php'],
        [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
        $pipes
    );
    if (!is_resource($process)) {
        return [];
    }
    fwrite($pipes[0], "<?php\n" . $code);
    fclose($pipes[0]);
    $result = [];
    while (($line = fgets($pipes[1])) !== false) {
        $event = json_decode($line, true);
        $result = $event['result'] ?? $result;
    }
    fclose($pipes[1]);
    return proc_close($process) === 0 ? $result : [];
}

function webDecode(string $code): string
{
    return webAnalysis($code)['code'] ?? '';
}

$marker = 'phpry-bench-alpha';
$base64 = base64_encode($marker);
$compressed = base64_encode(gzdeflate($marker));
$fragment = base64_encode('echo "' . $marker . '";');
$hex = bin2hex($marker);
$bytes = implode(',', unpack('C*', $marker));
$shifted = '';
foreach (str_split($marker) as $byte) {
    $shifted .= chr(ord($byte) + 1);
}
$byteDecoder = 'function unshift_bytes($input) { $input = str_rot13(base64_decode($input));'
    . ' for ($i = 0; $i < strlen($input); $i++) { $input[$i] = chr(ord($input[$i]) - 1); }'
    . ' return $input; }';

$cases = [
    'base64' => 'echo base64_decode("' . $base64 . '");',
    'deflate-base64' => 'echo gzinflate(base64_decode("' . $compressed . '"));',
    'dynamic-function' => '$f="base64_"."decode"; echo $f("' . $base64 . '");',
    'literal-eval' => 'eval(base64_decode("' . $fragment . '"));',
    'hex-pack' => 'echo pack("H*", "' . $hex . '");',
    'self-read' => '$data = file_get_contents(__FILE__); $parts = explode("/* end:"." ", $data);'
        . ' echo base64_decode(trim(explode("*/", $parts[1])[0])); /* end: ' . $base64 . ' */',
    'foreach-bytes' => 'function plain($values) { $text = ""; foreach ($values as $byte) { $text .= chr($byte); }'
        . ' return $text; } echo plain([' . $bytes . ']);',
    'while-reverse' => 'function backwards($input) { $i = strlen($input); $text = "";'
        . ' while ($i > 0) { $i--; $text .= $input[$i]; } return $text; } echo backwards("' . strrev($marker) . '");',
    'custom-loop-hex' => 'function plain($hex) { $text = ""; for ($i = 0; $i < strlen($hex); $i += 2) {'
        . ' $text .= chr(hexdec(substr($hex, $i, 2))); } return $text; } echo plain("' . $hex . '");',
    'local-byte-replacement' => $byteDecoder . ' echo unshift_bytes("' . base64_encode(str_rot13($shifted)) . '");',
    'literal-regex-capture' => 'preg_match("#item:(.*)!#", "item:' . $base64
        . '!", $matches); echo base64_decode($matches[1]);',
    'forward-helper' => 'function join_text($chunks) { $text=""; foreach ($chunks as $chunk) { $text .= $chunk; }'
        . ' return $text; } $message = join_text(["phpry-", "bench-", "alpha"]); echo $message;',
    'stateful-lookup' => 'function pick($key) { static $map; if (is_array($key)) { $map = $key; return; }'
        . ' return isset($map[$key]) ? $map[$key] : ""; } pick(["a"=>"base64_", "b"=>"decode"]);'
        . ' echo (pick("a").pick("b"))("' . $base64 . '");',
];

$checks = [];
foreach ($cases as $name => $source) {
    $checks['decode quality / ' . $name] = preg_match('/echo\s+([\'"])phpry-bench-alpha\1\s*;/', webDecode($source)) === 1;
}
$checks['decode quality / runtime input remains opaque'] = str_contains(
    webDecode('echo base64_decode($_POST["data"]);'),
    'base64_decode($_POST["data"])'
);
$checks['decode quality / byte decoder keeps runtime input opaque'] = str_contains(
    webDecode($byteDecoder . ' echo unshift_bytes($_POST["data"]);'),
    'echo unshift_bytes($_POST["data"]);'
);
$checks['decode quality / byte decoder leaves implicit string growth to PHP'] = str_contains(
    webDecode('function extend_text($text) { $text[4] = "b"; return $text; } echo extend_text("a");'),
    'echo extend_text("a");'
);
$checks['decode quality / literal regex preserves written argument and return'] = str_contains(
    webDecode('$ok = preg_match("#item:(.*)!#", "item:value!", $matches); echo $ok, $matches[1];'),
    '$ok = preg_match("#item:(.*)!#", "item:value!", $matches);'
);
$checks['decode quality / runtime regex capture stays opaque'] = str_contains(
    webDecode('$matches = ["old", "stale"]; preg_match("#item:(.*)!#", $_POST["text"], $matches); echo $matches[1];'),
    'echo $matches[1];'
);
$checks['decode quality / temporary array keeps side effects'] = str_contains(
    webDecode('echo trim([unknown_helper(), " harmless "][1]);'),
    'unknown_helper()'
);
$checks['decode quality / helper keeps writes to superglobals'] = str_contains(
    webDecode('function write_request() { $_POST = []; return "opaque"; } echo write_request();'),
    'echo write_request();'
);
$checks['decode quality / helper keeps effects in an argument'] = str_contains(
    webDecode('function join_text($chunks) { $r = ""; foreach ($chunks as $c) { $r .= $c; } return $r; }'
        . ' echo join_text($changed = ["x", "y"]);'),
    'join_text($changed ='
);
$checks['decode quality / nonterminating loop remains opaque'] = str_contains(
    webDecode('function repeat() { while (true) {} return "opaque"; } echo repeat();'),
    'echo repeat();'
);

$expanded = webAnalysis("echo str_repeat(\"x\", 1100000);\nfile_put_contents(\"test.txt\", \"\");");
$checks['decode quality / expanded output returns a bounded preview'] =
    ($expanded['codeTruncated'] ?? false) && ($expanded['inspectionPartial'] ?? false)
    && strlen($expanded['code']) === 1024 * 1024 && str_contains($expanded['code'], str_repeat('x', 128));
$write = $expanded['alerts'][0] ?? [];
$checks['decode quality / alert after clipped preview links to original only'] =
    ($write['label'] ?? null) === 'file_put_contents' && ($write['views']['unlocated'] ?? 0) === 1
    && ($write['locations'] ?? null) === [['panel' => 'original', 'line' => 3, 'context' => 'auto-exec']]
    && !str_contains($expanded['code'], 'file_put_contents');

$body = base64_encode('file_put_contents("test.txt", "");');
$hidden = webAnalysis('echo str_repeat("x", 1100000); eval(base64_decode("' . $body . '"));');
$hiddenWrites = array_column($hidden['alerts'] ?? [], null, 'label')['file_put_contents'] ?? [];
$checks['decode quality / risk exposed by decoding is reported without a guessed line'] =
    ($hiddenWrites['views'] ?? []) === ['unlocated' => 1] && ($hiddenWrites['locations'] ?? null) === [];

$flow = webAnalysis('$input = request_value();' . str_repeat('echo 0;', 1500)
    . 'echo str_repeat("x", 1100000); file_put_contents("test.txt", $input);'
    . 'function request_value() { return $_POST["body"]; }');
$flowWrite = array_column($flow['alerts'] ?? [], null, 'label')['file_put_contents'] ?? [];
$checks['decode quality / partial scan follows assignments and forward returns across batches'] =
    ($flow['codeTruncated'] ?? false) && ($flow['inspectionFlowLimited'] ?? true) === false
    && ($flowWrite['note'] ?? null) === 'tainted by $_POST'
    && ($flowWrite['views'] ?? []) === ['original' => 1, 'unlocated' => 1];

$manyLines = webAnalysis('function fixture() {' . str_repeat('echo 0;', 21000) . 'file_put_contents("test.txt", "");}');
$checks['decode quality / decoded preview respects the line limit'] =
    ($manyLines['codeTruncated'] ?? false) && substr_count($manyLines['code'], "\n") === 19999;
$checks['decode quality / partial scan preserves function scope across batches'] =
    ($manyLines['alerts'][0]['locations'][0]['context'] ?? null) === 'in-function:fixture';

$largeSource = webAnalysis(str_repeat(' ', 256 * 1024) . 'echo strrev("yrp");');
$checks['decode quality / large source retains decoded output with partial inspection'] =
    ($largeSource['inspectionPartial'] ?? false) && ($largeSource['codeTruncated'] ?? true) === false
    && preg_match('/echo\s+([\'\"])pry\1\s*;/', $largeSource['code']) === 1 && $largeSource['alerts'] === [];

return $checks;
