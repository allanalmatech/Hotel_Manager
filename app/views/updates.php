<?php
$status = $data['status'];
$current = $status['current'] ?? null;
$available = $status['available'] ?? null;
$when = static fn(string $utc): string => hotelTime($utc, $property['timezone'], 'j M Y, H:i');
?>
<p>Get the newest version of this system from its Git repository. Only the Super Admin can see this page.</p>
<?php if (!$data['configured']): ?>
<p class="notice wait"><?= icon('warning') ?><span><b>Updates are not set up on this server yet.</b> Whoever looks after the server can follow docs/updates.md to switch them on.</span></p>
<?php return; endif; ?>
<?php if (!$data['running']): ?>
<p class="notice error" role="alert"><?= icon('warning') ?><span><b>The update service on the server is not running.</b> Whoever looks after the server needs to start it before you can check or update.</span></p>
<?php endif; ?>
<?php if ($data['stale']): ?>
<p class="notice error" role="alert"><?= icon('warning') ?><span><b>Updates are on hold because of a PHP cache setting.</b> The server would keep running the old version for a while after an update. Whoever looks after the server can fix it with step 5 in docs/updates.md.</span></p>
<?php endif; ?>
<?php if ($data['exposed']): ?>
<p class="notice wait"><?= icon('warning') ?><span><b>The web server can change its own program files.</b> Ask whoever looks after the server to make the program folder read-only for it.</span></p>
<?php endif; ?>
<?php if (!empty($status['problem'])): ?><p class="notice error" role="alert"><?= icon('warning') ?><span><?= e($status['problem']) ?></span></p><?php endif; ?>
<?php if ($data['busy']): ?>
<p class="notice wait" role="status"><?= icon('clock') ?><span><b><?= ($status['working'] ?? '') === 'check' ? 'Checking for updates.' : (($status['working'] ?? '') === 'update' ? 'Installing the update.' : 'Waiting for the server to start.') ?></b> This can take a minute to begin. The page refreshes by itself.</span></p>
<?php endif; ?>
<section class="card"><h2>Installed version</h2>
  <?php if ($current): ?>
  <dl><dt>Version</dt><dd><code><?= e(substr($current['commit'], 0, 7)) ?></code></dd><dt>From</dt><dd><?= e($when($current['at'])) ?></dd><dt>Latest change</dt><dd><?= e($current['subject']) ?></dd></dl>
  <?php else: ?><p>Not known yet. It appears once the update service has run.</p><?php endif; ?>
  <p><?php if (empty($status['checked'])): ?>Not checked yet for this version.<?php else: ?><?= $available ? badge('wait', 'New version available') : badge('good', 'Up to date') ?> Checked <?= e($when($status['checked'])) ?>.<?php endif; ?></p>
  <?php if ($data['running'] && !$data['busy']): ?>
  <form method="post"><?php formToken('check-updates'); ?><button<?= $available ? ' class="quiet"' : '' ?>>Check for updates</button></form>
  <?php endif; ?>
</section>
<?php if ($available && !$data['busy']): ?>
<section class="card"><h2>New version available</h2>
  <p><code><?= e(substr($available['commit'], 0, 7)) ?></code> from <?= e($when($available['at'])) ?>, with <?= e($available['count']) ?> <?= (int)$available['count'] === 1 ? 'change' : 'changes' ?>.</p>
  <ul><?php foreach ($available['changes'] as $change): ?><li><?= e($change['subject']) ?></li><?php endforeach; ?></ul>
  <?php if ($available['count'] > count($available['changes'])): ?><p>Showing the latest <?= count($available['changes']) ?>.</p><?php endif; ?>
  <?php if ($available['blocked'] !== ''): ?>
  <p class="notice error" role="alert"><?= icon('warning') ?><span><b>This version cannot be installed from here.</b> <?= e($available['blocked']) ?></span></p>
  <?php elseif ($data['running'] && !$data['stale']): ?>
  <p>Everyone sees a “please wait” page while the update runs, so choose a quiet moment. <?= $available['database'] ? 'This version changes the database, so a backup is made first. ' : '' ?>If the update fails, the previous version<?= $available['database'] ? ' and its data are' : ' is' ?> put back.</p>
  <form method="post"><?php formToken('install-update'); ?><input type="hidden" name="commit" value="<?= e($available['commit']) ?>">
    <?php confirmPassword(); ?><button>Update now</button>
  </form>
  <?php endif; ?>
</section>
<?php endif; ?>
<?php if (!empty($status['history'])): ?>
<section class="card scroll" role="region" aria-label="Update history" tabindex="0"><table><caption>Last 10 updates</caption>
  <thead><tr><th>Time</th><th>From</th><th>To</th><th>Result</th></tr></thead><tbody>
  <?php foreach ($status['history'] as $entry): ?><tr><td><?= e($when($entry['at'])) ?></td><td><code><?= e(substr($entry['from'], 0, 7)) ?></code></td><td><code><?= e(substr($entry['to'], 0, 7)) ?></code></td><td><?= $entry['result'] === 'done' ? badge('good', 'Installed') : badge('bad', 'Undone') ?></td></tr><?php endforeach; ?>
  </tbody></table></section>
<?php endif; ?>
