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

/** The books must always equal the records they were posted from. */
function checkBooks(Hms\Db $db): void
{
    check(!$db->all('SELECT entry_id FROM journal_lines GROUP BY entry_id HAVING SUM(amount) <> 0'), 'An entry does not balance');
    $sum = static fn(string $sql): int => (int)array_values($db->one($sql))[0];
    $account = static fn(string $code): int => $sum("SELECT COALESCE(SUM(l.amount), 0) FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE a.code = '$code'");
    $bills = static fn(string $status): int => $sum("SELECT COALESCE(SUM(CAST(paid AS SIGNED) - CAST(refunded AS SIGNED) - CAST(kept AS SIGNED)), 0) FROM bookings WHERE status IN ($status)");
    check($account('2200') === -$bills("'held', 'booked', 'cancelled'"), 'Deposits differ from the bookings');
    check($account('1100') === $sum('SELECT COALESCE(SUM(CAST(total AS SIGNED) - CAST(cancelled_total AS SIGNED) - CAST(paid AS SIGNED) + CAST(refunded AS SIGNED)), 0) FROM orders') - $bills("'in', 'out'"), 'Owed by guests differs from the orders');
    check($account('1200') === $sum('SELECT COALESCE(SUM(b.quantity * CAST(COALESCE(i.cost, 0) AS SIGNED)), 0) FROM stock_balances b JOIN catalog_items i ON i.id = b.item_id'), 'Stock value differs from the shelf');
    check($account('2000') === -$sum("SELECT COALESCE(SUM(amount), 0) FROM expenses WHERE status = 'approved'"), 'Owed to suppliers differs from unpaid expenses');
    foreach (['1000' => 'cash', '1010' => 'mobile_money', '1020' => 'card', '1030' => 'bank_transfer'] as $code => $method) {
        $expected = $sum("SELECT (SELECT COALESCE(SUM(amount), 0) FROM payments WHERE method = '$method') - (SELECT COALESCE(SUM(amount), 0) FROM refunds WHERE method = '$method')
            - (SELECT COALESCE(SUM(x.amount), 0) FROM expenses x LEFT JOIN till_shifts s ON s.id = x.shift_id WHERE x.method = '$method' AND (x.status = 'paid' OR (x.status = 'corrected' AND s.closed_at < x.corrected_at)))
            + (SELECT COALESCE(SUM(IF(t.code = '$code', m.amount, 0)), 0) FROM money_moves m JOIN accounts t ON t.id = m.to_account WHERE m.status = 'done')
            - (SELECT COALESCE(SUM(IF(f.code = '$code', m.amount, 0)), 0) FROM money_moves m JOIN accounts f ON f.id = m.from_account WHERE m.status = 'done')"
            . ($method === 'cash' ? ' + (SELECT COALESCE(SUM(counted_cash - expected_cash), 0) FROM till_shifts WHERE closed_at IS NOT NULL)' : ''));
        check($account((string)$code) === $expected, "The $method balance differs from the records: " . $account((string)$code) . " and $expected");
    }
}
