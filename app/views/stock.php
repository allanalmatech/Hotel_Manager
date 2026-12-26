<?php
declare(strict_types=1);

$adjust = $may('stock.adjust');
$reasons = ['opening' => 'Opening stock', 'received' => 'Received', 'damaged' => 'Damaged or lost', 'count' => 'Counted', 'sale' => 'Sold', 'returned' => 'Returned to shelf', 'cost' => 'New cost price'];
?>
<p>Each outlet has its own stock. Sales take stock away automatically. <?php tip('Every change is kept in the list below with the name of the person who made it.'); ?></p>
<?php if ($data['requests']): $waiting = array_filter($data['requests'], static fn(array $row): bool => $row['status'] === 'pending'); ?>
<form method="post" class="card scroll"><?php formToken('decide-stock'); ?><h2><?= $adjust ? 'Requests for stock' : 'Your requests' ?></h2>
  <table><tbody><?php foreach ($data['requests'] as $row): ?><tr><?php if ($adjust): ?><td><?php if ($row['status'] === 'pending'): ?><input type="checkbox" name="ids[]" value="<?= e($row['id']) ?>" aria-label="Choose request <?= e($row['id']) ?>"><?php endif; ?></td><?php endif; ?>
    <td><b>Add <?= e($row['quantity']) ?> <?= e($row['item']) ?></b><small><?= e($row['outlet']) ?>, <?= e(hotelTime($row['requested_at'], $property['timezone'])) ?></small></td><td><?= e($row['requester']) ?>: “<?= e($row['reason']) ?>”</td>
    <td><?= $row['status'] === 'pending' ? badge('wait', 'Waiting') : badge($row['status'] === 'approved' ? 'good' : 'bad', $row['status'] === 'approved' ? 'Added' : 'Turned down') ?><small><?= e($row['reviewer'] ?? '') ?></small></td></tr><?php endforeach; ?></tbody></table>
  <?php if ($adjust && $waiting): ?><div class="tabs"><button name="decision" value="approved">Add ticked to stock</button><button class="quiet" name="decision" value="rejected">Turn down ticked</button></div><?php endif; ?></form>
<?php endif; ?>
<section class="card scroll" role="region" aria-label="Stock on hand" tabindex="0"><h2>Stock on hand</h2>
  <?php if (!$data['stock']): ?><p>No products count stock yet. Turn on “Count stock” for a product first.</p><?php else: ?>
  <table><thead><tr><th>Item</th><th>Outlet</th><th class="number">Left</th><th></th></tr></thead><tbody>
  <?php foreach ($data['stock'] as $row): ?><tr><td><b><?= e($row['name']) ?></b></td><td><?= e($row['outlet']) ?></td><td class="number"><?= (int)$row['quantity'] === 0 ? badge('bad', 'Finished') : '<b>' . e($row['quantity']) . '</b>' ?></td>
    <td><?php if (!$adjust): ?><details><summary>Ask for more</summary><form method="post"><?php formToken('request-stock'); ?><input type="hidden" name="item_id" value="<?= e($row['item_id']) ?>"><input type="hidden" name="outlet_id" value="<?= e($row['outlet_id']) ?>">
      <label>How many to add?<input name="quantity" type="number" min="1" max="999999" required inputmode="numeric"></label><label>Why?<input name="note" maxlength="200" required></label><button>Send request</button></form></details>
    <?php else: ?><details><summary>Change</summary><form method="post"><?php formToken('adjust-stock'); ?><input type="hidden" name="item_id" value="<?= e($row['item_id']) ?>"><input type="hidden" name="outlet_id" value="<?= e($row['outlet_id']) ?>">
      <label>What happened?<select name="reason"><option value="received">New stock received</option><option value="damaged">Damaged or lost</option><option value="count">I counted what is there</option></select></label>
      <label>Quantity<input name="quantity" type="number" min="0" max="999999" required inputmode="numeric"></label>
      <label>Note <span>(needed for damage and counts)</span><input name="note" maxlength="200"></label><button>Save</button></form></details><?php endif; ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?></section>
<?php if ($adjust): ?><section class="card scroll" role="region" aria-label="Stock history" tabindex="0"><h2>Latest changes</h2>
  <?php if (!$data['movements']): ?><p>No changes yet.</p><?php else: ?><table><thead><tr><th>When</th><th>Item</th><th>What</th><th class="number">Change</th><th class="number">Left</th><th>Who</th></tr></thead><tbody>
  <?php foreach ($data['movements'] as $row): ?><tr><td><?= e(hotelTime($row['created_at'], $property['timezone'])) ?></td><td><?= e($row['item']) ?><small><?= e($row['outlet']) ?></small></td><td><?= e($reasons[$row['reason']] ?? $row['reason']) ?><small><?= e($row['note']) ?></small></td>
    <td class="number"><?= (int)$row['delta'] > 0 ? '+' : '' ?><?= e($row['delta']) ?></td><td class="number"><?= e($row['balance_after']) ?></td><td><?= e($row['actor']) ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section><?php endif; ?>
