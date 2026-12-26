<?php
declare(strict_types=1);

// Catalog, stock, POS, till, receipt and cancellation rules over HTTP. Run through tests/run.sh.
$base = getenv('HMS_TEST_URL') ?: 'http://127.0.0.1:8192/';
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

/** Sends requests at the same moment from different browsers and returns their status codes. */
function together(array $calls): array
{
    $multi = curl_multi_init();
    foreach ($calls as [$browser, $path, $fields]) {
        curl_setopt_array($browser, [CURLOPT_URL => $GLOBALS['base'] . $path, CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($fields)]);
        curl_multi_add_handle($multi, $browser);
    }
    do {
        curl_multi_exec($multi, $running);
        curl_multi_select($multi, 0.1);
    } while ($running);
    $codes = [];
    foreach ($calls as [$browser]) {
        $codes[] = curl_getinfo($browser, CURLINFO_RESPONSE_CODE);
        curl_multi_remove_handle($multi, $browser);
    }
    sort($codes);
    return $codes;
}

function location(CurlHandle $browser): string
{
    return (string)parse_url((string)curl_getinfo($browser, CURLINFO_REDIRECT_URL), PHP_URL_QUERY);
}

// ---- Property, outlets and staff
$pass = bin2hex(random_bytes(12));
$setup = browser();
request($setup, '?page=setup', ['action' => 'install', 'csrf' => csrf(request($setup, '?page=setup', null, 200)), 'setup_token' => $token, 'business' => 'Synthetic Inn',
    'contact' => '', 'currency' => 'UGX', 'timezone' => 'Africa/Kampala', 'name' => 'Owner', 'username' => 'owner', 'password' => $pass], 303);
[$owner, $ownerCsrf] = signIn('owner', $pass);
$as = static fn(string $csrf, string $action, array $fields = []): array => ['csrf' => $csrf, 'action' => $action] + $fields;
request($owner, '?page=organization', $as($ownerCsrf, 'create-department', ['location_name' => 'Food']), 303);
$department = $value('SELECT id FROM departments');
foreach (['Bar', 'Spa'] as $name) {
    request($owner, '?page=organization', $as($ownerCsrf, 'create-outlet', ['location_name' => $name, 'department_id' => $department]), 303);
}
$bar = $value("SELECT id FROM outlets WHERE name = 'Bar'");
$spa = $value("SELECT id FROM outlets WHERE name = 'Spa'");
$staff = [];
foreach (['waiter' => ['Waiter', $bar], 'cashier' => ['Cashier', $bar], 'cashier2' => ['Cashier', $bar], 'manager' => ['Manager', $bar], 'masseur' => ['Cashier', $spa], 'porter' => ['General Staff', $bar]] as $name => [$role, $outlet]) {
    request($owner, '?page=accounts', $as($ownerCsrf, 'create-account', ['name' => ucfirst($name), 'username' => $name, 'password' => $pass, 'confirm_password' => $pass,
        'role_id' => $value('SELECT id FROM roles WHERE name = ?', [$role]), 'scope' => 'o:' . $outlet]), 303);
    $staff[$name] = signIn($name, $pass);
}
[$waiter, $waiterCsrf] = $staff['waiter'];
[$cashier, $cashierCsrf] = $staff['cashier'];
[$cashier2, $cashier2Csrf] = $staff['cashier2'];
[$manager, $managerCsrf] = $staff['manager'];
[$masseur, $masseurCsrf] = $staff['masseur'];
[$porter, $porterCsrf] = $staff['porter'];

