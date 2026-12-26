<?php
declare(strict_types=1);

use Hms\Books;
use Hms\Money;

$currency = $property['currency'];
$places = [Books::CASH => 'Cash', Books::MOBILE => 'Mobile money', Books::CARD => 'Card payments', Books::BANK => 'Bank', Books::OWNER => 'Owner, or money from before'];
$typed = static fn(string $key, string $default = ''): string => $GLOBALS['errorMessage'] !== '' && is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;
$state = ['asked' => ['wait', 'Waiting'], 'done' => ['good', 'Done'], 'refused' => ['bad', 'Refused'], 'corrected' => ['bad', 'Corrected']];
$owner = !empty($user['protected_role']);
$whole = $user['department_id'] === null && $user['outlet_id'] === null;
?>
<p>Record money you take to the bank, or move between cash, mobile money and the bank. It is not income or an expense. <?php tip('Close your till first, so its count is right. To enter what the hotel had when it started using this system, move it from the owner to cash or the bank.'); ?></p>
<?php if ($data['money']): ?><div class="stats"><?php foreach ($data['money'] as $name => $balance): ?><div class="card"><small><?= e($name) ?></small><b><?= e(amount($balance, $currency)) ?></b><?php if ($balance < 0): ?><small>Below zero: record what the hotel started with.</small><?php endif; ?></div><?php endforeach; ?></div><?php endif; ?>
<?php if ($may('money.move')): ?><details class="card"<?= $errorMessage !== '' || !$data['moves'] ? ' open' : '' ?>><summary><?= icon('plus') ?>Record a money move</summary><form method="post"><?php formToken('record-move'); ?><input type="hidden" name="request_key" value="<?= e(newKey()) ?>">
  <div class="pair"><?php foreach (['from' => ['Taken from', Books::CASH], 'to' => ['Put into', Books::BANK]] as $end => [$label, $usual]): ?><label><?= $label ?><select name="<?= $end ?>"><?php foreach ($places as $code => $name): ?><option value="<?= e($code) ?>"<?= $typed($end, (string)$usual) === (string)$code ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select></label><?php endforeach; ?>
    <label>Amount in <?= e($currency) ?><input name="amount" inputmode="decimal" required autocomplete="off" value="<?= e($typed('amount')) ?>"></label><label>Date<input type="date" name="move_date" required max="<?= e($data['today']) ?>" value="<?= e($typed('move_date', $data['today'])) ?>"></label>
    <label>Deposit slip or reference <span>(optional)</span><input name="reference" maxlength="60" value="<?= e($typed('reference')) ?>"></label><label>Note <span>(optional)</span><input name="note" maxlength="200" value="<?= e($typed('note')) ?>"></label></div>
  <button class="lg"><?= icon('check') ?>Save</button></form></details><?php endif; ?>
<section class="card scroll" role="region" aria-label="Money moves" tabindex="0"><h2>Money moves</h2><?php if (!$data['moves']): ?><p>None yet.</p><?php else: ?>
  <table><thead><tr><th>Date</th><th>From and to</th><th>Who</th><th class="number"><?= e($currency) ?></th><th></th><th></th></tr></thead><tbody>
  <?php foreach ($data['moves'] as $row): $decide = $whole && $may('expenses.approve') && ($owner || (int)$row['created_by'] !== (int)$user['id']); ?><tr><td><?= e((new DateTimeImmutable($row['move_date']))->format('j M')) ?></td><td><b><?= e($row['source']) ?> to <?= e($row['target']) ?></b><small>Move <?= e($row['number']) ?><?= $row['reference'] === '' ? '' : ', ' . e($row['reference']) ?><?= $row['note'] === '' ? '' : '. ' . e($row['note']) ?></small></td>
    <td><?= e($row['staff']) ?><?php if ($row['reviewer']): ?><small>Decided by <?= e($row['reviewer']) ?><?= $row['decision_note'] === '' ? '' : ': ' . e($row['decision_note']) ?></small><?php endif; ?></td><td class="number"><?= e(amount((int)$row['amount'], $currency)) ?></td><td><?= badge(...$state[$row['status']]) ?></td>
    <td><?php if ($decide && $row['status'] === 'asked'): ?><details class="manage"><summary>Decide</summary><form method="post"><?php formToken('decide-move'); ?><input type="hidden" name="move_id" value="<?= e($row['id']) ?>"><label>Note <span>(needed if you refuse)</span><input name="decision_note" maxlength="200"></label><div class="tabs"><button name="decision" value="approved">Agree</button><button class="quiet" name="decision" value="refused">Refuse</button></div></form></details>
      <?php elseif ($decide && $row['status'] === 'done'): ?><details class="manage"><summary class="danger">Correct</summary><form method="post"><?php formToken('correct-move'); ?><input type="hidden" name="move_id" value="<?= e($row['id']) ?>"><label>What is wrong?<input name="correction_note" maxlength="200" required></label><button class="bad">Undo this move</button></form></details><?php endif; ?></td></tr><?php endforeach; ?></tbody></table><?php endif; ?></section>
