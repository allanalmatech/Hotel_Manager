<?php
declare(strict_types=1);

use Hms\Money;
use Hms\Pos;

$currency = $data['currency'];
$due = (int)$data['balance'];
$pending = $data['pending'];
$bill = $data['booking_id'] !== null;
$open = $data['status'] === 'submitted' && !$pending;
$when = static fn(string $utc): string => hotelTime($utc, $property['timezone']);
$methods = static function (): void { ?>
  <fieldset class="radios"><legend>How</legend><?php foreach (Pos::METHODS as $code => $label): ?><label><input type="radio" name="method" value="<?= e($code) ?>" required<?= $code === 'cash' ? ' checked' : '' ?>><?= e($label) ?></label><?php endforeach; ?></fieldset>
<?php };
?>
<main id="main" class="page" tabindex="-1">
  <a class="button quiet back" href="?page=orders"><?= icon('back') ?>All orders</a>
  <?php if ($flash !== ''): ?><p class="notice" role="status"><?= e($flash) ?></p><?php endif; ?>
  <h1>Order <?= e($data['number']) ?> <?= $data['status'] === 'cancelled' ? badge('bad', 'Cancelled') : ($pending ? badge('wait', 'Cancel asked') : ($bill ? badge('good', 'On the room bill') : ($due < 0 ? badge('bad', 'Refund due') : ($due === 0 ? badge('good', 'Paid') : badge('wait', (int)$data['paid'] > 0 ? 'Part paid' : 'Not paid'))))) ?></h1>
  <p><?= e($data['destination'] ?: 'Walk-in guest') ?>. Taken by <?= e($data['staff']) ?> at <?= e($data['outlet']) ?>, <?= e($when($data['created_at'])) ?>.</p>
  <div class="columns"><div>
    <section class="card"><h2>What was ordered</h2><table><tbody>
      <?php foreach ($data['lines'] as $line): $left = (int)$line['quantity'] - (int)$line['cancelled_quantity']; ?>
      <tr><td><b><?= e($line['quantity']) ?> <?= e($line['name']) ?></b><small><?= e(amount((int)$line['unit_price'], $currency)) ?> <?= $line['unit'] === 'each' ? 'each' : 'per ' . e($line['unit']) ?></small><?php if ($left < (int)$line['quantity']): ?><small><?= badge('bad', $line['cancelled_quantity'] . ' cancelled') ?></small><?php endif; ?></td>
        <td class="number"><?= e(amount((int)$line['unit_price'] * $left, $currency)) ?></td></tr>
      <?php endforeach; ?>
      <tr><td><b>Total</b></td><td class="number"><b><?= e(Money::format((int)$data['total'] - (int)$data['cancelled_total'], $currency)) ?></b></td></tr>
      <?php foreach ($data['payments'] as $payment): ?><tr><td><?= e(Pos::METHODS[$payment['method']]) ?><small><?= e($when($payment['created_at'])) ?>, <?= e($payment['staff']) ?><?= $payment['reference'] !== '' ? ', ref ' . e($payment['reference']) : '' ?></small>
        <?php if ($may('payments.collect')): ?><a href="?page=receipt&amp;id=<?= e($payment['receipt_id']) ?>">Receipt <?= e(sprintf('R%06d', $payment['receipt_number'])) ?></a><?php endif; ?></td><td class="number"><?= e(amount(-(int)$payment['amount'], $currency)) ?></td></tr><?php endforeach; ?>
      <?php foreach ($data['refunds'] as $refund): ?><tr><td>Refund, <?= e(strtolower(Pos::METHODS[$refund['method']])) ?><small><?= e($when($refund['created_at'])) ?>, <?= e($refund['staff']) ?><?= $refund['reference'] !== '' ? ', ref ' . e($refund['reference']) : '' ?></small></td><td class="number"><?= e(amount((int)$refund['amount'], $currency)) ?></td></tr><?php endforeach; ?>
      <?php if ($due !== 0 && !$bill): ?><tr><td><b><?= $due > 0 ? 'Still to pay' : 'Refund due to the guest' ?></b></td><td class="number"><b><?= e(Money::format(abs($due), $currency)) ?></b></td></tr><?php endif; ?>
    </tbody></table></section>
    <?php foreach ($data['requests'] as $request): if ($request['status'] === 'pending') { continue; } ?>
    <section class="card"><h2>Cancellation <?= $request['status'] === 'approved' ? badge('bad', 'Agreed') : badge('good', 'Order kept') ?></h2>
      <p><?= e(implode(', ', array_map(static fn(array $line): string => $line['quantity'] . ' ' . $line['name'], $request['lines']))) ?>. Asked by <?= e($request['requester']) ?>: “<?= e($request['reason']) ?>”</p>
      <p>Decided by <?= e($request['reviewer']) ?>, <?= e($when($request['decided_at'])) ?><?= $request['decision_note'] !== '' ? ': “' . e($request['decision_note']) . '”' : '.' ?></p></section>
    <?php endforeach; ?>
  </div><div>
    <?php if ($pending): $own = (int)$pending['requested_by'] === (int)$user['id']; ?>
    <section class="card"><h2>Cancellation waiting for a decision <?php tip('Approving removes these items from what the guest owes. The original order stays on record.'); ?></h2>
      <p>Asked by <?= e($pending['requester']) ?>, <?= e($when($pending['requested_at'])) ?>: “<?= e($pending['reason']) ?>”</p>
      <?php if ($may('orders.cancel.approve') && (!$own || $user['protected_role'])): ?>
      <form method="post"><?php formToken('decide-cancel'); ?><input type="hidden" name="order_id" value="<?= e($data['id']) ?>"><input type="hidden" name="request_id" value="<?= e($pending['id']) ?>">
        <?php foreach ($pending['lines'] as $line): ?><p><b><?= e($line['quantity']) ?> <?= e($line['name']) ?></b></p>
        <?php if ($line['track_stock']): ?><label>How many went back on the shelf unused?<input type="number" name="returned[<?= e($line['order_line_id']) ?>]" min="0" max="<?= e($line['quantity']) ?>" value="0" inputmode="numeric"></label><?php endif; endforeach; ?>
        <label>Note <span>(needed if you keep the order)</span><input name="decision_note" maxlength="200"></label>
        <div class="split"><button class="quiet lg" name="decision" value="rejected">Keep the order</button><button class="bad lg" name="decision" value="approved">Agree to cancel</button></div>
      </form>
      <?php else: ?><ul><?php foreach ($pending['lines'] as $line): ?><li><?= e($line['quantity']) ?> <?= e($line['name']) ?></li><?php endforeach; ?></ul><p class="notice wait"><?= icon('clock') ?><span>Nothing is removed until a person who can approve cancellations agrees.</span></p><?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($data['visit'] && $may('sessions.manage')): ?><p><a class="button quiet" href="?page=visit&amp;id=<?= e($data['visit']) ?>"><?= icon('clock') ?>Open the visit</a></p><?php endif; ?>
    <?php if ($bill && $may($pages['stay'][1])): ?><p><a class="button quiet" href="?page=stay&amp;id=<?= e($data['booking_id']) ?>"><?= icon('bed') ?>Open the room bill</a></p><?php endif; ?>
    <?php if (!$bill && $open && $due > 0 && $may('payments.collect')): ?>
    <section class="card"><h2>Take payment</h2>
      <?php if (!$data['shift']): ?><p><a class="button" href="?page=till">Open your till first</a></p><?php else: ?>
      <form method="post"><?php formToken('pay-order'); ?><input type="hidden" name="order_id" value="<?= e($data['id']) ?>"><input type="hidden" name="request_key" value="<?= newKey() ?>">
        <?php $methods(); ?>
        <label>Amount to pay now <?php tip('To split a bill, enter part of it here. The rest stays on the order.'); ?><input name="amount" inputmode="decimal" required value="<?= e(Money::plain($due, $currency)) ?>"></label>
        <label>Cash the guest gave you <span>(cash only, to work out change)</span><input name="tendered" inputmode="decimal"></label>
        <label>Reference <span>(optional)</span><input name="reference" maxlength="60"></label>
        <button class="gold xl"><?= icon('print') ?>Confirm and print receipt</button>
      </form><?php endif; ?>
    </section>
    <?php endif; ?>
    <?php if ($bill): ?>
    <?php elseif (!$pending && $due < 0 && $may('refunds.execute')): ?>
    <section class="card"><h2>Pay the refund</h2><p>Record this only after the money has gone back to the guest.</p>
      <form method="post"><?php formToken('refund-order'); ?><input type="hidden" name="order_id" value="<?= e($data['id']) ?>"><input type="hidden" name="request_key" value="<?= newKey() ?>">
        <?php $methods(); ?>
        <label>Amount<input name="amount" inputmode="decimal" required value="<?= e(Money::plain(-$due, $currency)) ?>"></label>
        <label>Reference <span>(optional)</span><input name="reference" maxlength="60"></label>
        <button class="lg">Refund paid</button>
      </form></section>
    <?php elseif (!$pending && $due < 0): ?><p class="notice wait"><?= icon('clock') ?><span>A refund is due. A person who can pay refunds must record it.</span></p><?php endif; ?>
    <?php if ($open && $may('orders.cancel.request')): ?>
    <details class="card"><summary class="danger">Ask to cancel</summary>
      <p>Someone with permission decides. Nothing is removed until they agree.</p>
      <form method="post"><?php formToken('request-cancel'); ?><input type="hidden" name="order_id" value="<?= e($data['id']) ?>">
        <fieldset class="picks"><legend>1. What should be cancelled?</legend>
        <?php foreach ($data['lines'] as $line): $left = (int)$line['quantity'] - (int)$line['cancelled_quantity']; if ($left === 0) { continue; } ?>
          <?php if ($left === 1): ?><label><input type="checkbox" name="lines[<?= e($line['id']) ?>]" value="1"><?= e($line['name']) ?></label>
          <?php else: ?><label class="many"><?= e($line['name']) ?><select name="lines[<?= e($line['id']) ?>]"><?php for ($n = 0; $n <= $left; $n++): ?><option value="<?= $n ?>"><?= $n === 0 ? 'None' : $n . ' of ' . $left ?></option><?php endfor; ?></select></label><?php endif; ?>
        <?php endforeach; ?></fieldset>
        <fieldset class="picks"><legend>2. Why?</legend>
        <?php foreach (Pos::REASONS as $code => $label): ?><label><input type="radio" name="reason_choice" value="<?= e($code) ?>" required><?= e($label) ?></label><?php endforeach; ?>
          <label><input type="radio" name="reason_choice" value="other">Another reason</label></fieldset>
        <label>Another reason <span>(only if you chose it above)</span><input name="reason" maxlength="200"></label>
        <button class="bad lg"><?= icon('send') ?>Send for a decision</button>
      </form></details>
    <?php endif; ?>
  </div></div>
</main>
