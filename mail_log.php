<?php

$logPath = __DIR__ . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'mail.log';

header('Content-Type: text/plain; charset=UTF-8');

if (!is_readable($logPath)) {
    http_response_code(404);
    echo 'Log file not found or not readable: ' . $logPath;
    exit;
}

// Stream the file content directly
readfile($logPath);
