<?php
declare(strict_types=1);

// Sends the reports that are due. Run it every five minutes from cron; it does nothing when nothing is due.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
// An update is replacing the code and database. The next run picks up whatever is due.
$updates = (string)getenv('HMS_UPDATE_DIR');
if ($updates !== '' && file_exists($updates . '/status/maintenance')) {
    exit;
}
foreach (['Core', 'Organization', 'Demo', 'Money', 'Books', 'Catalog', 'Pos', 'Stays', 'Visits', 'Reports', 'Pdf', 'Platform', 'Smtp', 'Mailer'] as $file) {
    require __DIR__ . "/../app/$file.php";
}

try {
    $smtp = Hms\Smtp::configured();
    if (!$smtp) {
        throw new RuntimeException('Mail settings are missing or incomplete. See docs/deployment.md.');
    }
    $db = new Hms\Db();
    $done = (new Hms\Mailer($db))->run(new Hms\Platform($db), $smtp);
    if (array_sum($done)) {
        echo "Sent {$done['sent']}, not sent {$done['failed']}.\n";
    }
} catch (Throwable $error) {
    fwrite(STDERR, ($error instanceof mysqli_sql_exception ? 'Database operation failed (code ' . $error->getCode() . ').' : $error->getMessage()) . "\n");
    exit(1);
}