// ---- Catalog, pictures and stock
request($owner, '?page=catalog', $as($ownerCsrf, 'add-starter-categories'), 303);
request($owner, '?page=catalog', $as($ownerCsrf, 'add-starter-categories'), 303);
check((int)$value('SELECT COUNT(*) FROM catalog_categories') === 10, 'Starter categories should be added once');
$drinks = $value("SELECT id FROM catalog_categories WHERE name = 'Bar & drinks'");
$save = static fn(string $csrf, array $fields): array => $as($csrf, 'save-item', $fields + ['category_id' => $drinks, 'kind' => 'product', 'unit' => 'each', 'active' => '1']);
request($owner, '?page=catalog', $save($ownerCsrf, ['item_name' => 'Free lunch', 'price' => '0']), 422);
request($owner, '?page=catalog', $save($ownerCsrf, ['item_name' => 'Fraction', 'price' => '10.50']), 422);
request($owner, '?page=catalog', $save($ownerCsrf, ['item_name' => 'Soda <b>', 'price' => '4,000', 'cost' => '2200', 'sku' => 'D-2', 'track_stock' => '1', 'quantity' => '10', 'opening_outlet' => $bar]), 303);
request($owner, '?page=catalog', $save($ownerCsrf, ['item_name' => 'Copycat', 'price' => '1', 'sku' => 'd-2']), 409);
request($owner, '?page=catalog', $save($ownerCsrf, ['item_name' => 'Massage', 'price' => '70000', 'kind' => 'service', 'unit' => 'hour', 'track_stock' => '1', 'outlets' => [(string)$spa]]), 303);
request($owner, '?page=catalog', $save($ownerCsrf, ['item_name' => 'Sauna', 'price' => '30000', 'cost' => '5000', 'kind' => 'service', 'unit' => 'session']), 303);
$soda = $value("SELECT id FROM catalog_items WHERE sku = 'D-2'");
$massage = $value("SELECT id FROM catalog_items WHERE name = 'Massage'");
$sauna = $value("SELECT id FROM catalog_items WHERE name = 'Sauna'");
check((int)$value('SELECT track_stock FROM catalog_items WHERE id = ?', [$massage]) === 0, 'Services must never count stock');
$stock = static fn(): int => (int)$value('SELECT quantity FROM stock_balances WHERE outlet_id = ? AND item_id = ?', [$bar, $soda]);
check($stock() === 10, 'Opening stock missing');
request($owner, '?page=business', $as($ownerCsrf, 'save-business', ['business' => 'Synthetic Inn', 'currency' => 'USD', 'timezone' => 'Africa/Kampala']), 409);
foreach (['catalog', 'stock', 'pos', 'orders', 'till', 'sales', 'accounts'] as $page) {
    request($porter, "?page=$page", null, 403);
}
request($porter, '?page=home', $save($porterCsrf, ['item_name' => 'X', 'price' => '1']), 403);
request($porter, '?page=home', $as($porterCsrf, 'place-order'), 403);

$picture = tempnam(sys_get_temp_dir(), 'hms');
imagepng(imagecreatetruecolor(1200, 800), $picture);
$upload = static function (string $file) use ($owner, $save, $ownerCsrf, $soda): int {
    curl_setopt_array($owner, [CURLOPT_URL => $GLOBALS['base'] . '?page=catalog', CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $save($ownerCsrf, ['item_id' => (string)$soda, 'item_name' => 'Soda <b>', 'price' => '4000', 'cost' => '2200', 'sku' => 'D-2', 'track_stock' => '1']) + ['image' => new CURLFile($file, 'image/png', 'x.png')]]);
    curl_exec($owner);
    return curl_getinfo($owner, CURLINFO_RESPONSE_CODE);
};
check($upload($picture) === 303, 'Picture upload failed');
$jpeg = request($waiter, "?page=image&id=$soda&v=1", null, 200);
check(getimagesizefromstring($jpeg)[0] === 640 && getimagesizefromstring($jpeg)['mime'] === 'image/jpeg', 'Picture was not resized to JPEG');
file_put_contents($picture, '<?php echo "not a picture";');
check($upload($picture) === 422, 'A file that is not a picture must be refused');
unlink($picture);

// ---- Suggested products wait for approval, as in Sauna Manager
request($cashier, '?page=catalog', $save($cashierCsrf, ['item_name' => 'Juice', 'price' => '5000', 'cost' => '2600', 'track_stock' => '1', 'favorite' => '1', 'quantity' => '6', 'opening_outlet' => $bar]), 303);
$juice = $value("SELECT id FROM catalog_items WHERE name = 'Juice'");
check($value('SELECT approval FROM catalog_items WHERE id = ?', [$juice]) === 'pending', 'A suggestion must wait');
check(!str_contains(request($cashier, '?page=pos', null, 200), 'data-name="Juice"'), 'A waiting item must not be on the till');
request($cashier, '?page=catalog', $as($cashierCsrf, 'decide-items', ['ids' => [$juice], 'decision' => 'approved']), 403);
request($cashier, '?page=catalog', $save($cashierCsrf, ['item_id' => $soda, 'item_name' => 'Cheap soda', 'price' => '1']), 403);
request($cashier2, '?page=catalog', $save($cashier2Csrf, ['item_id' => $juice, 'item_name' => 'Not mine', 'price' => '1']), 403);
request($cashier2, '?page=catalog', $as($cashier2Csrf, 'withdraw-item', ['item_id' => $juice]), 403);
request($owner, '?page=catalog', $as($ownerCsrf, 'decide-items', ['ids' => [$juice], 'decision' => 'approved']), 303);
request($owner, '?page=catalog', $as($ownerCsrf, 'decide-items', ['ids' => [$juice], 'decision' => 'rejected']), 409);
request($cashier, '?page=catalog', $as($cashierCsrf, 'withdraw-item', ['item_id' => $juice]), 403);
check(str_contains(request($cashier, '?page=pos', null, 200), 'data-name="Juice"'), 'An approved item must be on the till');
request($cashier, '?page=catalog', $save($cashierCsrf, ['item_name' => 'Mistake', 'price' => '5', 'track_stock' => '1', 'quantity' => '1', 'opening_outlet' => $bar]), 303);
request($cashier, '?page=catalog', $as($cashierCsrf, 'withdraw-item', ['item_id' => $value("SELECT id FROM catalog_items WHERE name = 'Mistake'")]), 303);
check($value("SELECT id FROM catalog_items WHERE name = 'Mistake'") === null, 'Own suggestion should be removable');

