<?php
declare(strict_types=1);

$currency = $property['currency'];
$status = $data['status'];
$start = new DateTimeImmutable($data['starts']);
$today = $start->format('Y-m-d') === $data['today'];
$due = (int)$data['due'];
$badge = ['booked' => ['wait', 'Booked'], 'in' => ['good', 'Inside now'], 'done' => ['good', 'Done'], 'cancelled' => ['bad', 'Cancelled']][$status];
$begin = static function (string $action) use ($data): void { formToken($action); ?><input type="hidden" name="visit_id" value="<?= e($data['id']) ?>"><?php };
$when = static fn(?string $utc): string => $utc === null ? '' : hotelTime($utc, $property['timezone']);
$stands = $data['order_id'] !== null && $data['order_status'] !== 'cancelled';
?>
<div class="no-print"><a class="button quiet back" href="?page=times&amp;service=<?= e($data['service_id']) ?>&amp;day=<?= e($start->format('Y-m-d')) ?>"><?= icon('back') ?>All times</a>
<h2><?= e($data['guest']) ?> <?= badge(...$badge) ?></h2>
<div class="columns"><div>
<section class="card"><dl><dt>Service</dt><dd><?= e($data['service']) ?></dd><dt>When</dt><dd><?= e($start->format('l j F, H:i')) ?> to <?= e(substr($data['ends'], 11, 5)) ?></dd><dt>People</dt><dd><?= e($data['places']) ?></dd>
  <?php if ($data['room'] !== null): ?><dt>Room</dt><dd><?= e($data['room']) ?></dd><?php endif; ?><?php if ($data['phone'] !== ''): ?><dt>Phone</dt><dd><?= e($data['phone']) ?></dd><?php endif; ?><?php if ($data['note'] !== ''): ?><dt>Note</dt><dd><?= e($data['note']) ?></dd><?php endif; ?>
  <?php if ($data['tag'] !== ''): ?><dt>Locker or tag</dt><dd><?= e($data['tag']) ?></dd><?php endif; ?><?php if ($data['kept'] !== ''): ?><dt><?= $status === 'done' ? 'We kept, and gave back' : 'We are keeping' ?></dt><dd><?= e($data['kept']) ?></dd><?php endif; ?>
  <dt>Money</dt><dd><?= $data['order_id'] === null ? 'Not charged yet' : ($data['order_status'] === 'cancelled' ? 'Charge cancelled' : ($data['on_bill'] !== null ? 'On the room bill' : ($due > 0 ? 'Still to pay ' . e(amount($due, $currency)) : ($due < 0 ? 'Give back ' . e(amount(-$due, $currency)) : 'Paid')))) ?><?php if ($data['order_id'] !== null && $may($pages['order'][1])): ?>, <a href="?page=order&amp;id=<?= e($data['order_id']) ?>">order <?= e($data['order_number']) ?></a><?php endif; ?></dd>
  <dt>Booked by</dt><dd><?= e($data['created_name']) ?>, <?= e($when($data['created_at'])) ?></dd><?php if ($data['started_name']): ?><dt>Started by</dt><dd><?= e($data['started_name']) ?>, <?= e($when($data['started_at'])) ?></dd><?php endif; ?><?php if ($data['finished_name']): ?><dt>Finished by</dt><dd><?= e($data['finished_name']) ?>, <?= e($when($data['finished_at'])) ?></dd><?php endif; ?><?php if ($data['end_note'] !== ''): ?><dt><?= $status === 'cancelled' ? 'Why' : 'Note at the end' ?></dt><dd><?= e($data['end_note']) ?></dd><?php endif; ?></dl></section>
