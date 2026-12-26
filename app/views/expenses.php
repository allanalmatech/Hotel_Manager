<?php
declare(strict_types=1);

use Hms\Money;
use Hms\Pos;

$currency = $property['currency'];
$find = $data['find'];
$typed = static fn(string $key, string $default = ''): string => $GLOBALS['errorMessage'] !== '' && is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;
$limit = (int)$property['expense_limit'];
$owner = !empty($user['protected_role']);
$state = ['asked' => ['wait', 'To approve'], 'approved' => ['wait', 'Not paid'], 'paid' => ['good', 'Paid'], 'refused' => ['bad', 'Refused'], 'corrected' => ['bad', 'Corrected']];
?>
<p>Record what the hotel spends. <?= $owner ? 'What you record is agreed straight away.' : ($limit ? 'Up to ' . e(Money::format($limit, $currency)) . ' needs no approval.' : 'Someone else agrees before money goes out.') ?> <?php tip('Money going to the bank is not an expense. Record that under Banking.'); ?></p>
<?php if ($may('expenses.record')): ?>
<details class="card"<?= $errorMessage !== '' ? ' open' : '' ?>><summary><?= icon('plus') ?>Record an expense</summary>
<form method="post" enctype="multipart/form-data"><?php formToken('record-expense'); ?><input type="hidden" name="request_key" value="<?= e(newKey()) ?>">
  <label>What was it for?<input name="detail" maxlength="120" required placeholder="For example: cooking gas" value="<?= e($typed('detail')) ?>"></label>
  <div class="pair">
    <label>Amount in <?= e($currency) ?><input name="amount" inputmode="decimal" required autocomplete="off" value="<?= e($typed('amount')) ?>"></label>
    <label>Kind of expense<select name="category" required><option value="">Choose</option><?php foreach ($data['categories'] as $category): ?><option value="<?= e($category['id']) ?>"<?= $typed('category') === (string)$category['id'] ? ' selected' : '' ?>><?= e($category['name']) ?></option><?php endforeach; ?></select></label>
    <label>For which department?<select name="department"><?php if ($user['department_id'] === null && $user['outlet_id'] === null): ?><option value="">Whole hotel</option><?php endif; ?><?php foreach ($data['departments'] as $department): ?><option value="<?= e($department['id']) ?>"<?= $typed('department') === (string)$department['id'] ? ' selected' : '' ?>><?= e($department['name']) ?></option><?php endforeach; ?></select></label>
    <label>Date<input type="date" name="expense_date" required max="<?= e($data['today']) ?>" value="<?= e($typed('expense_date', $data['today'])) ?>"></label>
    <label>Paid to <span>(optional)</span><input name="supplier" maxlength="80" value="<?= e($typed('supplier')) ?>"></label>
    <label>Receipt or invoice number <span>(optional)</span><input name="document" maxlength="40" value="<?= e($typed('document')) ?>"></label>
  </div>
  <label>Photo or PDF of the receipt <span>(optional, up to 5 MB)</span><input type="file" name="paper" accept="image/jpeg,image/png,image/webp,application/pdf"></label>
  <?php if ($owner || $limit): ?><label>Paid already? <span><?= $owner ? '' : '(only for amounts that need no approval)' ?></span><select name="method"><option value="">Not paid yet</option><?php if ($data['shift']): ?><option value="till">Cash from my till</option><?php endif; ?><?php foreach (Pos::METHODS as $code => $label): ?><option value="<?= e($code) ?>"><?= e($code === 'cash' ? 'Cash from the safe' : $label) ?></option><?php endforeach; ?></select></label><?php endif; ?>
  <button class="lg"><?= icon('check') ?>Save expense</button>
