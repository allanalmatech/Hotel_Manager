<?php
declare(strict_types=1);

namespace Hms;

/** Reports that go out by email: who gets what, when, and what was sent. */
final class Mailer
{
    public const ACTIONS = ['add-schedule', 'switch-schedule', 'remove-schedule', 'send-schedule', 'ask-again', 'retry-send'];
    public const OFTEN = ['day' => 'Every day', 'week' => 'Every week', 'month' => 'Every month', 'quarter' => '3 months', 'half' => '6 months', 'year' => 'Every year'];
    private const STEP = ['day' => '1 day', 'week' => '1 week', 'month' => '1 month', 'quarter' => '3 months', 'half' => '6 months', 'year' => '1 year'];
    private const WAIT_MINUTES = [15, 60, 240, 720];
    private const MAIL_ROWS = 60;
    private const CATCH_UP_DAYS = 7;

    private Db $db;

    public function __construct(Db $db)
    {
        $this->db = $db;
    }

    // ---- Periods

    /** First day of the day, week, month, quarter, half or year that holds this moment. */
    private static function start(string $often, \DateTimeImmutable $moment): \DateTimeImmutable
    {
        $month = (int)$moment->format('n');
        $first = match ($often) {
            'day' => $moment,
            'week' => $moment->modify('-' . ((int)$moment->format('N') - 1) . ' days'),
            'month' => $moment->modify('first day of this month'),
            'quarter' => $moment->setDate((int)$moment->format('Y'), $month - ($month - 1) % 3, 1),
            'half' => $moment->setDate((int)$moment->format('Y'), $month - ($month - 1) % 6, 1),
            'year' => $moment->setDate((int)$moment->format('Y'), 1, 1),
        };
        return $first->setTime(0, 0);
    }

    /** The first sending time after a moment. Both are in the hotel's own time zone. */
    public static function nextRun(string $often, int $day, int $hour, \DateTimeImmutable $after): \DateTimeImmutable
    {
        $start = self::start($often, $after);
        $due = $start->modify('+' . ($day - 1) . ' days')->setTime($hour, 0);
        return $due > $after ? $due : $start->modify('+' . self::STEP[$often])->modify('+' . ($day - 1) . ' days')->setTime($hour, 0);
    }

    /** The finished period a sending time reports on, as first and last day. */
    public static function period(string $often, \DateTimeImmutable $due): array
    {
        $start = self::start($often, $due);
        return [$start->modify('-' . self::STEP[$often])->format('Y-m-d'), $start->modify('-1 day')->format('Y-m-d')];
    }

    public static function when(array $schedule): string
    {
        $day = (int)$schedule['send_day'];
        $time = sprintf('%02d:00', $schedule['send_hour']);
        $nth = $day . (in_array($day, [1, 21], true) ? 'st' : (in_array($day, [2, 22], true) ? 'nd' : (in_array($day, [3, 23], true) ? 'rd' : 'th')));
        return match ($schedule['frequency']) {
            'day' => 'Every day',
            'week' => [1 => 'Mondays', 'Tuesdays', 'Wednesdays', 'Thursdays', 'Fridays', 'Saturdays', 'Sundays'][$day],
            'month' => "$nth of each month",
            'quarter' => "$nth of January, April, July and October",
            'half' => "$nth of January and July",
            'year' => "$day January",
        } . ', ' . $time;
    }