// ---- Selling
$sell = static fn(string $csrf, array $items, int $total, array $extra = []): array => $as($csrf, 'place-order', $extra + ['request_key' => $key(), 'outlet_id' => $bar, 'items' => $items, 'destination' => '', 'expected_total' => (string)$total]);
request($cashier, '?page=pos', $sell($cashierCsrf, [$soda => 1], 4000, ['method' => 'cash']), 409); // till closed
request($cashier, '?page=till', $as($cashierCsrf, 'open-till', ['outlet_id' => $spa, 'opening_float' => '0']), 403);
request($cashier, '?page=till', $as($cashierCsrf, 'open-till', ['outlet_id' => $bar, 'opening_float' => '50,000']), 303);
request($cashier, '?page=till', $as($cashierCsrf, 'open-till', ['outlet_id' => $bar, 'opening_float' => '0']), 409);
$sale = $sell($cashierCsrf, [$soda => 2, $sauna => 1], 38000, ['method' => 'cash', 'tendered' => '50000']);
request($cashier, '?page=pos', $sale, 303);
$receipt = location($cashier);
check(preg_match('/^page=receipt&id=\d+$/D', $receipt) === 1, 'A paid sale should lead to its receipt');
request($cashier, '?page=pos', $sale, 303);
check(location($cashier) === $receipt, 'The same submission must return the same receipt');
request($cashier, '?page=pos', array_replace($sale, ['items' => [$soda => 1], 'expected_total' => '4000']), 409);
check((int)$value('SELECT COUNT(*) FROM orders') === 1 && (int)$value('SELECT COUNT(*) FROM payments') === 1 && $stock() === 8, 'A repeated sale must not count twice');
$html = request($cashier, "?$receipt", null, 200);
check(str_contains($html, 'Soda &lt;b&gt;') && str_contains($html, '12,000') && str_contains($html, 'R000001') && str_contains($html, 'class="barcode"'), 'Receipt is missing change, number or barcode');
request($cashier, '?page=pos', $sell($cashierCsrf, [$soda => 1], 3999), 409); // stale price
request($cashier, '?page=pos', $sell($cashierCsrf, [$soda => 9], 36000), 409); // more than in stock
request($cashier, '?page=pos', $sell($cashierCsrf, [$massage => 1], 70000), 409); // other outlet only
request($cashier, '?page=pos', $sell($cashierCsrf, [$soda => 1], 4000, ['outlet_id' => $spa]), 403);
request($cashier, '?page=pos', $sell($cashierCsrf, [], 0), 422);
request($cashier, '?page=pos', $sell($cashierCsrf, [$soda => 1], 4000, ['method' => 'cash', 'tendered' => '3000']), 422);
check($stock() === 8 && (int)$value('SELECT COUNT(*) FROM orders') === 1, 'A refused sale must leave nothing behind');
request($masseur, "?$receipt", null, 404);
request($waiter, "?$receipt", null, 403);

