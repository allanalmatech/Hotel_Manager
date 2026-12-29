<?php
declare(strict_types=1);

$currency = $property['currency'];
$service = $data['service'];
$looks = $may('sessions.manage');
$day = new DateTimeImmutable($data['day']);
$base = '?page=times&amp;service=' . e($service['id'] ?? '') . '&amp;day=';
$chosen = null;
foreach ($data['slots'] as $slot) {
    if ($slot['time'] === $data['time'] && !$slot['over'] && $slot['left'] > 0) {
        $chosen = $slot;
    }
}
$who = static fn(array $visit): string => $visit['guest'] . ($visit['room'] !== null ? ', room ' . $visit['room'] : '') . ((int)$visit['places'] > 1 ? ', ' . $visit['places'] . ' people' : '');
$state = static fn(array $visit): array => $visit['status'] === 'in' ? ['good', 'Inside now'] : ($visit['status'] === 'done' ? ['good', 'Done'] : ($visit['status'] === 'cancelled' ? ['bad', 'Cancelled'] : ['wait', $visit['order_id'] === null ? 'Booked' : ($visit['on_bill'] !== null ? 'Booked, on the room bill' : ((int)$visit['due'] <= 0 ? 'Booked, paid' : 'Booked, not paid'))]));
$typed = static fn(string $key, string $default = ''): string => $GLOBALS['errorMessage'] !== '' && is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;
?>
<div class="split"><p>For any service that needs a time or a place, such as the sauna, a massage or a meeting room.</p><?php if ($may('catalog.manage')): ?><a class="button quiet" href="?page=timesetup"><?= icon('edit') ?>Set up</a><?php endif; ?></div>
<?php if (!$data['services']): ?><p class="notice">No service is booked by time here yet. <?= $may('catalog.manage') ? '<a href="?page=timesetup">Set up the first one</a>' : 'Ask your manager to set one up.' ?></p><?php elseif ($looks): ?>
<form method="get" class="find"><input type="hidden" name="page" value="times"><?= icon('search') ?><label class="hidden" for="find-visit">Find a guest</label><input id="find-visit" name="find" type="search" maxlength="60" value="<?= e($data['find']) ?>" placeholder="Scan the guest’s paper, or type a name or locker, then press Enter"></form>
<?php if ($data['find'] !== ''): ?><section class="card scroll"><h2>Found</h2><?php if (!$data['found']): ?><p>Nothing matches “<?= e($data['find']) ?>”.</p><?php else: ?><table><tbody><?php foreach ($data['found'] as $visit): ?>
  <tr><td><a href="?page=visit&amp;id=<?= e($visit['id']) ?>"><b><?= e($who($visit)) ?></b></a><small><?= e($visit['service']) ?></small></td><td><?= e((new DateTimeImmutable($visit['starts']))->format('j M, H:i')) ?></td><td><?= badge(...$state($visit)) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section><?php endif; ?>
