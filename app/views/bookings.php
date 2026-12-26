<?php
declare(strict_types=1);

$from = new DateTimeImmutable($data['from']);
$days = [];
for ($day = $from; $day->format('Y-m-d') <= $data['to']; $day = $day->modify('+1 day')) {
    $days[] = $day;
}
$word = ['held' => ['wait', 'Held'], 'booked' => ['good', 'Booked'], 'in' => ['good', 'Here now'], 'out' => ['wait', 'Left'], 'cancelled' => ['bad', 'Cancelled']];
?>
<div class="split"><p>Tap an empty square to book that room from that night. <?php tip('A dashed box is only held, and goes back on sale by itself when its time runs out. Taking a deposit makes it a firm booking.'); ?></p><a class="button gold" href="?page=book"><?= icon('plus') ?>New booking</a></div>
<form method="get" class="find"><input type="hidden" name="page" value="bookings"><?= icon('search') ?><label class="hidden" for="find-guest">Find a guest</label><input id="find-guest" name="find" type="search" maxlength="60" value="<?= e($data['find']) ?>" placeholder="Find a guest by name, phone or booking number, then press Enter"></form>
<?php if ($data['find'] !== ''): ?><section class="card scroll"><h2>Found</h2><?php if (!$data['found']): ?><p>No booking matches “<?= e($data['find']) ?>”.</p><?php else: ?><table><tbody><?php foreach ($data['found'] as $row): ?>
  <tr><td><a href="?page=stay&amp;id=<?= e($row['id']) ?>"><b><?= e($row['guest']) ?></b></a><small>Booking <?= e($row['number']) ?><?= $row['phone'] === '' ? '' : ', ' . e($row['phone']) ?></small></td><td>Room <?= e($row['room']) ?></td><td><?= e((new DateTimeImmutable($row['arrive']))->format('j M')) ?> to <?= e((new DateTimeImmutable($row['leave']))->format('j M Y')) ?></td><td><?= badge(...$word[$row['status']]) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section><?php endif; ?>
<div class="tabs"><a class="button quiet" href="?page=bookings&amp;from=<?= e($from->modify('-14 days')->format('Y-m-d')) ?>"><?= icon('back') ?>Earlier</a><a class="button" href="?page=bookings">Today</a><a class="button quiet" href="?page=bookings&amp;from=<?= e($from->modify('+14 days')->format('Y-m-d')) ?>">Later</a></div>
<?php if (!$data['rooms']): ?><p class="notice">No rooms are set up yet.</p><?php else: ?>
<section class="card scroll" role="region" aria-label="Bookings by room and night" tabindex="0"><table class="nights"><thead><tr><th>Room</th><?php foreach ($days as $day): $now = $day->format('Y-m-d') === $data['today']; ?><th<?= $now ? ' class="now"' : '' ?>><?= $now ? 'Today' : $day->format('D') ?><br><b><?= $day->format($day->format('j') === '1' || $day == $from ? 'j M' : 'j') ?></b></th><?php endforeach; ?></tr></thead><tbody>
<?php foreach ($data['rooms'] as $room): $nights = $data['nights'][(int)$room['id']] ?? []; ?><tr><th scope="row"><?= e($room['number']) ?><small><?= e($room['type']) ?></small></th>
  <?php for ($i = 0; $i < count($days); $i += $span): $date = $days[$i]->format('Y-m-d'); $night = $nights[$date] ?? null; $span = 1;
    if ($night) {
        while (isset($days[$i + $span]) && ($next = $nights[$days[$i + $span]->format('Y-m-d')] ?? null) && $next['booking_id'] === $night['booking_id'] && $next['closure_id'] === $night['closure_id']) { $span++; }
    } ?>
    <td colspan="<?= $span ?>"><?php if ($night && $night['booking_id']): ?><a class="<?= e($night['status']) ?>" href="?page=stay&amp;id=<?= e($night['booking_id']) ?>" title="<?= e($night['label']) ?>"><?= e($night['label']) ?></a>
    <?php elseif ($night): ?><a class="shut" title="<?= e($night['label']) ?>"><?= e($night['label']) ?></a><?php elseif ($date >= $data['today']): ?><a class="empty" href="?page=book&amp;room=<?= e($room['id']) ?>&amp;arrive=<?= $date ?>" aria-label="Book room <?= e($room['number']) ?> from <?= $days[$i]->format('j F') ?>">+</a><?php endif; ?></td><?php endfor; ?></tr><?php endforeach; ?>
</tbody></table></section><?php endif; ?>
