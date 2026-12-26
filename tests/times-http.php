<?php
declare(strict_types=1);

// Services booked by time, such as a sauna, over HTTP. Run through tests/run.sh.
$base = getenv('HMS_TEST_URL') ?: 'http://127.0.0.1:8199/';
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

// The hotel keeps a time zone where it is around noon, so that "now" is always inside opening hours.
$offset = 12 - (int)gmdate('G');
$zone = 'UTC';
foreach (DateTimeZone::listIdentifiers() as $name) {
    if ((new DateTimeZone($name))->getOffset(new DateTimeImmutable()) === $offset * 3600) {
        $zone = $name;
        break;
    }
}
$now = new DateTimeImmutable('now', new DateTimeZone($zone));
$today = $now->format('Y-m-d');
$tomorrow = $now->modify('+1 day')->format('Y-m-d');
$slot = $now->format('H:00');
$next = $now->modify('+1 hour')->format('H:00');

$pass = bin2hex(random_bytes(12));
$setup = browser();
request($setup, '?page=setup', ['action' => 'install', 'csrf' => csrf(request($setup, '?page=setup', null, 200)), 'setup_token' => $token, 'business' => 'Synthetic Spa',
    'contact' => '', 'currency' => 'UGX', 'timezone' => $zone, 'name' => 'Owner', 'username' => 'owner', 'password' => $pass], 303);
[$owner, $ownerCsrf] = signIn('owner', $pass);
request($owner, '?page=organization', $as($ownerCsrf, 'create-department', ['location_name' => 'Hotel']), 303);
foreach (['Spa', 'Bar'] as $name) {
    request($owner, '?page=organization', $as($ownerCsrf, 'create-outlet', ['location_name' => $name, 'department_id' => $value('SELECT id FROM departments')]), 303);
}
[$spa, $bar] = [$value("SELECT id FROM outlets WHERE name = 'Spa'"), $value("SELECT id FROM outlets WHERE name = 'Bar'")];
foreach (['cashier' => ['Cashier', "o:$spa"], 'supervisor' => ['Supervisor', "o:$spa"], 'waiter' => ['Waiter', "o:$spa"], 'barman' => ['Cashier', "o:$bar"]] as $name => [$role, $scope]) {
    request($owner, '?page=accounts', $as($ownerCsrf, 'create-account', ['name' => ucfirst($name), 'username' => $name, 'password' => $pass, 'confirm_password' => $pass,
        'role_id' => $value('SELECT id FROM roles WHERE name = ?', [$role]), 'scope' => $scope]), 303);
    [${$name}, ${$name . 'Csrf'}] = signIn($name, $pass);
}
request($owner, '?page=catalog', $as($ownerCsrf, 'add-starter-categories'), 303);
request($owner, '?page=catalog', $as($ownerCsrf, 'save-item', ['item_name' => 'Sauna', 'price' => '30,000', 'kind' => 'service', 'category_id' => $value('SELECT MIN(id) FROM catalog_categories'), 'unit' => 'person', 'active' => 1]), 303);
$item = $value('SELECT id FROM catalog_items');

// ---- Setting up
check(str_contains(request($cashier, "?page=pos&outlet=$spa", null, 200), "data-id=\"$item\""), 'A service without times is sold on the till');
$service = static fn(string $csrf, array $fields = []): array => $as($csrf, 'save-service', $fields + ['service_id' => '', 'item_id' => $item, 'outlet_id' => $spa, 'places' => 3, 'minutes' => 60, 'opens' => '06:00', 'closes' => '22:00']);
request($cashier, '?page=timesetup', null, 403);
request($cashier, '?page=times', $service($cashierCsrf), 403);
request($owner, '?page=timesetup', $service($ownerCsrf, ['closes' => '06:30']), 422);
request($owner, '?page=timesetup', $service($ownerCsrf), 303);
request($owner, '?page=timesetup', $service($ownerCsrf), 422);
$sauna = $value('SELECT id FROM service_times');
$html = request($cashier, "?page=pos&outlet=$spa", null, 200);
check(!str_contains($html, "data-id=\"$item\"") && str_contains($html, "?page=times&amp;service=$sauna"), 'A service with times is booked on its own page, and the till links there');
request($waiter, '?page=times', null, 403);
check(!str_contains(request($barman, '?page=times', null, 200), 'Sauna,'), 'Another outlet must not see the sauna');