<div class="tabs"><?php foreach ($data['services'] as $row): $on = $row['id'] === $service['id']; ?><a class="button<?= $on ? '' : ' quiet' ?>"<?= $on ? ' aria-current="true"' : '' ?> href="?page=times&amp;service=<?= e($row['id']) ?>&amp;day=<?= e($data['day']) ?>"><?= e($row['name']) ?></a><?php endforeach; ?></div>
<div class="desk"><div>
<?php if ($chosen): $last = 0; foreach ($data['slots'] as $slot) { if ($slot['time'] >= $chosen['time'] && $slot['left'] > 0 && $last < 12) { $last++; } elseif ($slot['time'] >= $chosen['time']) { break; } } $here = $chosen['now'] && $data['day'] === $data['today']; ?>
<form method="post" class="card"><?php formToken('add-visit'); ?><input type="hidden" name="request_key" value="<?= e(newKey()) ?>"><input type="hidden" name="service_id" value="<?= e($service['id']) ?>"><input type="hidden" name="day" value="<?= e($data['day']) ?>"><input type="hidden" name="time" value="<?= e($chosen['time']) ?>">
  <h2><?= e($service['name']) ?>, <?= e($data['day'] === $data['today'] ? 'today' : $day->format('j F')) ?> at <?= e($chosen['time']) ?></h2><p><?= e($chosen['left']) ?> of <?= e($service['places']) ?> places left. <?= e(amount((int)$service['price'], $currency)) ?> each.</p>
  <div class="pair"><?php if ($data['guests']): ?><label>Staying in a room? <span>(goes on the room bill)</span><select name="booking_id"><option value="">No, pays separately</option><?php foreach ($data['guests'] as $guest): ?><option value="<?= e($guest['id']) ?>"<?= $typed('booking_id') === (string)$guest['id'] ? ' selected' : '' ?>>Room <?= e($guest['room']) ?>, <?= e($guest['guest']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    <label>Name <span><?= $here ? '(optional for a walk-in guest)' : '(not needed for a room guest)' ?></span><input name="guest" maxlength="100" autocomplete="off" value="<?= e($typed('guest')) ?>"></label><label>Phone <span>(optional)</span><input name="phone" type="tel" maxlength="30" autocomplete="off" value="<?= e($typed('phone')) ?>"></label>
    <label>How many people<input name="places" type="number" min="1" max="<?= e($chosen['left']) ?>" required value="<?= e($typed('places', '1')) ?>"></label>
    <label>Until<select name="times"><?php for ($i = 1; $i <= $last; $i++): ?><option value="<?= $i ?>"<?= $typed('times') === (string)$i ? ' selected' : '' ?>><?= e((new DateTimeImmutable($data['day'] . ' ' . $chosen['time']))->modify('+' . $i * (int)$service['minutes'] . ' minutes')->format('H:i')) ?></option><?php endfor; ?></select></label>
    <label>Note <span>(optional)</span><input name="note" maxlength="200" value="<?= e($typed('note')) ?>"></label></div>
  <?php if ($here): ?><div class="pair"><label>Locker or tag <span>(optional)</span><input name="tag" maxlength="20" autocomplete="off" value="<?= e($typed('tag')) ?>"></label><label>Things we keep for them <?php tip('For example: phone and car keys. It is printed on their receipt, and the visit cannot finish until you tick that they got everything back.'); ?><input name="kept" maxlength="200" autocomplete="off" placeholder="Leave empty if nothing" value="<?= e($typed('kept')) ?>"></label></div>
  <?php else: ?><label class="check"><input type="checkbox" name="charge" value="1"> They pay now</label><?php endif; ?>
  <div class="tabs"><?php if ($here): ?><button class="gold xl" name="start" value="1"><?= icon('check') ?>They are here, start now</button><?php endif; ?><button class="<?= $here ? 'quiet' : 'gold' ?> lg"><?= icon('event') ?>Book this time<?= $here ? ' for later' : '' ?></button><a class="button quiet lg" href="<?= $base . e($data['day']) ?>">Close</a></div></form>
<?php endif; ?>
<section class="card scroll"><div class="split"><h2><?= e($service['name']) ?>, <?= e($service['places']) ?> <?= (int)$service['places'] === 1 ? 'place' : 'places' ?> each time</h2></div>
  <div class="tabs"><a class="button quiet" href="<?= $base . $day->modify('-1 day')->format('Y-m-d') ?>" aria-label="The day before"><?= icon('back') ?></a><a class="button<?= $data['day'] === $data['today'] ? '' : ' quiet' ?>" href="<?= $base . e($data['today']) ?>">Today</a><a class="button<?= $data['day'] === $data['today'] ? ' quiet' : '' ?>" href="<?= $base . $day->modify('+1 day')->format('Y-m-d') ?>"><?= $data['day'] === $data['today'] ? 'Tomorrow' : 'Next day' ?></a></div>
  <p><b><?= e($day->format('l j F')) ?></b></p>
  <table class="slots"><thead><tr><th>Time</th><th>Who</th><th>Places left</th><th></th></tr></thead><tbody>
  <?php $rows = array_filter($data['slots'], static fn(array $slot): bool => !$slot['over'] || $slot['visits']); foreach ($rows as $slot): ?><tr<?= $slot['now'] ? ' class="now"' : '' ?>><td><b><?= e($slot['time']) ?></b><?= $slot['now'] ? '<small>Now</small>' : '' ?></td>
    <td><?php foreach ($slot['visits'] as $visit): ?><div class="guest"><a href="?page=visit&amp;id=<?= e($visit['id']) ?>"><?= e($who($visit)) ?></a> <?= badge(...$state($visit)) ?></div><?php endforeach; ?><?= $slot['visits'] ? '' : '<span class="nobody">Nobody yet</span>' ?></td>
    <td><?= $slot['over'] ? 'Finished' : ($slot['left'] ?: 'Full') ?></td>
    <td class="number"><?php if (!$slot['over'] && $slot['left'] > 0): ?><a class="button quiet" href="<?= $base . e($data['day']) ?>&amp;time=<?= e($slot['time']) ?>"><?= icon('plus') ?>Add a guest</a><?php endif; ?></td></tr><?php endforeach; ?></tbody></table><?php if (!$rows): ?><p>No times are left on this day.</p><?php endif; ?></section>
</div>
<aside class="card"><h2>Inside now</h2><?php if (!$data['inside']): ?><p>Nobody.</p><?php endif; $clock = hotelTime(gmdate('Y-m-d H:i:s'), $property['timezone'], 'Y-m-d H:i:s'); foreach ($data['inside'] as $visit): $late = $visit['ends'] <= $clock; ?>
  <div class="todo"><div class="split"><a href="?page=visit&amp;id=<?= e($visit['id']) ?>"><b><?= e($who($visit)) ?></b></a><?= $visit['tag'] === '' ? '' : badge('wait', 'Locker ' . $visit['tag']) ?></div>
    <small><?= e($visit['service']) ?> until <?= e(substr($visit['ends'], 11, 5)) ?>.<?= $late ? ' <b class="danger">Their time is over.</b>' : '' ?> <?= $visit['kept'] === '' ? 'Nothing kept.' : 'We are keeping: ' . e($visit['kept']) . '.' ?><?= (int)$visit['due'] > 0 && $visit['on_bill'] === null ? ' <b class="danger">Not paid.</b>' : '' ?></small>
    <form method="post"><?php formToken('finish-visit'); ?><input type="hidden" name="visit_id" value="<?= e($visit['id']) ?>"><?php if ($visit['kept'] !== ''): ?><input type="hidden" name="returned" value="1"><?php endif; ?><button><?= icon('check') ?><?= $visit['kept'] === '' ? 'Finish' : 'Everything given back, finish' ?></button></form></div><?php endforeach; ?></aside></div>
<?php endif; ?>