<?php if ($status === 'cancelled' && $stands): ?><p class="notice wait"><?= icon('warning') ?><span><b>The charge is still there.</b> Open the order and choose Ask to cancel, so that someone can agree to it.</span></p><?php endif; ?>
</div><div>
<?php if ($status === 'booked'): ?>
<form method="post" class="card"><?php $begin('start-visit'); ?><h2>The guest is here</h2><?php if (!$today): ?><p>This visit is not for today. Move it first if they come today.</p><?php endif; ?>
  <label>Locker or tag <span>(optional)</span><input name="tag" maxlength="20" autocomplete="off"></label><label>Things we keep for them <span>(leave empty if nothing)</span><input name="kept" maxlength="200" autocomplete="off" placeholder="For example: phone and car keys"></label>
  <?php if ($data['room'] !== null && $data['order_id'] === null): ?><fieldset class="radios"><legend>How do they pay?</legend><label><input type="radio" name="to" value="room" checked>Room bill</label><label><input type="radio" name="to" value="now">Pays now</label></fieldset><?php endif; ?>
  <button class="gold xl"<?= $today ? '' : ' disabled' ?>><?= icon('check') ?>Start</button></form>
<details class="card"<?= isset($_GET['day']) ? ' open' : '' ?>><summary>Move to another time</summary>
  <form method="get" class="finder"><input type="hidden" name="page" value="visit"><input type="hidden" name="id" value="<?= e($data['id']) ?>"><label>Day<input type="date" name="day" required min="<?= e($data['today']) ?>" value="<?= e($data['day']) ?>"></label><button class="quiet">Show times</button></form>
  <form method="post" action="?page=visit&amp;id=<?= e($data['id']) ?>"><?php $begin('move-visit'); ?><input type="hidden" name="day" value="<?= e($data['day']) ?>"><label>Time<select name="time" required><option value="">Choose</option><?php foreach ($data['slots'] as $slot): if (!$slot['over'] && $slot['left'] > 0): ?><option><?= e($slot['time']) ?></option><?php endif; endforeach; ?></select></label><button>Move</button></form></details>
<details class="card"><summary class="danger">Cancel, or they did not come</summary><form method="post"><?php $begin('cancel-visit'); ?><label>Why?<input name="reason" maxlength="200" required list="reasons"></label><datalist id="reasons"><option>Did not come</option><option>Changed their mind</option></datalist><button class="bad">Cancel this visit</button></form></details>
<?php elseif ($status === 'in'): ?>
<form method="post" class="card"><?php $begin('finish-visit'); ?><h2>They are leaving</h2><?php if ($data['kept'] !== ''): ?><label class="check"><input type="checkbox" name="returned" value="1" required> They got everything back: <?= e($data['kept']) ?></label><?php endif; ?><label>Note <span>(optional)</span><input name="end_note" maxlength="200"></label><button class="lg"><?= icon('check') ?>Finish</button></form>
<?php endif; ?>
<?php if (in_array($status, ['booked', 'in'], true)): ?><p><button type="button" class="quiet" id="print"><?= icon('print') ?>Print a paper for the guest</button></p><?php endif; ?>
</div></div></div>
<article class="slip print-only"><h2><?= e($property['name']) ?></h2><p class="centre"><?= $data['kept'] === '' ? 'Please show this paper when you come.' : 'Keep this paper. Show it to get your things back.' ?></p>
  <dl><dt>Guest</dt><dd><?= e($data['guest']) ?></dd><dt>Service</dt><dd><?= e($data['service']) ?></dd><dt>Time</dt><dd><?= e($start->format('j M, H:i')) ?> to <?= e(substr($data['ends'], 11, 5)) ?></dd><dt>People</dt><dd><?= e($data['places']) ?></dd><?php if ($data['tag'] !== ''): ?><dt>Locker or tag</dt><dd><?= e($data['tag']) ?></dd><?php endif; ?></dl>
  <?php if ($data['kept'] !== ''): ?><dl><dt>We keep for you</dt><dd><?= e($data['kept']) ?></dd></dl><?php endif; ?><?= barcode(sprintf('S%06d', $data['number'])) ?></article>
