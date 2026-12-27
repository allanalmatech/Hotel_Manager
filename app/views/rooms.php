<?php
declare(strict_types=1);

$currency = $property['currency'];
$desk = $may('bookings.manage');
$today = $data['today'];
$soon = static function (string $date) use ($today): string {
    $days = (int)(new DateTimeImmutable($today))->diff(new DateTimeImmutable($date))->format('%r%a');
    return $days === 0 ? 'today' : ($days === 1 ? 'tomorrow' : (new DateTimeImmutable($date))->format('j M'));
};
/** One word for the state of a room. Who is in it matters more than whether it is clean. */
$state = static fn(array $room): string => $room['guest'] ? 'in' : ($room['closed'] !== null ? 'shut' : (!$room['clean'] ? 'dirty' : ($room['arrival'] ? 'arrive' : 'free')));
$is = ['free' => static fn(array $room): bool => $state($room) === 'free', 'arriving' => static fn(array $room): bool => $room['arrival'] !== null,
    'leaving' => static fn(array $room): bool => $room['guest'] && $room['guest']['leave'] <= $today, 'dirty' => static fn(array $room): bool => !$room['clean'] && !$room['guest']];
$all = $data['rooms'];
$shown = $data['show'] === '' ? $all : array_filter($all, $is[$data['show']]);
$full = count(array_filter($all, static fn(array $room): bool => $room['guest'] !== null));
$floors = [];
foreach ($shown as $room) {
    $floors[$room['floor']][] = $room;
}
?>
<div class="split"><p><?= e((new DateTimeImmutable($today))->format('l j F Y')) ?>. <?= $full ?> of <?= count($all) ?> rooms have guests.</p><?php if ($desk && $all): ?><a class="button gold" href="?page=book"><?= icon('plus') ?>New guest or booking</a><?php endif; ?></div>
<?php if (!$all): ?><p class="notice">No rooms are set up yet. <?php if ($may('rooms.manage')): ?><a href="?page=roomsetup">Add the rooms</a><?php else: ?>Ask your manager to add them.<?php endif; ?></p><?php else: ?>
<div class="tabs"><?php foreach (['' => 'All', 'free' => 'Free', 'arriving' => 'Arriving', 'leaving' => 'Leaving today', 'dirty' => 'To clean'] as $key => $label): ?><a class="button<?= $data['show'] === $key ? '' : ' quiet' ?>"<?= $data['show'] === $key ? ' aria-current="true"' : '' ?> href="?page=rooms<?= $key === '' ? '' : '&amp;show=' . $key ?>"><?= $label ?> <?= $key === '' ? count($all) : count(array_filter($all, $is[$key])) ?></a><?php endforeach; ?></div>
<div class="desk"><div>
  <?php if (!$shown): ?><p>No rooms here.</p><?php endif; ?>
  <?php foreach ($floors as $floor => $rooms): ?><?php if ((string)$floor !== ''): ?><h2><?= e($floor) ?></h2><?php endif; ?><div class="rooms"><?php foreach ($rooms as $room): $now = $state($room); $guest = $room['guest'];
    [$line, $more] = match ($now) {
        'in' => [$desk ? $guest['guest'] : 'Guest inside', 'Leaves ' . $soon($guest['leave']) . ($desk && $guest['leave'] <= $today && (int)$guest['owes'] > 0 ? ', not paid' : '')],
        'shut' => ['Closed', $room['closed'] . ', open again ' . (new DateTimeImmutable($room['closed_to']))->modify('+1 day')->format('j M')],
        'dirty' => ['Needs cleaning', $room['arrival'] ? 'Guest coming today' : 'No guest today'],
        'arrive' => ['Arriving ' . $soon($room['arrival']['arrive'] < $today ? $today : $room['arrival']['arrive']), $desk ? $room['arrival']['guest'] : 'Ready'],
        'free' => ['Free, clean', amount((int)$room['price'], $currency) . ' a night'],
    };
    $target = $desk ? ($guest ? '?page=stay&id=' . $guest['id'] : ($room['arrival'] ? '?page=stay&id=' . $room['arrival']['id'] : ($now === 'free' ? '?page=book&room=' . $room['id'] : ''))) : '';
    $tag = $target === '' ? 'div' : 'a'; ?>
    <<?= $tag ?> class="room <?= $now ?>"<?= $target === '' ? '' : ' href="' . e($target) . '"' ?>><span><b><?= e($room['number']) ?></b> <?= e($room['type']) ?></span><span><em><?= e($line) ?></em><small><?= e($more) ?></small></span></<?= $tag ?>><?php endforeach; ?></div><?php endforeach; ?>
</div>
<aside class="card"><h2>Next to do</h2><?php $todo = 0;
  foreach ($all as $room): $guest = $room['guest'];
    if ($desk && $guest && $guest['leave'] <= $today): $todo++; $owes = (int)$guest['owes']; ?>
    <div class="todo"><b>Room <?= e($room['number']) ?>, <?= e($guest['guest']) ?></b><small><?= $guest['leave'] < $today ? 'Should have left ' . e($soon($guest['leave'])) . '. ' : 'Leaves today. ' ?><?= $owes > 0 ? 'Owes ' . e(amount($owes, $currency)) . '.' : 'Paid in full.' ?></small><a class="button<?= $owes > 0 ? '' : ' quiet' ?>" href="?page=stay&amp;id=<?= e($guest['id']) ?>"><?= icon($owes > 0 ? 'list' : 'logout') ?><?= $owes > 0 ? 'Open bill' : 'Check out' ?></a></div><?php endif;
    if ($desk && $room['arrival']): $todo++; $stay = $room['arrival']; ?>
    <div class="todo"><b>Room <?= e($room['number']) ?>, <?= e($stay['guest']) ?></b><small><?= $stay['arrive'] < $today ? 'Was due ' . e((new DateTimeImmutable($stay['arrive']))->format('j M')) . '.' : 'Arrives today.' ?> <?= (int)$stay['paid'] ? 'Paid ' . e(amount((int)$stay['paid'], $currency)) . ' ahead.' : 'No deposit.' ?></small><a class="button quiet" href="?page=stay&amp;id=<?= e($stay['id']) ?>"><?= icon('key') ?>Check in</a></div><?php endif;
    if (!$room['clean'] && !$guest && $room['closed'] === null): $todo++; ?>
    <div class="todo"><b>Room <?= e($room['number']) ?></b><small>Needs cleaning<?= $room['arrival'] ? ' for a guest today' : '' ?>.</small><form method="post"><?php formToken('mark-room'); ?><input type="hidden" name="room_id" value="<?= e($room['id']) ?>"><input type="hidden" name="clean" value="1"><button class="quiet"><?= icon('check') ?>It is clean now</button></form></div><?php endif;
  endforeach; if (!$todo): ?><p>Nothing is waiting.</p><?php endif; ?>
  <?php $clean = array_filter($all, static fn(array $room): bool => $room['clean'] && !$room['guest'] && $room['closed'] === null); if ($clean): ?><details><summary>A room needs cleaning</summary><form method="post"><?php formToken('mark-room'); ?><input type="hidden" name="clean" value="0"><label>Room<select name="room_id"><?php foreach ($clean as $room): ?><option value="<?= e($room['id']) ?>"><?= e($room['number']) ?></option><?php endforeach; ?></select></label><button class="quiet">Add to the cleaning list</button></form></details><?php endif; ?>
</aside></div>
<?php endif; ?>