    private static function utc(\DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    private static function local(string $utc, array $business): \DateTimeImmutable
    {
        return (new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($business['timezone']));
    }

    // ---- The page

    /** People see, and can change, only emails with a report they may open themselves. */
    public function schedules(int $property, array $reports): array
    {
        $rows = $this->db->all('SELECT s.*, u.name AS staff FROM report_schedules s JOIN users u ON u.id = s.created_by WHERE s.property_id = ? AND s.removed_at IS NULL ORDER BY s.id', [$property]);
        $rows = array_values(array_filter($rows, static fn(array $row): bool => isset($reports[$row['report']])));
        foreach ($rows as &$row) {
            $row['people'] = $this->db->all('SELECT r.* FROM report_schedule_recipients x JOIN report_recipients r ON r.id = x.recipient_id WHERE x.schedule_id = ? ORDER BY r.email', [(int)$row['id']]);
        }
        return $rows;
    }

    public function sends(int $property, array $reports): array
    {
        $rows = $this->db->all('SELECT x.*, s.report, r.email FROM report_sends x JOIN report_schedules s ON s.id = x.schedule_id JOIN report_recipients r ON r.id = x.recipient_id
            WHERE s.property_id = ? ORDER BY x.id DESC LIMIT 40', [$property]);
        return array_values(array_filter($rows, static fn(array $row): bool => isset($reports[$row['report']])));
    }

    /** @return string what to tell the person */
    public function action(string $action, array $user, array $business, array $reports): string
    {
        $property = (int)$user['property_id'];
        if (!in_array($action, self::ACTIONS, true) || !Platform::allows($user, 'reports.send', $property)) {
            throw new Rejected('You do not have permission for this action.', 403);
        }
        $smtp = Smtp::configured();
        if (!$smtp && $action !== 'switch-schedule' && $action !== 'remove-schedule') {
            throw new Rejected('Email is not set up on the server yet.', 409);
        }
        /** @var array<string,string> $ask address => confirmation link, mailed after the change is saved */
        $ask = [];
        $told = $this->db->retry(function () use ($action, $user, $business, $reports, $property, $smtp, &$ask): string {
            $ask = [];
            $this->db->one('SELECT id FROM properties WHERE id = ? FOR UPDATE', [$property]);
            if (!$this->db->one('SELECT id FROM users WHERE id = ? AND active = 1 AND session_version = ?', [(int)$user['id'], (int)$user['session_version']])) {
                throw new Rejected('Your session is no longer active.', 403);
            }
            $now = new \DateTimeImmutable('now', new \DateTimeZone($business['timezone']));
            if ($action === 'add-schedule') {
                [$subject, $ask] = $this->add($user, $reports, $now, $smtp);
                $told = 'Saved. The first one goes out ' . self::local($this->db->one('SELECT next_run FROM report_schedules WHERE id = ?', [$subject])['next_run'], $business)->format('j F Y, H:i') . '.';
            } elseif ($action === 'ask-again') {
                $subject = positiveId('recipient_id');
                $person = $this->db->one('SELECT * FROM report_recipients WHERE id = ? AND property_id = ? AND confirmed_at IS NULL FOR UPDATE', [$subject, $property]);
                if (!$person) {
                    throw new Rejected('That address does not need to confirm.', 409);
                }
                $ask = $this->question($person, $smtp);
                $told = 'Asked again.';
            } elseif ($action === 'retry-send') {
                $subject = positiveId('send_id');
                $send = $this->db->one("SELECT x.id, s.report FROM report_sends x JOIN report_schedules s ON s.id = x.schedule_id WHERE x.id = ? AND s.property_id = ? AND x.status = 'failed' AND s.removed_at IS NULL", [$subject, $property]);
                if (!$send || !isset($reports[$send['report']])) {
                    throw new Rejected('That email cannot be sent again.', 409);
                }
                $this->db->run("UPDATE report_sends SET status = 'waiting', attempts = 0, next_try = UTC_TIMESTAMP(), problem = '' WHERE id = ?", [$subject]);
                $told = 'It will be tried again within a few minutes.';
            } else {
                $subject = positiveId('schedule_id');
                $schedule = $this->db->one('SELECT * FROM report_schedules WHERE id = ? AND property_id = ? AND removed_at IS NULL FOR UPDATE', [$subject, $property]);
                if (!$schedule || !isset($reports[$schedule['report']])) {
                    throw new Rejected('That email report was not found.', 404);
                }
                if ($action === 'remove-schedule') {
                    $this->db->run('UPDATE report_schedules SET active = 0, removed_at = UTC_TIMESTAMP() WHERE id = ?', [$subject]);
                    $this->db->run("UPDATE report_sends SET status = 'failed', problem = 'Removed before it was sent.' WHERE schedule_id = ? AND status = 'waiting'", [$subject]);
                    $told = 'Removed.';
                } elseif ($action === 'switch-schedule') {
                    $on = (int)!$schedule['active'];
                    // Whoever starts it again answers for it, so it runs with their permissions.
                    $next = $on ? self::utc(self::nextRun($schedule['frequency'], (int)$schedule['send_day'], (int)$schedule['send_hour'], $now)) : $schedule['next_run'];
                    $this->db->run("UPDATE report_schedules SET active = ?, problem = '', next_run = ?, created_by = ? WHERE id = ?", [$on, $next, $on ? (int)$user['id'] : (int)$schedule['created_by'], $subject]);
                    $told = $on ? 'Started again.' : 'Paused.';
                } else {
                    if (!$this->queue($schedule, self::period($schedule['frequency'], $now), true)) {
                        throw new Rejected('Nobody has confirmed their address yet.', 409);
                    }
                    $told = 'The last finished one goes out within a few minutes.';
                }
            }
            $this->db->run('INSERT INTO audit_events (property_id, actor_id, action, subject_id) VALUES (?, ?, ?, ?)', [$property, (int)$user['id'], 'mail.' . $action, $subject]);
            return $told;
        });
        foreach ($ask as $email => $link) {
            $text = $business['name'] . " would like to send you reports by email.\n\nOpen this page to agree. It works for 7 days:\n$link\n\nIf you did not expect this, do nothing and you will not get any reports.";
            try {
                $smtp->send(['to' => $email, 'subject' => 'Confirm your address for reports from ' . $business['name'], 'text' => $text, 'key' => $link,
                    'html' => self::page('<h1 style="font-size:20px">' . self::h($business['name']) . '</h1><p>We would like to send you reports by email.</p><p><a href="' . self::h($link) . '">Agree to get reports</a></p><p>The link works for 7 days. If you did not expect this, do nothing and you will not get any reports.</p>')], $business['name']);
                $told .= ' ' . $email . ' must confirm by email first.';
            } catch (MailFailed $error) {
                $this->db->run('UPDATE report_recipients SET asked_at = NULL WHERE property_id = ? AND email = ?', [$property, $email]);
                $told .= ' The question to ' . $email . ' was not sent. ' . $error->getMessage() . ' Choose Ask again later.';
            }
        }
        return $told;
    }

    /** @return array{int,array<string,string>} */
    private function add(array $user, array $reports, \DateTimeImmutable $now, Smtp $smtp): array
    {
        $property = (int)$user['property_id'];
        $report = input('report', 20);
        $often = input('frequency', 10);
        if (!isset($reports[$report], self::OFTEN[$often])) {
            throw new Rejected('Choose a report and how often to send it.');
        }
        $day = $often === 'day' ? '1' : input($often === 'week' ? 'weekday' : 'monthday', 2);
        $hour = input('hour', 2);
        if (!ctype_digit($day) || (int)$day < 1 || (int)$day > ($often === 'week' ? 7 : 28) || !ctype_digit($hour) || (int)$hour > 23) {
            throw new Rejected('Check the day and time.');
        }
        $categories = [];
        if ($report === 'services' && is_array($_POST['categories'] ?? null)) {
            $known = array_map('intval', array_column($this->db->all('SELECT id FROM catalog_categories WHERE property_id = ?', [$property]), 'id'));
            $categories = array_values(array_intersect($known, array_map(static fn($id): int => is_string($id) ? (int)$id : 0, $_POST['categories'])));
            if (count($categories) > 100) {
                throw new Rejected('Choose fewer services, or leave them all out to include everything.');
            }
        }
        $emails = [];
        foreach (preg_split('/[\s,;]+/', strtolower(input('emails', 1000)), -1, PREG_SPLIT_NO_EMPTY) as $email) {
            $emails[] = Smtp::address($email) ?? throw new Rejected('Check this email address: ' . $email);
        }
        $emails = array_values(array_unique($emails));
        if (!$emails || count($emails) > 10) {
            throw new Rejected('Enter between 1 and 10 email addresses.');
        }
        if ((int)$this->db->one('SELECT COUNT(*) AS n FROM report_schedules WHERE property_id = ? AND removed_at IS NULL', [$property])['n'] >= 40) {
            throw new Rejected('There are already 40 email reports. Remove one first.', 409);
        }
        $this->db->run('INSERT INTO report_schedules (property_id, report, categories, frequency, send_day, send_hour, attach_pdf, next_run, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$property, $report, json_encode($categories), $often, (int)$day, (int)$hour, (int)(input('attach_pdf', 1, false) === '1'), self::utc(self::nextRun($often, (int)$day, (int)$hour, $now)), (int)$user['id']]);
        $schedule = $this->db->id();
        $ask = [];
        foreach ($emails as $email) {
            $this->db->run('INSERT INTO report_recipients (property_id, email, stop_key) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE email = email', [$property, $email, bin2hex(random_bytes(16))]);
            $person = $this->db->one('SELECT * FROM report_recipients WHERE property_id = ? AND email = ? FOR UPDATE', [$property, $email]);
            $this->db->run('INSERT INTO report_schedule_recipients (schedule_id, recipient_id) VALUES (?, ?)', [$schedule, (int)$person['id']]);
            // Someone asked a short while ago already has a working link.
            if ($person['confirmed_at'] === null && ($person['asked_at'] === null || $person['confirm_expires'] < self::utc($now))) {
                $ask += $this->question($person, $smtp);
            }
        }
        return [$schedule, $ask];
    }

    /** Makes a new link and limits how often a mailbox, and all of them together, can be asked. */
    private function question(array $person, Smtp $smtp): array
    {
        if ($person['asked_at'] !== null && $person['asked_at'] > gmdate('Y-m-d H:i:s', time() - 300)) {
            throw new Rejected('This address was asked a moment ago. Wait 5 minutes before asking again.', 429);
        }
        if ((int)$this->db->one('SELECT COUNT(*) AS n FROM report_recipients WHERE property_id = ? AND asked_at > UTC_TIMESTAMP() - INTERVAL 1 HOUR', [(int)$person['property_id']])['n'] >= 20) {
            throw new Rejected('Many addresses were asked in the last hour. Try again later.', 429);
        }
        $token = bin2hex(random_bytes(32));
        $this->db->run('UPDATE report_recipients SET confirm_hash = ?, confirm_expires = UTC_TIMESTAMP() + INTERVAL 7 DAY, asked_at = UTC_TIMESTAMP(), stopped_at = NULL WHERE id = ?', [hash('sha256', $token), (int)$person['id']]);
        return [$person['email'] => $smtp->link(['page' => 'address', 'do' => 'confirm', 'id' => $person['id'], 'key' => $token])];
    }

    // ---- Links in the messages. They work without signing in.

    /** The address behind a link, or null when the link is wrong, used or too old. */
    public function person(string $do, int $id, string $key): ?array
    {
        $person = $this->db->one('SELECT r.*, p.name AS business, r.confirm_expires > UTC_TIMESTAMP() AS fresh FROM report_recipients r JOIN properties p ON p.id = r.property_id WHERE r.id = ?', [$id]);
        $valid = $person && ($do === 'confirm' ? $person['fresh'] && hash_equals((string)$person['confirm_hash'], hash('sha256', $key)) : $do === 'stop' && hash_equals($person['stop_key'], $key));
        return $valid ? $person : null;
    }

    public function answer(string $do, int $id, string $key): string
    {
        return $this->db->transaction(function () use ($do, $id, $key): string {
            $this->db->one('SELECT id FROM report_recipients WHERE id = ? FOR UPDATE', [$id]);
            if (!$this->person($do, $id, $key)) {
                throw new Rejected('This link is no longer valid. Ask the hotel to send a new one.', 404);
            }
            if ($do === 'confirm') {
                $this->db->run('UPDATE report_recipients SET confirmed_at = UTC_TIMESTAMP(), stopped_at = NULL, confirm_hash = NULL, confirm_expires = NULL WHERE id = ?', [$id]);
                return 'Thank you. Reports will come to this address from now on.';
            }
            $this->db->run('UPDATE report_recipients SET confirmed_at = NULL, stopped_at = UTC_TIMESTAMP(), confirm_hash = NULL, confirm_expires = NULL WHERE id = ?', [$id]);
            $this->db->run("UPDATE report_sends SET status = 'failed', problem = 'This person stopped the emails.' WHERE recipient_id = ? AND status = 'waiting'", [$id]);
            return 'Done. No more reports will come to this address.';
        });
    }

    // ---- Sending, from bin/send-reports.php

    /** Adds one waiting email for each confirmed address. @return int how many addresses there are */
    private function queue(array $schedule, array $period, bool $again = false): int
    {
        $people = $this->db->all('SELECT r.id FROM report_schedule_recipients x JOIN report_recipients r ON r.id = x.recipient_id WHERE x.schedule_id = ? AND r.confirmed_at IS NOT NULL', [(int)$schedule['id']]);
        foreach ($people as $person) {
            $this->db->run('INSERT INTO report_sends (schedule_id, recipient_id, period_from, period_to, next_try) VALUES (?, ?, ?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE '
                . ($again ? "status = 'waiting', attempts = 0, next_try = UTC_TIMESTAMP(), problem = ''" : 'id = id'), [(int)$schedule['id'], (int)$person['id'], ...$period]);
        }
        return count($people);
    }

    /** One pass: queue what is due, then send what waits. Safe to run as often as wanted. @return array{sent:int,failed:int} */
    public function run(Platform $platform, Smtp $smtp): array
    {
        $done = ['sent' => 0, 'failed' => 0];
        $lock = "CONCAT('hms:mail:', LEFT(SHA2(DATABASE(), 256), 48))";
        if ((int)$this->db->one("SELECT GET_LOCK($lock, 0) AS n")['n'] !== 1) {
            return $done;
        }
        $this->db->run('UPDATE properties SET mail_checked_at = UTC_TIMESTAMP()');
        foreach ($this->db->all('SELECT s.id FROM report_schedules s WHERE s.active = 1 AND s.next_run <= UTC_TIMESTAMP() ORDER BY s.id') as $row) {
            $this->db->retry(fn() => $this->due((int)$row['id']));
        }
        $made = [];
        while ($send = $this->claim()) {
            try {
                $made[$send['schedule_id'] . $send['period_from'] . $send['period_to']] ??= $this->build($platform, $smtp, $send);
                $this->deliver($smtp, $send, $made[$send['schedule_id'] . $send['period_from'] . $send['period_to']]);
                $this->db->run("UPDATE report_sends SET status = 'sent', sent_at = UTC_TIMESTAMP(), problem = '' WHERE id = ?", [(int)$send['id']]);
                $done['sent']++;
            } catch (Rejected $error) {
                // The person who set it up has left or lost the permission. Someone who has it can start it again.
                $this->db->run('UPDATE report_schedules SET active = 0, problem = ? WHERE id = ?', [mb_substr($error->getMessage(), 0, 200), (int)$send['schedule_id']]);
                $this->fail($send, $error->getMessage(), true);
                $done['failed']++;
            } catch (MailFailed $error) {
                $this->fail($send, $error->getMessage(), $error->permanent);
                $done['failed']++;
            }
        }
        $this->db->one("SELECT RELEASE_LOCK($lock) AS n");
        return $done;
    }

    /** Queues every period that came due, but after a long break only those of the last days. */
    private function due(int $id): void
    {
        $schedule = $this->db->one('SELECT s.*, p.timezone FROM report_schedules s JOIN properties p ON p.id = s.property_id WHERE s.id = ? AND s.active = 1 FOR UPDATE', [$id]);
        if (!$schedule) {
            return;
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone($schedule['timezone']));
        $due = self::local($schedule['next_run'], $schedule);
        while ($due <= $now) {
            $next = self::nextRun($schedule['frequency'], (int)$schedule['send_day'], (int)$schedule['send_hour'], $due);
            if ($next > $now || $due > $now->modify('-' . self::CATCH_UP_DAYS . ' days')) {
                $this->queue($schedule, self::period($schedule['frequency'], $due));
            }
            $due = $next;
        }
        $this->db->run('UPDATE report_schedules SET next_run = ? WHERE id = ?', [self::utc($due), $id]);
    }

    /** Takes the next waiting email and books its following try first, so a crash can never send it over and over. */
    private function claim(): ?array
    {
        return $this->db->retry(function (): ?array {
            $send = $this->db->one("SELECT * FROM report_sends WHERE status = 'waiting' AND next_try <= UTC_TIMESTAMP() ORDER BY schedule_id, id LIMIT 1 FOR UPDATE");
            if ($send) {
                $wait = self::WAIT_MINUTES[min((int)$send['attempts'], count(self::WAIT_MINUTES) - 1)];
                $this->db->run('UPDATE report_sends SET attempts = attempts + 1, next_try = UTC_TIMESTAMP() + INTERVAL ? MINUTE WHERE id = ?', [$wait, (int)$send['id']]);
                $send['attempts']++;
            }
            return $send;
        });
    }

    private function fail(array $send, string $why, bool $final): void
    {
        $final = $final || (int)$send['attempts'] > count(self::WAIT_MINUTES);
        $this->db->run('UPDATE report_sends SET status = ?, problem = ? WHERE id = ?', [$final ? 'failed' : 'waiting', mb_substr($why, 0, 200), (int)$send['id']]);
    }

    private function build(Platform $platform, Smtp $smtp, array $send): array
    {
        $schedule = $this->db->one('SELECT * FROM report_schedules WHERE id = ?', [(int)$send['schedule_id']]);
        $user = $platform->member((int)$schedule['created_by']);
        if (!$user || !Platform::allows($user, 'reports.send', (int)$schedule['property_id'])) {
            throw new Rejected('Stopped, because the person who set it up can no longer send reports.');
        }
        $business = $platform->business($user);
        $outlets = $platform->organization($user)['outlets'];
        (new Stays($this->db, $user, $business, $outlets))->catchUp();
        $reports = new Reports($this->db, $user, $business, $outlets);
        if (!isset($reports->available()[$schedule['report']])) {
            throw new Rejected('Stopped, because the person who set it up can no longer see this report.');
        }
        $filter = ['from' => $send['period_from'], 'to' => $send['period_to'], 'account' => 0, 'department' => 0, 'categories' => json_decode($schedule['categories'], true)];
        $report = $reports->text($reports->make($schedule['report'], $filter));
        $now = new \DateTimeImmutable('now', new \DateTimeZone($business['timezone']));
        $pdf = $schedule['attach_pdf'] ? Pdf::render($report, $business['name'], 'Made ' . $now->format('j M Y, H:i') . ' for email. Amounts in ' . $business['currency'] . '.') : null;
        $link = $smtp->link(array_filter(['page' => 'reports', 'report' => $schedule['report'], 'from' => $filter['from'], 'to' => $filter['to'], 'categories' => $filter['categories']]));
        return ['report' => $report, 'business' => $business, 'pdf' => $pdf, 'link' => $link, 'file' => strtolower($report['title']) . '-' . $filter['from'] . '-' . $filter['to'] . '.pdf'];
    }

    private function deliver(Smtp $smtp, array $send, array $made): void
    {
        $person = $this->db->one('SELECT * FROM report_recipients WHERE id = ? AND confirmed_at IS NOT NULL', [(int)$send['recipient_id']]);
        if (!$person) {
            throw new MailFailed('This person stopped the emails.', true);
        }
        $report = $made['report'];
        $stop = $smtp->link(['page' => 'address', 'do' => 'stop', 'id' => $person['id'], 'key' => $person['stop_key']]);
        $rows = array_slice($report['rows'], 0, self::MAIL_ROWS);
        $cut = count($report['rows']) > count($rows) ? 'Only the first ' . count($rows) . ' lines are shown here. ' . ($made['pdf'] === null ? 'Open the report to see the rest.' : 'The PDF has all of them.') : '';
        $text = $made['business']['name'] . "\n" . $report['title'] . "\n" . $report['period'] . '. Amounts in ' . $made['business']['currency'] . ".\n\n";
        $html = '<p style="margin:0">' . self::h($made['business']['name']) . '</p><h1 style="font-size:22px;margin:4px 0">' . self::h($report['title']) . '</h1><p style="margin:0 0 16px">' . self::h($report['period']) . '. Amounts in ' . self::h($made['business']['currency']) . '.</p>';
        if (!$rows) {
            $text .= "Nothing was recorded in these dates.\n";
            $html .= '<p>Nothing was recorded in these dates.</p>';
        } else {
            $cell = static fn(string $tag, string $value, bool $number, string $more = ''): string => "<$tag style=\"padding:6px 8px;border-bottom:1px solid #c9d8d5;text-align:" . ($number ? 'right' : 'left') . "$more\">" . self::h($value) . "</$tag>";
            $html .= '<table style="border-collapse:collapse;width:100%;font-size:14px"><tr>';
            foreach ($report['columns'] as [$label, $number]) {
                $html .= $cell('th', $label, $number);
            }
            $html .= '</tr>';
            foreach ($rows as $row) {
                $html .= '<tr>';
                foreach ($report['columns'] as $index => [, $number]) {
                    $html .= $cell('td', $row['cells'][$index], $number, $row['style'] === '' ? '' : ';font-weight:bold');
                }
                $html .= '</tr>';
                $text .= implode('  ', array_filter($row['cells'], static fn(string $value): bool => $value !== '')) . "\n";
            }
            $html .= '</table>';
        }
        foreach (array_filter([$cut, ...$report['notes']]) as $note) {
            $text .= "\n$note";
            $html .= '<p style="font-size:13px">' . self::h($note) . '</p>';
        }
        $text .= "\n\nOpen the report (you need to sign in): {$made['link']}\nStop these emails: $stop\n";
        $html .= '<p><a href="' . self::h($made['link']) . '">Open the report</a> (you need to sign in)</p><p style="font-size:13px"><a href="' . self::h($stop) . '">Stop these emails</a></p>';
        $mail = ['to' => $person['email'], 'subject' => $report['title'] . ', ' . $report['period'] . ', ' . $made['business']['name'], 'text' => $text, 'html' => self::page($html), 'stop' => $stop,
            'key' => implode(':', [$send['schedule_id'], $send['recipient_id'], $send['period_from'], $send['period_to'], $person['stop_key']])];
        $smtp->send($made['pdf'] === null ? $mail : $mail + ['pdf' => $made['pdf'], 'file' => $made['file']], $made['business']['name']);
    }

    private static function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function page(string $body): string
    {
        return '<!doctype html><html lang="en"><body style="margin:0;padding:24px;font-family:Arial,sans-serif;color:#152d32;background:#ffffff"><div style="max-width:720px;margin:auto">' . $body . '</div></body></html>';
    }
}
