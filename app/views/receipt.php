<?php
declare(strict_types=1);

use Hms\Money;

$slip = $data['snapshot'];
$currency = $slip['currency'];
$change = $slip['tendered'] - $slip['amount'];
$copy = $data['print'] !== 'original';
$bill = $data['booking_id'] !== null;
$source = $bill ? '?page=stay&amp;id=' . e($data['booking_id']) : '?page=order&amp;id=' . e($data['order_id']);
$show = static fn(int $minor): string => e(amount($minor, $currency));
?>
<div class="paid" data-print="<?= e($data['print']) ?>">
  <main id="main" tabindex="-1">
    <h1><span class="done"><?= icon('check') ?></span>Paid: <?= e(strtolower($slip['method'])) ?></h1>
    <?php if ($change > 0): ?><p class="give">Give the guest this change<strong><small><?= e($currency) ?></small> <?= $show($change) ?></strong></p>
    <p>You received <?= $show($slip['tendered']) ?> for <?= $show($slip['amount']) ?>.</p>
    <?php else: ?><p class="give">Received<strong><small><?= e($currency) ?></small> <?= $show($slip['amount']) ?></strong></p><?php endif; ?>
    <?php if ($slip['balance'] > 0): ?><p class="notice wait"><?= icon('warning') ?><span><b><?= e(Money::format($slip['balance'], $currency)) ?> was still to pay</b> after this payment. <a href="<?= $source ?>"><?= $bill ? 'Open the bill' : 'Open the order' ?></a></span></p><?php endif; ?>
    <div class="split"><?php if ($may('orders.create')): ?><a class="button gold xl" href="?page=pos"><?= icon('plus') ?>New order</a><?php endif; ?>
      <form method="post"><?php formToken('print-receipt'); ?><input type="hidden" name="receipt_id" value="<?= e($data['id']) ?>"><button class="quiet xl"><?= icon('print') ?>Print again</button></form></div>
    <p><a href="<?= $source ?>"><?= $bill ? 'Back to the bill' : 'See order ' . e($slip['order']) ?></a> <?php tip('Printing again never makes a second sale. The paper is marked as a copy.'); ?></p>
  </main>
  <aside><article class="slip<?= $copy ? ' copy' : '' ?>" aria-label="Receipt">
    <h2><?= e($slip['business']) ?></h2><?php if ($slip['contact'] !== ''): ?><p class="centre"><?= e($slip['contact']) ?></p><?php endif; ?>
    <?php if ($copy): ?><p class="centre mark-copy">COPY</p><?php endif; ?>
    <?php if ($data['cancelled_total'] > 0): ?><p class="centre mark-copy">ORDER CHANGED: SOME ITEMS CANCELLED</p><?php endif; ?>
    <dl><dt>Receipt</dt><dd><?= e(sprintf('R%06d', $data['number'])) ?></dd><dt><?= $bill ? 'Booking' : 'Order' ?></dt><dd><?= e($bill ? $slip['booking'] : $slip['order']) ?></dd><dt>Date</dt><dd><?= e($slip['issued']) ?></dd><dt>Place</dt><dd><?= e($slip['outlet']) ?></dd><dt>Served by</dt><dd><?= e($slip['cashier']) ?></dd><dt>For</dt><dd><?= e($slip['destination'] ?: 'Walk-in guest') ?></dd></dl>
    <dl><?php foreach ($slip['lines'] as $line): ?><dt><?= e($line['quantity']) ?> <?= e($line['name']) ?><?= $line['quantity'] > 1 ? ' at ' . $show($line['price']) : '' ?><?php if (!empty($line['sku'])): ?><small><?= e($line['sku']) ?></small><?php endif; ?></dt><dd><?= $show($line['price'] * $line['quantity']) ?></dd><?php endforeach; ?></dl>
    <dl><dt class="sum">Total <?= e($currency) ?></dt><dd class="sum"><?= $show($slip['total']) ?></dd>
      <?php if ($slip['paid_before'] > 0): ?><dt>Paid earlier</dt><dd><?= $show($slip['paid_before']) ?></dd><?php endif; ?>
      <dt><?= e($slip['method']) ?></dt><dd><?= $show($slip['tendered']) ?></dd>
      <?php if ($slip['reference'] !== ''): ?><dt>Reference</dt><dd><?= e($slip['reference']) ?></dd><?php endif; ?>
      <?php if ($change > 0): ?><dt>Change</dt><dd><?= $show($change) ?></dd><?php endif; ?>
      <?php if ($slip['balance'] > 0): ?><dt>Still to pay</dt><dd><?= $show($slip['balance']) ?></dd><?php elseif ($slip['balance'] < 0): ?><dt>Paid ahead</dt><dd><?= $show(-$slip['balance']) ?></dd><?php endif; ?></dl>
    <?php if (isset($slip['visit'])): ?><dl><?php if ($slip['visit']['tag'] !== ''): ?><dt>Locker or tag</dt><dd><?= e($slip['visit']['tag']) ?></dd><?php endif; ?><?php if ($slip['visit']['kept'] !== ''): ?><dt>We keep for you</dt><dd><?= e($slip['visit']['kept']) ?></dd><?php endif; ?></dl><?php if ($slip['visit']['kept'] !== ''): ?><p class="centre">Show this paper to get your things back.</p><?php endif; ?><?php endif; ?>
    <?= barcode(sprintf('R%06d', $data['number'])) ?>
    <p class="centre">Thank you. Please come again.</p>
  </article></aside>
</div>
