<?php
declare(strict_types=1);

// Shared by the HTTP tests. Expects $base to be the local test URL.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

function browser(): CurlHandle
{
    $handle = curl_init();
    curl_setopt_array($handle, [CURLOPT_COOKIEFILE => '', CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10, CURLOPT_NOPROXY => '*']);
    return $handle;
}

function request(CurlHandle $browser, string $path, ?array $fields, int $status): string
{
    curl_setopt($browser, CURLOPT_URL, $GLOBALS['base'] . $path);
    if ($fields === null) {
        curl_setopt($browser, CURLOPT_HTTPGET, true);
    } else {
        curl_setopt($browser, CURLOPT_POST, true);
        curl_setopt($browser, CURLOPT_POSTFIELDS, http_build_query($fields));
    }
    $body = curl_exec($browser);
    $code = curl_getinfo($browser, CURLINFO_RESPONSE_CODE);
    check($code === $status && is_string($body), "$path expected HTTP $status; received $code");
    return $body;
}

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function csrf(string $html): string
{
    check(preg_match('/name="csrf" value="([a-f0-9]{64})"/', $html, $matches) === 1, 'Expected CSRF field');
    return $matches[1];
}

/** Signs in with a fresh browser and returns [browser, CSRF token]. */
function signIn(string $username, string $password): array
{
    $browser = browser();
    $token = csrf(request($browser, '?page=login', null, 200));
    request($browser, '?page=login', ['action' => 'login', 'csrf' => $token, 'username' => $username, 'password' => $password], 303);
    return [$browser, csrf(request($browser, '?page=home', null, 200))];
}
