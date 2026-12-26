<?php
declare(strict_types=1);

namespace Hms;

/** A mail that could not be sent. A permanent failure is not tried again. */
final class MailFailed extends \RuntimeException
{
    public bool $permanent;

    public function __construct(string $message, bool $permanent = false)
    {
        parent::__construct($message);
        $this->permanent = $permanent;
    }
}

/** Sends one message at a time through the mail server named in the environment. Settings never reach the database or a page. */
final class Smtp
{
    private string $host;
    private int $port;
    private string $security;
    private string $user;
    private string $password;
    private string $from;
    private string $url;
    /** @var resource|null */
    private $socket = null;

    private function __construct()
    {
        $this->host = (string)getenv('HMS_MAIL_HOST');
        $this->security = getenv('HMS_MAIL_SECURITY') ?: 'starttls';
        $this->port = (int)(getenv('HMS_MAIL_PORT') ?: ($this->security === 'tls' ? 465 : 587));
        $this->user = (string)getenv('HMS_MAIL_USER');
        $this->password = (string)getenv('HMS_MAIL_PASSWORD');
        $this->from = (string)getenv('HMS_MAIL_FROM');
        $this->url = rtrim((string)getenv('HMS_APP_URL'), '/') . '/';
    }

    /** Null until the server has complete mail settings. */
    public static function configured(): ?self
    {
        $mail = new self();
        $local = in_array($mail->host, ['127.0.0.1', 'localhost'], true);
        $ready = preg_match('/^[A-Za-z0-9.-]+$/D', $mail->host) && $mail->port > 0 && $mail->port < 65536
            && (in_array($mail->security, ['starttls', 'tls'], true) || ($mail->security === 'none' && $local))
            && self::address($mail->from) !== null
            && preg_match('~^(https://[A-Za-z0-9.-]+(:[0-9]+)?|http://127\.0\.0\.1:[0-9]+)(/[A-Za-z0-9._/-]*)?/$~D', $mail->url);
        return $ready ? $mail : null;
    }

    public static function address(string $email): ?string
    {
        $email = trim($email);
        return strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\s"<>]/', $email) ? $email : null;
    }

    /** Address of a page in this installation, for links in messages. */
    public function link(array $query): string
    {
        return $this->url . '?' . http_build_query($query);
    }

    /**
     * @param array{to:string,subject:string,text:string,html:string,key:string,stop?:string,pdf?:string,file?:string} $mail
     * A repeated key gives the same Message-ID, so a mailbox can recognise a repeat.
     */
    public function send(array $mail, string $sender): void
    {
        $message = $this->compose($mail, $sender);
        try {
            $this->open();
            $this->say('MAIL FROM:<' . $this->from . '>', 250);
            $this->say('RCPT TO:<' . $mail['to'] . '>', 250, 'The mail server refused this address');
            $this->say('DATA', 354);
            $this->say(preg_replace('/^\./m', '..', $message) . "\r\n.", 250, 'The mail server refused the message');
            $this->write('QUIT');
        } finally {
            if ($this->socket) {
                fclose($this->socket);
                $this->socket = null;
            }
        }
    }

