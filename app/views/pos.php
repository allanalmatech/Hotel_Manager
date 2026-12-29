<?php
declare(strict_types=1);

use Hms\Money;
use Hms\Pos;

$currency = $property['currency'];
$canPay = $may('payments.collect');
if (!$data['outlet']): ?>
<main id="main" class="page" tabindex="-1"><h1>Where are you selling?</h1>
  <?php if (!$data['outlets']): ?><p class="notice">No outlets are set up yet. Ask your manager to add one under Departments &amp; outlets.</p><?php endif; ?>
  <div class="tiles"><?php foreach ($data['outlets'] as $outlet): ?><a href="?page=pos&amp;outlet=<?= e($outlet['id']) ?>"><?= icon('map') ?><?= e($outlet['name']) ?></a><?php endforeach; ?></div>
</main>
<?php return; endif;
$categories = [];
$popular = false;
foreach ($data['menu'] as $item) {
    $categories[$item['category_id']] = [$item['category'], $item['icon']];
    $popular = $popular || $item['favorite'];
}
asort($categories);
$outletName = array_column($data['outlets'], 'name', 'id')[$data['outlet']];
?>
<div class="sell" id="pos" data-user="<?= e($user['id']) ?>" data-outlet="<?= e($data['outlet']) ?>" data-decimals="<?= Money::decimals($currency) ?>" data-csrf="<?= e($csrf) ?>" data-stay="<?= e(queryId('stay')) ?>">
  <main id="main" tabindex="-1">
    <h1 class="hidden">Sell at <?= e($outletName) ?></h1>
    <?php if ($flash !== ''): ?><p class="notice" role="status"><?= e($flash) ?></p><?php endif; ?>
    <?php if (count($data['outlets']) > 1): ?><p class="where"><?= icon('map') ?><b><?= e($outletName) ?></b> <a href="?page=pos&amp;outlet=0">Change</a></p><?php endif; ?>
    <?php if ($canPay && !$data['shift']): ?><p class="notice wait"><?= icon('warning') ?><span><b>Your till is closed.</b> You can send orders, but <a href="?page=till">open your till</a> before taking payment.</span></p><?php endif; ?>
    <div class="cats" role="group" aria-label="Categories">
      <?php if ($popular): ?><button type="button" data-cat="popular" aria-pressed="true"><?= icon('star') ?>Popular</button><?php endif; ?>
      <?php foreach ($categories as $id => [$name, $symbol]): ?><button type="button" data-cat="<?= e($id) ?>" aria-pressed="false"><?= icon($symbol) ?><?= e($name) ?></button><?php endforeach; ?>
    </div>
    <label class="find"><?= icon('search') ?><span class="hidden">Find an item</span><input id="find" type="search" autocomplete="off" placeholder="Find an item by name, or scan its barcode"></label>
    <?php if ($data['timed']): ?><div class="tabs timed"><?php foreach ($data['timed'] as $service): ?><a class="button quiet" href="?page=times&amp;service=<?= e($service['id']) ?>"><?= icon('clock') ?><?= e($service['name']) ?>: choose a time</a><?php endforeach; ?></div><?php endif; ?>
    <div class="menu">
      <?php foreach ($data['menu'] as $item): $out = $item['track_stock'] && (int)$item['stock'] < 1; ?>
      <button type="button" class="item" data-id="<?= e($item['id']) ?>" data-name="<?= e($item['name']) ?>" data-sku="<?= e($item['sku'] ?? '') ?>" data-price="<?= e($item['price']) ?>" data-unit="<?= e($item['unit']) ?>"
        data-cat="<?= e($item['category_id']) ?>" data-popular="<?= e($item['favorite']) ?>"<?= $item['track_stock'] ? ' data-stock="' . e($item['stock']) . '"' : '' ?><?= $out ? ' disabled' : '' ?>>
        <span class="pic"><?php if ($item['image_version']): ?><img src="?page=image&amp;id=<?= e($item['id']) ?>&amp;v=<?= e($item['image_version']) ?>" alt="" loading="lazy"><?php else: echo icon($item['icon']); endif; ?></span><b><?= e($item['name']) ?></b><span class="price"><?= e(amount((int)$item['price'], $currency)) ?><?= $item['unit'] === 'each' ? '' : ' / ' . e($item['unit']) ?><?= $item['track_stock'] && !$out ? ', ' . e($item['stock']) . ' left' : '' ?></span>
        <?php if ($out): ?><span class="out">Finished</span><?php endif; ?><em hidden></em>
      </button>
      <?php endforeach; ?>
    </div>
    <?php if (!$data['menu']): ?><p class="notice">Nothing is for sale here yet. A manager can add products and services under Products &amp; services.</p><?php endif; ?>
    <p id="nothing" hidden>No item matches that name or barcode.</p>
  </main>
  <aside id="order" aria-label="Order">
    <div class="split"><h2>New order <?php tip('Tap an item to add it. Tap again, or use plus, for more. Nothing is sent until you press a button below.'); ?></h2><span id="count">0 items</span></div>
    <button type="button" class="for" id="for"><?= icon('person') ?><span><b id="for-name">Walk-in guest</b><small>Change to a table or room</small></span></button>
    <div id="lines"><p class="empty">Tap an item to start.</p></div>
    <p class="notice error" id="problem" role="alert" hidden></p>
    <div class="total"><span>Total</span><strong><small><?= e($currency) ?></small> <output id="total">0</output></strong></div>
    <?php if ($canPay && $data['shift']): ?><button type="button" class="gold xl" id="pay" disabled><?= icon('till') ?>Take payment</button><?php endif; ?>
    <button type="button" class="<?= $canPay ? 'quiet lg' : 'gold xl' ?>" id="later" disabled><?= icon('send') ?><span id="later-text"><?= $canPay ? 'Send order, pay later' : 'Send order' ?></span></button>
    <button type="button" class="link" id="clear" hidden>Clear this order</button>
  </aside>
  <div class="phone-bar" id="phone-bar" hidden><a href="#order" id="phone-count">See items</a><output id="phone-total">0</output>
    <button type="button" class="gold xl" id="phone-go"><?= $canPay && $data['shift'] ? icon('till') . '<span id="phone-text">Take payment</span>' : icon('send') . '<span id="phone-text">Send order</span>' ?></button></div>