// Receipts keep the original business and item names, and reprints are copies.
request($cashier, "?$receipt", $as($cashierCsrf, 'print-receipt', ['receipt_id' => explode('=', $receipt)[2]]), 303);
request($owner, '?page=catalog', $save($ownerCsrf, ['item_id' => $soda, 'item_name' => 'Cola', 'price' => '4500', 'cost' => '2500', 'sku' => 'D-2', 'track_stock' => '1']), 303);
$html = request($cashier, "?$receipt", null, 200);
check(str_contains($html, 'COPY') && str_contains($html, 'Soda &lt;b&gt;') && str_contains($html, '38,000'), 'A reprint must be a copy of the original');
check((int)$value('SELECT COUNT(*) FROM catalog_prices WHERE item_id = ?', [$soda]) === 2, 'Price history missing');

// ---- Waiters order, cashiers collect
request($waiter, '?page=pos', $sell($waiterCsrf, [$soda => 1], 4500, ['method' => 'cash']), 403);
request($waiter, '?page=pos', $sell($waiterCsrf, [$soda => 3], 13500, ['destination' => 'Table 4']), 303);
$order = (int)explode('=', location($waiter))[2];
$line = $value('SELECT id FROM order_lines WHERE order_id = ?', [$order]);
$view = "?page=order&id=$order";
$pay = static fn(string $csrf, string $amount, array $extra = []): array => $as($csrf, 'pay-order', $extra + ['order_id' => $order, 'request_key' => $key(), 'method' => 'cash', 'amount' => $amount]);
request($waiter, $view, $pay($waiterCsrf, '13500'), 403);
request($masseur, $view, null, 404);
request($masseur, '?page=orders', $as($masseurCsrf, 'request-cancel', ['order_id' => $order, 'lines' => [$line => 1], 'reason_choice' => 'wrong']), 404);
check(!str_contains(request($waiter, '?page=orders', null, 200), '>1</b><small>'), 'A waiter should see only their own orders');
request($cashier, $view, $pay($cashierCsrf, '13501'), 422);
$part = $pay($cashierCsrf, '4500', ['method' => 'mobile_money', 'reference' => 'MM-1']);
request($cashier, $view, $part, 303);
request($cashier, $view, $part, 303);
request($cashier, $view, array_replace($part, ['amount' => '1']), 409);
check((int)$value('SELECT paid FROM orders WHERE id = ?', [$order]) === 4500, 'A repeated part payment must count once');

// ---- Cancellation: staff ask, someone else decides, nothing is erased
$ask = static function (string $csrf, int $count, array $extra = []) use ($as, &$order, &$line): array {
    return $as($csrf, 'request-cancel', $extra + ['order_id' => $order, 'lines' => [$line => $count], 'reason_choice' => 'wrong']);
};
$decide = static function (string $csrf, string $decision, array $extra = []) use ($as, $value, &$order): array {
    return $as($csrf, 'decide-cancel', $extra + ['order_id' => $order, 'request_id' => $value('SELECT MAX(id) FROM cancellation_requests'), 'decision' => $decision]);
};
request($waiter, $view, $ask($waiterCsrf, 4), 422);
request($waiter, $view, $ask($waiterCsrf, 1, ['reason_choice' => 'other', 'reason' => '']), 422);
request($waiter, $view, $ask($waiterCsrf, 1), 303);
request($waiter, $view, $ask($waiterCsrf, 1), 409);
request($waiter, $view, $decide($waiterCsrf, 'approved'), 403);
request($cashier, $view, $decide($cashierCsrf, 'approved'), 403);
request($cashier, $view, $pay($cashierCsrf, '9000'), 409);
check($stock() === 5 && (int)$value('SELECT cancelled_total FROM orders WHERE id = ?', [$order]) === 0, 'Asking must change nothing');
request($manager, $view, $decide($managerCsrf, 'rejected'), 422);
request($manager, $view, $decide($managerCsrf, 'rejected', ['decision_note' => 'Already served']), 303);
request($waiter, $view, $ask($waiterCsrf, 3), 303);
request($manager, $view, $decide($managerCsrf, 'approved', ['returned' => [$line => '4']]), 422);
check(together([[$manager, $view, $decide($managerCsrf, 'approved', ['returned' => [$line => '2']])], [$owner, $view, $decide($ownerCsrf, 'approved', ['returned' => [$line => '2']])]]) === [303, 409], 'Two reviewers must not both decide');
check($stock() === 7, 'Only verified returns go back to stock');
$row = $db->one('SELECT status, total, cancelled_total, paid FROM orders WHERE id = ?', [$order]);
check($row == ['status' => 'cancelled', 'total' => 13500, 'cancelled_total' => 13500, 'paid' => 4500], 'The original order and payment must stay on record');

