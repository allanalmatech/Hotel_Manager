<?php
declare(strict_types=1);

// Expenses, banking, books and reports over HTTP. Run through tests/run.sh.
$base = getenv('HMS_TEST_URL') ?: 'http://127.0.0.1:8193/';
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
request($setup, '?page=setup', ['action' => 'install', 'csrf' => csrf(request($setup, '?page=setup', null, 200)), 'setup_token' => $token, 'business' => '=Synthetic (Inn) "é"',
    'contact' => '', 'currency' => 'UGX', 'timezone' => 'Africa/Kampala', 'name' => 'Owner', 'username' => 'owner', 'password' => $pass], 303);
[$owner, $ownerCsrf] = signIn('owner', $pass);
foreach (['Food', 'Wellness'] as $name) {
    request($owner, '?page=organization', $as($ownerCsrf, 'create-department', ['location_name' => $name]), 303);
}
[$food, $wellness] = array_column($db->all('SELECT id FROM departments ORDER BY id'), 'id');
request($owner, '?page=organization', $as($ownerCsrf, 'create-outlet', ['location_name' => 'Bar', 'department_id' => $food]), 303);
request($owner, '?page=organization', $as($ownerCsrf, 'create-outlet', ['location_name' => 'Spa', 'department_id' => $wellness]), 303);
$bar = $value("SELECT id FROM outlets WHERE name = 'Bar'");
foreach (['cashier' => ['Cashier', "o:$bar"], 'manager' => ['Manager', "d:$food"], 'spa' => ['Manager', "d:$wellness"], 'finance' => ['Finance', 'property'], 'waiter' => ['Waiter', "o:$bar"], 'desk' => ['Receptionist', "o:$bar"]] as $name => [$role, $scope]) {
    request($owner, '?page=accounts', $as($ownerCsrf, 'create-account', ['name' => ucfirst($name), 'username' => $name, 'password' => $pass, 'confirm_password' => $pass,
        'role_id' => $value('SELECT id FROM roles WHERE name = ?', [$role]), 'scope' => $scope]), 303);
    [${$name}, ${$name . 'Csrf'}] = signIn($name, $pass);
}
$today = (new DateTimeImmutable('now', new DateTimeZone('Africa/Kampala')))->format('Y-m-d');
$yesterday = (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
$cat = static fn(string $code): string => (string)$value('SELECT id FROM accounts WHERE code = ?', [$code]);
$balance = static fn(string $code): int => (int)$value('SELECT COALESCE(SUM(l.amount), 0) FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE a.code = ?', [$code]);

// ---- Who may open what
foreach (['expenses', 'banking', 'budgets', 'reports'] as $page) {
    request($waiter, "?page=$page", null, 403);
}
request($cashier, '?page=reports', null, 403);
request($cashier, '?page=banking', null, 403);
request($manager, '?page=budgets', null, 403);
request($manager, '?page=reports&report=services', null, 200);
check(!str_contains(request($manager, '?page=reports&report=ledger', null, 200), 'Cash book'), 'A manager without the ledger permission must not reach the cash book');

// ---- Asking, deciding and paying
$record = static fn(string $csrf, array $fields = []): array => $as($csrf, 'record-expense', $fields + ['request_key' => $key(), 'detail' => 'Ice', 'amount' => '40,000', 'category' => $cat('6050'), 'department' => $food, 'expense_date' => $today]);
$last = static fn(): string => (string)$value('SELECT MAX(id) FROM expenses');
$status = static fn(string $id): string => (string)$value('SELECT status FROM expenses WHERE id = ?', [$id]);
request($cashier, '?page=expenses', $record($cashierCsrf, ['amount' => '0']), 422);
request($cashier, '?page=expenses', $record($cashierCsrf, ['category' => $cat('1000')]), 422);
request($cashier, '?page=expenses', $record($cashierCsrf, ['department' => $wellness]), 403);
request($cashier, '?page=expenses', $record($cashierCsrf, ['department' => '']), 403);
request($cashier, '?page=expenses', $record($cashierCsrf, ['expense_date' => '2199-01-01']), 422);
request($cashier, '?page=expenses', $record($cashierCsrf, ['expense_date' => (new DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d')]), 422);
$ice = $record($cashierCsrf, ['method' => 'cash']);
request($cashier, '?page=expenses', $ice, 303);
request($cashier, '?page=expenses', $ice, 303);
check((int)$value('SELECT COUNT(*) FROM expenses') === 1 && $status($last()) === 'asked' && $balance('1000') === 0, 'A repeated request counts once, and money must not move before approval');
$id = $last();
$view = "?page=expense&id=$id";
$decide = static fn(string $csrf, string $id, string $decision, string $note = ''): array => $as($csrf, 'decide-expense', ['expense_id' => $id, 'decision' => $decision, 'decision_note' => $note]);
$pay = static fn(string $csrf, string $id, string $method): array => $as($csrf, 'pay-expense', ['expense_id' => $id, 'method' => $method]);
request($cashier, $view, $decide($cashierCsrf, $id, 'approved'), 403);
request($cashier, $view, $pay($cashierCsrf, $id, 'cash'), 409);
request($spa, $view, null, 404);
request($spa, '?page=expenses', $decide($spaCsrf, $id, 'approved'), 404);
request($desk, $view, null, 404);
request($manager, $view, $decide($managerCsrf, $id, 'refused'), 422);
request($manager, $view, $decide($managerCsrf, $id, 'approved'), 303);
request($manager, $view, $decide($managerCsrf, $id, 'approved'), 409);
check($balance('6050') === 40000 && $balance('2000') === -40000, 'An agreed expense is a cost and a debt');
request($cashier, $view, $pay($cashierCsrf, $id, 'till'), 409); // till closed
request($cashier, '?page=till', $as($cashierCsrf, 'open-till', ['outlet_id' => $bar, 'opening_float' => '100000']), 303);
request($cashier, $view, $pay($cashierCsrf, $id, 'till'), 303);
request($cashier, $view, $pay($cashierCsrf, $id, 'till'), 409);
check($balance('2000') === 0 && $balance('1000') === -40000, 'Paying clears the debt');
request($manager, '?page=expenses', $record($managerCsrf), 303);
request($manager, '?page=expense&id=' . $last(), $decide($managerCsrf, $last(), 'approved'), 403); // own request
request($finance, '?page=expense&id=' . $last(), $decide($financeCsrf, $last(), 'refused', 'Not needed'), 303);

// The till knows the money left the drawer.
request($cashier, '?page=till', $as($cashierCsrf, 'close-till', ['counted_cash' => '60000']), 303);
check((int)$value('SELECT expected_cash FROM till_shifts') === 60000, 'Expected cash must go down by what was paid from the till');
request($manager, $view, $as($managerCsrf, 'correct-expense', ['expense_id' => $id]), 422);
request($manager, $view, $as($managerCsrf, 'correct-expense', ['expense_id' => $id, 'correction_note' => 'Wrong amount']), 303);
check($status($id) === 'corrected' && $balance('6050') === 0 && $balance('1000') === -40000 && $balance('5200') === 40000, 'A corrected till expense goes to till differences once the till is closed');
check((int)$value("SELECT COUNT(*) FROM journal_entries WHERE source LIKE 'expense%' AND source_id = ?", [$id]) === 3, 'The original entries must stay');

// ---- Spending limit
request($finance, '?page=budgets', $as($financeCsrf, 'save-limit', ['expense_limit' => '20000']), 303);
request($cashier, '?page=expenses', $record($cashierCsrf, ['amount' => '20000', 'method' => 'mobile_money', 'detail' => 'Taxi']), 303);
check($status($last()) === 'paid' && $balance('1010') === -20000, 'A small expense needs no approval');
request($cashier, '?page=expenses', $record($cashierCsrf, ['amount' => '20001', 'method' => 'mobile_money']), 303);
check($status($last()) === 'asked', 'Above the limit somebody must agree');
request($finance, '?page=expenses', $decide($financeCsrf, $last(), 'refused', 'No'), 303);

// ---- Papers
$upload = static function (string $content, string $name) use ($cashier, $cashierCsrf, $as, $last): int {
    $file = tempnam(sys_get_temp_dir(), 'hms');
    file_put_contents($file, $content);
    curl_setopt_array($cashier, [CURLOPT_URL => $GLOBALS['base'] . '?page=expenses', CURLOPT_POST => true, CURLOPT_POSTFIELDS => $as($cashierCsrf, 'attach-paper', ['expense_id' => $last()]) + ['paper' => new CURLFile($file, 'application/pdf', $name)]]);
    curl_exec($cashier);
    unlink($file);
    return curl_getinfo($cashier, CURLINFO_RESPONSE_CODE);
};
check($upload('<script>alert(1)</script>', 'x.pdf') === 422, 'Only real pictures and PDFs are papers');
check($upload("%PDF-1.4\nsynthetic", 'x.pdf') === 303 && $upload("%PDF-1.4\nother", 'x.pdf') === 409, 'A paper can be added once and not replaced');
check(request($cashier, '?page=paper&id=' . $last(), null, 200) === "%PDF-1.4\nsynthetic", 'The paper should come back unchanged');
request($spa, '?page=paper&id=' . $last(), null, 404);

// ---- Worth checking
foreach ([100000, 110000, 90000, 400000] as $amount) {
    request($owner, '?page=expenses', $record($ownerCsrf, ['amount' => (string)$amount, 'category' => $cat('6040'), 'detail' => "Repair $amount", 'method' => 'bank_transfer', 'supplier' => 'Fixers', 'document' => "INV-$amount", 'department' => '']), 303);
}
request($owner, '?page=expenses', $record($ownerCsrf, ['amount' => '90000', 'category' => $cat('6040'), 'detail' => 'Repair again', 'supplier' => 'Fixers', 'document' => 'INV-90000', 'department' => '']), 303);
$html = request($finance, '?page=expenses', null, 200);
check(str_contains($html, 'higher than usual') && str_contains($html, 'INV-90000 was already used') && str_contains($html, 'no receipt or invoice'), 'Unusual, repeated and paperless expenses should be pointed out');
request($finance, '?page=expenses', $as($financeCsrf, 'check-expense', ['expense_id' => $last(), 'back' => 'list']), 303);
check(!str_contains(request($finance, '?page=expenses', null, 200), 'INV-90000 was already used'), 'A checked expense should leave the list');
request($finance, '?page=expense&id=' . $last(), $as($financeCsrf, 'correct-expense', ['expense_id' => $last(), 'correction_note' => 'Entered twice']), 303);

// ---- Banking
$move = static fn(string $csrf, array $fields = []): array => $as($csrf, 'record-move', $fields + ['request_key' => $key(), 'from' => '1000', 'to' => '1030', 'amount' => '500000', 'move_date' => $today, 'reference' => 'SLIP 77']);
request($owner, '?page=banking', $move($ownerCsrf, ['from' => '3000', 'to' => '1000', 'amount' => '2000000', 'reference' => '']), 303);
check($balance('1000') === 1960000 && $balance('3000') === -2000000, 'What the hotel started with should be in the cash book');
request($desk, '?page=banking', $move($deskCsrf, ['to' => '1000']), 422);
request($desk, '?page=banking', $move($deskCsrf, ['to' => '4000']), 422);
request($cashier, '?page=expenses', $move($cashierCsrf), 403);
$slip = $move($deskCsrf);
request($desk, '?page=banking', $slip, 303);
request($desk, '?page=banking', $slip, 303);
$bank = $balance('1030');
$moveId = $value('SELECT MAX(id) FROM money_moves');
check((int)$moveId === 2, 'A repeated move counts once');
request($manager, '?page=banking', $as($managerCsrf, 'decide-move', ['move_id' => $moveId, 'decision' => 'approved']), 403); // one department only
request($finance, '?page=banking', $as($financeCsrf, 'decide-move', ['move_id' => $moveId, 'decision' => 'approved']), 303);
request($finance, '?page=banking', $as($financeCsrf, 'decide-move', ['move_id' => $moveId, 'decision' => 'approved']), 409);
check($balance('1030') === $bank + 500000 && $balance('1000') === 1460000, 'Banking moves money and is not an expense');
request($finance, '?page=banking', $as($financeCsrf, 'correct-move', ['move_id' => $moveId, 'correction_note' => 'Wrong slip']), 303);
check($balance('1000') === 1960000, 'Undoing a move restores the balances');

// ---- Buying stock is not a cost until it is sold
request($owner, '?page=catalog', $as($ownerCsrf, 'add-starter-categories'), 303);
$item = ['item_name' => 'Soda', 'price' => '4000', 'cost' => '2200', 'kind' => 'product', 'unit' => 'each', 'active' => '1', 'track_stock' => '1', 'category_id' => $value("SELECT id FROM catalog_categories WHERE name = 'Shop'")];
request($owner, '?page=catalog', $as($ownerCsrf, 'save-item', $item), 303);
$soda = $value('SELECT id FROM catalog_items');
request($owner, '?page=stock', $as($ownerCsrf, 'adjust-stock', ['outlet_id' => $bar, 'item_id' => $soda, 'quantity' => '10', 'reason' => 'received']), 303);
check($balance('1200') === 22000 && $balance('2100') === -22000, 'Received stock should be worth its cost');
request($owner, '?page=expenses', $record($ownerCsrf, ['amount' => '22000', 'category' => $cat('2100'), 'method' => 'cash', 'detail' => 'Crate of soda']), 303);
check($balance('2100') === 0, 'Paying for the stock should clear what was received');
request($owner, '?page=till', $as($ownerCsrf, 'open-till', ['outlet_id' => $bar, 'opening_float' => '0']), 303);
$sell = static fn(int $count): array => $as($ownerCsrf, 'place-order', ['request_key' => $key(), 'outlet_id' => $bar, 'items' => [$soda => $count], 'destination' => '', 'expected_total' => (string)(4000 * $count), 'method' => 'cash']);
request($owner, '?page=pos', $sell(4), 303);
check($balance('4000') === -16000 && $balance('5000') === 8800, 'A sale should post income and the cost of the goods');
request($owner, '?page=catalog', $as($ownerCsrf, 'save-item', ['item_id' => $soda, 'cost' => '2500'] + $item), 303);
check($balance('1200') === 15000 && $balance('5100') === -1800, 'A new cost price should revalue the shelf');
$line = $value('SELECT MAX(id) FROM order_lines');
$order = $value('SELECT MAX(id) FROM orders');
request($owner, "?page=order&id=$order", $as($ownerCsrf, 'request-cancel', ['order_id' => $order, 'lines' => [$line => 3], 'reason_choice' => 'wrong']), 303);
request($owner, "?page=order&id=$order", $as($ownerCsrf, 'decide-cancel', ['order_id' => $order, 'request_id' => $value('SELECT MAX(id) FROM cancellation_requests'), 'decision' => 'approved', 'returned' => [$line => '2']]), 303);
check($balance('4000') === -4000 && $balance('5000') === 2200, 'After cancelling 3 of 4, one sale and the cost of one remain');
request($owner, "?page=order&id=$order", $as($ownerCsrf, 'refund-order', ['order_id' => $order, 'request_key' => $key(), 'method' => 'cash', 'amount' => '12000']), 303);
// A suggestion with opening stock that is taken back leaves nothing in the books.
$stock = $balance('1200');
request($cashier, '?page=catalog', $as($cashierCsrf, 'save-item', ['item_name' => 'Mistake', 'quantity' => '5', 'opening_outlet' => $bar] + $item), 303);
check($balance('1200') === $stock + 11000, 'Opening stock should be worth its cost');
request($cashier, '?page=catalog', $as($cashierCsrf, 'withdraw-item', ['item_id' => $value("SELECT id FROM catalog_items WHERE name = 'Mistake'")]), 303);
check($balance('1200') === $stock, 'Removing the suggestion should take its stock out of the books');
checkBooks($db);

// ---- Reports: page, PDF and spreadsheet agree
$csv = static function (string $report, string $more = '') use ($owner): array {
    $rows = array_map(static fn(string $line): array => str_getcsv($line, ',', '"', ''), explode("\n", trim(substr(request($owner, "?page=reports&report=$report$more&format=csv", null, 200), 3))));
    return $rows;
};
$find = static function (array $rows, string $label): array {
    foreach ($rows as $row) {
        if (($row[0] ?? '') === $label || ($row[1] ?? '') === $label) { return $row; }
    }
    throw new RuntimeException("Missing row: $label");
};
$ledger = $csv('ledger');
check($ledger[0][0] === "'=Synthetic (Inn) \"é\"", 'A name must never run as a spreadsheet formula');
check((int)$find($ledger, 'Total')[6] === $balance('1000') && (int)$find($ledger, 'Total')[4] - (int)$find($ledger, 'Total')[5] === $balance('1000'), 'The cash book must end on the cash balance');
$trial = $csv('trial');
check($find($trial, 'Total')[2] === $find($trial, 'Total')[3], 'The trial balance must balance');
$sheet = $csv('balance');
check($find($sheet, 'Total owned')[1] === $find($sheet, 'Owed and owner together')[1], 'The balance sheet must balance');
$profit = $csv('profit');
$result = (int)end($profit)[1];
$expected = -(int)$value("SELECT SUM(l.amount) FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE a.kind IN ('income', 'expense')");
check($result === $expected && (int)$find($sheet, 'Profit so far')[1] === $expected, "Profit does not match the books: $result and $expected");
check($find($csv('services', '&categories[]=' . $item['category_id']), 'Soda')[2] === '4000', 'Services report is wrong');
check(count($csv('services', '&categories[]=' . $value("SELECT id FROM catalog_categories WHERE name = 'Laundry'"))) === 4, 'Only the chosen services should be listed');
foreach (array_keys((new ReflectionClass((static function (): string { require_once __DIR__ . '/../app/Reports.php'; return Hms\Reports::class; })()))->getConstant('ALL')) as $name) {
    request($owner, "?page=reports&report=$name", null, 200);
    $pdf = request($owner, "?page=reports&report=$name&format=pdf", null, 200);
    check(str_starts_with($pdf, '%PDF-1.4') && str_ends_with($pdf, "%%EOF\n"), "The $name PDF is not complete");
}
request($owner, '?page=reports&report=nothing&from=2026-99-99&account=999999&department=x&categories[a][]=1', null, 200);
request($owner, '?page=reports&report=ledger&account=999999', null, 404);

// ---- Closing the books
request($cashier, '?page=expenses', $record($cashierCsrf, ['expense_date' => $yesterday, 'amount' => '30000']), 303);
$close = static fn(string $date): array => $as($financeCsrf, 'close-books', ['closed_to' => $date]);
request($finance, '?page=budgets', $close($today), 422);
request($finance, '?page=budgets', $close($yesterday), 409); // one still waits
request($finance, '?page=expenses', $decide($financeCsrf, $last(), 'approved'), 303);
request($finance, '?page=budgets', $close($yesterday), 303);
request($owner, '?page=expenses', $record($ownerCsrf, ['expense_date' => $yesterday]), 409);
request($desk, '?page=banking', $move($deskCsrf, ['move_date' => $yesterday]), 409);
request($owner, '?page=pos', $sell(1), 303); // selling goes on
request($finance, '?page=budgets', $close(''), 303);
check((int)$value("SELECT COUNT(*) FROM audit_events WHERE action IN ('books.close', 'books.reopen')") === 2, 'Closing and reopening must be logged');

// ---- Categories and budgets
$category = static fn(array $fields): array => $as($financeCsrf, 'save-category-account', $fields);
request($finance, '?page=budgets', $category(['category_name' => 'Rent', 'budget' => '']), 409);
request($finance, '?page=budgets', $category(['category_id' => $cat('1000'), 'category_name' => 'Hacked']), 404);
request($finance, '?page=budgets', $category(['category_name' => 'Music', 'budget' => '100000']), 303);
request($finance, '?page=budgets', $category(['category_id' => $cat('6040'), 'category_name' => 'Repairs', 'budget' => '50000', 'active' => '1']), 303);
check(str_contains(request($finance, '?page=expenses', null, 200), 'Over budget'), 'Spending above the budget should be shown');
check(!str_contains(request($manager, '?page=expenses', null, 200), 'Spent against budget'), 'Hotel budgets are not for one department');
checkBooks($db);
echo "Finance HTTP integration passed: expenses, approval, limits, papers, checks, banking, stock value, corrections, reports, PDF, spreadsheets, budgets and closing.\n";
