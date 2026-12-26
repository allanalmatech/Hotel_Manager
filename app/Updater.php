<?php
declare(strict_types=1);

namespace Hms;

use RuntimeException;
use Throwable;

/** A reason that is safe and useful to show the Super Admin. */
final class UpdateRefused extends RuntimeException
{
}

/**
 * The server side of updates, run by bin/update.php under the account that owns the checkout, never by the web server.
 * Requests come from a folder the web server can write to, so they are untrusted: the worst one can do is
 * move this installation forward along the configured branch of the configured repository.
 */
final class Updater
{
    private const REF = 'refs/hms/update';
    private const KEEP_BACKUPS = 10;
    private string $root;
    private string $folder;
    private string $repository;
    private string $branch;
    /** @var resource */
    private $lock;

    public function __construct()
    {
        $this->root = dirname(__DIR__);
        $this->folder = rtrim((string)getenv('HMS_UPDATE_DIR'), '/');
        $this->repository = (string)getenv('HMS_UPDATE_REPOSITORY');
        $this->branch = getenv('HMS_UPDATE_BRANCH') ?: 'main';
        if (!str_starts_with($this->folder, '/') || !is_dir($this->folder)) {
            throw new RuntimeException('Set HMS_UPDATE_DIR to an existing folder outside the checkout.');
        }
        if (str_starts_with(realpath($this->folder) . '/', realpath($this->root) . '/')) {
            throw new RuntimeException('HMS_UPDATE_DIR must be outside the checkout.');
        }
        if ($this->repository === '' || $this->repository[0] === '-' || !preg_match('#^[A-Za-z0-9][A-Za-z0-9._/-]*$#D', $this->branch)) {
            throw new RuntimeException('Set HMS_UPDATE_REPOSITORY and HMS_UPDATE_BRANCH.');
        }
        foreach (['private' => 0700, 'status' => 0755, 'requests' => 0750] as $name => $mode) {
            if (!is_dir("$this->folder/$name") && !mkdir("$this->folder/$name", $mode)) {
                throw new RuntimeException("Could not create the $name folder.");
            }
        }
        if ((fileperms("$this->folder/private") & 0077) !== 0) {
            throw new RuntimeException('The private folder must be readable by its owner only (mode 700). It holds database backups.');
        }
    }

    /** One pass: finish anything interrupted, then handle at most one request. */
    public function run(bool $recover = false): bool
    {
        $this->lock = fopen("$this->folder/private/lock", 'c');
        if (!$this->lock || !flock($this->lock, LOCK_EX | LOCK_NB)) {
            return true;
        }
        touch("$this->folder/status/heartbeat");
        $journal = $this->read("$this->folder/private/journal.json");
        if ($journal) {
            if (!empty($journal['stuck']) && !$recover) {
                return false;
            }
            return $this->rollBack($journal, 'The last update was interrupted.');
        }
        if (file_exists("$this->folder/status/maintenance")) {
            unlink("$this->folder/status/maintenance");
        }
        $status = $this->status();
        if (!empty($status['working']) || empty($status['current'])) {
            $this->save(['working' => null, 'current' => $this->describe('HEAD')]);
        }
        $request = $this->takeRequest();
        if (!$request) {
            return true;
        }
        try {
            if ($request['action'] === 'check') {
                $this->save(['working' => 'check']);
                $this->check();
            } else {
                $this->save(['working' => 'update']);
                return $this->update($request['commit']);
            }
            return true;
        } catch (Throwable $error) {
            $this->log($error->getMessage());
            $this->save(['working' => null, 'problem' => $error instanceof UpdateRefused ? $error->getMessage()
                : 'The task could not be finished. Nothing was changed. The details are in the update log on the server.']);
            return false;
        }
    }

    private function takeRequest(): ?array
    {
        $file = "$this->folder/requests/request.json";
        if (!is_link($file) && !file_exists($file)) {
            return null;
        }
        $text = !is_link($file) && is_file($file) && filesize($file) <= 1024 ? file_get_contents($file) : '';
        unlink($file);
        $request = json_decode((string)$text, true);
        if (is_array($request) && ($request['action'] ?? '') === 'check') {
            return ['action' => 'check'];
        }
        if (is_array($request) && ($request['action'] ?? '') === 'update' && is_string($request['commit'] ?? null)
            && preg_match('/^[0-9a-f]{40}$/D', $request['commit'])) {
            return ['action' => 'update', 'commit' => $request['commit']];
        }
        $this->log('Ignored a malformed request.');
        return null;
    }

