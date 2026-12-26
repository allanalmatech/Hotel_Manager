<?php
declare(strict_types=1);

namespace Hms;

use mysqli;
use mysqli_result;
use RuntimeException;
use Throwable;

final class Rejected extends RuntimeException
{
    public int $status;

    public function __construct(string $message, int $status = 422)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}

final class Db
{
    private mysqli $connection;

    public function __construct()
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $user = getenv('HMS_DB_USER');
        $name = getenv('HMS_DB_NAME');
        $port = getenv('HMS_DB_PORT') ?: '3306';
        if (!$user || !$name || !ctype_digit($port) || (int)$port < 1 || (int)$port > 65535) {
            throw new RuntimeException('Database environment not configured');
        }
        $this->connection = new mysqli(getenv('HMS_DB_HOST') ?: '127.0.0.1', $user,
            (string)getenv('HMS_DB_PASSWORD'), $name, (int)$port);
        $this->connection->set_charset('utf8mb4');
        $this->connection->query("SET SESSION time_zone = '+00:00', sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
    }

    private function statement(string $sql, array $args): \mysqli_stmt
    {
        $stmt = $this->connection->prepare($sql);
        if ($args) {
            $types = implode('', array_map(static fn($arg) => is_int($arg) ? 'i' : 's', $args));
            $stmt->bind_param($types, ...$args);
        }
        $stmt->execute();
        return $stmt;
    }

    public function all(string $sql, array $args = []): array
    {
        $stmt = $this->statement($sql, $args);
        $result = $stmt->get_result();
        if (!$result instanceof mysqli_result) {
            throw new RuntimeException('Expected a result set');
        }
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        return $rows;
    }

    public function one(string $sql, array $args = []): ?array
    {
        return $this->all($sql, $args)[0] ?? null;
    }

    public function run(string $sql, array $args = []): int
    {
        $stmt = $this->statement($sql, $args);
        $affected = $stmt->affected_rows;
        $stmt->close();
        return $affected;
    }

    public function id(): int
    {
        return (int)$this->connection->insert_id;
    }

    public function transaction(callable $work)
    {
        $this->connection->begin_transaction();
        try {
            $value = $work();
            $this->connection->commit();
            return $value;
        } catch (Throwable $error) {
            $this->connection->rollback();
            throw $error;
        }
    }

    /** Repeats a whole transaction after a deadlock, a lock wait, or a duplicate request key racing its first submission. */
    public function retry(callable $work)
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->transaction($work);
            } catch (\mysqli_sql_exception $error) {
                if (!in_array($error->getCode(), [1213, 1205, 1062], true) || $attempt >= 4) {
                    throw $error;
                }
                usleep(random_int(10000, 60000));
            }
        }
    }

    /** Next number of a document series. Locks the series until the transaction ends, so numbers have no gaps. */
    public function next(int $property, string $series): int
    {
        $this->run('INSERT INTO document_sequences (property_id, name, counter) VALUES (?, ?, LAST_INSERT_ID(1))
            ON DUPLICATE KEY UPDATE counter = LAST_INSERT_ID(counter + 1)', [$property, $series]);
        return $this->id();
    }

    public function migrationStatement(string $sql): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException('Migrations require CLI');
        }
        $this->connection->query($sql);
    }
}

function input(string $key, int $max, bool $required = true): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
        throw new Rejected('Invalid field: ' . $key);
    }
    $value = trim($value);
    if (($required && $value === '') || mb_strlen($value) > $max) {
        throw new Rejected('Check the length of: ' . $key);
    }
    return $value;
}

function positiveId(string $key): int
{
    $value = input($key, 10);
    if (!preg_match('/^[1-9][0-9]*$/D', $value) || (int)$value > 4294967295) {
        throw new Rejected('Invalid record selection.');
    }
    return (int)$value;
}

function requestKey(): string
{
    $key = input('request_key', 32);
    if (!preg_match('/^[0-9a-f]{32}$/D', $key)) {
        throw new Rejected('Reload the page and try again.');
    }
    return $key;
}

function username(): string
{
    $name = strtolower(input('username', 50));
    if (!preg_match('/^[a-z0-9][a-z0-9._-]{2,49}$/D', $name)) {
        throw new Rejected('Use 3–50 letters, numbers, dots, underscores or hyphens for the username.');
    }
    return $name;
}

function password(string $key = 'password', bool $new = false): string
{
    $value = $_POST[$key] ?? '';
    if (!is_string($value) || $value === '' || strlen($value) > 72 || str_contains($value, "\0")
        || ($new && strlen($value) < 14)) {
        throw new Rejected($new ? 'Use a password between 14 and 72 bytes.' : 'Check the password.');
    }
    return $value;
}
