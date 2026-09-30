<?php

declare(strict_types=1);

// Liveness only. Dependency and snapshot freshness checks are separate.
$mode = $argv[1] ?? '';

if ($mode === 'api') {
    $context = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true]]);
    $http_response_header = [];
    $result = @file_get_contents('http://127.0.0.1:8080/up', false, $context);
    $headers = $http_response_header;
    exit($result !== false && isset($headers[0]) && str_contains($headers[0], ' 200 ') ? 0 : 1);
}

if ($mode === 'worker') {
    $path = '/var/www/html/storage/worker.heartbeat';
    $value = is_file($path) ? trim((string) file_get_contents($path)) : '';
    $age = time() - (int) $value;
    exit(ctype_digit($value) && $age >= 0 && $age <= 240 ? 0 : 1);
}

if ($mode === 'refresher') {
    $path = '/var/www/html/storage/refresher.pid';
    $pid = is_file($path) ? (int) file_get_contents($path) : 0;
    exit($pid > 1 && function_exists('posix_kill') && posix_kill($pid, 0) ? 0 : 1);
}

exit(1);