</div>
<?php if ($canPay && $data['shift']): ?>
<div class="paying" id="paying" hidden>
  <aside>
    <button type="button" class="quiet" id="back"><?= icon('back') ?>Back to the order</button>
    <h2 id="pay-for">Walk-in guest</h2><ul id="pay-lines"></ul>
    <div class="to-pay"><b>To pay</b><strong><small><?= e($currency) ?></small> <output id="pay-total">0</output></strong></div>
  </aside>
  <main tabindex="-1">
    <h1>How is the guest paying?</h1>
    <div class="methods" role="radiogroup" aria-label="Payment method">
      <?php foreach (Pos::METHODS as $code => $label): ?><button type="button" role="radio" aria-checked="<?= $code === 'cash' ? 'true' : 'false' ?>" data-method="<?= e($code) ?>"><?= icon(['cash' => 'cash', 'mobile_money' => 'phone', 'card' => 'card', 'bank_transfer' => 'bank'][$code]) ?><?= e($label) ?></button><?php endforeach; ?>
    </div>
    <div id="cash">
      <div><h2>How much did they give you?</h2><div class="quick" id="quick"></div>
        <div class="card change"><p><span>Received</span><output id="received">0</output></p><p><b id="change-label">Change to give</b><output id="change">0</output></p></div></div>
      <div class="pad" id="pad" aria-label="Number pad"><?php foreach (['1', '2', '3', '4', '5', '6', '7', '8', '9', Money::decimals($currency) ? '.' : '000', '0'] as $digit): ?><button type="button" data-key="<?= $digit ?>"><?= $digit ?></button><?php endforeach; ?><button type="button" data-key="back" aria-label="Delete last digit"><?= icon('backspace') ?></button></div>
    </div>
    <div id="other" hidden><p class="notice wait"><?= icon('warning') ?><span><b>Check that the money has arrived</b> before you confirm. This system records the payment. It does not collect it.</span></p>
      <label>Reference from the message or slip <span>(optional)</span><input id="reference" maxlength="60" autocomplete="off"></label></div>
    <button type="button" class="link" id="split">Paying in two ways? Split the payment</button>
    <p class="notice error" id="pay-problem" role="alert" hidden></p>
    <button type="button" class="gold xl" id="confirm"><?= icon('print') ?><span id="confirm-text">Confirm</span></button>
  </main>
</div>
<?php endif; ?>
<dialog id="for-dialog" aria-labelledby="for-title">
  <form method="dialog"><h2 id="for-title">Who is it for?</h2>
    <div class="methods"><button type="button" data-for=""><?= icon('person') ?>Walk-in guest</button><button type="button" data-for="Table"><?= icon('table') ?>Table</button><button type="button" data-for="Room"><?= icon('bed') ?>Room</button></div>
    <?php if ($data['guests']): ?><div id="for-guests" hidden><p>Tap the guest to put the order on their room bill.</p><div class="picks guests"><?php foreach ($data['guests'] as $guest): ?><button type="button" class="quiet" data-stay="<?= e($guest['id']) ?>" data-room="<?= e($guest['room']) ?>"><b><?= e($guest['room']) ?></b> <?= e($guest['guest']) ?></button><?php endforeach; ?></div></div><?php endif; ?>
    <label id="for-number" hidden><b id="for-label">Number</b><input id="for-input" maxlength="50" autocomplete="off"></label>
    <div class="split"><button type="button" class="quiet lg" id="for-close">Close</button><button class="lg" id="for-save" value="save" hidden>Save</button></div>
  </form>
</dialog>
<noscript><p class="notice error">Turn on JavaScript in this browser to take orders.</p></noscript>
