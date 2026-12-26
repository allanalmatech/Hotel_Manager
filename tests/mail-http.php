<?php
declare(strict_types=1);

// Reports by email: periods, confirmation, sending, retries and who may see what. Run through tests/run.sh.
$base = getenv('HMS_TEST_URL') ?: '';
$box = getenv('HMS_TEST_MAILBOX') ?: '';
if (PHP_SAPI !== 'cli' || !preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{1,4}/$~D', $base) || !str_ends_with(getenv('HMS_DB_NAME') ?: '', '_test') || !is_dir($box)) {
    fwrite(STDERR, "Run this through tests/run.sh.\n");
    exit(2);
}
require __DIR__ . '/../app/Core.php';
require __DIR__ . '/../app/Mailer.php';
require __DIR__ . '/http.php';
use Hms\Mailer;

// ---- Sending times and periods
$zone = new DateTimeZone('Africa/Kampala');
foreach ([
    ['day', 1, 7, '2026-12-26 06:59', '2026-12-26 07:00', '2026-12-25', '2026-12-25'],
    ['day', 1, 7, '2026-12-26 07:00', '2026-12-27 07:00', '2026-12-26', '2026-12-26'],
    ['week', 1, 7, '2026-12-26 10:00', '2026-12-28 07:00', '2026-12-21', '2026-12-27'],
    ['week', 7, 0, '2026-12-27 00:00', '2027-01-03 00:00', '2026-12-21', '2026-12-27'],
    ['month', 28, 7, '2027-01-31 10:00', '2027-02-28 07:00', '2027-01-01', '2027-01-31'],
    ['quarter', 2, 7, '2026-12-31 10:00', '2027-01-02 07:00', '2026-10-01', '2026-12-31'],
    ['half', 1, 7, '2027-01-01 07:00', '2027-07-01 07:00', '2027-01-01', '2027-06-30'],
    ['year', 5, 7, '2026-12-26 10:00', '2027-01-05 07:00', '2026-01-01', '2026-12-31'],
] as [$often, $day, $hour, $after, $due, $from, $to]) {
    $next = Mailer::nextRun($often, $day, $hour, new DateTimeImmutable($after, $zone));
    check($next->format('Y-m-d H:i') === $due && Mailer::period($often, $next) === [$from, $to], "$often after $after gave " . $next->format('Y-m-d H:i') . ' for ' . implode(' to ', Mailer::period($often, $next)));
}

$db = new Hms\Db();
$value = static fn(string $sql, array $args = []) => array_values($db->one($sql, $args) ?? [null])[0];
$as = static fn(string $csrf, string $action, array $fields = []): array => ['csrf' => $csrf, 'action' => $action] + $fields;
$worker = static function (): string {
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/send-reports.php') . ' 2>&1', $lines, $status);
    check($status === 0, 'The sender failed: ' . implode("\n", $lines));
    return implode("\n", $lines);
};
$mails = static fn(string $to = '*'): array => array_map('file_get_contents', glob("$box/[0-9]*-$to"));
$part = static function (string $mail, string $type): string {
    check(preg_match('~Content-Type: ' . $type . '[^\r]*\r\n(?:[A-Z][^\r]*\r\n)*\r\n([A-Za-z0-9+/=\r\n]+)~', $mail, $found) === 1, "The message has no $type part");
    return (string)base64_decode($found[1]);
};
$link = static function (string $mail, string $do) use ($part): string {
    check(preg_match('~http://127\.0\.0\.1:8194/(\?page=address&do=' . $do . '&\S+)~', $part($mail, 'text/plain'), $found) === 1, "The message has no $do link");
    return $found[1];
};

$pass = bin2hex(random_bytes(12));
$setup = browser();
request($setup, '?page=setup', ['action' => 'install', 'csrf' => csrf(request($setup, '?page=setup', null, 200)), 'setup_token' => getenv('HMS_TEST_TOKEN'), 'business' => 'Synthetic "Inn" é',
    'contact' => '', 'currency' => 'UGX', 'timezone' => 'Africa/Kampala', 'name' => 'Owner', 'username' => 'owner', 'password' => $pass], 303);
[$owner, $ownerCsrf] = signIn('owner', $pass);
request($owner, '?page=roles', $as($ownerCsrf, 'create-role', ['role_name' => 'Sender', 'grants' => ['reports.view', 'reports.send'], 'confirm_password' => $pass]), 303);
foreach (['sender' => 'Sender', 'finance' => 'Finance', 'admin' => 'Admin'] as $name => $role) {
    request($owner, '?page=accounts', $as($ownerCsrf, 'create-account', ['name' => ucfirst($name), 'username' => $name, 'password' => $pass, 'confirm_password' => $pass,
        'role_id' => $value('SELECT id FROM roles WHERE name = ?', [$role]), 'scope' => 'property']), 303);
    [${$name}, ${$name . 'Csrf'}] = signIn($name, $pass);
}
request($owner, '?page=catalog', $as($ownerCsrf, 'add-starter-categories'), 303);
$new = static fn(array $change = []): array => $change + ['report' => 'daily', 'frequency' => 'day', 'hour' => '7', 'emails' => 'boss@hotel.test', 'attach_pdf' => '1'];

