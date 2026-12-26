<?php
declare(strict_types=1);

use Hms\Catalog;
use Hms\Money;

$currency = $property['currency'];
$byId = array_column($data['items'], null, 'id');
$manager = $may('catalog.manage');
$pending = array_filter($data['items'], static fn(array $item): bool => $item['approval'] === 'pending');
$edit = $byId[$data['edit']] ?? null;
$categoryForm = static function (?array $category) use ($property): void { ?>
  <form method="post"><?php formToken('save-category'); ?><input type="hidden" name="category_id" value="<?= e($category['id'] ?? '') ?>">
    <label>Name<input name="category_name" maxlength="60" required value="<?= e($category['name'] ?? '') ?>"></label>
    <fieldset class="icons"><legend>Picture</legend><?php foreach (Catalog::ICONS as $name): ?><label><input type="radio" name="icon" value="<?= e($name) ?>" required aria-label="<?= e($name) ?>"<?= ($category['icon'] ?? 'service') === $name ? ' checked' : '' ?>><?= icon($name) ?></label><?php endforeach; ?></fieldset>
    <label class="check"><input type="checkbox" name="active" value="1"<?= $category['active'] ?? 1 ? ' checked' : '' ?>> Show on the till</label>
    <button>Save category</button></form>
<?php };
?>
<p>Everything the hotel sells is listed here: food and drinks, sauna, laundry, transport and any other service. <?php tip('A product is a thing you hand over. A service is something staff do, such as a massage or an airport trip.'); ?></p>
<?php if (!$manager): ?><p class="notice wait"><?= icon('clock') ?><span>Items you add here wait for approval. They appear on the till once a person who manages products agrees.</span></p><?php endif; ?>
<?php if ($manager && $pending): ?>
<form method="post" class="card scroll"><?php formToken('decide-items'); ?><h2>Waiting for approval</h2>
  <table><thead><tr><th></th><th>Item</th><th>From</th><th class="number">Cost</th><th class="number">Price</th></tr></thead><tbody>
  <?php foreach ($pending as $item): ?><tr><td><input type="checkbox" name="ids[]" value="<?= e($item['id']) ?>" aria-label="Choose <?= e($item['name']) ?>"></td><td><b><?= e($item['name']) ?></b><small><?= e($item['category']) ?></small></td><td><?= e($item['creator']) ?></td>
    <td class="number"><?= $item['cost'] === null ? '—' : e(amount((int)$item['cost'], $currency)) ?></td><td class="number"><?= e(amount((int)$item['price'], $currency)) ?></td></tr><?php endforeach; ?></tbody></table>
  <div class="tabs"><button name="decision" value="approved">Approve ticked</button><button class="quiet" name="decision" value="rejected">Turn down ticked</button></div></form>
<?php endif; ?>
<?php if (!$data['categories'] && !$manager): ?><p>Ask a manager to set up categories first.</p>
<?php elseif (!$data['categories']): ?>
<section class="card"><h2>Start with categories</h2><p>Categories are the big buttons at the top of the till.</p>
  <form method="post"><?php formToken('add-starter-categories'); ?><button>Add the common hotel categories</button></form>
  <details><summary>Or create your own</summary><?php $categoryForm(null); ?></details></section>
