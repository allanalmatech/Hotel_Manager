<?php
declare(strict_types=1);

// Run once a minute by the account that owns the checkout. See docs/updates.md.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

// Everything is loaded here, because an update replaces these files while this script runs.
require __DIR__ . '/../app/Core.php';
require __DIR__ . '/../app/Updater.php';

$command = $argv[1] ?? 'run';
if (!in_array($command, ['run', 'recover', 'confirm'], true)) {
    fwrite(STDERR, "Usage: php bin/update.php [run|recover|confirm ID]\n");
    exit(2);
}
umask(0022);
try {
    if ($command === 'confirm') {
        (new Hms\Updater())->confirm($argv[2] ?? '');
        echo "Confirmed. Select Check for updates again.\n";
        exit;
    }
    exit((new Hms\Updater())->run($command === 'recover') ? 0 : 1);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . "\n");
    exit(1);
}
