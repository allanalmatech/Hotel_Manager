<?php
declare(strict_types=1);

// Installs this working copy from a throwaway Git repository, then updates it through the Updates page and the helper.
// The site runs with the restricted database account from database/runtime-grants.json.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!str_ends_with(getenv('HMS_DB_NAME') ?: '', '_test')) {
    fwrite(STDERR, "Use a disposable _test database.\n");
    exit(2);
}
require __DIR__ . '/../app/Core.php';
require __DIR__ . '/http.php';
use Hms\Db;

/** @return array{int,string} */
function run(array $command, array $environment = [], ?string $folder = null): array
{
    $process = proc_open($command, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['redirect', 1]], $pipes, $folder, $environment + getenv());
    $output = stream_get_contents($pipes[1]);
    return [proc_close($process), $output];
}
function must(array $command, array $environment = [], ?string $folder = null): string
{
    [$status, $output] = run($command, $environment, $folder);
    check($status === 0, implode(' ', $command) . " failed: $output");
    return trim($output);
}
function git(string $folder, string ...$arguments): string
{
    return must(['git', '-C', $folder, '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', ...$arguments]);
}
/** Publishes files to the throwaway repository and returns the commit. */
function publish(string $subject, array $files, string $branch = 'main'): string
{
    global $source;
    foreach ($files as $name => $content) {
        file_put_contents("$source/$name", $content);
    }
    git($source, 'add', '-A');
    git($source, 'commit', '-q', '-m', $subject);
    git($source, 'push', '-q', 'origin', "HEAD:$branch");
    return git($source, 'rev-parse', 'HEAD');
}
function helper(int $expected = 0, string ...$arguments): void
{
    global $site, $helperEnvironment;
    [$status, $output] = run([PHP_BINARY, "$site/bin/update.php", ...$arguments], $helperEnvironment);
    check($status === $expected, "Helper returned $status: $output");
}
function forge(string $text): void
{
    file_put_contents($GLOBALS['folder'] . '/requests/request.json', $text);
}
function status(): array
{
    return json_decode(file_get_contents($GLOBALS['folder'] . '/status/status.json'), true, 16, JSON_THROW_ON_ERROR);
}
function checkForUpdates(): string
{
    global $owner, $token;
    request($owner, '?page=updates', ['action' => 'check-updates', 'csrf' => $token], 303);
    check(str_contains(request($owner, '?page=updates', null, 200), 'http-equiv="refresh"'), 'A waiting request must refresh the page');
    helper();
    return request($owner, '?page=updates', null, 200);
}
function install(string $commit, int $web = 303, int $helper = 0, ?string $password = null): string
{
    global $owner, $token, $ownerPass;
    $page = request($owner, '?page=updates', ['action' => 'install-update', 'csrf' => $token, 'commit' => $commit, 'confirm_password' => $password ?? $ownerPass], $web);
    if ($web !== 303) {
        return $page;
    }
    helper($helper);
    return request($owner, '?page=updates', null, 200);
}
function head(): string { return git($GLOBALS['site'], 'rev-parse', 'HEAD'); }
function tables(): array { return array_column($GLOBALS['db']->all('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY 1'), 'TABLE_NAME'); }

