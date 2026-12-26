<?php
declare(strict_types=1);

// Installs release 001 in an empty schema, adds staff and history, upgrades to the current release and checks nothing was lost.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!str_ends_with(getenv('HMS_DB_NAME') ?: '', '_test')) {
    fwrite(STDERR, "Use a disposable _test database.\n");
    exit(2);
}
foreach (['Core', 'Organization', 'Demo', 'Money', 'Books', 'Catalog', 'Pos', 'Stays', 'Visits', 'Updates', 'Platform', 'Themes'] as $file) {
    require __DIR__ . "/../app/$file.php";
}
use Hms\Db;
use Hms\Platform;

function expect(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** @return array{int,string} */
function hms(string $command, ?string $root = null): array
{
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(($root ?? dirname(__DIR__)) . '/bin/hms.php') . " $command 2>&1", $lines, $status);
    return [$status, implode("\n", $lines)];
}

/** Runs a command with a copy of an earlier release that holds only the first migrations. */
function earlier(string $command, int $migrations): void
{
    $old = sys_get_temp_dir() . '/hms-old-' . bin2hex(random_bytes(4));
    foreach (['bin', 'app', 'database/migrations'] as $folder) {
        mkdir("$old/$folder", 0700, true);
    }
    $all = glob(dirname(__DIR__) . '/database/migrations/*.sql');
    sort($all);
    $copies = ['bin/hms.php', 'app/Core.php', ...array_map(static fn(string $file): string => 'database/migrations/' . basename($file), array_slice($all, 0, $migrations))];
    foreach ($copies as $file) {
        copy(dirname(__DIR__) . "/$file", "$old/$file");
    }
    try {
        [$status, $output] = hms($command, $old);
        expect($status === 0, "Earlier release failed: $output");
    } finally {
        foreach ($copies as $file) {
            unlink("$old/$file");
        }
        foreach (['bin', 'app', 'database/migrations', 'database', ''] as $folder) {
            rmdir(rtrim("$old/$folder", '/'));
        }
    }
}
earlier('prepare', 1);

// The state the 001 installer left behind, plus one member of staff per role.
$db = new Db();
$db->run("INSERT INTO properties (id, name, currency, timezone) VALUES (1, 'Upgrade Lodge', 'UGX', 'Africa/Kampala')");
$original = ['workspace.view', 'property.manage', 'accounts.manage', 'roles.create', 'audit.view'];
foreach ($original as $code) {
    $db->run('INSERT INTO permissions (code) VALUES (?)', [$code]);
}
$roles = ['Super Admin' => $original, 'Admin' => ['workspace.view', 'property.manage', 'audit.view']]
    + array_fill_keys(['Manager', 'Supervisor', 'Receptionist', 'Cashier', 'Waiter', 'General Staff', 'Finance', 'Housekeeping', 'HR', 'Storekeeper', 'Night Porter'], ['workspace.view']);
foreach ($roles as $name => $grants) {
    $db->run('INSERT INTO roles (property_id, name, protected_role) VALUES (1, ?, ?)', [$name, (int)($name === 'Super Admin')]);
    $role = $db->id();
    foreach ($grants as $grant) {
        $db->run('INSERT INTO role_permissions (role_id, permission_code) VALUES (?, ?)', [$role, $grant]);
    }
    $db->run('INSERT INTO users (property_id, role_id, name, username, password_hash) VALUES (1, ?, ?, ?, ?)', [$role, $name, strtolower(str_replace(' ', '-', $name)), password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])]);
    $db->run("INSERT INTO audit_events (property_id, actor_id, action, subject_id) VALUES (1, ?, 'session.login', ?)", [$db->id(), $db->id()]);
}
$db->run('UPDATE installation SET setup_hash = NULL, setup_expires = NULL, installed_at = UTC_TIMESTAMP() WHERE id = 1');
$staff = 'SELECT u.username, u.password_hash, u.active, u.session_version, r.name AS role FROM users u JOIN roles r ON r.id = u.role_id ORDER BY u.id';
$before = [$db->all($staff), $db->all('SELECT * FROM audit_events ORDER BY id'), $db->all('SELECT id, name, currency, timezone FROM properties')];

expect(hms('health')[0] === 1, 'Health must report the pending upgrade');
expect(hms('prepare')[0] === 1, 'Prepare must not upgrade an installed schema');

