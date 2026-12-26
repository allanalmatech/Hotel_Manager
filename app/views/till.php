<?php
declare(strict_types=1);

use Hms\Money;
use Hms\Pos;

$currency = $property['currency'];
$shift = $data['shift'];
$when = static fn(string $utc): string => hotelTime($utc, $property['timezone']);
$noncash = array_filter($data['totals'], static fn(array $row): bool => $row['method'] !== 'cash');
?>
<main id="main" class="page" tabindex="-1">
  <h1><?= $shift ? 'Close your till' : 'My till' ?></h1>
  <?php if ($flash !== ''): ?><p class="notice" role="status"><?= e($flash) ?></p><?php endif; ?>
  <?php if ($shift): ?>
  <p>Open at <?= e($shift['outlet']) ?> since <?= e($when($shift['opened_at'])) ?>. You started with <?= e(Money::format((int)$shift['opening_float'], $currency)) ?>.</p>
  <form method="post" class="card small"><?php formToken('close-till'); ?>
    <label>Cash in the drawer now <?php tip('Count all the notes and coins, including what you started with. We compare your count with the recorded sales.'); ?><input name="counted_cash" inputmode="decimal" required autocomplete="off"></label>
    <label>What happened? <span>(only if the count does not match)</span><input name="note" maxlength="200"></label>
    <?php if ($noncash): ?><p><?php foreach ($noncash as $row): ?><?= e(Pos::METHODS[$row['method']]) ?> <?= e(amount((int)$row['amount'], $currency)) ?>. <?php endforeach; ?>Do not count these here.</p><?php endif; ?>
    <button class="gold xl"><?= icon('lock') ?>Close till</button>
  </form>
  <?php elseif ($may(['payments.collect', 'refunds.execute'])): ?>
  <form method="post" class="card small"><?php formToken('open-till'); ?><h2>Open your till <?php tip('Do this once at the start of your shift. Every payment you take is counted against this till until you close it.'); ?></h2>
    <label>Where are you working?<select name="outlet_id" required><?php if (count($data['outlets']) !== 1): ?><option value="">Choose a place</option><?php endif; ?><?php foreach ($data['outlets'] as $outlet): ?><option value="<?= e($outlet['id']) ?>"><?= e($outlet['name']) ?></option><?php endforeach; ?></select></label>
    <label>Cash in the drawer to start<input name="opening_float" inputmode="decimal" required value="0" autocomplete="off"></label>
    <button class="gold xl"><?= icon('key') ?>Open till</button>
  </form>
  <?php endif; ?>
  <section class="card scroll" role="region" aria-label="Till shifts" tabindex="0"><h2><?= $may('tills.review') ? 'All till shifts' : 'Your earlier shifts' ?></h2>
    <?php if (!$data['shifts']): ?><p>No shifts yet.</p><?php else: ?>
    <table><thead><tr><th>Who</th><th>Opened</th><th>Closed</th><th class="number">Expected</th><th class="number">Counted</th><th class="number">Difference</th><th>Note</th></tr></thead><tbody>
    <?php foreach ($data['shifts'] as $row): $gap = $row['closed_at'] ? (int)$row['counted_cash'] - (int)$row['expected_cash'] : 0; ?>
      <tr><td><b><?= e($row['staff']) ?></b><small><?= e($row['outlet']) ?></small></td><td><?= e($when($row['opened_at'])) ?></td>
      <?php if ($row['closed_at']): ?><td><?= e($when($row['closed_at'])) ?></td><td class="number"><?= e(amount((int)$row['expected_cash'], $currency)) ?></td><td class="number"><?= e(amount((int)$row['counted_cash'], $currency)) ?></td>
      <td class="number"><?= $gap === 0 ? badge('good', 'Matches') : badge('bad', amount($gap, $currency)) ?></td><td><?= e($row['note']) ?></td>
      <?php else: ?><td colspan="5"><?= badge('wait', 'Still open') ?></td><?php endif; ?></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?></section>
</main>
