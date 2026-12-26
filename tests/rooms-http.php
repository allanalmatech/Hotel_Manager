<?php
declare(strict_types=1);

// Rooms, bookings, check-in, the guest's bill and check-out over HTTP. Run through tests/run.sh.
$base = getenv('HMS_TEST_URL') ?: 'http://127.0.0.1:8198/';
$token = getenv('HMS_TEST_TOKEN');
if (PHP_SAPI !== 'cli' || !preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{1,4}/$~D', $base) || !str_ends_with(getenv('HMS_DB_NAME') ?: '', '_test')) {
    fwrite(STDERR, "Use a disposable _test database and the local test URL.\n");
    exit(2);
}
require __DIR__ . '/../app/Core.php';
require __DIR__ . '/http.php';
$db = new Hms\Db();
$value = static fn(string $sql, array $args = []) => array_values($db->one($sql, $args) ?? [null])[0];
$key = static fn(): string => bin2hex(random_bytes(16));
$as = static fn(string $csrf, string $action, array $fields = []): array => ['csrf' => $csrf, 'action' => $action] + $fields;

$pass = bin2hex(random_bytes(12));
$setup = browser();
request($setup, '?page=setup', ['action' => 'install', 'csrf' => csrf(request($setup, '?page=setup', null, 200)), 'setup_token' => $token, 'business' => 'Synthetic Inn',
    'contact' => '', 'currency' => 'UGX', 'timezone' => 'Africa/Kampala', 'name' => 'Owner', 'username' => 'owner', 'password' => $pass], 303);
[$owner, $ownerCsrf] = signIn('owner', $pass);
request($owner, '?page=organization', $as($ownerCsrf, 'create-department', ['location_name' => 'Hotel']), 303);
$department = $value('SELECT id FROM departments');
foreach (['Front desk', 'Bar', 'Annex'] as $name) {
    request($owner, '?page=organization', $as($ownerCsrf, 'create-outlet', ['location_name' => $name, 'department_id' => $department]), 303);
}
[$desk1, $bar, $annex] = array_map(static fn(string $name) => $value('SELECT id FROM outlets WHERE name = ?', [$name]), ['Front desk', 'Bar', 'Annex']);
foreach (['desk' => ['Receptionist', "o:$desk1"], 'maid' => ['Housekeeping', "o:$desk1"], 'waiter' => ['Waiter', "o:$bar"], 'other' => ['Manager', "o:$annex"]] as $name => [$role, $scope]) {
    request($owner, '?page=accounts', $as($ownerCsrf, 'create-account', ['name' => ucfirst($name), 'username' => $name, 'password' => $pass, 'confirm_password' => $pass,
        'role_id' => $value('SELECT id FROM roles WHERE name = ?', [$role]), 'scope' => $scope]), 303);
    [${$name}, ${$name . 'Csrf'}] = signIn($name, $pass);
}
$today = new DateTimeImmutable('today', new DateTimeZone('Africa/Kampala'));
$day = static fn(int $days): string => $today->modify(sprintf('%+d days', $days))->format('Y-m-d');
$balance = static fn(string $code): int => (int)$value('SELECT COALESCE(SUM(l.amount), 0) FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE a.code = ?', [$code]);

// ---- Setting up rooms
request($desk, '?page=roomsetup', null, 403);
request($desk, '?page=rooms', $as($deskCsrf, 'save-type', ['name' => 'Free', 'price' => '1', 'sleeps' => 2, 'outlet_id' => $desk1]), 403);
request($owner, '?page=roomsetup', $as($ownerCsrf, 'save-type', ['name' => 'Double', 'price' => '0', 'sleeps' => 2, 'outlet_id' => $desk1]), 422);
foreach ([['Double', '100,000', 2], ['Suite', '250,000', 4]] as [$name, $price, $sleeps]) {
    request($owner, '?page=roomsetup', $as($ownerCsrf, 'save-type', ['type_id' => '', 'name' => $name, 'price' => $price, 'sleeps' => $sleeps, 'outlet_id' => $desk1]), 303);
}
[$double, $suite] = array_column($db->all('SELECT id FROM room_types ORDER BY id'), 'id');
request($owner, '?page=roomsetup', $as($ownerCsrf, 'save-room', ['room_id' => '', 'type_id' => $double, 'floor' => 'Ground', 'numbers' => '101-104, 105']), 303);
request($owner, '?page=roomsetup', $as($ownerCsrf, 'save-room', ['room_id' => '', 'type_id' => $suite, 'floor' => '', 'numbers' => '201']), 303);
request($owner, '?page=roomsetup', $as($ownerCsrf, 'save-room', ['room_id' => '', 'type_id' => $suite, 'floor' => '', 'numbers' => '101']), 409);
check((int)$value('SELECT COUNT(*) FROM rooms') === 6, 'Six rooms expected');
$room = array_column($db->all('SELECT id, number FROM rooms'), 'id', 'number');
check(str_contains(request($owner, '?page=roomsetup', null, 200), 'Double'), 'The setup page must list the types');
check(!str_contains(request($owner, "?page=pos&outlet=$desk1", null, 200), 'Suite'), 'Rooms are booked, not sold as till items');