// Stop at 004 and trade a little, so that 005 has sales to bring into the books.
earlier('upgrade', 4);
$db->run("INSERT INTO departments (id, property_id, name) VALUES (1, 1, 'Food')");
$db->run("INSERT INTO outlets (id, property_id, department_id, name) VALUES (1, 1, 1, 'Bar')");
$db->run("INSERT INTO catalog_categories (id, property_id, name, icon) VALUES (1, 1, 'Drinks', 'drink')");
$db->run("INSERT INTO catalog_items (id, property_id, category_id, kind, name, unit, price, cost, track_stock, created_by) VALUES (1, 1, 1, 'product', 'Soda', 'each', 4000, 2200, 1, 1)");
$db->run('INSERT INTO stock_balances (property_id, outlet_id, item_id, quantity) VALUES (1, 1, 1, 7)');
$db->run("INSERT INTO till_shifts (id, property_id, outlet_id, user_id, opening_float, closed_at, expected_cash, counted_cash) VALUES (1, 1, 1, 1, 0, UTC_TIMESTAMP(), 5000, 4900)");
$db->run("INSERT INTO orders (id, property_id, outlet_id, number, request_key, request_hash, currency, total, paid, business_date, created_by) VALUES (1, 1, 1, 1, REPEAT('a', 32), REPEAT('b', 64), 'UGX', 12000, 9000, CURRENT_DATE, 1)");
foreach (['cash' => 5000, 'mobile_money' => 4000] as $method => $amount) {
    $db->run('INSERT INTO payments (property_id, order_id, shift_id, request_key, method, amount, tendered, actor_id) VALUES (1, 1, 1, ?, ?, ?, ?, 1)', [md5($method), $method, $amount, $amount]);
}
[$status, $output] = hms('upgrade');
expect($status === 0 && substr_count($output, 'Applied') === count(glob(dirname(__DIR__) . '/database/migrations/*.sql')) - 4, "Upgrade failed: $output");
[$status, $output] = hms('upgrade');
expect($status === 0 && str_contains($output, 'up to date'), 'A second upgrade must change nothing');
expect(hms('health')[0] === 0, 'Health failed after the upgrade');

$after = [$db->all($staff), $db->all('SELECT * FROM audit_events ORDER BY id'), $db->all('SELECT id, name, currency, timezone FROM properties')];
expect($before === $after, 'Staff, role assignments, activity or property changed during the upgrade');

$tables = array_column($db->all('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), 'TABLE_NAME');
$listed = array_keys(json_decode(file_get_contents(__DIR__ . '/../database/runtime-grants.json'), true, 4, JSON_THROW_ON_ERROR));
sort($tables);
sort($listed);
expect($tables === $listed, 'database/runtime-grants.json must list every table: ' . implode(', ', [...array_diff($tables, $listed), ...array_diff($listed, $tables)]));

// Existing roles must end up exactly like the ones a fresh installation creates.
$templates = (new ReflectionClassConstant(Platform::class, 'TEMPLATES'))->getValue() + ['Super Admin' => array_keys(Platform::permissions()), 'Night Porter' => ['workspace.view']];
foreach ($templates as $name => $grants) {
    $held = array_column($db->all('SELECT p.permission_code FROM role_permissions p JOIN roles r ON r.id = p.role_id WHERE r.name = ?', [$name]), 'permission_code');
    sort($grants);
    sort($held);
    expect($grants === $held, "Upgraded permissions differ from a fresh installation for $name");
}

// The books open with what the sales left behind, and have the accounts a fresh installation gets.
$balances = array_map('intval', array_column($db->all('SELECT a.code, l.amount FROM journal_lines l JOIN accounts a ON a.id = l.account_id'), 'amount', 'code'));
ksort($balances);
expect($balances === [1000 => 4900, 1010 => 4000, 1100 => 3000, 1200 => 15400, 3000 => -27300], 'Opening balances are wrong: ' . json_encode($balances));
$accounts = $db->all('SELECT code, name, kind, category FROM accounts WHERE property_id = 1 ORDER BY code');
$db->run("INSERT INTO properties (id, name, currency, timezone) VALUES (2, 'Fresh', 'UGX', 'Africa/Kampala')");
(new Hms\Books($db))->seed(2);
expect($accounts === $db->all('SELECT code, name, kind, category FROM accounts WHERE property_id = 2 ORDER BY code'), 'Upgraded accounts differ from a fresh installation');
echo "Upgrade passed: 001 to current keeps staff, roles, activity and property, brings earlier sales into the books, adds the new permissions, and can be repeated.\n";