// ---- Who may set these up, and for what
request($finance, '?page=mail', null, 403);
request($finance, '?page=mail', $as($financeCsrf, 'add-schedule', $new()), 403);
check(!str_contains(request($sender, '?page=mail', null, 200), 'Profit and loss'), 'Only reports a person may open can be offered');
request($sender, '?page=mail', $as($senderCsrf, 'add-schedule', $new(['report' => 'profit'])), 422);
foreach ([['emails' => "a@hotel.test\r\nBcc: x"], ['emails' => 'nobody'], ['emails' => ''], ['hour' => '24'], ['frequency' => 'week', 'weekday' => '8'], ['frequency' => 'month', 'monthday' => '29'], ['frequency' => 'never']] as $bad) {
    request($owner, '?page=mail', $as($ownerCsrf, 'add-schedule', $new($bad)), 422);
}
check((int)$value('SELECT COUNT(*) FROM report_schedules') === 0 && !$mails(), 'A refused form must save and send nothing');

// ---- An address gets no report before it confirms
request($owner, '?page=mail', $as($ownerCsrf, 'add-schedule', $new(['emails' => 'Boss@hotel.test, gone@hotel.test'])), 303);
check(count($mails()) === 2 && str_contains(request($owner, '?page=mail', null, 200), 'must confirm by email first'), 'Both addresses must be asked');
request($owner, '?page=mail', $as($ownerCsrf, 'ask-again', ['recipient_id' => $value("SELECT id FROM report_recipients WHERE email = 'boss@hotel.test'")]), 429);
$daily = $value('SELECT id FROM report_schedules');
$due = static fn($id, string $ago = '1 MINUTE') => $db->run("UPDATE report_schedules SET next_run = UTC_TIMESTAMP() - INTERVAL $ago WHERE id = ?", [(int)$id]);
$due($daily);
check($worker() === '' && count($mails()) === 2, 'An unconfirmed address must get no report');
check($value('SELECT next_run > UTC_TIMESTAMP() FROM report_schedules') === 1, 'The next sending time must be ahead');
foreach (['boss@hotel.test', 'gone@hotel.test'] as $email) {
    $path = $link($mails($email)[0], 'confirm');
    $visitor = browser();
    $page = request($visitor, $path, null, 200);
    check($value('SELECT confirmed_at FROM report_recipients WHERE email = ?', [$email]) === null, 'Opening the link must not confirm by itself');
    request($visitor, substr($path, 0, -1) . (str_ends_with($path, '0') ? '1' : '0'), null, 404);
    request($visitor, $path, $as(csrf($page), 'confirm'), 303);
    check(str_contains(request($visitor, '?page=address', null, 200), 'Thank you'), 'The person must see that it worked');
    request($visitor, $path, null, 404);
}
request(browser(), '?page=address', null, 404);

// ---- One email for each period, with the PDF
$due($daily);
check($worker() === 'Sent 1, not sent 1.', 'One address works and one is refused');
$report = $mails('boss@hotel.test')[1];
$yesterday = new DateTimeImmutable('yesterday', $zone);
check(preg_match('/^Subject: ((?:[^\r]|\r\n )+)/m', $report, $subject) === 1 && mb_decode_mimeheader($subject[1]) === 'Business report, ' . $yesterday->format('j F Y') . ', Synthetic "Inn" é', 'The subject is wrong');
check(str_starts_with($part($report, 'application/pdf'), '%PDF-') && str_contains($part($report, 'text/html'), 'Synthetic &quot;Inn&quot; é') && str_contains($report, 'List-Unsubscribe: <http'), 'The report is incomplete');
check(max(array_map('strlen', explode("\r\n", $report))) <= 998, 'Lines are too long for email');
check($value("SELECT status FROM report_sends x JOIN report_recipients r ON r.id = x.recipient_id WHERE r.email = 'gone@hotel.test'") === 'failed', 'A refused address must not be tried for ever');
$due($daily);
check($worker() === '' && count($mails('boss@hotel.test')) === 2, 'The same period must not be sent twice');
request($owner, '?page=mail', $as($ownerCsrf, 'send-schedule', ['schedule_id' => $daily]), 303);
$worker();
preg_match_all('/^Message-ID: (\S+)/m', implode("\n", array_slice($mails('boss@hotel.test'), 1)), $ids);
check(count($ids[1]) === 2 && $ids[1][0] === $ids[1][1], 'Sending again on request repeats the same message');

