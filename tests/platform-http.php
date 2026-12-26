<?php
declare(strict_types=1);

// Run against a freshly prepared, disposable local installation. Creates fixtures.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$base = getenv('HMS_TEST_URL') ?: 'http://127.0.0.1:8187/';
$token = getenv('HMS_TEST_TOKEN');
$dbName = getenv('HMS_DB_NAME') ?: '';
if (!preg_match('~^http://127\.0\.0\.1:[1-9][0-9]{1,4}/$~D', $base)
    || !preg_match('/^[0-9a-f]{64}$/D', (string)$token) || !str_ends_with($dbName, '_test')) {
    fwrite(STDERR, "Use a disposable _test database, the local test URL and a fresh setup token.\n");
    exit(2);
}
require __DIR__ . '/../app/Core.php';
$db = new Hms\Db();
if (!$db->one('SELECT id FROM installation WHERE id = 1 AND installed_at IS NULL')) {
    throw new RuntimeException('Expected a prepared database with no installed business.');
}

require __DIR__ . '/http.php';

$owner = browser();
$staff = browser();
$anonymous = browser();
$ownerPass = bin2hex(random_bytes(20));
$staffPass = bin2hex(random_bytes(20));
$setup = '?page=setup';
$login = '?page=login';
$home = '?page=home';
$accounts = '?page=accounts';
$roles = '?page=roles';
$business = '?page=business';
$organization = '?page=organization';
$setupCsrf = csrf(request($owner, $setup, null, 200));
$setupData = ['action' => 'install', 'csrf' => $setupCsrf, 'setup_token' => str_repeat('f', 64),
    'business' => 'Synthetic Hotel & Spa', 'contact' => '', 'currency' => 'UGX', 'timezone' => 'Africa/Kampala',
    'name' => 'Fixture Owner', 'username' => 'owner-test', 'password' => $ownerPass];
request($owner, $setup, $setupData, 403);
check((int)$db->one('SELECT COUNT(*) AS n FROM properties')['n'] === 0, 'Invalid token created business data');
$setupData['setup_token'] = $token;
request($owner, $setup, $setupData, 303);
request($owner, $setup, $setupData, 404);
check($db->one('SELECT setup_hash FROM installation')['setup_hash'] === null, 'Token remained usable');
request($anonymous, $accounts, null, 303);
request($anonymous, $accounts, ['action' => 'create-account'], 403);
$loginCsrf = csrf(request($owner, $login, null, 200));
request($owner, $login, ['action' => 'login', 'csrf' => $loginCsrf, 'username' => 'owner-test', 'password' => $ownerPass], 303);
$ownerCsrf = csrf(request($owner, $home, null, 200));
check($loginCsrf !== $ownerCsrf, 'Login should rotate the CSRF token');
$department = ['action' => 'create-department', 'csrf' => $ownerCsrf];
request($owner, $organization, $department + ['location_name' => 'Food Service'], 303);
request($owner, $organization, $department + ['location_name' => 'Food Service'], 409);
request($owner, $organization, $department + ['location_name' => 'Front Office'], 303);
$foodId = (int)$db->one('SELECT id FROM departments WHERE name = ?', ['Food Service'])['id'];
$frontId = (int)$db->one('SELECT id FROM departments WHERE name = ?', ['Front Office'])['id'];
$newOutlet = ['action' => 'create-outlet', 'csrf' => $ownerCsrf];
request($owner, $organization, $newOutlet + ['location_name' => 'Hotel Bar', 'department_id' => $foodId], 303);
request($owner, $organization, $newOutlet + ['location_name' => 'Breakfast Room', 'department_id' => $foodId], 303);
request($owner, $organization, $newOutlet + ['location_name' => 'Check-in Desk', 'department_id' => $frontId], 303);
$barId = (int)$db->one('SELECT id FROM outlets WHERE name = ?', ['Hotel Bar'])['id'];
$db->run("INSERT INTO properties (id, name, currency, timezone) VALUES (2, 'Unrelated property', 'UGX', 'Africa/Kampala')");
$db->run("INSERT INTO departments (property_id, name) VALUES (2, 'Unrelated department')");
$foreignId = $db->id();
request($owner, $organization, $newOutlet + ['location_name' => 'Invalid outlet', 'department_id' => $foreignId], 422);
$rename = ['action' => 'rename-outlet', 'csrf' => $ownerCsrf, 'location_id' => $barId, 'location_name' => 'Terrace Bar'];
request($owner, $organization, $rename, 303);
request($owner, $roles, ['action' => 'create-role', 'csrf' => $loginCsrf], 403);
$custom = ['action' => 'create-role', 'csrf' => $ownerCsrf, 'role_name' => 'Profile Clerk', 'confirm_password' => $ownerPass];
request($owner, $roles, $custom + ['grants' => ['unknown.permission']], 403);
request($owner, $roles, $custom + ['grants' => ['property.manage']], 303);
$customId = $db->one('SELECT id FROM roles WHERE name = ?', ['Profile Clerk'])['id'];
$protectedId = $db->one('SELECT id FROM roles WHERE protected_role = 1')['id'];
$create = ['action' => 'create-account', 'csrf' => $ownerCsrf, 'name' => 'Fixture Clerk', 'username' => 'clerk-test',
    'password' => $staffPass, 'confirm_password' => $ownerPass, 'scope' => 'property'];