// ---- Booking
$book = static fn(string $csrf, int|string $number, int $from, int $to, array $fields = []): array => $as($csrf, 'book', $fields + ['request_key' => $key(), 'rooms' => [$room[$number]], 'arrive' => $day($from), 'leave' => $day($to), 'guest' => 'Ann <b>Guest</b>', 'phone' => '0700', 'adults' => 2, 'children' => 0]);
$last = static fn(): int => (int)$value('SELECT MAX(id) FROM bookings');
$status = static fn(int $id): string => (string)$value('SELECT status FROM bookings WHERE id = ?', [$id]);
foreach (['rooms', 'bookings', 'book'] as $page) {
    request($desk, "?page=$page", null, 200);
    request($waiter, "?page=$page", null, 403);
}
request($maid, '?page=bookings', null, 403);
request($maid, '?page=rooms', $book($maidCsrf, '101', 0, 2), 403);
request($other, '?page=book', $book($otherCsrf, '101', 0, 2), 404);
foreach ([[0, 0], [2, 1], [-1, 2], [0, 400]] as [$from, $to]) {
    request($desk, '?page=book', $book($deskCsrf, '101', $from, $to), 422);
}
request($desk, '?page=book', $book($deskCsrf, '101', 0, 2, ['rate' => '5000']), 403);
$first = $book($deskCsrf, '101', 0, 2);
request($desk, '?page=book', $first, 303);
request($desk, '?page=book', $first, 303);
$ann = $last();
check((int)$value('SELECT COUNT(*) FROM bookings') === 1 && (int)$value('SELECT rate FROM bookings') === 100000, 'A repeated request must book once, at the usual price');
request($desk, '?page=book', $book($deskCsrf, '101', 1, 3), 409);
request($desk, '?page=book', $book($deskCsrf, '101', 2, 3, ['guest' => 'Next']), 303);
$next = $last();
$html = request($desk, '?page=bookings', null, 200);
check(str_contains($html, 'Ann &lt;b&gt;Guest&lt;/b&gt;') && !str_contains($html, '<b>Guest</b>'), 'Guest names must be escaped in the calendar');
check(str_contains(request($desk, '?page=bookings&find=0700', null, 200), "id=$ann"), 'A guest can be found by phone');
request($other, "?page=stay&id=$ann", null, 404);

// Two people take the same room at the same moment.
[$desk2, $desk2Csrf] = signIn('desk', $pass);
$pair = curl_multi_init();
foreach ([[$desk, $deskCsrf], [$desk2, $desk2Csrf]] as [$browser, $csrf]) {
    curl_setopt_array($browser, [CURLOPT_URL => $base . '?page=book', CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($book($csrf, '201', 5, 8))]);
    curl_multi_add_handle($pair, $browser);
}
do {
    curl_multi_exec($pair, $running);
    curl_multi_select($pair, 0.1);
} while ($running);
$codes = [];
foreach ([$desk, $desk2] as $browser) {
    $codes[] = curl_getinfo($browser, CURLINFO_RESPONSE_CODE);
    curl_multi_remove_handle($pair, $browser);
}
sort($codes);
check($codes === [303, 409], 'Exactly one of two bookings for one room may succeed: ' . implode(', ', $codes));

// A group gets one booking for each room, or none at all.
$count = (int)$value('SELECT COUNT(*) FROM bookings');
request($desk, '?page=book', $book($deskCsrf, '102', 5, 6, ['rooms' => [$room['102'], $room['201']]]), 409);
check((int)$value('SELECT COUNT(*) FROM bookings') === $count, 'A group booking must not be half made');
request($desk, '?page=book', $book($deskCsrf, '102', 9, 10, ['rooms' => [$room['102'], $room['103']]]), 303);
check((int)$value('SELECT COUNT(*) FROM bookings') === $count + 2, 'A group booking takes both rooms');

