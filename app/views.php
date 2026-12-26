<?php
declare(strict_types=1);

use Hms\Platform;

function e($text): string { return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function formToken(string $action): void { ?>
  <input type="hidden" name="csrf" value="<?= e($GLOBALS['csrf']) ?>">
  <input type="hidden" name="action" value="<?= e($action) ?>">
<?php }
function businessFields(array $fields): void { ?>
  <label>Business name<input name="business" maxlength="120" required value="<?= e($fields['name'] ?? '') ?>"></label>
  <label>Business contact <span>(optional)</span><input name="contact" maxlength="160" value="<?= e($fields['contact'] ?? '') ?>"></label>
  <div class="fields">
    <label>Currency code<input name="currency" minlength="3" maxlength="3" required value="<?= e($fields['currency'] ?? 'UGX') ?>"></label>
    <label>Timezone<input name="timezone" maxlength="64" required value="<?= e($fields['timezone'] ?? 'Africa/Kampala') ?>"></label>
  </div>
<?php }
function accountFields(): void { ?>
  <label>Full name<input name="name" maxlength="100" required autocomplete="name"></label>
  <label>Username<input name="username" minlength="3" maxlength="50" required autocomplete="username"></label>
  <label>New password<input name="password" type="password" minlength="14" maxlength="72" required autocomplete="new-password"></label>
<?php }
function confirmPassword(): void { ?>
  <label>Your current password<input type="password" name="confirm_password" maxlength="72" autocomplete="current-password" required></label>
<?php }
function scopeOptions(array $directory, string $scope = ''): void {
    $departmentNames = array_column($directory['departments'], 'name', 'id'); ?>
    <option value="">Select a scope</option>
    <option value="property"<?= $scope === 'property' ? ' selected' : '' ?>>Entire property</option>
    <?php foreach ($directory['departments'] as $department): $value = 'd:' . $department['id']; ?>
      <option value="<?= e($value) ?>"<?= $value === $scope ? ' selected' : '' ?>>Department: <?= e($department['name']) ?></option>
    <?php endforeach; ?>
    <?php foreach ($directory['outlets'] as $outlet): $value = 'o:' . $outlet['id']; ?>
      <option value="<?= e($value) ?>"<?= $value === $scope ? ' selected' : '' ?>>Outlet: <?= e($departmentNames[$outlet['department_id']] . ' / ' . $outlet['name']) ?></option>
    <?php endforeach;
}
function locationGroups(array $directory, bool $editable = false): void {
    $grouped = [];
    foreach ($directory['outlets'] as $outlet) {
        $grouped[$outlet['department_id']][] = $outlet;
    }
    foreach ($directory['departments'] as $department): ?>
      <section class="location"><h3><?= e($department['name']) ?></h3>
        <?php if ($editable) { renameForm('rename-department', $department, 'department'); } ?>
        <?php $outlets = $grouped[$department['id']] ?? []; ?>
        <?php if (!$outlets): ?><p>No outlets listed for this department.</p><?php else: ?>
          <ul><?php foreach ($outlets as $outlet): ?><li><?= e($outlet['name']) ?>
            <?php if ($editable) { renameForm('rename-outlet', $outlet, 'outlet'); } ?>
          </li><?php endforeach; ?></ul>
        <?php endif; ?>
      </section>
    <?php endforeach;
    if (!$directory['departments']) { ?><p>No departments or outlets are assigned to this workspace yet.</p><?php }
}
function renameForm(string $action, array $location, string $label): void { ?>
    <details><summary>Rename <?= e($label) ?></summary>
      <form method="post"><?php formToken($action); ?>
        <input type="hidden" name="location_id" value="<?= e($location['id']) ?>">
        <label>New name<input name="location_name" maxlength="100" required value="<?= e($location['name']) ?>"></label>
        <button>Save name</button>
      </form>
    </details>
<?php }
$title = $pages[$page][0] ?? ['login' => 'Sign in', 'setup' => 'Set up your property'][$page] ?? 'Request status';
$branding = $property['name'] ?? 'Hotel Management';
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= e($title) ?> · Hotel Management</title>
  <link rel="stylesheet" href="./platform.css">
  <?php if (!empty($data['demo_profiles'])): ?><script src="./demo-login.js" defer></script><?php endif; ?>
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<header class="bar"><div class="wrap bar-inner">
  <a class="brand" href="?"><span aria-hidden="true">H</span><?= e($branding) ?></a>
  <?php if ($user && $property): ?>
  <form method="post" action="?page=home"><?php formToken('logout'); ?><button class="quiet">Sign out</button></form>
  <?php endif; ?>
</div></header>
<div class="wrap layout<?= !$user || !$property ? ' narrow' : '' ?>">
  <?php if ($user && $property): ?>
  <nav aria-label="Workspace">
    <?php foreach ($pages as $key => [$label, $permission]): ?>
      <?php if (Platform::allows($user, $permission, (int)$property['id'])): ?>
      <a href="?page=<?= e($key) ?>"<?= $page === $key ? ' aria-current="page"' : '' ?>><?= e($label) ?></a>
      <?php endif; ?>
    <?php endforeach; ?>
  </nav>
  <?php endif; ?>
  <main id="main" tabindex="-1">
    <p class="eyebrow"><?= $page === 'setup' ? 'Installation' : 'Hotel management system' ?></p>
    <h1><?= e($title) ?></h1>
    <?php if ($errorMessage !== ''): ?><p class="notice error" role="alert"><?= e($errorMessage) ?></p><?php endif; ?>
    <?php if ($flash !== ''): ?><p class="notice" role="status"><?= e($flash) ?></p><?php endif; ?>

    <?php if ($page === 'setup'): ?>
    <p>Enter the one-time setup token from the server and create the property’s owner account. Passwords must be 14–72 bytes.</p>
    <form method="post" class="card"><?php formToken('install'); ?>
      <label>One-time setup token<input name="setup_token" minlength="64" maxlength="64" autocomplete="off" spellcheck="false" required></label>
      <?php businessFields([]); ?>
      <h2>Super Admin</h2>
      <?php accountFields(); ?>
      <button>Create property</button>
    </form>
    <?php elseif ($page === 'login'): ?>
    <p>Use the account assigned to you by your property administrator.</p>
    <form method="post" class="card" id="login-form"><?php formToken('login'); ?>
      <label>Username<input name="username" autocomplete="username" maxlength="50" required></label>
      <label>Password<input name="password" type="password" autocomplete="current-password" maxlength="72" required></label>
      <button>Sign in</button>
    </form>
    <?php if (!empty($data['demo_profiles'])): ?>
    <section class="card" aria-label="Demo accounts">
      <h2>Try a demo account</h2><p>Choose an account to fill the form, then select Sign in. These accounts use sample data.</p>
      <ul>
        <?php foreach ($data['demo_profiles'] as $profile): ?>
        <li><button type="button" class="quiet" data-demo-user="<?= e($profile['username']) ?>" data-demo-password="<?= e($profile['password']) ?>">
          <span aria-hidden="true">⧉</span> Use <?= e($profile['name']) ?></button> <code><?= e($profile['username']) ?></code></li>
        <?php endforeach; ?>
      </ul><p id="demo-feedback" role="status"></p>
    </section>
    <?php endif; ?>
    <?php elseif ($page === 'home'): ?>
    <?php if (!empty($user['demo_account'])): ?><p class="notice">Demo account · Sample hotel data</p><?php endif; ?>
    <p>Welcome, <?= e($user['name']) ?>. You’re signed in as <strong><?= e($user['role_name']) ?></strong>.</p>
    <section class="card"><h2><?= e($property['name']) ?></h2>
      <dl><dt>Currency</dt><dd><?= e($property['currency']) ?></dd><dt>Timezone</dt><dd><?= e($property['timezone']) ?></dd></dl>
    </section>
    <section class="card"><h2>Your work locations</h2><?php locationGroups($data); ?></section>
    <?php elseif ($page === 'business'): ?>
    <p>Manage the name, contact information, currency and time zone for this property.</p>
    <form method="post" class="card"><?php formToken('save-business'); businessFields($property); ?><button>Save profile</button></form>
    <?php elseif ($page === 'organization'): ?>
    <p>Group locations by department so staff can be assigned the access they need.</p>
    <form method="post" class="card"><?php formToken('create-department'); ?>
      <h2>New department</h2>
      <label>Department name<input name="location_name" maxlength="100" required></label>
      <button>Create department</button>
    </form>
    <?php if ($data['departments']): ?>
    <form method="post" class="card"><?php formToken('create-outlet'); ?>
      <h2>New outlet</h2>
      <label>Outlet name<input name="location_name" maxlength="100" required></label>
      <label>Department<select name="department_id" required><option value="">Select a department</option>
        <?php foreach ($data['departments'] as $department): ?><option value="<?= e($department['id']) ?>"><?= e($department['name']) ?></option><?php endforeach; ?>
      </select></label>
      <button>Create outlet</button>
    </form>
    <?php endif; ?>
    <section class="card"><h2>Location directory</h2><?php locationGroups($data, true); ?></section>
    <?php elseif ($page === 'password'): ?>
    <p>Changing your password signs you out on all devices.</p>
    <form method="post" class="card"><?php formToken('change-password'); confirmPassword(); ?>
      <label>New password<input name="password" type="password" minlength="14" maxlength="72" autocomplete="new-password" required></label>
      <button>Change password</button>
    </form>
    <?php elseif ($page === 'demo'): ?>
    <p>Demo accounts can view their sample outlet. Turning demo mode off hides them from the login page and signs current demo users out.</p>
    <form method="post" class="card"><?php formToken('set-demo'); ?>
      <label>Demo mode<select name="demo_enabled">
        <option value="1"<?= $property['demo_preview'] ? ' selected' : '' ?>>On — show demo accounts</option>
        <option value="0"<?= !$property['demo_preview'] ? ' selected' : '' ?>>Off — disable demo accounts</option>
      </select></label>
      <?php confirmPassword(); ?><button>Save demo mode</button>
    </form>
    <?php elseif ($page === 'roles'): ?>
    <p>Custom roles can open the workspace. Select any additional property-level access. Account administration cannot be delegated in this release.</p>
    <form method="post" class="card"><?php formToken('create-role'); ?>
      <label>Role name<input name="role_name" maxlength="50" required></label>
      <fieldset><legend>Additional access</legend>
      <?php foreach (['property.manage', 'audit.view'] as $grant): ?>
        <label class="check"><input type="checkbox" name="grants[]" value="<?= e($grant) ?>"> <?= e(Platform::permissions()[$grant]) ?></label>
      <?php endforeach; ?>
      </fieldset>
      <?php confirmPassword(); ?><button>Create role</button>
    </form>
    <section class="card"><h2>Assignable roles</h2><ul class="badges">
    <?php foreach ($data['roles'] as $role): ?><li><?= e($role['name']) ?></li><?php endforeach; ?></ul></section>
    <?php elseif ($page === 'accounts'): ?>
    <p>Assign both a role and a work scope. Only staff with property-wide access and the corresponding permissions can manage the property. Share initial passwords privately.</p>
    <form method="post" class="card"><?php formToken('create-account'); ?><h2>New staff account</h2>
      <?php accountFields(); ?>
      <label>Role<select name="role_id" required><option value="">Select a role</option>
      <?php foreach ($data['roles'] as $role): ?><option value="<?= e($role['id']) ?>"><?= e($role['name']) ?></option><?php endforeach; ?>
      </select></label>
      <label>Work scope<select name="scope" required><?php scopeOptions($data); ?></select></label>
      <?php confirmPassword(); ?><button>Create account</button>
    </form>
    <section class="card"><h2>Staff directory</h2><div class="scroll" role="region" aria-label="Staff directory" tabindex="0">
      <table><caption>First 100 accounts for this property</caption><thead><tr><th>Name</th><th>Username</th><th>Role</th><th>Scope</th><th>Status</th><th>Actions</th></tr></thead><tbody>
      <?php foreach ($data['accounts'] as $account): ?><tr>
        <td><?= e($account['name']) ?></td><td><?= e($account['username']) ?></td><td><?= e($account['role']) ?></td>
        <td><?= e($account['outlet_name'] !== null ? $account['outlet_department_name'] . ' / ' . $account['outlet_name'] : ($account['department_name'] ?? 'Entire property')) ?></td>
        <td><?= $account['active'] ? 'Active' : 'Disabled' ?></td><td>
        <?php if ($account['active'] && !$account['protected_role']): ?>
          <details><summary>Manage</summary><form method="post" class="manage">
            <?php formToken('rescope-account'); ?><input type="hidden" name="user_id" value="<?= e($account['id']) ?>">
            <?php $scope = $account['outlet_id'] !== null ? 'o:' . $account['outlet_id'] : ($account['department_id'] !== null ? 'd:' . $account['department_id'] : 'property'); ?>
            <label>Work scope<select name="scope" required><?php scopeOptions($data, $scope); ?></select></label>
            <?php confirmPassword(); ?><button>Update scope</button>
          </form><form method="post" class="manage">
            <input type="hidden" name="csrf" value="<?= e($csrf) ?>"><input type="hidden" name="user_id" value="<?= e($account['id']) ?>">
            <?php confirmPassword(); ?>
            <button class="quiet" type="submit" name="action" value="disable-account">Disable account</button>
            <label>Replacement password<input name="password" type="password" minlength="14" maxlength="72" autocomplete="new-password"></label>
            <button type="submit" name="action" value="reset-account">Reset password</button>
          </form></details>
        <?php else: ?>—<?php endif; ?>
        </td></tr><?php endforeach; ?>
      </tbody></table>
    </div></section>
    <?php elseif ($page === 'audit'): ?>
    <p>Review recent installation, identity and business-profile activity. All timestamps are UTC.</p>
    <section class="card scroll" role="region" aria-label="Activity log" tabindex="0"><table><caption>Latest 100 events</caption>
    <thead><tr><th>Time (UTC)</th><th>Actor</th><th>Action</th><th>Record ID</th></tr></thead><tbody>
    <?php foreach ($data['events'] as $event): ?><tr><td><?= e($event['occurred_at']) ?></td><td><?= e($event['username']) ?></td><td><?= e($event['action']) ?></td><td><?= e($event['subject_id']) ?></td></tr><?php endforeach; ?>
    </tbody></table></section>
    <?php else: ?><a href="?">Return to start</a><?php endif; ?>
  </main>
</div>
</body></html>