</form></details>
<?php endif; ?>
<?php if ($data['check']): ?><section class="card"><h2>Worth checking <?php tip('These are questions, not accusations. Open one to see its receipt, or say it is right to take it off this list.'); ?></h2>
  <?php foreach ($data['check'] as $row): ?><div class="ask"><div><b><?= e($row['detail']) ?>, <?= e(amount((int)$row['amount'], $currency)) ?></b><?php foreach ($row['reasons'] as $reason): ?><small><?= e($reason) ?></small><?php endforeach; ?></div>
    <div class="tabs"><?php if ($owner || (int)$row['created_by'] !== (int)$user['id']): ?><form method="post"><?php formToken('check-expense'); ?><input type="hidden" name="expense_id" value="<?= e($row['id']) ?>"><input type="hidden" name="back" value="list"><button class="quiet"><?= icon('check') ?>It is right</button></form><?php endif; ?><a class="button quiet" href="?page=expense&amp;id=<?= e($row['id']) ?>">Open</a></div></div><?php endforeach; ?></section><?php endif; ?>
<div class="tabs"><?php foreach (['' => 'All', 'asked' => 'To approve', 'approved' => 'Not paid'] as $key => $label): ?><a class="button<?= $find['status'] === $key ? '' : ' quiet' ?>"<?= $find['status'] === $key ? ' aria-current="true"' : '' ?> href="?page=expenses<?= $key === '' ? '' : '&amp;status=' . $key ?>"><?= e($label) ?></a><?php endforeach; ?></div>
<?php if ($find['status'] === ''): ?><form method="get" class="card finder"><input type="hidden" name="page" value="expenses"><label>From<input type="date" name="from" value="<?= e($find['from']) ?>"></label><label>To<input type="date" name="to" value="<?= e($find['to']) ?>"></label>
  <label>Kind<select name="category"><option value="">All kinds</option><?php foreach ($data['categories'] as $category): ?><option value="<?= e($category['id']) ?>"<?= (int)$category['id'] === $find['category'] ? ' selected' : '' ?>><?= e($category['name']) ?></option><?php endforeach; ?></select></label><button>Show</button></form><?php endif; ?>
<section class="card scroll" role="region" aria-label="Expenses" tabindex="0">
  <?php if (!$data['expenses']): ?><p>No expenses here.</p><?php else: ?>
  <table><thead><tr><th>Date</th><th>What for</th><th>For</th><th>Receipt</th><th class="number"><?= e($currency) ?></th><th></th></tr></thead><tbody>
  <?php foreach ($data['expenses'] as $row): ?><tr><td><?= e((new DateTimeImmutable($row['expense_date']))->format('j M')) ?></td><td><a href="?page=expense&amp;id=<?= e($row['id']) ?>"><b><?= e($row['detail']) ?></b></a><small><?= e($row['category']) ?>, <?= e($row['staff']) ?></small></td>
    <td><?= e($row['department'] ?? 'Whole hotel') ?></td><td><?= $row['paper'] ? 'Added' : 'Missing' ?></td><td class="number"><?= e(amount((int)$row['amount'], $currency)) ?></td><td><?= badge(...$state[$row['status']]) ?></td></tr><?php endforeach; ?></tbody></table>
  <?php endif; ?>
  <?php $query = ['page' => 'expenses', 'from' => $find['from'], 'to' => $find['to'], 'category' => $find['category'], 'status' => $find['status']]; ?>
  <div class="split"><?php if ($find['sheet'] > 1): ?><a href="?<?= e(http_build_query($query + ['sheet' => $find['sheet'] - 1])) ?>">Newer</a><?php endif; ?><?php if (count($data['expenses']) === 100): ?><a href="?<?= e(http_build_query($query + ['sheet' => $find['sheet'] + 1])) ?>">Older</a><?php endif; ?></div>
</section>
<?php $budgets = array_filter($data['budgets'], static fn(array $row): bool => $row['budget'] !== null); if ($budgets): ?><section class="card"><h2>Spent against budget this month</h2>
  <?php foreach ($budgets as $row): $over = (int)$row['spent'] > (int)$row['budget']; ?><p class="budget"><span><?= e($row['name']) ?></span><b><?= e(amount((int)$row['spent'], $currency)) ?> of <?= e(amount((int)$row['budget'], $currency)) ?></b><?= $over ? badge('bad', 'Over budget') : '' ?><progress max="<?= e(max(1, (int)$row['budget'])) ?>" value="<?= e(min((int)$row['spent'], max(1, (int)$row['budget']))) ?>" aria-label="<?= e($row['name']) ?>"<?= $over ? ' class="over"' : '' ?>></progress></p><?php endforeach; ?></section><?php endif; ?>