// ---- A hold runs out by itself, unless a deposit makes it firm
$pay = static fn(string $csrf, int $id, string $amount, array $fields = []): array => $as($csrf, 'pay-bill', $fields + ['booking_id' => $id, 'request_key' => $key(), 'method' => 'cash', 'amount' => $amount]);
request($desk, '?page=book', $book($deskCsrf, '104', 3, 4, ['hold' => '24', 'guest' => 'Late']), 303);
$late = $last();
check($status($late) === 'held', 'The booking must be held');
$db->run('UPDATE bookings SET hold_until = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = ?', [$late]);
request($waiter, '?page=home', null, 200);
check($status($late) === 'cancelled' && !$value('SELECT COUNT(*) FROM room_nights WHERE booking_id = ?', [$late]), 'An expired hold must free the room');
request($desk, '?page=book', $book($deskCsrf, '104', 3, 5, ['hold' => '24', 'guest' => 'Firm']), 303);
$firm = $last();
request($desk, "?page=stay&id=$firm", $pay($deskCsrf, $firm, '50000'), 409);
request($desk, '?page=till', $as($deskCsrf, 'open-till', ['outlet_id' => $desk1, 'opening_float' => '0']), 303);
request($desk, "?page=stay&id=$firm", $pay($deskCsrf, $firm, '200001'), 422);
$deposit = $pay($deskCsrf, $firm, '50000');
request($desk, "?page=stay&id=$firm", $deposit, 303);
request($desk, "?page=stay&id=$firm", $deposit, 303);
check($status($firm) === 'booked' && $balance('2200') === -50000 && $balance('4000') === 0, 'A deposit is owed to the guest, not income, and counts once');
checkBooks($db);

// ---- Cancelling: the deposit is given back or kept by someone allowed to
request($desk, "?page=stay&id=$firm", $as($deskCsrf, 'cancel-booking', ['booking_id' => $firm, 'reason' => '']), 422);
request($desk, "?page=stay&id=$firm", $as($deskCsrf, 'cancel-booking', ['booking_id' => $firm, 'reason' => 'Did not come']), 303);
request($desk, "?page=stay&id=$firm", $as($deskCsrf, 'keep-deposit', ['booking_id' => $firm, 'reason' => 'Rule']), 403);
$back = static fn(int $id, string $amount): array => $as($ownerCsrf, 'refund-bill', ['booking_id' => $id, 'request_key' => $key(), 'method' => 'mobile_money', 'amount' => $amount]);
request($desk, "?page=stay&id=$firm", ['csrf' => $deskCsrf] + $back($firm, '1000'), 403);
request($owner, "?page=stay&id=$firm", $back($firm, '50001'), 409);
request($owner, "?page=stay&id=$firm", $back($firm, '20000'), 303);
request($owner, "?page=stay&id=$firm", $as($ownerCsrf, 'keep-deposit', ['booking_id' => $firm, 'reason' => 'Late cancellation']), 303);
request($owner, "?page=stay&id=$firm", $as($ownerCsrf, 'keep-deposit', ['booking_id' => $firm, 'reason' => 'Again']), 409);
check($balance('2200') === 0 && $balance('4000') === -30000, 'What is kept becomes income once');
checkBooks($db);
request($desk, "?page=stay&id=$firm", null, 200);

// ---- Check in
request($desk, "?page=stay&id=$ann", $pay($deskCsrf, $ann, '60000'), 303);
$enter = static fn(string $csrf, int $id, array $fields = []): array => $as($csrf, 'check-in', $fields + ['booking_id' => $id, 'guest' => 'Ann Guest', 'phone' => '0700', 'id_kind' => 'Passport', 'id_number' => 'SECRET-77', 'adults' => 2, 'children' => 0, 'allow_charges' => '1']);
request($desk, "?page=stay&id=$next", $enter($deskCsrf, $next), 409);
request($maid, '?page=rooms', $as($maidCsrf, 'mark-room', ['room_id' => $room['101'], 'clean' => '0']), 303);
request($desk, "?page=stay&id=$ann", $enter($deskCsrf, $ann), 409);
request($maid, '?page=rooms', $as($maidCsrf, 'mark-room', ['room_id' => $room['101'], 'clean' => '1']), 303);
request($desk, "?page=stay&id=$ann", $enter($deskCsrf, $ann), 303);
request($desk, "?page=stay&id=$ann", $enter($deskCsrf, $ann), 409);
check((int)$value('SELECT COUNT(*) FROM orders WHERE booking_id = ?', [$ann]) === 1 && $balance('2200') === 0 && $balance('1100') === 40000, 'The first night is charged and the deposit counts against it');
checkBooks($db);
$html = request($maid, '?page=rooms', null, 200);
check(str_contains($html, 'Guest inside') && !str_contains($html, 'Ann') && !str_contains($html, 'SECRET'), 'Cleaners must not see who is in a room');
check(str_contains(request($desk, "?page=stay&id=$ann", null, 200), 'SECRET-77'), 'The front desk sees the ID');

