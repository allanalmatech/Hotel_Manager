<?php
declare(strict_types=1);

namespace Hms;

/**
 * The web side of updates. It can only leave a request for the helper (bin/update.php) and read what the helper reports.
 * It never runs Git, and the request cannot name a repository, a branch or a command.
 */
final class Updates
{
    /** The helper runs every minute. After this many seconds of silence it is treated as stopped. */
    private const SILENT_AFTER = 300;
    private string $folder;

    public function __construct()
    {
        $this->folder = rtrim((string)getenv('HMS_UPDATE_DIR'), '/');
    }

    /** Only the property's own Super Admin, never a delegated role or a demo account. */
    public static function allowed(?array $user): bool
    {
        return $user && empty($user['demo_account']) && !empty($user['protected_role'])
            && Platform::allows($user, 'accounts.manage', (int)$user['property_id']);
    }

    public function view(): array
    {
        $configured = $this->folder !== '' && is_dir($this->folder . '/requests');
        $status = [];
        $seen = 0;
        if ($configured) {
            clearstatcache();
            $text = @file_get_contents($this->folder . '/status/status.json');
            $status = is_string($text) ? (json_decode($text, true) ?: []) : [];
            $seen = (int)@filemtime($this->folder . '/status/heartbeat');
        }
        $running = $seen > time() - self::SILENT_AFTER;
        $waiting = $configured && file_exists($this->folder . '/requests/request.json');
        return ['configured' => $configured, 'running' => $running, 'status' => $status,
            'busy' => $running && ($waiting || !empty($status['working'])),
            'stale' => self::keepsOldCode(),
            'exposed' => is_writable(__DIR__) || is_writable(__FILE__)];
    }

    /** The helper reopens the site three seconds after replacing files, so PHP must notice new files faster than that. */
    private static function keepsOldCode(): bool
    {
        return (bool)ini_get('opcache.enable') && (!ini_get('opcache.validate_timestamps') || (int)ini_get('opcache.revalidate_freq') > 2);
    }

    /** Refuses anything other than the exact version the Super Admin was shown. */
    public function validate(string $action): array
    {
        $view = $this->view();
        if (!$view['configured'] || !$view['running']) {
            throw new Rejected('The update service on the server is not running.', 409);
        }
        if ($view['busy']) {
            throw new Rejected('An update task is already waiting or running.', 409);
        }
        if ($action === 'check-updates') {
            return ['action' => 'check'];
        }
        if ($view['stale']) {
            throw new Rejected('PHP on this server would keep running the old version for a while after an update. Whoever looks after the server has to correct its cache setting first.', 409);
        }
        $commit = input('commit', 40);
        $available = $view['status']['available'] ?? null;
        if (!$available || !empty($available['blocked']) || !hash_equals((string)$available['commit'], $commit)) {
            throw new Rejected('That version is no longer the one on offer. Check for updates again.', 409);
        }
        return ['action' => 'update', 'commit' => $commit];
    }

    public function request(array $request): void
    {
        $temporary = $this->folder . '/requests/' . bin2hex(random_bytes(8)) . '.tmp';
        if (@file_put_contents($temporary, json_encode($request, JSON_THROW_ON_ERROR)) === false
            || !chmod($temporary, 0644) || !rename($temporary, $this->folder . '/requests/request.json')) {
            @unlink($temporary);
            throw new Rejected('The request could not be saved. Ask whoever looks after the server to check the update folder.', 503);
        }
    }
}