<?php else: ?>
<details class="card" id="item"<?= $edit || !$data['items'] ? ' open' : '' ?>><summary><?= $edit ? 'Edit ' . e($edit['name']) : 'Add a product or service' ?></summary>
  <form method="post" action="?page=catalog" enctype="multipart/form-data"><?php formToken('save-item'); ?><input type="hidden" name="item_id" value="<?= e($edit['id'] ?? '') ?>">
    <label>Name<input name="item_name" maxlength="80" required value="<?= e($edit['name'] ?? '') ?>"></label>
    <div class="pair"><label>Type<select name="kind"><option value="product">Product</option><option value="service"<?= ($edit['kind'] ?? '') === 'service' ? ' selected' : '' ?>>Service</option></select></label>
    <label>Category<select name="category_id" required><?php foreach ($data['categories'] as $category): ?><option value="<?= e($category['id']) ?>"<?= ($edit['category_id'] ?? 0) === $category['id'] ? ' selected' : '' ?>><?= e($category['name']) ?></option><?php endforeach; ?></select></label></div>
    <div class="pair"><label>Price in <?= e($currency) ?><input name="price" inputmode="decimal" required value="<?= $edit ? e(Money::plain((int)$edit['price'], $currency)) : '' ?>"></label>
    <label>Price is per<select name="unit"><?php foreach (Catalog::UNITS as $unit): ?><option value="<?= e($unit) ?>"<?= ($edit['unit'] ?? 'each') === $unit ? ' selected' : '' ?>><?= e($unit === 'each' ? 'item' : $unit) ?></option><?php endforeach; ?></select></label></div>
    <div class="pair"><label>What it costs the hotel <span>(optional, used for profit)</span><input name="cost" inputmode="decimal" value="<?= isset($edit['cost']) ? e(Money::plain((int)$edit['cost'], $currency)) : '' ?>"></label>
    <label>Picture <span>(optional, JPG, PNG or WebP)</span><input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label></div>
    <label>Barcode or code <span>(optional)</span><input name="sku" maxlength="40" value="<?= e($edit['sku'] ?? '') ?>"></label>
    <label class="check"><input type="checkbox" name="track_stock" value="1"<?= !empty($edit['track_stock']) ? ' checked' : '' ?>> Count stock for this product <?php tip('The till stops selling it when the count reaches zero. Add stock on the Stock page. Services never use stock.'); ?></label>
    <?php if (!$edit && $data['outlets']): ?><div class="pair"><label>Opening stock <span>(optional)</span><input name="quantity" type="number" min="0" max="999999" inputmode="numeric"></label>
    <label>Kept at<select name="opening_outlet"><?php foreach ($data['outlets'] as $outlet): ?><option value="<?= e($outlet['id']) ?>"><?= e($outlet['name']) ?></option><?php endforeach; ?></select></label></div><?php endif; ?>
    <?php if ($manager): ?>
    <label class="check"><input type="checkbox" name="favorite" value="1"<?= !empty($edit['favorite']) ? ' checked' : '' ?>> Show under Popular on the till</label>
    <label class="check"><input type="checkbox" name="active" value="1"<?= $edit['active'] ?? 1 ? ' checked' : '' ?>> For sale</label>
    <?php if ($data['outlets']): ?><fieldset><legend>Sold at (leave all empty for everywhere)</legend><?php foreach ($data['outlets'] as $outlet): ?><label class="check"><input type="checkbox" name="outlets[]" value="<?= e($outlet['id']) ?>"<?= in_array((int)$outlet['id'], $edit['outlets'] ?? [], true) ? ' checked' : '' ?>> <?= e($outlet['name']) ?></label><?php endforeach; ?></fieldset><?php endif; ?>
    <?php endif; ?>
    <button><?= $manager ? 'Save' : 'Send for approval' ?></button> <?php if ($edit): ?><a href="?page=catalog">Stop editing</a><?php endif; ?>
  </form></details>
<section class="card scroll" role="region" aria-label="Products and services" tabindex="0"><h2><?= $manager ? 'Products and services' : 'Items you added' ?></h2>
  <?php if (!$data['items']): ?><p>Nothing here yet.</p><?php else: ?><table><thead><tr><th>Name</th><th>Category</th><th class="number"><?= e($currency) ?></th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($data['items'] as $item): ?><tr><td><b><?= e($item['name']) ?></b><small><?= e(ucfirst($item['kind'])) ?><?= $item['sku'] !== null ? ', ' . e($item['sku']) : '' ?></small></td><td><?= e($item['category']) ?></td><td class="number"><?= e(amount((int)$item['price'], $currency)) ?><small><?= $item['unit'] === 'each' ? '' : 'per ' . e($item['unit']) ?></small></td>
    <td><?= $item['approval'] === 'pending' ? badge('wait', 'Waiting') : ($item['approval'] === 'rejected' ? badge('bad', 'Turned down') : ($item['active'] ? badge('good', 'For sale') : badge('bad', 'Not sold'))) ?></td>
    <td class="number"><?php if ($manager || $item['approval'] !== 'approved'): ?><a class="button quiet" href="?page=catalog&amp;item=<?= e($item['id']) ?>#item">Edit</a><?php endif; ?>
    <?php if ($item['approval'] !== 'approved' && (int)$item['created_by'] === (int)$user['id']): ?><form method="post"><?php formToken('withdraw-item'); ?><input type="hidden" name="item_id" value="<?= e($item['id']) ?>"><button class="link">Remove</button></form><?php endif; ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?></section>
<?php if ($manager): ?><section class="card"><h2>Categories</h2>
  <?php foreach ($data['categories'] as $category): ?><details><summary><?= icon($category['icon']) ?><?= e($category['name']) ?><?= $category['active'] ? '' : ' (hidden)' ?></summary><?php $categoryForm($category); ?></details><?php endforeach; ?>
  <details><summary><?= icon('plus') ?>New category</summary><?php $categoryForm(null); ?></details></section><?php endif; ?>
<?php endif;
