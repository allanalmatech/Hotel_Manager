<?php
declare(strict_types=1);

// Loaded before anything else so that no request runs half-replaced code or meets a half-changed database.
(static function (): void {
    $folder = (string)getenv('HMS_UPDATE_DIR');
    if ($folder === '' || !file_exists($folder . '/status/maintenance')) {
        return;
    }
    http_response_code(503);
    header('Retry-After: 30');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    $message = 'The system is being updated. Please wait a moment and try again.';
    if (($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json') {
        header('Content-Type: application/json');
        exit(json_encode(['error' => $message], JSON_THROW_ON_ERROR));
    }
    header('Content-Type: text/html; charset=UTF-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'self'; font-src 'self'; base-uri 'none'; frame-ancestors 'none'");
    exit('<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<meta http-equiv="refresh" content="10"><title>Updating</title><link rel="stylesheet" href="./platform.css"><link rel="stylesheet" href="./themes.css"></head>'
        . '<body><div class="wrap layout narrow"><main><h1>Updating the system</h1><p class="notice wait" role="status">' . $message
        . '</p><p>This page checks again every 10 seconds.</p></main></div></body></html>');
})();