    private function fetch(): string
    {
        try {
            $this->git('fetch', '--quiet', '--no-tags', '--no-recurse-submodules', $this->repository, '+refs/heads/' . $this->branch . ':' . self::REF);
        } catch (RuntimeException $error) {
            $this->log($error->getMessage());
            throw new UpdateRefused('The server could not reach the Git repository. Check its internet connection and try again.');
        }
        return trim($this->git('rev-parse', self::REF . '^{commit}'));
    }

    private function check(): void
    {
        $tip = $this->fetch();
        $current = $this->describe('HEAD');
        $available = null;
        if ($tip !== $current['commit']) {
            $changes = [];
            foreach (explode("\n", trim($this->git('log', '-n', '20', '--format=%cI%x09%s', 'HEAD..' . $tip))) as $line) {
                [$date, $subject] = explode("\t", $line, 2) + ['', ''];
                if ($subject !== '') {
                    $changes[] = ['at' => $this->utc($date), 'subject' => mb_strimwidth(mb_scrub($subject, 'UTF-8'), 0, 160, '…', 'UTF-8')];
                }
            }
            $count = (int)trim($this->git('rev-list', '--count', 'HEAD..' . $tip));
            // Nothing newer means the installed version is ahead of, or level with, the branch.
            if ($count > 0) {
                $available = $this->describe($tip) + ['count' => $count, 'changes' => $changes, 'database' => false, 'blocked' => ''];
                try {
                    $available['database'] = (bool)$this->newMigrations($tip);
                } catch (UpdateRefused $error) {
                    $available['blocked'] = $error->getMessage();
                }
            }
        }
        $this->save(['working' => null, 'problem' => null, 'current' => $current, 'available' => $available, 'checked' => gmdate('Y-m-d H:i:s')]);
    }

    /** Checks that the installation can move straight to $commit and returns the migrations this would add. */
    private function newMigrations(string $commit): array
    {
        if ($this->tryGit('merge-base', '--is-ancestor', 'HEAD', $commit) !== 0) {
            throw new UpdateRefused('The installed version has changes that are not in the repository, so it cannot be updated from here.');
        }
        if (trim($this->git('status', '--porcelain', '--untracked-files=no')) !== '') {
            throw new UpdateRefused('Program files were edited directly on the server. Those edits must be moved into the repository or undone first.');
        }
        $added = [];
        foreach (array_filter(explode("\n", $this->git('diff', '--no-renames', '--name-status', 'HEAD', $commit, '--', 'database/migrations'))) as $line) {
            [$change, $file] = explode("\t", $line, 2);
            if ($change !== 'A') {
                throw new UpdateRefused('This version alters a database step that was already applied. It needs a developer to look at it.');
            }
            $added[] = $file;
        }
        $this->requireServerChanges($commit);
        return $added;
    }

    /** Some releases need a change that only the operator can make, such as a web server setting. Those wait until it is confirmed. */
    private function requireServerChanges(string $commit): void
    {
        $list = 'database/server-changes.json';
        $read = fn(string $revision): array => $this->tryGit('cat-file', '-e', "$revision:$list") === 0
            ? (json_decode($this->git('show', "$revision:$list"), true) ?? throw new UpdateRefused('The list of server changes in this version is damaged.')) : [];
        $settled = [...array_column($read('HEAD'), 'id'), ...$this->confirmed()];
        $open = array_filter($read($commit), static fn(array $change): bool => !in_array($change['id'], $settled, true));
        if ($open) {
            throw new UpdateRefused('Whoever looks after the server has to do this first: '
                . implode(' ', array_map(static fn(array $change): string => $change['what'] . ' (' . $change['id'] . ')', $open)));
        }
    }

    private function confirmed(): array
    {
        return $this->read("$this->folder/private/server-changes-done.json") ?? [];
    }

