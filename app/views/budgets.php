<?php
declare(strict_types=1);

use Hms\Money;

$currency = $property['currency'];
$closed = $property['books_closed_to'];
?>
<div class="columns">
<form method="post" class="card"><?php formToken('save-limit'); ?><h2>Spending without approval</h2><p>Staff who record expenses can spend up to this much each time without asking. Zero means every expense needs approval.</p>
  <label>Limit in <?= e($currency) ?><input name="expense_limit" inputmode="decimal" required value="<?= e(Money::plain((int)$property['expense_limit'], $currency)) ?>"></label><button>Save limit</button></form>
<form method="post" class="card"><?php formToken('close-books'); ?><h2>Close the books <?php tip('Close a month after you have checked it, so its reports never change. Leave the date empty to open everything again. Both are kept in the activity log.'); ?></h2><p><?= $closed ? 'Closed up to ' . e((new DateTimeImmutable($closed))->format('j F Y')) . '. Nothing can be added on or before that day.' : 'Nothing is closed yet.' ?></p>
  <label>Close up to and including<input type="date" name="closed_to" max="<?= e((new DateTimeImmutable($data['today']))->modify('-1 day')->format('Y-m-d')) ?>" value="<?= e($closed ?? '') ?>"></label><button>Save</button></form>
</div>
<section class="card"><h2>Kinds of expense</h2><p>Give a kind a monthly budget to see how much of it is used.</p>
  <?php foreach ([...$data['budgets'], ['id' => '', 'name' => '', 'budget' => null, 'active' => 1, 'spent' => 0]] as $row): ?>
  <details class="row"><summary><?= $row['id'] === '' ? icon('plus') . 'Add a kind of expense' : e($row['name']) . ($row['active'] ? '' : ' (not used)') ?><?php if ($row['id'] !== ''): ?><small><?= e(amount((int)$row['spent'], $currency)) ?> this month<?= $row['budget'] === null ? '' : ' of ' . e(amount((int)$row['budget'], $currency)) ?></small><?php endif; ?></summary>
    <form method="post"><?php formToken('save-category-account'); ?><input type="hidden" name="category_id" value="<?= e($row['id']) ?>"><div class="pair"><label>Name<input name="category_name" maxlength="80" required value="<?= e($row['name']) ?>"></label>
      <label>Budget for each month in <?= e($currency) ?> <span>(optional)</span><input name="budget" inputmode="decimal" value="<?= $row['budget'] === null ? '' : e(Money::plain((int)$row['budget'], $currency)) ?>"></label></div>
      <?php if ($row['id'] !== ''): ?><label class="check"><input type="checkbox" name="active" value="1"<?= $row['active'] ? ' checked' : '' ?>> Staff can choose it</label><?php endif; ?><button>Save</button></form></details>
  <?php endforeach; ?></section>