// ---- Booking places
$add = static fn(string $csrf, array $fields = []): array => $as($csrf, 'add-visit', $fields + ['request_key' => $key(), 'service_id' => $sauna, 'day' => $tomorrow, 'time' => '10:00', 'times' => 1, 'places' => 1, 'guest' => 'Ann <i>One</i>', 'phone' => '0700']);
$last = static fn(): int => (int)$value('SELECT MAX(id) FROM visits');
$status = static fn(int $id): string => (string)$value('SELECT status FROM visits WHERE id = ?', [$id]);
request($barman, '?page=times', $add($barmanCsrf), 404);
foreach ([['time' => '10:30'], ['time' => '05:00'], ['time' => '21:00', 'times' => 2], ['times' => 13], ['places' => 0], ['day' => '2020-01-01'], ['day' => $today, 'time' => '06:00'], ['guest' => '']] as $wrong) {
    request($cashier, '?page=times', $add($cashierCsrf, $wrong), 422);
}
$first = $add($cashierCsrf, ['places' => 2, 'times' => 2]);
request($cashier, '?page=times', $first, 303);
request($cashier, '?page=times', $first, 303);
$ann = $last();
check((int)$value('SELECT COUNT(*) FROM visits') === 1 && !$value('SELECT COUNT(*) FROM orders'), 'A repeated request books once, and a booking is not charged');
$html = request($cashier, "?page=times&service=$sauna&day=$tomorrow", null, 200);
check(str_contains($html, 'Ann &lt;i&gt;One&lt;/i&gt;') && !str_contains($html, '<i>One</i>'), 'Guest names must be escaped');
request($cashier, '?page=times', $add($cashierCsrf, ['places' => 2, 'time' => '11:00']), 409);
request($cashier, '?page=times', $add($cashierCsrf, ['places' => 2, 'time' => '09:00', 'times' => 2]), 409);
request($cashier, '?page=times', $add($cashierCsrf, ['places' => 3, 'time' => '12:00']), 303);

// Two people take the last place at the same moment.
[$cashier2, $cashier2Csrf] = signIn('cashier', $pass);
$pair = curl_multi_init();
foreach ([[$cashier, $cashierCsrf], [$cashier2, $cashier2Csrf]] as [$browser, $csrf]) {
    curl_setopt_array($browser, [CURLOPT_URL => $base . '?page=times', CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($add($csrf))]);
    curl_multi_add_handle($pair, $browser);
}
do {
    curl_multi_exec($pair, $running);
    curl_multi_select($pair, 0.1);
} while ($running);
$codes = [];
foreach ([$cashier, $cashier2] as $browser) {
    $codes[] = curl_getinfo($browser, CURLINFO_RESPONSE_CODE);
    curl_multi_remove_handle($pair, $browser);
}
sort($codes);
check($codes === [303, 409], 'Exactly one of two guests may get the last place: ' . implode(', ', $codes));

// ---- Moving and cancelling
$on = static fn(string $csrf, string $action, int $id, array $fields = []): array => $as($csrf, $action, $fields + ['visit_id' => $id]);
request($cashier, "?page=visit&id=$ann", $on($cashierCsrf, 'start-visit', $ann), 409);
request($cashier, "?page=visit&id=$ann", $on($cashierCsrf, 'move-visit', $ann, ['day' => $tomorrow, 'time' => '11:00']), 409);
request($cashier, "?page=visit&id=$ann", $on($cashierCsrf, 'move-visit', $ann, ['day' => $tomorrow, 'time' => '14:00']), 303);
check($value('SELECT ends FROM visits WHERE id = ?', [$ann]) === "$tomorrow 16:00:00", 'A moved visit keeps its length');
request($barman, "?page=visit&id=$ann", null, 404);
request($cashier, "?page=visit&id=$ann", $on($cashierCsrf, 'cancel-visit', $ann, ['reason' => '']), 422);
request($cashier, "?page=visit&id=$ann", $on($cashierCsrf, 'cancel-visit', $ann, ['reason' => 'Did not come']), 303);
request($cashier, '?page=times', $add($cashierCsrf, ['places' => 3, 'time' => '14:00', 'times' => 2, 'charge' => '1']), 303);
$paidAhead = $last();
$order = (int)$value('SELECT order_id FROM visits WHERE id = ?', [$paidAhead]);
check((int)$value('SELECT total FROM orders WHERE id = ?', [$order]) === 180000, 'Three people for two times are charged six times the price');
request($cashier, "?page=visit&id=$paidAhead", $on($cashierCsrf, 'cancel-visit', $paidAhead, ['reason' => 'Changed their mind']), 303);
check(str_contains(request($cashier, "?page=visit&id=$paidAhead", null, 200), 'The charge is still there') && $value('SELECT status FROM orders WHERE id = ?', [$order]) === 'submitted', 'Cancelling a visit must not quietly cancel its charge');
checkBooks($db);