    private function open(): void
    {
        $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => $this->host, 'SNI_enabled' => true]]);
        $socket = @stream_socket_client(($this->security === 'tls' ? 'tls' : 'tcp') . '://' . $this->host . ':' . $this->port, $code, $text, 10, STREAM_CLIENT_CONNECT, $context);
        if (!$socket) {
            throw new MailFailed('The mail server could not be reached.');
        }
        $this->socket = $socket;
        stream_set_timeout($socket, 20);
        $this->expect(220);
        $hello = 'EHLO ' . (parse_url($this->url, PHP_URL_HOST) ?: 'localhost');
        $offers = $this->say($hello, 250);
        if ($this->security === 'starttls') {
            $this->say('STARTTLS', 220, 'The mail server does not offer a protected connection');
            if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new MailFailed('A protected connection to the mail server could not be made.');
            }
            $offers = $this->say($hello, 250);
        }
        if ($this->user !== '') {
            $refused = 'The mail server did not accept the sign-in';
            if (preg_match('/^AUTH\b.*\bPLAIN\b/mi', $offers)) {
                $this->say('AUTH PLAIN ' . base64_encode("\0" . $this->user . "\0" . $this->password), 235, $refused, false);
            } else {
                $this->say('AUTH LOGIN', 334, $refused, false);
                $this->say(base64_encode($this->user), 334, $refused, false);
                $this->say(base64_encode($this->password), 235, $refused, false);
            }
        }
    }

    private function write(string $line): void
    {
        $line .= "\r\n";
        for ($sent = 0; $sent < strlen($line); $sent += $done) {
            $done = @fwrite($this->socket, substr($line, $sent, 65536));
            if (!$done) {
                throw new MailFailed('The connection to the mail server was lost.');
            }
        }
    }

    /** Only answers about the address or the message can be permanent. Trouble with the settings is tried again. */
    private function say(string $line, int $code, string $refused = 'The mail server did not answer as expected', ?bool $final = null): string
    {
        $this->write($line);
        return $this->expect($code, $refused, $final ?? str_contains($refused, 'refused'));
    }

    private function expect(int $code, string $refused = 'The mail server did not answer as expected', bool $final = false): string
    {
        $text = '';
        do {
            $line = fgets($this->socket, 1024);
            if ($line === false || strlen($text) > 20000) {
                throw new MailFailed('The connection to the mail server was lost.');
            }
            $text .= substr($line, 4);
        } while (($line[3] ?? ' ') === '-');
        $answer = (int)substr($line, 0, 3);
        if ($answer !== $code) {
            throw new MailFailed("$refused ($answer).", $final && $answer >= 500);
        }
        return $text;
    }

    private static function header(string $text): string
    {
        $text = trim((string)preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text));
        return preg_match('/^[A-Za-z0-9 ,.()-]*$/D', $text) ? $text : mb_encode_mimeheader($text, 'UTF-8', 'B', "\r\n");
    }

    private function compose(array $mail, string $sender): string
    {
        $body = static fn(string $content): string => rtrim(chunk_split(base64_encode($content), 76, "\r\n"));
        $domain = substr((string)strrchr($this->from, '@'), 1);
        $outer = 'hms-' . bin2hex(random_bytes(12));
        $inner = 'hms-' . bin2hex(random_bytes(12));
        $lines = ['Date: ' . gmdate('D, d M Y H:i:s') . ' +0000', 'From: "' . self::header(str_replace(['"', '\\'], '', $sender)) . '" <' . $this->from . '>', 'To: <' . $mail['to'] . '>',
            'Subject: ' . self::header($mail['subject']), 'Message-ID: <' . hash('sha256', $mail['key']) . '@' . $domain . '>', 'MIME-Version: 1.0', 'Auto-Submitted: auto-generated'];
        // A quoted name cannot hold an encoded word.
        $lines[1] = str_contains($lines[1], '=?') ? str_replace('"', '', $lines[1]) : $lines[1];
        if (isset($mail['stop'])) {
            $lines[] = 'List-Unsubscribe: <' . $mail['stop'] . '>';
        }
        array_push($lines, "Content-Type: multipart/mixed; boundary=\"$outer\"", '', "--$outer", "Content-Type: multipart/alternative; boundary=\"$inner\"", '');
        foreach (['plain' => $mail['text'], 'html' => $mail['html']] as $type => $content) {
            array_push($lines, "--$inner", "Content-Type: text/$type; charset=UTF-8", 'Content-Transfer-Encoding: base64', '', $body($content));
        }
        $lines[] = "--$inner--";
        if (isset($mail['pdf'])) {
            $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $mail['file'] ?? 'report.pdf');
            array_push($lines, "--$outer", "Content-Type: application/pdf; name=\"$name\"", "Content-Disposition: attachment; filename=\"$name\"", 'Content-Transfer-Encoding: base64', '', $body($mail['pdf']));
        }
        $lines[] = "--$outer--";
        return implode("\r\n", $lines);
    }
}
