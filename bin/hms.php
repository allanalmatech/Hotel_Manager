<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../app/Core.php';

use Hms\Db;

$command = $argv[1] ?? '';
if (!in_array($command, ['prepare', 'upgrade', 'health', 'grants'], true)) {
    fwrite(STDERR, "Usage: php bin/hms.php prepare|upgrade|health|grants\n");
    exit(2);
}

try {
    $db = new Db();
    $lock = $db->one("SELECT GET_LOCK(CONCAT('hms:', LEFT(SHA2(DATABASE(), 256), 56)), 5) AS acquired");
    if ((int)$lock['acquired'] !== 1) {
        throw new RuntimeException('Another schema operation is running.');
    }
    $tables = array_column($db->all('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), 'TABLE_NAME');
    if (!$tables && $command === 'prepare') {
        $db->migrationStatement('CREATE TABLE schema_migrations (version VARCHAR(100) PRIMARY KEY, checksum CHAR(64) NOT NULL) ENGINE=InnoDB');
    } elseif (!in_array('schema_migrations', $tables, true)) {
        throw new RuntimeException($tables ? 'Refusing a non-empty database without an HMS migration registry.' : 'Run prepare for a fresh installation.');
    }

    $files = glob(__DIR__ . '/../database/migrations/[0-9][0-9][0-9]_*.sql');
    if (!$files) {
        throw new RuntimeException('No migration files found.');
    }
    sort($files);
    $known = array_map('basename', $files);
    $applied = array_column($db->all('SELECT version, checksum FROM schema_migrations ORDER BY version'), 'checksum', 'version');
    if (array_keys($applied) !== array_slice($known, 0, count($applied))) {
        throw new RuntimeException('Installed migrations do not match the release sequence.');
    }
    if (!$applied && array_diff($tables, ['schema_migrations'])) {
        throw new RuntimeException('Partial migration or foreign schema detected. Use a fresh empty schema for a new install.');
    }

    $migrations = [];
    foreach ($files as $file) {
        $version = basename($file);
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException('Migration could not be read.');
        }
        $checksum = hash('sha256', str_replace("\r\n", "\n", $sql));
        if (!isset($applied[$version])) {
            $migrations[$version] = [$sql, $checksum];
        } elseif ($applied[$version] === str_repeat('0', 64)) {
            throw new RuntimeException('Interrupted migration: ' . $version . '. Use a fresh schema or restore the pre-upgrade backup.');
        } elseif ($applied[$version] !== $checksum) {
            throw new RuntimeException('Applied migration was changed: ' . $version);
        }
    }

    $state = in_array('installation', $tables, true) ? $db->one('SELECT installed_at FROM installation WHERE id = 1') : null;
    $installed = !empty($state['installed_at']);
    if ($command === 'health') {
        if (!$state || $migrations) {
            throw new RuntimeException('Schema preparation or upgrade is required.');
        }
        echo $installed ? "Installed; schema is up to date.\n" : "Awaiting authenticated web setup\n";
        exit;
    }
    if ($command === 'grants') {
        // Gives the web server's restricted database account the rights listed for each table. Never removes any.
        if ($migrations) {
            throw new RuntimeException('Run upgrade before grants.');
        }
        $account = (string)getenv('HMS_RUNTIME_ACCOUNT');
        if (!preg_match('/^([A-Za-z0-9_.-]{1,32})@([A-Za-z0-9_.:%-]{1,255})$/D', $account, $parts)) {
            throw new RuntimeException('Set HMS_RUNTIME_ACCOUNT to the web database account, for example hms_web@localhost.');
        }
        if (str_contains($db->one('SELECT VERSION() AS version')['version'], 'MariaDB')) {
            // Without this, MariaDB would create a missing account with no password.
            $db->migrationStatement("SET SESSION sql_mode = CONCAT(@@sql_mode, ',NO_AUTO_CREATE_USER')");
        }
        $rights = json_decode((string)file_get_contents(__DIR__ . '/../database/runtime-grants.json'), true, 4, JSON_THROW_ON_ERROR);
        if ($missing = array_diff($tables, array_keys($rights))) {
            throw new RuntimeException('database/runtime-grants.json does not list: ' . implode(', ', $missing));
        }
        foreach ($rights as $table => $privileges) {
            if (!preg_match('/^[a-z_]+$/D', $table) || array_diff($privileges, ['SELECT', 'INSERT', 'UPDATE', 'DELETE'])) {
                throw new RuntimeException('Invalid entry in database/runtime-grants.json: ' . $table);
            }
            $db->migrationStatement('GRANT ' . implode(', ', $privileges) . " ON `$table` TO '$parts[1]'@'$parts[2]'");
        }
        echo 'Rights applied to ' . count($rights) . " tables.\n";
        exit;
    }
    if ($command === 'upgrade' && !$installed) {
        throw new RuntimeException('No installed HMS schema to upgrade.');
    }
    if ($command === 'prepare' && $installed) {
        if ($migrations) {
            throw new RuntimeException('An installed schema has pending migrations. Back up, take the service offline, and run upgrade.');
        }
        echo "Already installed.\n";
        exit;
    }

    foreach ($migrations as $version => [$sql, $checksum]) {
        // DDL can commit implicitly. Leave a durable marker if interrupted.
        $db->run('INSERT INTO schema_migrations (version, checksum) VALUES (?, ?)', [$version, str_repeat('0', 64)]);
        foreach (explode(';', $sql) as $index => $statement) {
            if (trim($statement) !== '') {
                try {
                    $db->migrationStatement($statement);
                } catch (mysqli_sql_exception $error) {
                    throw new RuntimeException($version . ' statement ' . ($index + 1) . ' failed (database code ' . $error->getCode() . ').', 0, $error);
                }
            }
        }
        $db->run('UPDATE schema_migrations SET checksum = ? WHERE version = ?', [$checksum, $version]);
        echo "Applied $version\n";
    }
    if ($command === 'upgrade') {
        echo $migrations ? "Upgrade applied. Verify application health before opening service.\n" : "Schema is up to date.\n";
        exit;
    }

    $token = $db->transaction(static function () use ($db): ?string {
        $db->run('INSERT INTO installation (id) VALUES (1) ON DUPLICATE KEY UPDATE id = id');
        $state = $db->one('SELECT installed_at FROM installation WHERE id = 1 FOR UPDATE');
        if ($state['installed_at']) {
            return null;
        }
        $token = bin2hex(random_bytes(32));
        $db->run('UPDATE installation SET setup_hash = ?, setup_expires = UTC_TIMESTAMP() + INTERVAL 30 MINUTE WHERE id = 1',
            [hash('sha256', $token)]);
        return $token;
    });
    echo $token === null ? "Already installed.\n" : "One-time setup token (30 minutes):\n$token\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof mysqli_sql_exception
        ? 'Database operation failed (code ' . $error->getCode() . "). Check schema, grants and connection settings.\n"
        : $error->getMessage() . "\n");
    exit(1);
}
