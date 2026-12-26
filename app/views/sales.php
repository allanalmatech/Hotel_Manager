<?php
declare(strict_types=1);

use Hms\Money;
use Hms\Pos;

$currency = $property['currency'];
$sum = static fn(string $key): int => array_sum(array_map('intval', array_column($data['days'], $key)));
$profit = static fn(array $row): string => (int)$row['unknown'] ? '—' : e(amount((int)$row['sales'] - (int)$row['cost'], $currency));
?>
<form method="get" class="card finder"><input type="hidden" name="page" value="sales"><label>From<input type="date" name="from" value="<?= e($data['from']) ?>"></label><label>To<input type="date" name="to" value="<?= e($data['to']) ?>"></label><button>Show</button></form>
<div class="stats">
  <div class="card"><small>Sales after cancellations <?php tip('The value of everything ordered on these days, paid or not, less approved cancellations.'); ?></small><b><?= e(Money::format($sum('sales'), $currency)) ?></b></div>
  <div class="card"><small>Orders</small><b><?= e(number_format($sum('orders'))) ?></b></div>
  <div class="card"><small>Profit on goods and services <?php tip('Sales less what the items cost the hotel. Wages, rent and other expenses are not included.'); ?></small><b><?= $sum('unknown') ? 'Not known' : e(Money::format($sum('sales') - $sum('cost'), $currency)) ?></b><?php if ($sum('unknown')): ?><small>Some items sold have no cost price.</small><?php endif; ?></div>
</div>
<section class="card scroll" role="region" aria-label="Money received" tabindex="0"><h2>Money received</h2><?php if (!$data['money']): ?><p>No payments in these dates.</p><?php else: ?>
  <table><thead><tr><th>How</th><th class="number">Received</th><th class="number">Refunded</th><th class="number">Kept</th></tr></thead><tbody><?php foreach ($data['money'] as $row): ?><tr><td><?= e(Pos::METHODS[$row['method']]) ?></td><td class="number"><?= e(amount((int)$row['received'], $currency)) ?></td><td class="number"><?= e(amount((int)$row['refunded'], $currency)) ?></td><td class="number"><b><?= e(amount((int)$row['received'] - (int)$row['refunded'], $currency)) ?></b></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section>
<section class="card scroll" role="region" aria-label="What sold" tabindex="0"><h2>What sold</h2><?php if (!$data['items']): ?><p>Nothing sold in these dates.</p><?php else: ?>
  <table><thead><tr><th>Item</th><th class="number">Quantity</th><th class="number">Sales</th><th class="number">Profit</th></tr></thead><tbody><?php foreach ($data['items'] as $row): ?><tr><td><b><?= e($row['name']) ?></b><small><?= e(ucfirst($row['kind'])) ?></small></td><td class="number"><?= e($row['quantity']) ?></td><td class="number"><?= e(amount((int)$row['sales'], $currency)) ?></td><td class="number"><?= $profit($row) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section>
<?php if ($data['days']): ?><section class="card scroll" role="region" aria-label="Day by day" tabindex="0"><h2>Day by day</h2>
  <table><thead><tr><th>Day</th><th class="number">Orders</th><th class="number">Sales</th><th class="number">Profit</th></tr></thead><tbody><?php foreach ($data['days'] as $row): ?><tr><td><?= e((new DateTimeImmutable($row['day']))->format('D j M Y')) ?></td><td class="number"><?= e($row['orders']) ?></td><td class="number"><?= e(amount((int)$row['sales'], $currency)) ?></td><td class="number"><?= $profit($row) ?></td></tr><?php endforeach; ?></tbody></table></section><?php endif; ?>
