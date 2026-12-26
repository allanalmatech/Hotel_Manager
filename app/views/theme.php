<?php
declare(strict_types=1);

use Hms\Themes;

$own = $user['theme'] ?? null;
$default = Themes::pick($property['theme'] ?? null);
$choice = static function (string $value, string $look, string $label, bool $chosen): void { ?>
  <button class="theme" name="theme" value="<?= e($value) ?>" aria-pressed="<?= $chosen ? 'true' : 'false' ?>">
    <span class="sample" data-theme="<?= e($look) ?>" aria-hidden="true"><i></i><span><b></b><b></b><em></em></span></span>
    <span><?= $chosen ? icon('check') : '' ?><?= e($label) ?></span>
  </button>
<?php };
?>
<p>Tap a look to use it. It changes the screens for you only, and follows you to any device you sign in on.</p>
<form method="post" class="themes"><?php formToken('set-theme'); ?>
  <?php $choice('business', $default, 'Same as the business', $own === null); ?>
  <?php foreach (Themes::ALL as $code => $label) { $choice($code, $code, $label, $own === $code); } ?>
</form>
<?php if ($may('property.manage')): ?>
<form method="post" class="card"><?php formToken('set-business-theme'); ?>
  <h2>Look for the whole business</h2>
  <p>The sign-in page uses it, and so does everyone who has not picked their own.</p>
  <label>Business theme<select name="theme">
    <?php foreach (Themes::ALL as $code => $label): ?><option value="<?= e($code) ?>"<?= $code === $default ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
  </select></label>
  <button>Save for the business</button>
</form>
<?php endif; ?>