// ---- Refunds are recorded separately, once
$refund = $as($managerCsrf, 'refund-order', ['order_id' => $order, 'request_key' => $key(), 'method' => 'mobile_money', 'amount' => '4500']);
request($cashier, $view, array_replace($refund, ['csrf' => $cashierCsrf]), 403);
request($manager, $view, array_replace($refund, ['amount' => '4501']), 409);
request($manager, $view, array_replace($refund, ['method' => 'cash']), 409); // no open till
request($manager, $view, $refund, 303);
request($manager, $view, $refund, 303);
request($manager, $view, array_replace($refund, ['request_key' => $key()]), 409);
check((int)$value('SELECT COUNT(*) FROM refunds') === 1, 'A refund must be paid once');

// A manager cannot approve their own request. The owner can, and it is audited as such.
foreach ([[$manager, $managerCsrf, 403], [$owner, $ownerCsrf, 303]] as [$browser, $csrf, $status]) {
    request($browser, "?page=pos&outlet=$bar", $sell($csrf, [$sauna => 1], 30000), 303);
    $order = (int)explode('=', location($browser))[2];
    $line = $value('SELECT id FROM order_lines WHERE order_id = ?', [$order]);
    $view = "?page=order&id=$order";
    request($browser, $view, $ask($csrf, 1), 303);
    request($browser, $view, $decide($csrf, 'approved'), $status);
}
check((int)$value("SELECT COUNT(*) FROM audit_events WHERE action = 'cancel.approved.own'") === 1, 'Own approval must be marked in the activity log');

// ---- Stock requests and the last unit
$askStock = $as($cashierCsrf, 'request-stock', ['outlet_id' => $bar, 'item_id' => $soda, 'quantity' => '5', 'note' => 'Delivery']);
request($cashier, '?page=stock', array_replace($askStock, ['action' => 'adjust-stock', 'reason' => 'received']), 403);
request($cashier, '?page=stock', array_replace($askStock, ['outlet_id' => $spa]), 403);
request($cashier, '?page=stock', $askStock, 303);
$request = $value('SELECT id FROM stock_requests');
request($cashier, '?page=stock', $as($cashierCsrf, 'decide-stock', ['ids' => [$request], 'decision' => 'approved']), 403);
request($cashier, '?page=pos', $sell($cashierCsrf, [$soda => 2], 9000, ['method' => 'card']), 303);
request($manager, '?page=stock', $as($managerCsrf, 'decide-stock', ['ids' => [$request], 'decision' => 'approved']), 303);
request($manager, '?page=stock', $as($managerCsrf, 'decide-stock', ['ids' => [$request], 'decision' => 'approved']), 409);
check($stock() === 10, 'Approval must add to current stock and keep sales made while waiting');
request($manager, '?page=stock', $as($managerCsrf, 'adjust-stock', ['outlet_id' => $bar, 'item_id' => $soda, 'quantity' => '1', 'reason' => 'count']), 422);
request($manager, '?page=stock', $as($managerCsrf, 'adjust-stock', ['outlet_id' => $bar, 'item_id' => $soda, 'quantity' => '1', 'reason' => 'count', 'note' => 'Shelf count']), 303);
$race = static fn(string $csrf): array => $sell($csrf, [$soda => 1, $juice => 1], 9500);
check(together([[$cashier, '?page=pos', $race($cashierCsrf)], [$cashier2, '?page=pos', $race($cashier2Csrf)], [$waiter, '?page=pos', $race($waiterCsrf)], [$manager, '?page=pos', $race($managerCsrf)]]) === [303, 409, 409, 409], 'The last unit must be sold once');
check($stock() === 0 && (int)$value('SELECT quantity FROM stock_balances WHERE item_id = ?', [$juice]) === 5, 'Refused sales must release every item');
check(!$db->all('SELECT b.item_id FROM stock_balances b JOIN stock_movements m USING (outlet_id, item_id) GROUP BY b.outlet_id, b.item_id, b.quantity HAVING b.quantity <> SUM(m.delta)'), 'Balances must equal their movements');

// Parallel sales of another item: gap-free, unique numbers.
$before = (int)$value('SELECT MAX(number) FROM orders');
$many = array_map(static fn(array $who): array => [$who[0], '?page=pos', $sell($who[1], [$juice => 1], 5000)], [$staff['cashier'], $staff['cashier2'], $staff['waiter'], $staff['manager']]);
check(together($many) === [303, 303, 303, 303], 'Parallel sales failed');
check((int)$value('SELECT MAX(number) FROM orders') === $before + 4 && (int)$value('SELECT COUNT(*) FROM orders') === $before + 4, 'Order numbers must have no gaps');

