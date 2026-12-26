<?php
declare(strict_types=1);

use Hms\Visits;
?>
<a class="button quiet back" href="?page=times"><?= icon('back') ?>Service times</a>
<p>Choose which services need a time, how many people fit, and when they are open. Prices stay under <a href="?page=catalog">Products &amp; services</a>. <?php tip('A service with times leaves the item buttons on the till. Staff book it here, so that it can never be overbooked.'); ?></p>
<section class="card"><h2>Services with times</h2>
<?php foreach ([...$data['services'], null] as $service): if (!$service && !$data['candidates']): ?><p>To add another one, first add the service under <a href="?page=catalog">Products &amp; services</a>.</p><?php continue; endif; if (!$service && !$data['outlets']): ?><p>First add an outlet under <a href="?page=organization">Departments &amp; outlets</a>.</p><?php continue; endif; ?>
<details class="row"<?= !$service && !$data['services'] ? ' open' : '' ?>><summary><?= $service ? e($service['name']) . ($service['active'] ? '' : ' (off)') : icon('plus') . 'Add a service' ?><?php if ($service): ?><small><?= e($service['places']) ?> <?= (int)$service['places'] === 1 ? 'place' : 'places' ?>, every <?= e($service['minutes']) ?> minutes, <?= e(Visits::clock((int)$service['opens'])) ?> to <?= e(Visits::clock((int)$service['closes'])) ?>, <?= e($service['outlet']) ?></small><?php endif; ?></summary>
  <form method="post"><?php formToken('save-service'); ?><input type="hidden" name="service_id" value="<?= e($service['id'] ?? '') ?>"><div class="pair">
    <?php if (!$service): ?><label>Service<select name="item_id" required><?php foreach ($data['candidates'] as $item): ?><option value="<?= e($item['id']) ?>"><?= e($item['name']) ?></option><?php endforeach; ?></select></label>
    <label>Where<select name="outlet_id" required><?php foreach ($data['outlets'] as $outlet): ?><option value="<?= e($outlet['id']) ?>"><?= e($outlet['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    <label>People at the same time <span>(1 for a massage or a meeting room)</span><input name="places" type="number" min="1" max="999" required value="<?= e($service['places'] ?? 6) ?>"></label><label>Minutes for one time<input name="minutes" type="number" min="5" max="720" required value="<?= e($service['minutes'] ?? 60) ?>"></label>
    <label>Opens<input name="opens" type="time" required value="<?= e(Visits::clock((int)($service['opens'] ?? 600))) ?>"></label><label>Closes <span>(00:00 for midnight)</span><input name="closes" type="time" required value="<?= e(Visits::clock((int)($service['closes'] ?? 1320))) ?>"></label></div>
    <?php if ($service): ?><label class="check"><input type="checkbox" name="active" value="1"<?= $service['active'] ? ' checked' : '' ?>> Book by time <span>(when off, it is sold on the till like any other item)</span></label><?php endif; ?><button>Save</button></form></details><?php endforeach; ?></section>