$work = sys_get_temp_dir() . '/hms-updates-' . bin2hex(random_bytes(4));
[$source, $site, $folder] = ["$work/source", "$work/site", "$work/state"];
$root = dirname(__DIR__);
$account = 'hms_updates_web';
$webPass = bin2hex(random_bytes(12));
$server = null;
$db = new Db();
try {
    foreach ([$source, "$folder/requests"] as $path) {
        mkdir($path, 0755, true);
    }
    foreach (explode("\n", git($root, 'ls-files', '--cached', '--others', '--exclude-standard')) as $file) {
        if (is_file("$root/$file")) {
            is_dir(dirname("$source/$file")) || mkdir(dirname("$source/$file"), 0755, true);
            copy("$root/$file", "$source/$file");
        }
    }
    must(['git', 'init', '-q', '--bare', '-b', 'main', "$work/origin.git"]);
    must(['git', 'init', '-q', '-b', 'main', $source]);
    git($source, 'remote', 'add', 'origin', "$work/origin.git");
    $first = publish('First release', []);
    must(['git', 'clone', '-q', "$work/origin.git", $site]);

    foreach (["DROP USER IF EXISTS '$account'@'127.0.0.1'", "CREATE USER '$account'@'127.0.0.1' IDENTIFIED BY '$webPass'"] as $sql) {
        $db->migrationStatement($sql);
    }
    $helperEnvironment = ['HMS_UPDATE_DIR' => $folder, 'HMS_UPDATE_REPOSITORY' => "$work/origin.git", 'HMS_UPDATE_BRANCH' => 'main', 'HMS_RUNTIME_ACCOUNT' => "$account@127.0.0.1"];
    $setup = must([PHP_BINARY, "$site/bin/hms.php", 'prepare']);
    must([PHP_BINARY, "$site/bin/hms.php", 'grants'], $helperEnvironment);
    $extra = ['INSERT ON `properties`', 'INSERT ON `permissions`', 'UPDATE ON `installation`'];
    foreach ($extra as $right) {
        $db->migrationStatement("GRANT $right TO '$account'@'127.0.0.1'");
    }

    $port = getenv('HMS_TEST_PORT') ?: '8195';
    $base = "http://127.0.0.1:$port/";
    $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$site/public"], [['file', '/dev/null', 'r'], ['file', "$work/server.log", 'w'], ['redirect', 1]], $pipes, $site,
        ['HMS_DB_USER' => $account, 'HMS_DB_PASSWORD' => $webPass, 'HMS_UPDATE_DIR' => $folder, 'PHP_CLI_SERVER_WORKERS' => '1'] + getenv());
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', (int)$port); $i++) {
        usleep(100000);
    }
    $ownerPass = bin2hex(random_bytes(20));
    $browser = browser();
    request($browser, '?page=setup', ['action' => 'install', 'csrf' => csrf(request($browser, '?page=setup', null, 200)), 'setup_token' => substr($setup, -64),
        'business' => 'Update Lodge', 'contact' => '', 'currency' => 'UGX', 'timezone' => 'Africa/Kampala', 'name' => 'Owner', 'username' => 'owner-test', 'password' => $ownerPass], 303);
    foreach ($extra as $right) {
        $db->migrationStatement("REVOKE $right FROM '$account'@'127.0.0.1'");
    }
    [$owner, $token] = signIn('owner-test', $ownerPass);

    // Who may see it, and the state before the helper has ever run.
    check(str_contains(request($owner, '?page=updates', null, 200), 'is not running'), 'A silent helper must be reported');
    request($owner, '?page=updates', ['action' => 'check-updates', 'csrf' => $token], 409);
    request($owner, '?page=roles', ['action' => 'create-role', 'csrf' => $token, 'role_name' => 'Deputy', 'grants' => ['accounts.manage', 'property.manage', 'audit.view'], 'confirm_password' => $ownerPass], 303);
    $role = $db->one("SELECT id FROM roles WHERE name = 'Deputy'")['id'];
    request($owner, '?page=accounts', ['action' => 'create-account', 'csrf' => $token, 'name' => 'Deputy', 'username' => 'deputy', 'password' => $ownerPass, 'role_id' => $role, 'scope' => 'property', 'confirm_password' => $ownerPass], 303);
    [$deputy, $deputyToken] = signIn('deputy', $ownerPass);
    helper();
    request($deputy, '?page=updates', null, 404);
    foreach (['check-updates', 'install-update'] as $action) {
        request($deputy, '?page=accounts', ['action' => $action, 'csrf' => $deputyToken, 'commit' => $first, 'confirm_password' => $ownerPass], 403);
    }
    check(!file_exists("$folder/requests/request.json"), 'A refused person must not leave a request');
    check(str_contains(checkForUpdates(), 'Up to date'), 'Nothing new should read as up to date');

    // A release without database changes.
    $second = publish('Second release <b>', ['release-note.txt' => 'two']);
    $page = checkForUpdates();
    check(str_contains($page, 'Second release &lt;b&gt;') && str_contains($page, 'Update now') && !str_contains($page, 'backup'), 'The new version should be listed, escaped');
    install($second, 403, 0, 'wrong-password');
    install($first, 409);
    check(!file_exists("$folder/requests/request.json") && head() === $first, 'A refused update must not be requested');
    check(str_contains(install($second), 'Installed</span>') && head() === $second && file_exists("$site/release-note.txt"), 'The second release should be installed');
    check((int)$db->one("SELECT COUNT(*) AS n FROM audit_events WHERE action = 'install-update'")['n'] === 1, 'The update must be in the activity log');
    check(!glob("$folder/private/backups/*"), 'No backup is needed without database changes');

    // PHP settings that would run old code after an update.
    if (extension_loaded('Zend OPcache')) {
        $stale = static fn(string ...$settings): string => must([PHP_BINARY, ...$settings, '-r', 'require $argv[1]; echo json_encode((new Hms\\Updates())->view()["stale"]);', "$site/app/Updates.php"]);
        check($stale('-d', 'opcache.revalidate_freq=60') === 'true' && $stale('-d', 'opcache.validate_timestamps=0') === 'true'
            && $stale('-d', 'opcache.revalidate_freq=0') === 'false', 'A slow PHP cache must hold updates');
    }

    // Forged requests from a compromised web server.
    $branch = publish('Unreviewed work', ['release-note.txt' => 'evil'], 'other');
    foreach (['{"action":"update","commit":"' . $branch . '"}', '{"action":"update","commit":"' . $first . '"}'] as $text) {
        forge($text);
        helper(1);
    }
    git($source, 'reset', '-q', '--hard', $second);
    foreach (['{"action":"update","commit":"main; id"}', '{"action":"run","command":"id"}', 'nonsense', str_repeat(' ', 2000)] as $text) {
        forge($text);
        helper();
    }
    symlink("$folder/private/journal.json", "$folder/requests/request.json");
    helper();
    check(!is_link("$folder/requests/request.json") && head() === $second, 'Forged requests must change nothing');

    // A release that adds a table, with rights for the restricted account.
    $number = count(glob("$root/database/migrations/*.sql")) + 1;
    $migration = static fn(int $step): string => sprintf('database/migrations/%03d_update_test.sql', $step);
    $rights = json_decode(file_get_contents("$source/database/runtime-grants.json"), true) + ['update_test' => ['SELECT', 'INSERT']];
    $third = publish('Third release', [$migration($number) => 'CREATE TABLE update_test (id INT PRIMARY KEY) ENGINE=InnoDB; INSERT INTO update_test VALUES (7);', 'database/runtime-grants.json' => json_encode($rights)]);
    check(str_contains(checkForUpdates(), 'a backup is made first'), 'A database change should be announced');
    install($third);
    $backups = glob("$folder/private/backups/*.sql");
    check(head() === $third && in_array('update_test', tables(), true) && count($backups) === 1 && (fileperms($backups[0]) & 0777) === 0600, 'The database release should be installed after a private backup');
    $restricted = @new mysqli('127.0.0.1', $account, $webPass, getenv('HMS_DB_NAME'), (int)(getenv('HMS_DB_PORT') ?: 3306));
    check($restricted->query('SELECT id FROM update_test')->fetch_row()[0] == 7, 'The web account should reach the new table');
    try {
        $restricted->query('DROP TABLE update_test');
        check(false, 'The web account must not change tables');
    } catch (mysqli_sql_exception) {
    }

    // A migration that fails halfway: code, tables and data all return.
    $before = [tables(), $db->all('SELECT * FROM schema_migrations ORDER BY version'), $db->all('SELECT * FROM users ORDER BY id'), $db->all('SELECT * FROM update_test')];
    $bad = publish('Broken release', [$migration($number + 1) => 'CREATE TABLE update_half (id INT) ENGINE=InnoDB; DELETE FROM update_test; ALTER TABLE missing_table ADD x INT;']);
    checkForUpdates();
    $page = install($bad, 303, 1);
    $after = [tables(), $db->all('SELECT * FROM schema_migrations ORDER BY version'), $db->all('SELECT * FROM users ORDER BY id'), $db->all('SELECT * FROM update_test')];
    check($before === $after && head() === $third && !file_exists("$site/" . $migration($number + 1)), 'A failed migration must be undone completely');
    check(str_contains($page, 'were put back') && str_contains($page, 'Undone</span>'), 'The failed update should be explained');

    // Refusals before anything is touched.
    unlink("$source/" . $migration($number + 1));
    publish('Bad PHP', ['app/broken.php' => '<?php function {']);
    checkForUpdates();
    $broken = status()['available']['commit'];
    check(str_contains(install($broken, 303, 1), 'cannot run') && head() === $third, 'A file with a syntax error must be refused');
    unlink("$source/app/broken.php");
    $needsServer = publish('Needs a server change', ['database/server-changes.json' => '[{"id":"test-change","what":"Allow the new thing."}]']);
    $page = checkForUpdates();
    check(str_contains($page, 'Allow the new thing. (test-change)') && !str_contains($page, 'Update now'), 'A release that needs a server change must wait');
    install($needsServer, 409);
    helper(0, 'confirm', 'test-change');
    check(str_contains(checkForUpdates(), 'Update now'), 'A confirmed server change should unblock the release');
    file_put_contents("$site/README.md", 'edited');
    check(str_contains(checkForUpdates(), 'edited directly on the server'), 'Local edits must block an update');
    git($site, 'checkout', '-q', '--', 'README.md');
    $altered = "$source/" . $migration($number);
    $original = file_get_contents($altered);
    publish('Alters history', [$migration($number) => "$original "]);
    check(str_contains(checkForUpdates(), 'already applied'), 'An altered migration must block an update');
    publish('Restores history', [$migration($number) => $original]);
    checkForUpdates();

    // Power loss in the middle of an update: closed to everyone, then put back by the next run.
    $journal = ['from' => ['commit' => $third], 'to' => ['commit' => $needsServer], 'backup' => null, 'tables' => []];
    git($site, 'merge', '-q', '--ff-only', $needsServer);
    file_put_contents("$folder/private/journal.json", json_encode($journal));
    touch("$folder/status/maintenance");
    check(str_contains(request($owner, '?page=home', null, 503), 'Updating the system'), 'The site must be closed during an update');
    curl_setopt($owner, CURLOPT_HTTPHEADER, ['Accept: application/json']);
    check(isset(json_decode(request($owner, '?page=pos', ['action' => 'x'], 503), true)['error']), 'The till needs a readable answer');
    curl_setopt($owner, CURLOPT_HTTPHEADER, []);
    helper(1);
    check(head() === $third, 'An interrupted update must be undone');
    request($owner, '?page=home', null, 200);

    // Rollback itself fails: stay closed until the operator steps in.
    file_put_contents("$folder/private/journal.json", json_encode(['backup' => "$folder/private/backups/missing.sql"] + $journal));
    touch("$folder/status/maintenance");
    helper(1);
    helper(1);
    request($owner, '?page=home', null, 503);
    file_put_contents("$folder/private/journal.json", json_encode(['stuck' => true] + $journal));
    helper(1, 'recover');
    request($owner, '?page=home', null, 200);

    checkForUpdates();
    $last = status()['available']['commit'];
    check(str_contains(install($last), 'Installed</span>') && head() === $last, 'A normal update should work after recovery');
    echo "Updates passed: permissions, forged requests, code and database releases, refusals, full rollback and recovery, with the restricted database account.\n";
} catch (Throwable $error) {
    foreach (["$folder/private/update.log", "$work/server.log"] as $log) {
        fwrite(STDERR, is_file($log) ? implode('', array_slice(file($log), -12)) : '');
    }
    throw $error;
} finally {
    if ($server) {
        proc_terminate($server);
    }
    $db->migrationStatement("DROP USER IF EXISTS '$account'@'127.0.0.1'");
    run(['rm', '-rf', $work]);
}