// ---- A walk-in guest, a locker and things kept
$walk = $add($cashierCsrf, ['day' => $today, 'time' => $slot, 'guest' => '', 'start' => '1', 'tag' => '4', 'kept' => 'Phone & watch']);
request($cashier, '?page=times', $walk, 303);
$guest = $last();
$order = (int)$value('SELECT order_id FROM visits WHERE id = ?', [$guest]);
check($status($guest) === 'in' && (int)$value('SELECT total FROM orders WHERE id = ?', [$order]) === 30000, 'A walk-in guest is inside and charged');
request($supervisor, '?page=times', $add($supervisorCsrf, ['day' => $today, 'time' => $slot, 'start' => '1', 'tag' => '4']), 409);
request($cashier, '?page=till', $as($cashierCsrf, 'open-till', ['outlet_id' => $spa, 'opening_float' => '0']), 303);
request($cashier, "?page=order&id=$order", $as($cashierCsrf, 'pay-order', ['order_id' => $order, 'request_key' => $key(), 'method' => 'cash', 'amount' => '30000']), 303);
$receipt = $db->one('SELECT id, number FROM receipts WHERE order_id = ?', [$order]);
$html = request($cashier, "?page=receipt&id={$receipt['id']}", null, 200);
check(str_contains($html, 'Phone &amp; watch') && str_contains($html, 'get your things back'), 'The receipt lists what the hotel keeps');
foreach ([sprintf('R%06d', $receipt['number']), sprintf('S%06d', $value('SELECT number FROM visits WHERE id = ?', [$guest])), '4'] as $code) {
    request($cashier, '?page=times&find=' . $code, null, 303);
    check(str_ends_with((string)curl_getinfo($cashier, CURLINFO_REDIRECT_URL), "?page=visit&id=$guest"), "Scanning $code must open the visit");
}
request($cashier, "?page=visit&id=$guest", $on($cashierCsrf, 'cancel-visit', $guest, ['reason' => 'x']), 409);
request($cashier, "?page=visit&id=$guest", $on($cashierCsrf, 'finish-visit', $guest), 409);
request($cashier, "?page=visit&id=$guest", $on($cashierCsrf, 'finish-visit', $guest, ['returned' => '1']), 303);
check($status($guest) === 'done' && $value('SELECT finished_by FROM visits WHERE id = ?', [$guest]) === $value("SELECT id FROM users WHERE username = 'cashier'"), 'Finishing records who gave the things back');
checkBooks($db);

// ---- A room guest
request($owner, '?page=roomsetup', $as($ownerCsrf, 'save-type', ['type_id' => '', 'name' => 'Double', 'price' => '100000', 'sleeps' => 2, 'outlet_id' => $bar]), 303);
request($owner, '?page=roomsetup', $as($ownerCsrf, 'save-room', ['room_id' => '', 'type_id' => $value('SELECT id FROM room_types'), 'floor' => '', 'numbers' => '7']), 303);
request($owner, '?page=book', $as($ownerCsrf, 'book', ['request_key' => $key(), 'rooms' => [$value('SELECT id FROM rooms')], 'arrive' => $today, 'leave' => $tomorrow, 'guest' => 'Room Guest', 'adults' => 1, 'children' => 0, 'here' => '1']), 303);
$stay = (int)$value('SELECT id FROM bookings');
request($supervisor, '?page=times', $add($supervisorCsrf, ['day' => $today, 'time' => $next, 'booking_id' => $stay, 'guest' => '']), 303);
$visit = $last();
request($supervisor, "?page=visit&id=$visit", $on($supervisorCsrf, 'start-visit', $visit, ['to' => 'room']), 303);
check((int)$value('SELECT o.booking_id FROM visits v JOIN orders o ON o.id = v.order_id WHERE v.id = ?', [$visit]) === $stay && str_contains(request($owner, "?page=stay&id=$stay", null, 200), 'Sauna'), 'The visit goes on the room bill');
request($supervisor, "?page=visit&id=$visit", null, 200);
request($supervisor, '?page=times', $add($supervisorCsrf, ['day' => $tomorrow, 'time' => '18:00', 'booking_id' => $stay, 'guest' => '']), 303);
$later = $last();
$db->run("UPDATE bookings SET status = 'out' WHERE id = ?", [$stay]);
$db->run('UPDATE visits SET starts = ?, ends = ? WHERE id = ?', ["$today $next:00", "$today 23:59:00", $later]);
request($supervisor, "?page=visit&id=$later", $on($supervisorCsrf, 'start-visit', $later, ['to' => 'room']), 409);
request($supervisor, "?page=visit&id=$later", $on($supervisorCsrf, 'start-visit', $later, ['to' => 'now']), 303);
check($value('SELECT o.booking_id FROM visits v JOIN orders o ON o.id = v.order_id WHERE v.id = ?', [$later]) === null, 'A guest who checked out pays for the visit');
checkBooks($db);

// ---- Switching it off sells it on the till again
request($owner, '?page=timesetup', $as($ownerCsrf, 'save-service', ['service_id' => $sauna, 'places' => 3, 'minutes' => 60, 'opens' => '06:00', 'closes' => '00:00']), 303);
check((int)$value('SELECT closes FROM service_times') === 1440 && str_contains(request($cashier, "?page=pos&outlet=$spa", null, 200), "data-id=\"$item\""), 'Without times the service returns to the till');
request($cashier, '?page=times', $add($cashierCsrf, ['time' => '20:00']), 404);
echo "Service times HTTP integration passed: setup, places, concurrency, moves, cancellations, walk-ins, lockers, things kept, scanning, room bills and scope.\n";
