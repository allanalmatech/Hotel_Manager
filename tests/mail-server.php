<?php
declare(strict_types=1);

// A tiny mail server for tests. It keeps messages as files. Addresses starting with "gone" accept one message and are then refused for good. A file called "busy" makes it refuse everyone for now.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$folder = getenv('HMS_TEST_MAILBOX');
$server = stream_socket_server('tcp://127.0.0.1:' . getenv('HMS_MAIL_PORT'));
for ($count = 0; ; ) {
    $client = @stream_socket_accept($server, 3600);
    if (!$client) {
        continue;
    }
    $say = static fn(string $line) => fwrite($client, $line . "\r\n");
    $say('220 test');
    $signedIn = false;
    clearstatcache();
    while (($line = fgets($client)) !== false) {
        $line = rtrim($line, "\r\n");
        if (str_starts_with($line, 'EHLO')) {
            $say("250-test\r\n250-AUTH LOGIN PLAIN\r\n250 8BITMIME");
        } elseif (str_starts_with($line, 'AUTH PLAIN ')) {
            $signedIn = base64_decode(substr($line, 11)) === "\0mailer\0synthetic";
            $say($signedIn ? '235 ok' : '535 no');
        } elseif (str_starts_with($line, 'RCPT')) {
            $to = substr($line, 9, -1);
            $say(!$signedIn ? '530 sign in' : (str_starts_with($to, 'gone') && glob("$folder/*-$to") ? '550 no such person' : (is_file("$folder/busy") ? '451 later' : '250 ok')));
        } elseif ($line === 'DATA') {
            $say('354 go');
            $message = '';
            while (($part = fgets($client)) !== false && $part !== ".\r\n") {
                $message .= str_starts_with($part, '..') ? substr($part, 1) : $part;
            }
            file_put_contents(sprintf('%s/%03d-%s', $folder, ++$count, $to), $message);
            $say('250 kept');
        } elseif ($line === 'QUIT') {
            break;
        } else {
            $say('250 ok');
        }
    }
    fclose($client);
}
