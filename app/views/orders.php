<?php
declare(strict_types=1);

$currency = $property['currency'];
$tabs = ['today' => 'Today', 'unpaid' => 'Not paid', 'cancel' => 'Cancel asked', 'refund' => 'Refund due', 'find' => 'Find'];
?>
<main id="main" class="page" tabindex="-1">
  <div class="split"><h1>Orders <?php tip('Cancelled orders stay in this list. Nothing is ever erased.'); ?></h1>
    <div class="tabs"><?php foreach ($tabs as $key => $label): ?><a class="button <?= $data['view'] === $key ? '' : 'quiet' ?>" href="?page=orders&amp;show=<?= $key ?>"<?= $data['view'] === $key ? ' aria-current="true"' : '' ?>><?= e($label) ?></a><?php endforeach; ?></div></div>
  <?php if ($flash !== ''): ?><p class="notice" role="status"><?= e($flash) ?></p><?php endif; ?>
  <?php if ($data['view'] === 'find'): $find = $data['find']; ?>
  <form method="get" class="card finder"><input type="hidden" name="page" value="orders"><input type="hidden" name="show" value="find">
    <label>Order or receipt number<input name="number" maxlength="10" value="<?= e($find['number']) ?>" placeholder="214 or R000182" autofocus></label>
    <label>From<input type="date" name="from" value="<?= e($find['from']) ?>"></label><label>To<input type="date" name="to" value="<?= e($find['to']) ?>"></label>
    <label>Paid by<select name="method"><option value="">Any</option><?php foreach (\Hms\Pos::METHODS as $code => $label): ?><option value="<?= e($code) ?>"<?= $find['method'] === $code ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></label>
    <button><?= icon('search') ?>Find</button></form>
  <p><b><?= e($data['sum']['n']) ?></b> orders worth <b><?= e(\Hms\Money::format((int)$data['sum']['value'], $currency)) ?></b> after cancellations.</p>
  <?php endif; ?>
  <section class="card scroll" role="region" aria-label="Orders" tabindex="0">
    <?php if (!$data['orders']): ?><p>No orders here.</p><?php else: ?>
    <table><thead><tr><th>Order</th><th>For</th><th>What</th><th>Payment</th><th class="number"><?= e($currency) ?></th><th></th></tr></thead><tbody>
    <?php foreach ($data['orders'] as $order): $due = (int)$order['balance']; $net = (int)$order['total'] - (int)$order['cancelled_total']; ?>
      <tr><td><b><?= e($order['number']) ?></b><small><?= e(hotelTime($order['created_at'], $property['timezone'], $data['view'] === 'today' ? 'H:i' : 'j M, H:i')) ?></small></td>
        <td><?= e($order['destination'] ?: 'Walk-in guest') ?><small><?= e($order['outlet']) ?>, <?= e($order['staff']) ?></small></td>
        <td><?= e(mb_strimwidth((string)$order['summary'], 0, 70, '…')) ?></td>
        <td><?= $order['pending'] ? badge('wait', 'Cancel asked') : ($due < 0 ? badge('bad', 'Refund due') : ($order['status'] === 'cancelled' ? badge('bad', 'Cancelled') : ($due === 0 ? badge('good', 'Paid') : badge('wait', (int)$order['paid'] > 0 ? 'Part paid' : 'Not paid')))) ?></td>
        <td class="number"><?php if ($net !== (int)$order['total']): ?><s><?= e(amount((int)$order['total'], $order['currency'])) ?></s> <?php endif; ?><b><?= e(amount($net, $order['currency'])) ?></b></td>
        <td class="number"><a class="button <?= $due > 0 && !$order['pending'] && $may('payments.collect') ? 'gold' : 'quiet' ?>" href="?page=order&amp;id=<?= e($order['id']) ?>"><?= $order['pending'] && $may('orders.cancel.approve') ? 'Decide' : ($due > 0 && !$order['pending'] && $may('payments.collect') ? 'Take payment' : 'Open') ?></a></td></tr>
    <?php endforeach; ?></tbody></table><?php endif; ?>
  </section>
  <?php if ($data['view'] === 'find'): $sheet = $data['find']['sheet']; $link = static fn(int $to): string => '?' . http_build_query(['page' => 'orders', 'show' => 'find', 'sheet' => $to] + $data['find']); ?>
  <div class="tabs"><?php if ($sheet > 1): ?><a class="button quiet" href="<?= e($link($sheet - 1)) ?>">Newer</a><?php endif; ?><?php if ($sheet * 100 < (int)$data['sum']['n']): ?><a class="button quiet" href="<?= e($link($sheet + 1)) ?>">Older</a><?php endif; ?></div>
  <?php elseif (count($data['orders']) === 100): ?><p>Showing the latest 100. Use Find for older orders.</p><?php endif; ?>
</main>
