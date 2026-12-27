<?php

require dirname(__DIR__) . '/analyze-source.php';

// Only this entry point is executed. The submitted file is read as data.
analyzeSource(file_get_contents('/phpry/input.txt'), static function (array $event): void {
    echo json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR), "\n";
    flush();
});
