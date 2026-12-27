<?php

require __DIR__ . '/analyze-source.php';

analyzeSource(stream_get_contents(STDIN), static function (array $event): void {
    echo json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";
    flush();
});
