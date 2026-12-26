<?php
declare(strict_types=1);

$filter = $data['filter'];
$uses = Hms\Reports::ALL[$data['name']][4];
$report = $data['report'];
$address = static fn(array $change): string => '?' . http_build_query(array_filter(array_merge(['page' => 'reports', 'report' => $data['name']], $filter, $change), static fn($value): bool => $value !== 0 && $value !== [] && $value !== ''));
$now = new DateTimeImmutable($data['today']);
$periods = ['Today' => [$now, $now], 'Yesterday' => [$now->modify('-1 day'), $now->modify('-1 day')], 'Last 7 days' => [$now->modify('-6 days'), $now], 'This month' => [$now->modify('first day of this month'), $now],
    'Last month' => [$now->modify('first day of last month'), $now->modify('last day of last month')], 'This year' => [$now->modify('first day of january this year'), $now], 'Last year' => [$now->modify('first day of january last year'), $now->modify('last day of december last year')]];
?>
<div class="report-page">
<nav class="choices" aria-label="Reports"><?php foreach ($data['available'] as $key => [$label, $about, , $symbol]): ?>
  <a href="?page=reports&amp;report=<?= e($key) ?>&amp;from=<?= e($filter['from']) ?>&amp;to=<?= e($filter['to']) ?>"<?= $key === $data['name'] ? ' aria-current="page"' : '' ?>><?= icon($symbol) ?><span><b><?= e($label) ?></b><small><?= e($about) ?></small></span></a>
<?php endforeach; ?></nav>
<div>
  <div class="tabs periods" role="group" aria-label="Period"><?php foreach ($periods as $label => [$start, $end]): $range = ['from' => $start->format('Y-m-d'), 'to' => $end->format('Y-m-d')]; $on = $range['from'] === $filter['from'] && $range['to'] === $filter['to']; ?><a class="button<?= $on ? '' : ' quiet' ?>"<?= $on ? ' aria-current="true"' : '' ?> href="<?= e($address($range)) ?>"><?= e($label) ?></a><?php endforeach; ?></div>
  <form method="get" class="card finder"><input type="hidden" name="page" value="reports"><input type="hidden" name="report" value="<?= e($data['name']) ?>">
    <?php if ($data['accounts']): ?><label>Ledger<select name="account"><?php foreach ($data['accounts'] as $account): ?><option value="<?= e($account['id']) ?>"<?= (int)$account['id'] === $filter['account'] ? ' selected' : '' ?>><?= e($account['code'] === Hms\Books::CASH ? 'Cash book' : $account['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    <label>From<input type="date" name="from" value="<?= e($filter['from']) ?>" max="<?= e($data['today']) ?>"></label><label>To<input type="date" name="to" value="<?= e($filter['to']) ?>" max="<?= e($data['today']) ?>"></label>
    <?php if (in_array('department', $uses, true)): ?><label>Department<select name="department"><option value="">All departments</option><?php foreach ($data['departments'] as $department): ?><option value="<?= e($department['id']) ?>"<?= (int)$department['id'] === $filter['department'] ? ' selected' : '' ?>><?= e($department['name']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
    <button>Show</button>
    <?php if ($data['categories']): ?><details class="whole"<?= $filter['categories'] ? ' open' : '' ?>><summary>Choose services</summary><div class="picks"><?php foreach ($data['categories'] as $category): ?><label><input type="checkbox" name="categories[]" value="<?= e($category['id']) ?>"<?= in_array((int)$category['id'], $filter['categories'], true) ? ' checked' : '' ?>><?= icon($category['icon']) ?><?= e($category['name']) ?></label><?php endforeach; ?></div></details><?php endif; ?>
  </form>
  <section class="card report" aria-labelledby="report-title">
    <div class="split"><div><p class="print-only"><?= e($property['name']) ?></p><h2 id="report-title"><?= e($report['title']) ?></h2><p><?= e($report['period']) ?>. Amounts in <?= e($property['currency']) ?>.</p></div>
      <div class="tabs"><a class="button" href="<?= e($address(['format' => 'pdf'])) ?>"><?= icon('download') ?>PDF</a><button type="button" class="quiet" id="print"><?= icon('print') ?>Print</button><a class="button quiet" href="<?= e($address(['format' => 'csv'])) ?>"><?= icon('download') ?>Spreadsheet</a></div></div>
    <?php if (!$report['rows']): ?><p>Nothing was recorded in these dates.</p><?php else: ?>
    <div class="scroll" role="region" aria-label="<?= e($report['title']) ?>" tabindex="0"><table><thead><tr><?php foreach ($report['columns'] as [$label, $isNumber]): ?><th<?= $isNumber ? ' class="number"' : '' ?>><?= e($label) ?></th><?php endforeach; ?></tr></thead><tbody>
    <?php foreach ($report['rows'] as $row): ?><tr<?= $row['style'] === '' ? '' : ' class="' . $row['style'] . '"' ?>><?php foreach ($report['columns'] as $index => [, $isNumber]): ?><td<?= $isNumber ? ' class="number"' : '' ?>><?= e($row['cells'][$index]) ?></td><?php endforeach; ?></tr><?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
    <?php foreach ($report['notes'] as $note): ?><p><?= e($note) ?></p><?php endforeach; ?>
  </section>
</div>
</div>