// ---- An order goes on the room bill
$cat = $value("SELECT id FROM catalog_categories WHERE name = 'Accommodation'");
request($owner, '?page=catalog', $as($ownerCsrf, 'save-item', ['item_name' => 'Soda', 'price' => '4000', 'cost' => '1000', 'kind' => 'service', 'category_id' => $cat, 'unit' => 'each', 'active' => 1, 'sku' => 'S1']), 303);
$soda = $value("SELECT id FROM catalog_items WHERE name = 'Soda'");
$html = request($waiter, "?page=pos&outlet=$bar", null, 200);
check(str_contains($html, 'Ann Guest') && !str_contains($html, 'SECRET-77'), 'The till offers guests who are here, without their ID');
$order = static fn(array $fields = []): array => $as($waiterCsrf, 'place-order', $fields + ['request_key' => $key(), 'outlet_id' => $bar, 'items' => [$soda => 2], 'destination' => '', 'expected_total' => '8000', 'booking_id' => $ann]);
request($waiter, '?page=pos', $order(['booking_id' => $next]), 409);
request($waiter, '?page=pos', $order(), 303);
$drink = $value('SELECT MAX(id) FROM orders');
check((int)$value('SELECT booking_id FROM orders WHERE id = ?', [$drink]) === $ann, 'The order must be on the room bill');
request($owner, '?page=till', $as($ownerCsrf, 'open-till', ['outlet_id' => $bar, 'opening_float' => '0']), 303);
request($owner, "?page=order&id=$drink", $as($ownerCsrf, 'pay-order', ['order_id' => $drink, 'request_key' => $key(), 'method' => 'cash', 'amount' => '8000']), 409);
checkBooks($db);

// ---- Nights pass
$back1 = static function (int $id) use ($db): void {
    $db->run('UPDATE room_nights SET night = night - INTERVAL 1 DAY WHERE booking_id = ? ORDER BY night', [$id]);
    $db->run('UPDATE orders o JOIN room_nights n ON n.order_id = o.id SET o.business_date = n.night WHERE n.booking_id = ?', [$id]);
    $db->run('UPDATE bookings SET arrive = arrive - INTERVAL 1 DAY, `leave` = `leave` - INTERVAL 1 DAY WHERE id = ?', [$id]);
};
$back1($ann);
request($waiter, '?page=home', null, 200);
check((int)$value('SELECT COUNT(*) FROM orders WHERE booking_id = ?', [$ann]) === 2, 'A night that is not over is not charged yet');
$back1($ann);
request($waiter, '?page=home', null, 200);
request($waiter, '?page=home', null, 200);
check((int)$value('SELECT COUNT(*) FROM orders WHERE booking_id = ?', [$ann]) === 3 && $value('SELECT MAX(business_date) FROM orders WHERE booking_id = ? AND outlet_id = ?', [$ann, $desk1]) === $day(-1), 'Each finished night is charged once, on its own day');
checkBooks($db);

// ---- A correction needs approval, and check-out waits for it
request($desk, "?page=stay&id=$ann", $as($deskCsrf, 'check-out', ['booking_id' => $ann, 'end_note' => '']), 409);
$line = $value('SELECT id FROM order_lines WHERE order_id = ?', [$drink]);
request($waiter, "?page=order&id=$drink", $as($waiterCsrf, 'request-cancel', ['order_id' => $drink, 'lines' => [$line => 1], 'reason' => 'Wrong order']), 303);
request($desk, "?page=stay&id=$ann", $pay($deskCsrf, $ann, '148001'), 422);
request($desk, "?page=stay&id=$ann", $pay($deskCsrf, $ann, '148000', ['tendered' => '150000']), 303);
$html = request($desk, '?page=receipt&id=' . $value('SELECT MAX(id) FROM receipts'), null, 200);
check(str_contains($html, 'Ann Guest') && str_contains($html, '2,000'), 'The receipt names the guest and shows the change');
request($desk, "?page=stay&id=$ann", $as($deskCsrf, 'check-out', ['booking_id' => $ann, 'end_note' => '']), 409);
$ask = $value('SELECT id FROM cancellation_requests WHERE order_id = ?', [$drink]);
request($owner, "?page=order&id=$drink", $as($ownerCsrf, 'decide-cancel', ['order_id' => $drink, 'request_id' => $ask, 'decision' => 'approved', 'decision_note' => '']), 303);
request($desk, "?page=stay&id=$ann", $as($deskCsrf, 'check-out', ['booking_id' => $ann, 'end_note' => '']), 409);
request($owner, "?page=stay&id=$ann", $back($ann, '4000'), 303);
request($desk, "?page=stay&id=$ann", $as($deskCsrf, 'check-out', ['booking_id' => $ann, 'end_note' => '']), 303);
check($status($ann) === 'out' && (int)$value('SELECT clean FROM rooms WHERE id = ?', [$room['101']]) === 0 && $balance('1100') === 0, 'Check-out settles the bill and sends the room to be cleaned');
checkBooks($db);

