<?php

const MAX_INPUT_BYTES = 256 * 1024;
const MAX_STREAM_BYTES = 8 * 1024 * 1024;
const MAX_RUN_SECONDS = 12;

header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Accel-Buffering: no');
header('Content-Type: application/x-ndjson; charset=utf-8');

$allowedOrigin = getenv('PHPRY_WEB_ORIGIN');
$origin = $_SERVER['HTTP_ORIGIN'] ?? null;
if ($allowedOrigin && $origin === $allowedOrigin) {
    header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    header('Access-Control-Allow-Methods: POST');
    header('Access-Control-Allow-Headers: Content-Type');
    header('Vary: Origin');
    if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

function failRequest(int $status, string $error): void
{
    http_response_code($status);
    echo json_encode(['error' => $error]), "\n";
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    failRequest(405, 'method');
    exit;
}
if (($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/octet-stream') {
    failRequest(415, 'content_type');
    exit;
}

$source = file_get_contents('php://input', false, null, 0, MAX_INPUT_BYTES + 1);
if ($source === false || trim($source) === '') {
    failRequest(400, 'empty');
    exit;
}
if (strlen($source) > MAX_INPUT_BYTES || substr_count($source, "\n") > 20000) {
    failRequest(413, 'input_limit');
    exit;
}

// Keep control of the worker until it exits or the deadline is reached.
ignore_user_abort(true);
$command = [
    PHP_BINDIR . '/php', '-d', 'memory_limit=192M', '-d', 'log_errors=0',
    '-d', 'display_errors=0', '-d', 'short_open_tag=0',
    dirname(__DIR__) . '/worker.php',
];
$launcher = getenv('PHPRY_WORKER_LAUNCHER');
if ($launcher !== false && $launcher !== '') {
    if (!is_executable($launcher)) {
        failRequest(503, 'analysis_failed');
        exit;
    }
    array_unshift($command, $launcher);
}
$process = proc_open(
    $command,
    [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']],
    $pipes,
    null,
    []
);
if (!is_resource($process)) {
    failRequest(503, 'analysis_failed');
    exit;
}

while (ob_get_level() > 0 && ob_end_clean()) {
    // Flush each complete NDJSON record independently.
}

[$input, $output] = $pipes;
stream_set_blocking($input, false);
stream_set_blocking($output, false);
$offset = 0;
$deadline = hrtime(true) + MAX_RUN_SECONDS * 1000000000;
$buffer = '';
$totalBytes = 0;
$finished = false;
$error = 'analysis_failed';

try {
    while (!$finished && !connection_aborted()) {
        $remaining = $deadline - hrtime(true);
        if ($remaining <= 0) {
            $error = 'timeout';
            break;
        }

        $read = [$output];
        $write = $input === null ? [] : [$input];
        $except = null;
        $ready = stream_select($read, $write, $except, 0, min(250000, (int) ceil($remaining / 1000)));
        if ($ready === false) {
            break;
        }
        if ($write) {
            $written = @fwrite($input, substr($source, $offset, 8192));
            if ($written === false) {
                break;
            }
            $offset += $written;
            if ($offset === strlen($source)) {
                fclose($input);
                $input = null;
            }
        }
        if (!$read) {
            continue;
        }

        $chunk = fread($output, 8192);
        if ($chunk === false || ($chunk === '' && feof($output))) {
            break;
        }
        $totalBytes += strlen($chunk);
        if ($totalBytes > MAX_STREAM_BYTES) {
            $error = 'output_limit';
            break;
        }
        $buffer .= $chunk;
        $records = explode("\n", $buffer);
        $buffer = array_pop($records);
        foreach ($records as $record) {
            $event = json_decode($record, true);
            if (!is_array($event)) {
                continue;
            }
            echo $record, "\n";
            flush();
            if (isset($event['result']) || isset($event['error'])) {
                $finished = true;
            }
        }
    }
} finally {
    if ($input !== null) {
        fclose($input);
    }
    fclose($output);
    if (!$finished) {
        proc_terminate($process, 9);
    }
    proc_close($process);
}

if (!$finished) {
    echo json_encode(['error' => $error]), "\n";
}