    /** The operator confirms a server change, so that the update that needs it can be installed. */
    public function confirm(string $id): void
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,60}$/D', $id)) {
            throw new RuntimeException('Give the ID shown in brackets on the Updates page.');
        }
        $this->write("$this->folder/private/server-changes-done.json", array_values(array_unique([...$this->confirmed(), $id])), 0600);
    }

    private function update(string $commit): bool
    {
        $this->fetch();
        $current = $this->describe('HEAD');
        if ($commit === $current['commit'] || $this->tryGit('merge-base', '--is-ancestor', $commit, self::REF) !== 0) {
            throw new UpdateRefused('That version is no longer the one on offer. Check for updates again.');
        }
        $migrations = $this->newMigrations($commit);
        $this->lint($commit);
        try {
            $this->hms('health');
            if ($migrations) {
                // Proves the account may grant before anything is changed.
                $this->hms('grants');
            }
        } catch (RuntimeException $error) {
            $this->log($error->getMessage());
            throw new UpdateRefused('The database is not ready for an update. Nothing was changed. The details are in the update log on the server.');
        }

        $target = $this->describe($commit);
        $journal = ['from' => $current, 'to' => $target, 'backup' => null, 'tables' => []];
        $this->writeJournal($journal);
        try {
            file_put_contents("$this->folder/status/maintenance", '');
            sleep(3); // Let requests that already started finish.
            if ($migrations) {
                $journal['tables'] = $this->tables();
                $backup = $this->backUp($current['commit']);
                $journal['backup'] = $backup;
                $this->writeJournal($journal);
            }
            $this->git('merge', '--quiet', '--ff-only', $commit);
            if ($migrations) {
                $this->hms('upgrade');
                $this->hms('grants');
            }
            $this->hms('health');
            sleep(3); // PHP may keep the replaced files in memory for two seconds.
        } catch (Throwable $error) {
            $this->log($error->getMessage());
            return $this->rollBack($journal, 'The update did not work.');
        }
        $this->finish($journal, 'done', '');
        $this->pruneBackups();
        return true;
    }

    private function rollBack(array $journal, string $reason): bool
    {
        try {
            $this->git('reset', '--quiet', '--hard', $journal['from']['commit']);
            if ($journal['backup'] !== null) {
                $this->restore($journal['backup'], $journal['tables']);
            }
            $this->hms('health');
            sleep(3);
        } catch (Throwable $error) {
            $this->log($error->getMessage());
            $this->writeJournal(['stuck' => true] + $journal);
            $this->save(['working' => null, 'problem' => $reason . ' The previous version could not be put back automatically, so the system is closed.']);
            fwrite(STDERR, "Update and rollback both failed. The site stays closed. See docs/updates.md.\n");
            return false;
        }
        $this->finish($journal, 'undone', $reason . ' The previous version and its data were put back.');
        return false;
    }

    private function finish(array $journal, string $result, string $problem): void
    {
        $history = $this->status()['history'] ?? [];
        array_unshift($history, ['at' => gmdate('Y-m-d H:i:s'), 'from' => $journal['from']['commit'], 'to' => $journal['to']['commit'], 'result' => $result]);
        $changes = ['working' => null, 'problem' => $problem ?: null, 'current' => $this->describe('HEAD'), 'history' => array_slice($history, 0, 10)];
        // Offer a fresh check rather than a stale list.
        $this->save($changes + ['available' => null, 'checked' => null]);
        $this->log("Update {$journal['from']['commit']} to {$journal['to']['commit']}: $result");
        unlink("$this->folder/private/journal.json");
        if (file_exists("$this->folder/status/maintenance")) {
            unlink("$this->folder/status/maintenance");
        }
    }

    private function lint(string $commit): void
    {
        foreach (array_filter(explode("\n", $this->git('diff', '--no-renames', '--name-only', '--diff-filter=AM', 'HEAD', $commit, '--', '*.php'))) as $file) {
            [$status, $output] = $this->process([PHP_BINARY, '-l'], $this->git('show', "$commit:$file"));
            if ($status !== 0) {
                $this->log("$file: $output");
                throw new UpdateRefused('The new version contains a file this server cannot run. Nothing was changed.');
            }
        }
    }

    /** @return string[] */
    private function tables(): array
    {
        return array_column((new Db())->all('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'), 'TABLE_NAME');
    }

    private function backUp(string $commit): string
    {
        if (!is_dir("$this->folder/private/backups")) {
            mkdir("$this->folder/private/backups", 0700);
        }
        $file = "$this->folder/private/backups/" . gmdate('Ymd-His') . '-' . substr($commit, 0, 12) . '.sql';
        $options = ['--single-transaction', '--no-tablespaces', '--hex-blob', '--default-character-set=utf8mb4'];
        if (!str_contains($this->must(['mysqldump', '--version']), 'MariaDB')) {
            $options[] = '--set-gtid-purged=OFF';
        }
        $this->database('mysqldump', [...$options, '--result-file=' . $file], (string)getenv('HMS_DB_NAME'));
        chmod($file, 0600);
        $handle = fopen($file, 'r');
        fseek($handle, -min(200, filesize($file)), SEEK_END);
        $end = (string)stream_get_contents($handle);
        fclose($handle);
        if (!str_contains($end, '-- Dump completed')) {
            throw new RuntimeException('The database backup is incomplete.');
        }
        return $file;
    }

    private function restore(string $backup, array $tables): void
    {
        $this->database('mysql', ['--default-character-set=utf8mb4'], (string)getenv('HMS_DB_NAME'), $backup);
        // The dump replaces every table it holds. Tables the failed update added have to go too, or a retry would trip over them.
        $db = new Db();
        $db->run('SET FOREIGN_KEY_CHECKS = 0');
        foreach (array_diff($this->tables(), $tables) as $table) {
            $db->migrationStatement('DROP TABLE `' . str_replace('`', '``', $table) . '`');
        }
    }

    private function pruneBackups(): void
    {
        $files = glob("$this->folder/private/backups/[0-9]*.sql") ?: [];
        sort($files);
        foreach (array_slice($files, 0, -self::KEEP_BACKUPS) as $file) {
            unlink($file);
        }
    }

    /** Runs a MySQL client program without putting the password on a command line. */
    private function database(string $program, array $options, string $schema, ?string $input = null): void
    {
        $quote = static fn(string $value): string => '"' . addcslashes($value, "\\\"") . '"';
        $file = "$this->folder/private/client-" . bin2hex(random_bytes(8)) . '.cnf';
        $old = umask(0077);
        file_put_contents($file, "[client]\nhost=" . $quote(getenv('HMS_DB_HOST') ?: '127.0.0.1') . "\nport=" . (int)(getenv('HMS_DB_PORT') ?: 3306)
            . "\nuser=" . $quote((string)getenv('HMS_DB_USER')) . "\npassword=" . $quote((string)getenv('HMS_DB_PASSWORD')) . "\n");
        umask($old);
        try {
            $this->must([$program, '--defaults-extra-file=' . $file, ...$options, $schema], $input);
        } finally {
            unlink($file);
        }
    }

    private function hms(string $command): string
    {
        return $this->must([PHP_BINARY, $this->root . '/bin/hms.php', $command]);
    }

    private function describe(string $revision): array
    {
        [$commit, $date, $subject] = explode("\t", trim($this->git('log', '-1', '--format=%H%x09%cI%x09%s', $revision)), 3) + ['', '', ''];
        return ['commit' => $commit, 'at' => $this->utc($date), 'subject' => mb_strimwidth(mb_scrub($subject, 'UTF-8'), 0, 160, '…', 'UTF-8')];
    }

    private function utc(string $date): string
    {
        return gmdate('Y-m-d H:i:s', (int)strtotime($date));
    }

    private function gitCommand(array $arguments): array
    {
        // Hooks in the checkout never run.
        return ['git', '-C', $this->root, '-c', 'core.hooksPath=/dev/null', ...$arguments];
    }

    private function git(string ...$arguments): string
    {
        return $this->must($this->gitCommand($arguments));
    }

    private function tryGit(string ...$arguments): int
    {
        return $this->process($this->gitCommand($arguments))[0];
    }

    private function must(array $command, ?string $inputFile = null): string
    {
        [$status, $output, $errors] = $this->process($command, '', $inputFile);
        if ($status !== 0) {
            throw new RuntimeException(basename($command[0]) . ' ' . ($command[0] === 'git' ? $command[5] : basename((string)end($command))) . " failed ($status): " . trim($errors));
        }
        return $output;
    }

    /** Runs a program directly, without a shell. @return array{int,string,string} */
    private function process(array $command, string $input = '', ?string $inputFile = null): array
    {
        $files = [$inputFile === null ? tmpfile() : fopen($inputFile, 'r'), tmpfile(), tmpfile()];
        if ($inputFile === null) {
            fwrite($files[0], $input);
            rewind($files[0]);
        }
        $environment = ['GIT_TERMINAL_PROMPT' => '0', 'GIT_HTTP_LOW_SPEED_LIMIT' => '1000', 'GIT_HTTP_LOW_SPEED_TIME' => '30', 'LC_ALL' => 'C'] + getenv();
        $process = proc_open($command, $files, $pipes, $this->root, $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start ' . $command[0]);
        }
        $status = proc_close($process);
        rewind($files[1]);
        rewind($files[2]);
        return [$status, (string)stream_get_contents($files[1]), (string)stream_get_contents($files[2])];
    }

    private function status(): array
    {
        return $this->read("$this->folder/status/status.json") ?? [];
    }

    private function save(array $changes): void
    {
        $this->write("$this->folder/status/status.json", array_merge($this->status(), $changes), 0644);
    }

    private function writeJournal(array $journal): void
    {
        $this->write("$this->folder/private/journal.json", $journal, 0600);
    }

    private function read(string $file): ?array
    {
        $value = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
        return is_array($value) ? $value : null;
    }

    private function write(string $file, array $value, int $mode): void
    {
        if (file_put_contents("$file.tmp", json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) === false
            || !chmod("$file.tmp", $mode) || !rename("$file.tmp", $file)) {
            throw new RuntimeException('Could not write ' . basename($file));
        }
    }

    private function log(string $message): void
    {
        file_put_contents("$this->folder/private/update.log", gmdate('Y-m-d H:i:s') . ' ' . trim($message) . "\n", FILE_APPEND);
    }
}