// ---- Closing the till: 50,000 float + 38,000 cash. Card and mobile money are not counted.
$close = static fn(string $counted, string $note = ''): array => $as($cashierCsrf, 'close-till', ['counted_cash' => $counted, 'note' => $note]);
request($cashier, '?page=till', $close('87000'), 422);
request($cashier, '?page=till', $close('87000', 'Gave too much change'), 303);
request($cashier, '?page=till', $close('88000'), 409);
$shift = $db->one('SELECT expected_cash, counted_cash, open_user_id FROM till_shifts');
check($shift == ['expected_cash' => 88000, 'counted_cash' => 87000, 'open_user_id' => null], 'Till totals are wrong');
check(str_contains(request($manager, '?page=till', null, 200), '-1,000'), 'A manager should see the difference');

// ---- History and sales report
$html = request($manager, '?page=orders&show=find&number=R000001', null, 200);
check(str_contains($html, '<b>1</b> orders worth <b>UGX 38,000</b>'), 'A scanned receipt should find its order');
check(str_contains(request($manager, '?page=orders&show=find&method=card', null, 200), '<b>1</b> orders'), 'Payment filter failed');
request($manager, '?page=orders&show=find&number=%27OR&from=2026-99-99&sheet=-1', null, 200);
request($cashier, '?page=sales', null, 403);
$html = request($manager, '?page=sales', null, 200);
$net = (int)$value('SELECT SUM(CAST(total AS SIGNED) - CAST(cancelled_total AS SIGNED)) FROM orders');
$cost = (int)$value('SELECT SUM((CAST(quantity AS SIGNED) - CAST(cancelled_quantity AS SIGNED)) * unit_cost) FROM order_lines');
check(str_contains($html, 'UGX ' . number_format($net)) && str_contains($html, 'UGX ' . number_format($net - $cost)), 'Sales or profit do not match the orders');
check(!$db->all('SELECT o.id FROM orders o WHERE o.total <> (SELECT SUM(unit_price * quantity) FROM order_lines l WHERE l.order_id = o.id)
    OR o.paid <> (SELECT COALESCE(SUM(amount), 0) FROM payments p WHERE p.order_id = o.id) OR o.refunded <> (SELECT COALESCE(SUM(amount), 0) FROM refunds f WHERE f.order_id = o.id)'), 'Order totals must match their records');

// ---- Demo accounts stay read-only whatever their role holds
foreach (['Organization', 'Demo', 'Money', 'Books', 'Catalog', 'Pos', 'Platform'] as $file) {
    require __DIR__ . "/../app/$file.php";
}
$person = ['property_id' => 1, 'department_id' => null, 'outlet_id' => null, 'demo_account' => 0, 'grants' => array_keys(Hms\Platform::permissions())];
foreach ($person['grants'] as $permission) {
    check(Hms\Platform::allows($person, $permission, 1), "$permission should work for staff");
    check(Hms\Platform::allows(['demo_account' => 1] + $person, $permission, 1) === ($permission === 'workspace.view'), "$permission must not work for a demo account");
}

// ---- Tips can be switched off per person
check(str_contains(request($waiter, '?page=pos', null, 200), 'role="tooltip"'), 'Tips should start on');
request($waiter, '?page=pos', $as($waiterCsrf, 'toggle-help'), 303);
check(!str_contains(request($waiter, '?page=pos', null, 200), 'role="tooltip"'), 'Tips should switch off');
check(str_contains(request($cashier, '?page=pos', null, 200), 'role="tooltip"'), 'Tips are a personal setting');

// Background submissions get JSON, including errors.
curl_setopt($waiter, CURLOPT_HTTPHEADER, ['Accept: application/json']);
check(str_starts_with(json_decode(request($waiter, '?page=pos', $sell($waiterCsrf, [$sauna => 1], 30000), 200), true)['next'], '?page=order&id='), 'Expected the next address as JSON');
check(str_contains(json_decode(request($waiter, '?page=pos', $sell($waiterCsrf, [$sauna => 1], 1), 409), true)['error'], 'price'), 'Expected the error as JSON');
checkBooks($db);
echo "POS HTTP integration passed: catalog, pictures, approvals, stock, sales, repeat requests, concurrency, payments, receipts, cancellations, refunds, till, history, report and tips.\n";
