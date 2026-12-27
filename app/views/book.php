<?php
declare(strict_types=1);

$currency = $property['currency'];
$typed = static fn(string $key, string $default = ''): string => $GLOBALS['errorMessage'] !== '' && is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;
$nights = (int)(new DateTimeImmutable($data['arrive']))->diff(new DateTimeImmutable($data['leave']))->days;
$starts = $data['arrive'] === $data['today'];
$chosen = $GLOBALS['errorMessage'] !== '' && is_array($_POST['rooms'] ?? null) ? $_POST['rooms'] : [(string)$data['room']];
?>
<form method="get" class="card finder"><input type="hidden" name="page" value="book"><input type="hidden" name="room" value="<?= e($data['room'] ?: '') ?>">
  <label>Arrives<input type="date" name="arrive" required min="<?= e($data['today']) ?>" value="<?= e($data['arrive']) ?>"></label><label>Leaves<input type="date" name="leave" required min="<?= e($data['today']) ?>" value="<?= e($data['leave']) ?>"></label><button class="quiet"><?= icon('search') ?>Show free rooms</button></form>
<form method="post"><?php formToken('book'); ?><input type="hidden" name="request_key" value="<?= e(newKey()) ?>"><input type="hidden" name="arrive" value="<?= e($data['arrive']) ?>"><input type="hidden" name="leave" value="<?= e($data['leave']) ?>">
<section class="card"><h2>1. The room</h2><p>Free for <?= $nights ?> <?= $nights === 1 ? 'night' : 'nights' ?>, <?= e((new DateTimeImmutable($data['arrive']))->format('j F')) ?> to <?= e((new DateTimeImmutable($data['leave']))->format('j F')) ?>. <?php tip('Choose more than one for a group. Each room gets its own bill.'); ?></p>
  <?php if (!$data['free']): ?><p class="notice wait"><?= icon('warning') ?><span>No room is free for all of these nights.</span></p><?php endif; ?>
  <div class="picks"><?php foreach ($data['free'] as $room): ?><label><input type="checkbox" name="rooms[]" value="<?= e($room['id']) ?>"<?= in_array((string)$room['id'], $chosen, true) ? ' checked' : '' ?>><span><b><?= e($room['number']) ?></b> <?= e($room['type']) ?><small><?= e(amount((int)$room['price'], $currency)) ?> a night, sleeps <?= e($room['sleeps']) ?><?= $starts && $room['occupied'] ? '. Guest still inside' : ($starts && !$room['clean'] ? '. Needs cleaning' : '') ?></small></span></label><?php endforeach; ?></div></section>
<section class="card"><h2>2. The guest</h2><div class="pair">
  <label>Full name<input name="guest" maxlength="100" required autocomplete="off" value="<?= e($typed('guest')) ?>"></label><label>Phone <span>(optional)</span><input name="phone" type="tel" maxlength="30" autocomplete="off" value="<?= e($typed('phone')) ?>"></label>
  <label>Adults<input name="adults" type="number" min="1" max="20" required value="<?= e($typed('adults', '1')) ?>"></label><label>Children<input name="children" type="number" min="0" max="20" required value="<?= e($typed('children', '0')) ?>"></label>
  <label>Note <span>(optional)</span><input name="note" maxlength="200" value="<?= e($typed('note')) ?>"></label>
  <?php if ($may('rooms.manage')): ?><label>Agreed price for one night <span>(leave empty for the usual price)</span><input name="rate" inputmode="decimal" value="<?= e($typed('rate')) ?>"></label><?php endif; ?></div></section>
<section class="card"><h2>3. Save it</h2>
  <?php if ($starts): ?><button class="gold xl" name="here" value="1"><?= icon('key') ?>The guest is here, check in</button><p>You can add their ID and take money on the next page.</p><?php endif; ?>
  <label>For a later arrival, keep the room<select name="hold"><option value="">Until they come</option><option value="24">For 24 hours, or until they pay a deposit</option><option value="48">For 2 days, or until they pay a deposit</option><option value="168">For 7 days, or until they pay a deposit</option></select></label>
  <button class="<?= $starts ? 'quiet' : 'gold' ?> lg"><?= icon('event') ?>Save the booking</button></section>
</form>
