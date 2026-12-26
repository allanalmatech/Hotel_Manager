<?php
declare(strict_types=1);

use Hms\Money;
use Hms\Pos;

$currency = $property['currency'];
$when = static fn(?string $utc): string => $utc === null ? '' : hotelTime($utc, $property['timezone']);
$own = (int)$data['created_by'] === (int)$user['id'];
$mayDecide = $may('expenses.approve') && (!$own || !empty($user['protected_role']));
$hidden = static function (string $action) use ($data): void { formToken($action); ?><input type="hidden" name="expense_id" value="<?= e($data['id']) ?>"><?php };
$status = ['asked' => ['wait', 'Waiting for approval'], 'approved' => ['wait', 'Agreed, not paid'], 'paid' => ['good', 'Paid'], 'refused' => ['bad', 'Refused'], 'corrected' => ['bad', 'Corrected']][$data['status']];
?>
<p><a class="button quiet" href="?page=expenses"><?= icon('back') ?>All expenses</a></p>
<div class="columns">
  <section class="card"><h2><?= e($data['detail']) ?></h2><p><?= badge(...$status) ?></p>
    <dl><dt>Amount</dt><dd><b><?= e(Money::format((int)$data['amount'], $currency)) ?></b></dd><dt>Number</dt><dd>Expense <?= e($data['number']) ?></dd><dt>Date</dt><dd><?= e((new DateTimeImmutable($data['expense_date']))->format('j F Y')) ?></dd><dt>Kind</dt><dd><?= e($data['category']) ?></dd>
      <dt>For</dt><dd><?= e($data['department'] ?? 'Whole hotel') ?></dd><?php if ($data['supplier'] !== ''): ?><dt>Paid to</dt><dd><?= e($data['supplier']) ?></dd><?php endif; ?><?php if ($data['document'] !== ''): ?><dt>Receipt number</dt><dd><?= e($data['document']) ?></dd><?php endif; ?></dl>
    <h3>What happened</h3>
    <ul><li>Recorded by <?= e($data['staff']) ?>, <?= e($when($data['created_at'])) ?></li>
      <?php if ($data['decided_by'] !== null): ?><li><?= $data['status'] === 'refused' ? 'Refused' : 'Agreed' ?> by <?= e($data['reviewer']) ?>, <?= e($when($data['decided_at'])) ?><?= $data['decision_note'] === '' ? '' : ': ' . e($data['decision_note']) ?></li><?php endif; ?>
      <?php if ($data['paid_by'] !== null): ?><li>Paid by <?= e($data['payer']) ?>, <?= e($when($data['paid_at'])) ?>: <?= e($data['shift_id'] === null ? Pos::METHODS[$data['method']] : 'Cash from their till') ?><?= $data['reference'] === '' ? '' : ', ' . e($data['reference']) ?></li><?php endif; ?>
      <?php if ($data['corrected_by'] !== null): ?><li>Corrected by <?= e($data['corrector']) ?>, <?= e($when($data['corrected_at'])) ?>: <?= e($data['correction_note']) ?></li><?php endif; ?></ul>
    <?php if ($data['paper']): ?><p><a class="button quiet" href="?page=paper&amp;id=<?= e($data['id']) ?>"><?= icon('download') ?>Receipt or invoice</a></p><?php endif; ?>
  </section>
  <div>
  <?php if ($data['reasons']): ?><section class="card"><h2>Worth checking</h2><ul><?php foreach ($data['reasons'] as $reason): ?><li><?= e($reason) ?></li><?php endforeach; ?></ul>
    <?php if ($mayDecide): ?><form method="post"><?php $hidden('check-expense'); ?><label>Note <span>(optional)</span><input name="check_note" maxlength="200"></label><button class="quiet"><?= icon('check') ?>It is right</button></form><?php endif; ?></section><?php endif; ?>
  <?php if ($data['status'] === 'asked'): ?><section class="card"><h2>Approval</h2><?php if ($mayDecide): ?><form method="post"><?php $hidden('decide-expense'); ?>
    <label>Note <span>(needed if you refuse)</span><input name="decision_note" maxlength="200"></label><div class="split"><button class="quiet lg" name="decision" value="refused">Refuse</button><button class="lg" name="decision" value="approved"><?= icon('check') ?>Agree</button></div></form>
    <?php else: ?><p><?= $own ? 'Someone else decides on what you recorded. Do not pay it before they agree.' : 'This is waiting for someone who approves expenses.' ?></p><?php endif; ?></section><?php endif; ?>
  <?php if ($data['status'] === 'approved' && $may('expenses.record')): ?><section class="card"><h2>Pay it</h2><form method="post"><?php $hidden('pay-expense'); ?>
    <label>How is it paid?<select name="method" required><option value="">Choose</option><?php if ($data['shift']): ?><option value="till">Cash from my till</option><?php endif; ?><?php foreach (Pos::METHODS as $code => $label): ?><option value="<?= e($code) ?>"><?= e($code === 'cash' ? 'Cash from the safe' : $label) ?></option><?php endforeach; ?></select></label>
    <label>Reference <span>(optional)</span><input name="reference" maxlength="60"></label><button class="lg"><?= icon('check') ?>It is paid</button></form><p>This records the payment. It does not send any money.</p></section><?php endif; ?>
  <?php if (!$data['paper'] && $may('expenses.record')): ?><section class="card"><h2>Add the receipt</h2><form method="post" enctype="multipart/form-data"><?php $hidden('attach-paper'); ?><label>Photo or PDF<input type="file" name="paper" required accept="image/jpeg,image/png,image/webp,application/pdf"></label><button class="quiet"><?= icon('camera') ?>Add receipt</button></form></section><?php endif; ?>
  <?php if ($mayDecide && in_array($data['status'], ['approved', 'paid'], true)): ?><details class="card"><summary class="danger">It is a mistake</summary><p>The expense stays in the records, marked as corrected, and a second entry takes it out of the books. Then record the right one.</p>
    <form method="post"><?php $hidden('correct-expense'); ?><label>What is wrong?<input name="correction_note" maxlength="200" required></label><button class="bad">Correct it</button></form></details><?php endif; ?>
  </div>
</div>