request($owner, $accounts, $create + ['role_id' => $protectedId], 403);
request($owner, $accounts, array_replace($create, ['role_id' => $customId, 'scope' => 'd:' . $foreignId]), 422);
request($owner, $accounts, $create + ['role_id' => $customId], 303);
$clerkId = $db->one('SELECT id FROM users WHERE username = ?', ['clerk-test'])['id'];
$staffCsrf = csrf(request($staff, $login, null, 200));
request($staff, $login, ['action' => 'login', 'csrf' => $staffCsrf, 'username' => 'clerk-test', 'password' => $staffPass], 303);
$staffCsrf = csrf(request($staff, $home, null, 200));
request($staff, $accounts, null, 403);
request($staff, $home, array_replace($create, ['csrf' => $staffCsrf, 'role_id' => $customId]), 403);
request($staff, $business, ['action' => 'save-business', 'csrf' => $staffCsrf, 'business' => 'Synthetic <Lodge>',
    'timezone' => 'Africa/Kampala', 'currency' => 'UGX'], 303);
$page = request($staff, $home, null, 200);
check(str_contains($page, 'Synthetic &lt;Lodge&gt;') && !str_contains($page, '<Lodge>'), 'Property name not escaped');
check(str_contains($page, 'Terrace Bar') && str_contains($page, 'Check-in Desk') && !str_contains($page, 'Unrelated department'), 'Property scope directory is incorrect');
$rescope = ['action' => 'rescope-account', 'csrf' => $ownerCsrf, 'user_id' => $clerkId, 'confirm_password' => $ownerPass];
request($owner, $accounts, $rescope + ['scope' => 'd:' . $foodId], 303);
request($staff, $home, null, 303);
$staffCsrf = csrf(request($staff, $login, null, 200));
request($staff, $login, ['action' => 'login', 'csrf' => $staffCsrf, 'username' => 'clerk-test', 'password' => $staffPass], 303);
$page = request($staff, $home, null, 200);
check(str_contains($page, 'Terrace Bar') && str_contains($page, 'Breakfast Room') && !str_contains($page, 'Check-in Desk'), 'Department scope directory is incorrect');
request($staff, $business, null, 403);
request($staff, $organization, null, 403);
// Everyone picks their own look; only property managers set the one the business and the sign-in page use.
$look = '?page=theme';
$themed = static fn(string $html): string => preg_match('/<html lang="en" data-theme="([a-z]+)">/', $html, $found) ? $found[1] : '';
$staffTheme = ['action' => 'set-theme', 'csrf' => csrf($page)];
check($themed($page) === 'evergreen', 'A new installation should use the standard theme');
request($staff, $look, ['action' => 'set-business-theme', 'theme' => 'rose', 'csrf' => csrf($page)], 403);
request($staff, $look, $staffTheme + ['theme' => 'neon'], 422);
request($owner, $look, ['action' => 'set-business-theme', 'theme' => 'ocean', 'csrf' => $ownerCsrf], 303);
check($themed(request($staff, $look, null, 200)) === 'ocean' && $themed(request(browser(), $login, null, 200)) === 'ocean', 'Business theme must reach staff and the sign-in page');
request($staff, $look, $staffTheme + ['theme' => 'dark'], 303);
check($themed(request($staff, $home, null, 200)) === 'dark' && $themed(request($owner, $home, null, 200)) === 'ocean', 'A personal theme must change only that person');
request($staff, $look, $staffTheme + ['theme' => 'business'], 303);
check($themed(request($staff, $home, null, 200)) === 'ocean', 'Going back to the business theme failed');
request($staff, $home, array_replace($department, ['location_name' => 'Overscoped department', 'csrf' => csrf($page)]), 403);
request($owner, $accounts, $rescope + ['scope' => 'o:' . $barId], 303);
request($staff, $home, null, 303);
$staffCsrf = csrf(request($staff, $login, null, 200));
request($staff, $login, ['action' => 'login', 'csrf' => $staffCsrf, 'username' => 'clerk-test', 'password' => $staffPass], 303);
$page = request($staff, $home, null, 200);
check(str_contains($page, 'Terrace Bar') && str_contains($page, 'Food Service') && !str_contains($page, 'Breakfast Room') && !str_contains($page, 'Check-in Desk'), 'Outlet scope directory is incorrect');
// A delegate with accounts.manage and roles.create can register staff, but never beyond their own permissions.
request($owner, $roles, array_replace($custom, ['role_name' => 'Staff Registrar', 'grants' => ['accounts.manage', 'roles.create', 'orders.create']]), 303);
$registrarRole = $db->one('SELECT id FROM roles WHERE name = ?', ['Staff Registrar'])['id'];
$registrarPass = bin2hex(random_bytes(20));
request($owner, $accounts, array_replace($create, ['username' => 'registrar-test', 'password' => $registrarPass, 'role_id' => $registrarRole]), 303);
[$registrar, $registrarCsrf] = signIn('registrar-test', $registrarPass);
$delegated = ['csrf' => $registrarCsrf, 'confirm_password' => $registrarPass];
request($registrar, $roles, $delegated + ['action' => 'create-role', 'role_name' => 'Escalated', 'grants' => ['refunds.execute']], 403);
request($registrar, $roles, $delegated + ['action' => 'create-role', 'role_name' => 'Order Taker', 'grants' => ['orders.create']], 303);
$takerRole = $db->one('SELECT id FROM roles WHERE name = ?', ['Order Taker'])['id'];
$managerRole = $db->one('SELECT id FROM roles WHERE name = ?', ['Manager'])['id'];
request($registrar, $accounts, array_replace($create, $delegated, ['username' => 'taker-test', 'role_id' => $takerRole]), 303);
request($registrar, $accounts, array_replace($create, $delegated, ['username' => 'boss-test', 'role_id' => $managerRole]), 403);
request($registrar, $roles, $delegated + ['action' => 'update-role', 'role_id' => $managerRole, 'grants' => []], 403);
request($registrar, $roles, $delegated + ['action' => 'update-role', 'role_id' => $registrarRole, 'grants' => ['orders.create']], 403);
request($registrar, $roles, $delegated + ['action' => 'update-role', 'role_id' => $takerRole, 'grants' => []], 303);
check(!$db->one("SELECT 1 AS n FROM role_permissions WHERE role_id = ? AND permission_code = 'orders.create'", [$takerRole]), 'Role edit did not remove the permission');
$ownerId = $db->one('SELECT id FROM users WHERE username = ?', ['owner-test'])['id'];
$disable = ['action' => 'disable-account', 'csrf' => $ownerCsrf, 'confirm_password' => $ownerPass];
request($owner, $accounts, $disable + ['user_id' => $ownerId], 403);
$replacement = bin2hex(random_bytes(20));
request($owner, $accounts, array_replace($disable, ['action' => 'reset-account', 'user_id' => $clerkId, 'password' => $replacement]), 303);
request($staff, $home, null, 303);
$staffCsrf = csrf(request($staff, $login, null, 200));
$staffLogin = ['action' => 'login', 'csrf' => $staffCsrf, 'username' => 'clerk-test', 'password' => $staffPass];
request($staff, $login, $staffLogin, 401);
request($staff, $login, array_replace($staffLogin, ['password' => $replacement]), 303);
request($owner, $accounts, $disable + ['user_id' => $clerkId], 303);
request($staff, $home, null, 303);
check((int)$db->one('SELECT COUNT(*) AS n FROM audit_events WHERE action = ?', ['disable-account'])['n'] === 1, 'Expected one audited disable');
check((int)$db->one('SELECT COUNT(*) AS n FROM audit_events WHERE action = ?', ['rescope-account'])['n'] === 2, 'Expected both scope changes to be audited');
check(str_contains(request($owner, '?page=audit', null, 200), 'save-business'), 'Profile change missing from activity log');
$anonymousCsrf = csrf(request($anonymous, $login, null, 200));
$bad = ['action' => 'login', 'csrf' => $anonymousCsrf, 'username' => 'unregistered-test', 'password' => 'incorrect-password'];
for ($i = 0; $i < 8; $i++) {
    request($anonymous, $login, $bad, 401);
}
request($anonymous, $login, $bad, 429);
echo "Platform HTTP integration passed: setup, CSRF, RBAC, escaping, profile, organization, location scopes, account revocation, audit and throttling.\n";