// ---- Trouble with the mail server, and a long break
$due($daily, '20 DAY');
touch("$box/busy");
$count = count($mails());
$worker();
check(count($mails()) === $count && $value("SELECT COUNT(*) FROM report_sends WHERE status = 'waiting' AND attempts = 1") >= 6, 'A busy server means trying again later');
check($worker() === '', 'The next try must wait');
unlink("$box/busy");
$db->run("UPDATE report_sends SET next_try = UTC_TIMESTAMP() WHERE status = 'waiting'");
$worker();
check((int)$value("SELECT COUNT(*) FROM report_sends WHERE status = 'waiting'") === 0 && count($mails('boss@hotel.test')) <= 11, 'After a break only the last days go out');
$db->run("UPDATE report_sends SET status = 'waiting', attempts = 4, next_try = UTC_TIMESTAMP() WHERE status = 'sent' LIMIT 1");
touch("$box/busy");
$worker();
unlink("$box/busy");
check($value("SELECT problem FROM report_sends WHERE attempts = 5") === 'The mail server refused this address (451).' && $value('SELECT status FROM report_sends WHERE attempts = 5') === 'failed', 'It must give up after five tries');
request($owner, '?page=mail', $as($ownerCsrf, 'retry-send', ['send_id' => $value('SELECT id FROM report_sends WHERE attempts = 5')]), 303);
check($worker() === 'Sent 1, not sent 0.', 'A person can try again');

// ---- Nobody reaches a report they may not open by way of an email
request($owner, '?page=mail', $as($ownerCsrf, 'add-schedule', $new(['report' => 'profit', 'frequency' => 'month', 'monthday' => '2'])), 303);
$profit = $value("SELECT id FROM report_schedules WHERE report = 'profit'");
check(!str_contains(request($sender, '?page=mail', null, 200), 'Profit and loss'), 'A hidden report must not be listed');
request($sender, '?page=mail', $as($senderCsrf, 'send-schedule', ['schedule_id' => $profit]), 404);
request($admin, '?page=mail', $as($adminCsrf, 'switch-schedule', ['schedule_id' => $profit]), 303);
$due($profit);
check($worker() === '', 'A paused report must not go out');
request($admin, '?page=mail', $as($adminCsrf, 'switch-schedule', ['schedule_id' => $profit]), 303);
request($owner, '?page=accounts', $as($ownerCsrf, 'disable-account', ['user_id' => $value("SELECT id FROM users WHERE username = 'admin'"), 'confirm_password' => $pass]), 303);
$due($profit);
$count = count($mails());
$worker();
check(count($mails()) === $count && (int)$value('SELECT active FROM report_schedules WHERE id = ?', [$profit]) === 0, 'It must stop when the person who started it has left');
check(str_contains(request($owner, '?page=mail', null, 200), 'can no longer send reports'), 'The page must say why it stopped');

// ---- Chosen services, no PDF, and stopping
$category = $value('SELECT id FROM catalog_categories ORDER BY id LIMIT 1');
request($owner, '?page=mail', $as($ownerCsrf, 'add-schedule', $new(['report' => 'services', 'frequency' => 'week', 'weekday' => '1', 'attach_pdf' => '', 'categories' => [$category, '99999']])), 303);
$services = $value("SELECT id FROM report_schedules WHERE report = 'services'");
check($value('SELECT categories FROM report_schedules WHERE id = ?', [$services]) === "[$category]", 'Only real services can be chosen');
request($owner, '?page=mail', $as($ownerCsrf, 'send-schedule', ['schedule_id' => $services]), 303);
$worker();
$all = $mails('boss@hotel.test');
check(!str_contains(end($all), 'application/pdf') && str_contains($part(end($all), 'text/plain'), 'Nothing was recorded'), 'A report without the PDF must carry its own text');
$path = $link(end($all), 'stop');
$visitor = browser();
request($visitor, $path, $as(csrf(request($visitor, $path, null, 200)), 'stop'), 303);
$due($daily);
$db->run('DELETE FROM report_sends');
check($worker() === 'Sent 0, not sent 1.' && count($mails('boss@hotel.test')) === count($all), 'Someone who stopped must get nothing more');
request($owner, '?page=mail', $as($ownerCsrf, 'remove-schedule', ['schedule_id' => $daily]), 303);
$due($daily);
check($worker() === '', 'A removed report must not go out');
echo "Mail HTTP integration passed: periods, permissions, confirmation, PDF, no repeats, retries, long breaks, stopping and removal.\n";