// ---- Moving, staying longer and leaving early
request($desk, '?page=book', $book($deskCsrf, '102', 0, 3, ['here' => '1', 'guest' => 'Ben']), 303);
$ben = $last();
check($status($ben) === 'in', 'A guest at the desk is checked in at once');
$change = static fn(int $to, string $number, array $fields = []): array => $as($deskCsrf, 'change-stay', $fields + ['booking_id' => $ben, 'leave' => $day($to), 'room_id' => $room[$number]]);
request($desk, "?page=stay&id=$ben", $change(10, '102'), 409);
request($desk, "?page=stay&id=$ben", $change(4, '101'), 409);
request($desk, "?page=stay&id=$ben", $change(4, '201', ['keep_rate' => '1']), 303);
check((int)$value('SELECT rate FROM bookings WHERE id = ?', [$ben]) === 250000 && (int)$value('SELECT COUNT(*) FROM room_nights WHERE booking_id = ? AND room_id = ?', [$ben, $room['201']]) === 3, 'A new room changes the price of the nights to come, and not the night on the bill');
check(!(int)$value('SELECT clean FROM rooms WHERE id = ?', [$room['102']]), 'The room they left needs cleaning');
request($desk, "?page=stay&id=$ben", $change(0, '201'), 422);
request($desk, "?page=stay&id=$ben", $pay($deskCsrf, $ben, '100000', ['method' => 'card']), 303);
request($desk, "?page=stay&id=$ben", $as($deskCsrf, 'check-out', ['booking_id' => $ben, 'end_note' => 'Left early']), 303);
check(!$value('SELECT COUNT(*) FROM room_nights WHERE booking_id = ? AND order_id IS NULL', [$ben]), 'Nights after an early check-out go back on sale');
checkBooks($db);

// ---- Repairs
$close = static fn(string $csrf, string $number, int $from, int $to): array => $as($csrf, 'close-room', ['room_id' => $room[$number], 'from' => $day($from), 'to' => $day($to), 'reason' => 'Shower']);
request($desk, '?page=rooms', $close($deskCsrf, '105', 0, 2), 403);
request($owner, '?page=roomsetup', $close($ownerCsrf, '101', 1, 4), 409);
request($owner, '?page=roomsetup', $close($ownerCsrf, '105', 0, 2), 303);
request($desk, '?page=book', $book($deskCsrf, '105', 1, 3), 409);
check(str_contains(request($desk, '?page=rooms', null, 200), 'Shower'), 'The board must show why a room is closed');
request($owner, '?page=roomsetup', $as($ownerCsrf, 'open-room', ['closure_id' => $value('SELECT MAX(id) FROM room_closures')]), 303);
request($desk, '?page=book', $book($deskCsrf, '105', 1, 3), 303);
request($owner, '?page=roomsetup', $as($ownerCsrf, 'save-room', ['room_id' => $room['105'], 'type_id' => $double, 'number' => '105', 'floor' => '']), 409);

// ---- Reports and the till agree
foreach (['html', 'pdf', 'csv'] as $format) {
    request($owner, "?page=reports&report=rooms&format=$format", null, 200);
}
check(str_contains(request($owner, "?page=reports&report=daily&from={$day(0)}&to={$day(0)}", null, 200), "258,000"), "Room payments belong in the daily report");
$cash = (int)$value("SELECT SUM(amount) FROM payments WHERE method = 'cash' AND shift_id = (SELECT id FROM till_shifts WHERE outlet_id = ?)", [$desk1]);
request($desk, '?page=till', $as($deskCsrf, 'close-till', ['counted_cash' => (string)$cash, 'note' => '']), 303);
check((int)$value('SELECT expected_cash FROM till_shifts WHERE outlet_id = ?', [$desk1]) === $cash, 'Cash for rooms must be expected in the till');
checkBooks($db);
echo "Rooms HTTP integration passed: setup, booking, concurrency, groups, holds, deposits, check-in, room bills, nights, corrections, check-out, moves, repairs, privacy and reports.\n";
