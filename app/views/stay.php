<?php
declare(strict_types=1);

use Hms\Money;
use Hms\Pos;
use Hms\Stays;

$currency = $property['currency'];
$status = $data['status'];
$owes = (int)$data['owes'];
$coming = (int)$data['coming'];
$left = (int)$data['paid'] - (int)$data['refunded'] - (int)$data['kept'];
$desk = $may('bookings.manage');
$date = static fn(string $day, string $format = 'j F'): string => (new DateTimeImmutable($day))->format($format);
$when = static fn(string $utc): string => hotelTime($utc, $property['timezone'], 'j M');
$early = in_array($status, ['held', 'booked'], true);
$state = ['held' => ['wait', 'Held until ' . ($data['hold_until'] ? hotelTime($data['hold_until'], $property['timezone']) : '')], 'booked' => ['good', 'Booked'], 'in' => ['good', 'Here now'], 'out' => ['wait', 'Checked out'], 'cancelled' => ['bad', 'Cancelled']][$status];
$nights = (int)(new DateTimeImmutable($data['arrive']))->diff(new DateTimeImmutable($data['leave']))->days;
$lines = [];
foreach ($data['charges'] as $row) {
    $lines[] = [$row['business_date'], $row['night'] ? ($row['summary'] ? $data['type'] : 'Cancelled') . ', night of ' . $date($row['night']) : ($row['summary'] ?? 'Cancelled'), 'Order ' . $row['number'] . ', ' . $row['outlet'], $row['night'] ? 'Added each night' : $row['staff'], (int)$row['amount'], null,
        in_array((int)$row['outlet_id'], array_map('intval', $data['outlets']), true) ? '?page=order&id=' . $row['id'] : '', $row['pending']];
}
foreach ($data['payments'] as $row) {
    $lines[] = [hotelTime($row['created_at'], $property['timezone'], 'Y-m-d'), Pos::METHODS[$row['method']] . ' received', sprintf('Receipt R%06d', $row['receipt_number']), $row['staff'], null, (int)$row['amount'], $may('payments.collect') ? '?page=receipt&id=' . $row['receipt_id'] : '', 0];
}
foreach ($data['refunds'] as $row) {
    $lines[] = [hotelTime($row['created_at'], $property['timezone'], 'Y-m-d'), 'Given back, ' . strtolower(Pos::METHODS[$row['method']]), $row['reference'], $row['staff'], null, -(int)$row['amount'], '', 0];
}
usort($lines, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
$methods = static function (): void { ?><fieldset class="radios"><legend>How</legend><?php foreach (Pos::METHODS as $code => $label): ?><label><input type="radio" name="method" value="<?= e($code) ?>" required<?= $code === 'cash' ? ' checked' : '' ?>><?= e($label) ?></label><?php endforeach; ?></fieldset><?php };
$start = static function (string $action) use ($data): void { formToken($action); ?><input type="hidden" name="booking_id" value="<?= e($data['id']) ?>"><?php };
?>
<div class="report"><p class="print-only"><?= e($property['name']) ?></p>
<h2>Room <?= e($data['room']) ?>, <?= e($data['guest']) ?> <?= badge(...$state) ?></h2>
<p>Booking <?= e($data['number']) ?>. <?= e($data['type']) ?>, <?= e($date($data['arrive'])) ?> to <?= e($date($data['leave'], 'j F Y')) ?>, <?= $nights ?> <?= $nights === 1 ? 'night' : 'nights' ?> at <?= e(Money::format((int)$data['rate'], $currency)) ?>. <?= e($data['adults']) ?> <?= (int)$data['adults'] === 1 ? 'adult' : 'adults' ?><?= (int)$data['children'] ? ', ' . e($data['children']) . ((int)$data['children'] === 1 ? ' child' : ' children') : '' ?>.<?= $data['note'] === '' ? '' : ' Note: ' . e($data['note']) ?></p>
<?php if ($data['end_note'] !== ''): ?><p><?= e($data['end_note']) ?></p><?php endif; ?></div>
<div class="desk"><div>
<section class="card report scroll"><div class="split"><h2><?= $early || $status === 'cancelled' ? 'Money so far' : 'The bill' ?></h2><div class="tabs"><?php if ($lines): ?><button type="button" class="quiet" id="print"><?= icon('print') ?>Print bill</button><?php endif; ?><?php if ($status === 'in' && $data['allow_charges'] && $may('orders.create')): ?><a class="button quiet" href="?page=pos&amp;stay=<?= e($data['id']) ?>"><?= icon('plus') ?>Add a charge</a><?php endif; ?></div></div>
  <?php if (!$lines): ?><p>Nothing yet.</p><?php else: ?><table><thead><tr><th>Date</th><th>What</th><th>Added by</th><th class="number">Charge</th><th class="number">Paid</th></tr></thead><tbody>
  <?php foreach ($lines as [$day, $what, $more, $who, $charge, $paid, $target, $pending]): ?><tr><td><?= e($date($day, 'j M')) ?></td><td><?= e($what) ?><small><?= $target === '' ? e($more) : '<a href="' . e($target) . '">' . e($more) . '</a>' ?></small><?= $pending ? badge('wait', 'Cancel asked') : '' ?></td><td><?= e($who) ?></td><td class="number"><?= $charge === null ? '' : e(amount($charge, $currency)) ?></td><td class="number"><?= $paid === null ? '' : e(amount($paid, $currency)) ?></td></tr><?php endforeach; ?>
  <tr class="sum"><td></td><td>Total</td><td></td><td class="number"><?= e(amount(array_sum(array_column($lines, 4)), $currency)) ?></td><td class="number"><?= e(amount(array_sum(array_column($lines, 5)), $currency)) ?></td></tr></tbody></table><?php if ($status !== 'cancelled'): ?><p class="print-only"><b><?= $owes >= 0 ? 'Still to pay' : 'Paid ahead' ?>: <?= e(Money::format(abs($owes), $currency)) ?></b></p><?php endif; ?><?php endif; ?>
  <?php if ($data['charges'] && $may('orders.cancel.request')): ?><p class="no-print">Something wrong on the bill? Open that order and choose Ask to cancel.</p><?php endif; ?></section>
<?php if ($early && $desk): ?>
<form method="post" class="card"><?php $start('check-in'); ?><h2>Check in</h2>
  <?php if ($data['arrive'] > $data['today']): ?><p class="notice">This booking starts on <?= e($date($data['arrive'])) ?>. To check in earlier, change its dates.</p><?php endif; ?>
  <div class="pair"><label>Full name<input name="guest" maxlength="100" required value="<?= e($data['guest']) ?>"></label><label>Phone <span>(optional)</span><input name="phone" type="tel" maxlength="30" value="<?= e($data['phone']) ?>"></label>
    <label>Kind of ID <span>(optional)</span><select name="id_kind"><option value="">None shown</option><?php foreach (Stays::ID_KINDS as $kind): ?><option><?= e($kind) ?></option><?php endforeach; ?></select></label><label>ID number <span>(only the front desk sees this)</span><input name="id_number" maxlength="60" autocomplete="off"></label>
    <label>Adults<input name="adults" type="number" min="1" max="20" required value="<?= e($data['adults']) ?>"></label><label>Children<input name="children" type="number" min="0" max="20" required value="<?= e($data['children']) ?>"></label></div>
  <label class="check"><input type="checkbox" name="allow_charges" value="1" checked> Let them add meals and services to the room bill</label>
  <button class="gold xl"<?= $data['arrive'] > $data['today'] ? ' disabled' : '' ?>><?= icon('key') ?>Check in to room <?= e($data['room']) ?></button></form>
<?php endif; ?>
<?php if ($desk && !$early): ?><section class="card no-print"><h2>The guest</h2><dl><dt>Phone</dt><dd><?= e($data['phone'] ?: 'Not given') ?></dd><dt>ID</dt><dd><?= e(trim($data['id_kind'] . ' ' . $data['id_number']) ?: 'Not recorded') ?></dd><dt>Orders to the room</dt><dd><?= $data['allow_charges'] ? 'Allowed' : 'Pays for each order' ?></dd></dl></section><?php endif; ?>
</div><div class="no-print">
<section class="card owing"><p><?= $status === 'cancelled' ? 'Deposit left' : ($owes >= 0 ? 'Still to pay now' : ($status === 'out' ? 'To give back' : 'Paid ahead')) ?></p><strong><?= e(amount($status === 'cancelled' ? $left : abs($owes), $currency)) ?></strong><?php if ($coming): ?><p><?= e(Money::format($coming, $currency)) ?> more for the nights to come. Whole stay left to pay: <?= e(amount(max(0, $owes + $coming), $currency)) ?>.</p><?php endif; ?></section>
<?php if ($may('payments.collect') && in_array($status, ['held', 'booked', 'in', 'out'], true) && $owes + $coming > 0): ?><section class="card"><h2><?= $early ? 'Take a deposit' : 'Take payment' ?></h2><?php if (empty($data['shift'])): ?><p><a class="button" href="?page=till">Open your till first</a></p><?php else: ?>
  <form method="post"><?php $start('pay-bill'); ?><input type="hidden" name="request_key" value="<?= e(newKey()) ?>"><?php $methods(); ?>
    <label>Amount<input name="amount" inputmode="decimal" required autocomplete="off" value="<?= $owes > 0 ? e(Money::plain($owes, $currency)) : '' ?>"></label><label>Cash the guest gave you <span>(cash only, to work out change)</span><input name="tendered" inputmode="decimal" autocomplete="off"></label><label>Reference <span>(optional)</span><input name="reference" maxlength="60"></label>
    <button class="gold lg"><?= icon('print') ?>Confirm and print receipt</button></form><?php endif; ?></section><?php endif; ?>
<?php if ($may('refunds.execute') && $status !== 'held' && $owes < 0): ?><details class="card"<?= in_array($status, ['out', 'cancelled'], true) ? ' open' : '' ?>><summary>Give money back</summary><p>Record this only after the money has gone back to the guest.</p><form method="post"><?php $start('refund-bill'); ?><input type="hidden" name="request_key" value="<?= e(newKey()) ?>"><?php $methods(); ?><label>Amount<input name="amount" inputmode="decimal" required value="<?= e(Money::plain(-$owes, $currency)) ?>"></label><label>Reference <span>(optional)</span><input name="reference" maxlength="60"></label><button>Money given back</button></form></details><?php endif; ?>
<?php if ($status === 'cancelled' && $left > 0 && $may('orders.cancel.approve')): ?><details class="card"><summary>Keep the deposit</summary><form method="post"><?php $start('keep-deposit'); ?><p>The hotel keeps what is left. It counts as income.</p><label>Why?<input name="reason" maxlength="150" required></label><button>Keep <?= e(amount($left, $currency)) ?></button></form></details><?php endif; ?>
<?php if ($status === 'in' && $desk): $late = $data['leave'] < $data['today']; ?><form method="post" class="card"><?php $start('check-out'); ?><h2>Before they go</h2>
  <?php if ($late): ?><p class="notice wait"><?= icon('warning') ?><span>They should have left on <?= e($date($data['leave'])) ?>. If they stayed longer, change the leaving day first so those nights go on the bill.</span></p><?php elseif ($data['leave'] > $data['today']): ?><p>They are booked until <?= e($date($data['leave'])) ?>. Checking out now drops the nights that are not on the bill yet.</p><?php endif; ?>
  <label class="check"><input type="checkbox" required> The key is back</label><label class="check"><input type="checkbox" required> The room has been checked</label>
  <label><?= $late ? 'Why are the extra nights not charged?' : 'Note <span>(optional)</span>' ?><input name="end_note" maxlength="200"<?= $late ? ' required' : '' ?>></label>
  <?php if ($owes !== 0): ?><p><?= $owes > 0 ? 'Check out opens when the bill is paid.' : 'Check out opens when the money paid ahead has gone back.' ?></p><?php endif; ?>
  <button class="lg"<?= $owes !== 0 ? ' disabled' : '' ?>><?= icon('logout') ?>Check out</button></form><?php endif; ?>
<?php if ($desk && in_array($status, ['held', 'booked', 'in'], true)): ?><details class="card"><summary>Change dates or room</summary><form method="post"><?php $start('change-stay'); ?>
  <?php if ($early): ?><label>Arrives<input type="date" name="arrive" required value="<?= e($data['arrive']) ?>"></label><?php endif; ?><label>Leaves<input type="date" name="leave" required value="<?= e($data['leave']) ?>"></label>
  <label>Room<select name="room_id"><option value="<?= e($data['room_id']) ?>"><?= e($data['room']) ?>, same room</option><?php foreach ($data['free'] as $room): if ((int)$room['id'] === (int)$data['room_id']) { continue; } ?><option value="<?= e($room['id']) ?>"><?= e($room['number']) ?>, <?= e($room['type']) ?>, <?= e(amount((int)$room['price'], $currency)) ?></option><?php endforeach; ?></select></label>
  <?php if ($may('rooms.manage')): ?><label class="check"><input type="checkbox" name="keep_rate" value="1"> Keep the old price in the new room</label><?php else: ?><p>A different room changes the price of the nights to come.</p><?php endif; ?><button>Save</button></form></details><?php endif; ?>
<?php if ($early && $desk): ?><details class="card"><summary class="danger">Cancel this booking</summary><form method="post"><?php $start('cancel-booking'); ?><p>The room goes back on sale.<?= $left ? ' The deposit stays on record until someone gives it back or keeps it.' : '' ?></p><label>Why? <span>(for example: did not come)</span><input name="reason" maxlength="200" required></label><button class="bad">Cancel the booking</button></form></details><?php endif; ?>
</div></div>
