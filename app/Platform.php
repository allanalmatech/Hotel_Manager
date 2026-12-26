<?php
declare(strict_types=1);

namespace Hms;

final class Platform
{
    private const PERMISSIONS = [
        'workspace.view' => 'Open the workspace',
        'orders.create' => 'Take orders',
        'payments.collect' => 'Take payments and print receipts',
        'orders.cancel.request' => 'Ask for an order to be cancelled',
        'orders.cancel.approve' => 'Approve or reject cancellations',
        'refunds.execute' => 'Pay out refunds',
        'tills.review' => 'Review all till shifts',
        'bookings.manage' => 'Book rooms, and check guests in and out',
        'sessions.manage' => 'Book services by time, such as the sauna, and look after guests’ things',
        'rooms.clean' => 'See rooms to clean and mark them clean',
        'rooms.manage' => 'Set up rooms and their prices, and close rooms for repair',
        'reports.view' => 'See sales totals and profit',
        'stock.request' => 'Ask for stock to be added',
        'stock.adjust' => 'Receive and count stock, and approve stock requests',
        'catalog.propose' => 'Suggest new products for approval',
        'catalog.manage' => 'Manage products, services and prices',
        'expenses.record' => 'Record expenses and ask for approval',
        'expenses.approve' => 'Approve expenses and money moves',
        'money.move' => 'Record banking and other money moves',
        'ledgers.view' => 'See ledgers, profit and balance reports',
        'reports.send' => 'Send reports by email',
        'books.close' => 'Set budgets and spending limits, and close the books',
        'property.manage' => 'Edit business profile, departments and outlets',
        'accounts.manage' => 'Create, disable and reset staff accounts',
        'roles.create' => 'Create and edit custom roles',
        'audit.view' => 'Review activity log',
    ];
    /** Permissions that still work for staff limited to a department or outlet. Records are filtered to that scope. */
    private const SCOPED = ['workspace.view', 'orders.create', 'payments.collect', 'orders.cancel.request', 'orders.cancel.approve',
        'refunds.execute', 'tills.review', 'reports.view', 'stock.request', 'stock.adjust', 'catalog.propose', 'expenses.record', 'expenses.approve', 'money.move', 'bookings.manage', 'sessions.manage', 'rooms.clean'];
    private const TEMPLATES = [
        'Admin' => ['workspace.view', 'property.manage', 'audit.view', 'catalog.manage', 'stock.adjust', 'orders.create',
            'orders.cancel.request', 'orders.cancel.approve', 'tills.review', 'reports.view', 'expenses.record', 'expenses.approve', 'ledgers.view', 'reports.send', 'bookings.manage', 'sessions.manage', 'rooms.clean', 'rooms.manage'],
        'Manager' => ['workspace.view', 'reports.view', 'catalog.propose', 'stock.adjust', 'orders.create', 'payments.collect', 'orders.cancel.request',
            'orders.cancel.approve', 'refunds.execute', 'tills.review', 'expenses.record', 'expenses.approve', 'bookings.manage', 'sessions.manage', 'rooms.clean'],
        'Supervisor' => ['workspace.view', 'orders.create', 'orders.cancel.request', 'catalog.propose', 'stock.request', 'expenses.record', 'sessions.manage', 'rooms.clean'],
        'Receptionist' => ['workspace.view', 'orders.create', 'payments.collect', 'orders.cancel.request', 'catalog.propose', 'stock.request', 'expenses.record', 'money.move', 'bookings.manage', 'sessions.manage', 'rooms.clean'],
        'Cashier' => ['workspace.view', 'orders.create', 'payments.collect', 'orders.cancel.request', 'catalog.propose', 'stock.request', 'expenses.record', 'sessions.manage'],
        'Waiter' => ['workspace.view', 'orders.create', 'orders.cancel.request'],
        'General Staff' => ['workspace.view'],
        'Finance' => ['workspace.view', 'reports.view', 'refunds.execute', 'tills.review', 'expenses.record', 'expenses.approve', 'money.move', 'ledgers.view', 'books.close'],
        'Housekeeping' => ['workspace.view', 'rooms.clean'], 'HR' => ['workspace.view'],
        'Storekeeper' => ['workspace.view', 'stock.adjust', 'catalog.propose', 'expenses.record'],
    ];
    private Db $db;
    private Organization $organization;

    public function __construct(Db $db)
    {
        $this->db = $db;
        $this->organization = new Organization($db);
    }

    public static function permissions(): array
    {
        return self::PERMISSIONS;
    }

    public function installed(): bool
    {
        return !empty($this->db->one('SELECT installed_at FROM installation WHERE id = 1')['installed_at']);
    }

    public static function propertyInput(): array
    {
        $data = [input('business', 120), input('contact', 160, false), strtoupper(input('currency', 3)), input('timezone', 64)];
        if (!preg_match('/^[A-Z]{3}$/D', $data[2]) || !in_array($data[3], timezone_identifiers_list(), true)) {
            throw new Rejected('Enter a three-letter currency code and a valid IANA timezone.');
        }
        return $data;
    }

    public function install(): void
    {
        $token = input('setup_token', 64);
        $this->db->transaction(function () use ($token): void {
            $state = $this->db->one('SELECT installed_at, setup_hash, setup_expires > UTC_TIMESTAMP() AS valid FROM installation WHERE id = 1 FOR UPDATE');
            if (!$state || $state['installed_at'] || !$state['valid'] || !hash_equals((string)$state['setup_hash'], hash('sha256', $token))) {
                throw new Rejected('Setup token is invalid or expired. Run the preparation command to request a new one.', 403);
            }
            $this->db->run('INSERT INTO properties (id, name, contact, currency, timezone) VALUES (1, ?, ?, ?, ?)', self::propertyInput());
            (new Books($this->db))->seed(1);
            foreach (array_keys(self::PERMISSIONS) as $code) {
                $this->db->run('INSERT INTO permissions (code) VALUES (?)', [$code]);
            }
            $owner = $this->addRole(1, 'Super Admin', array_keys(self::PERMISSIONS), 1);
            foreach (self::TEMPLATES as $name => $grants) {
                $this->addRole(1, $name, $grants);
            }
            $this->db->run('INSERT INTO users (property_id, role_id, name, username, password_hash) VALUES (1, ?, ?, ?, ?)',
                [$owner, input('name', 100), username(), password_hash(password('password', true), PASSWORD_DEFAULT)]);
            $id = $this->db->id();
            if (Demo::available()) {
                $this->seedDemo();
            }
            $this->audit(1, $id, 'installation.complete', 1);
            $this->db->run('UPDATE installation SET setup_hash = NULL, setup_expires = NULL, installed_at = UTC_TIMESTAMP() WHERE id = 1');
        });
    }

    private function addRole(int $property, string $name, array $grants, int $protected = 0): int
    {
        $this->db->run('INSERT INTO roles (property_id, name, protected_role) VALUES (?, ?, ?)', [$property, $name, $protected]);
        $id = $this->db->id();
        foreach ($grants as $grant) {
            $this->db->run('INSERT INTO role_permissions (role_id, permission_code) VALUES (?, ?)', [$id, $grant]);
        }
        return $id;
    }

    private function seedDemo(): void
    {
        $role = $this->addRole(1, 'Demo Preview', ['workspace.view'], 1);
        foreach (Demo::profiles() as $profile) {
            $this->db->run('INSERT INTO departments (property_id, name) VALUES (1, ?)', [$profile['department']]);
            $department = $this->db->id();
            $this->db->run('INSERT INTO outlets (property_id, department_id, name) VALUES (1, ?, ?)', [$department, $profile['outlet']]);
            $outlet = $this->db->id();
            $this->db->run('INSERT INTO users (property_id, role_id, name, username, password_hash, outlet_id, demo_account) VALUES (1, ?, ?, ?, ?, ?, 1)',
                [$role, $profile['name'], $profile['username'], password_hash($profile['password'], PASSWORD_DEFAULT), $outlet]);
        }
        $this->db->run('UPDATE properties SET demo_preview = 1 WHERE id = 1');
    }

    private function demoEnabled(int $property): bool
    {
        return Demo::available() && !empty($this->db->one('SELECT demo_preview FROM properties WHERE id = ?', [$property])['demo_preview']);
    }

    public function publicDemoProfiles(): array
    {
        return $this->demoEnabled(1) ? Demo::profiles() : [];
    }

    public static function canManageDemo(?array $user): bool
    {
        return Demo::available() && $user && empty($user['demo_account']) && !empty($user['protected_role'])
            && self::allows($user, 'accounts.manage', (int)$user['property_id']);
    }

    private function audit(int $property, int $actor, string $event, int $subject): void
    {
        $this->db->run('INSERT INTO audit_events (property_id, actor_id, action, subject_id) VALUES (?, ?, ?, ?)', [$property, $actor, $event, $subject]);
    }

    private function loginQuota(string $name, string $address, int $accountLimit = 8): void
    {
        $limits = [hash('sha256', 'source:' . $address) => 30, hash('sha256', 'account:' . $name) => $accountLimit];
        ksort($limits);
        $this->db->transaction(function () use ($limits): void {
            foreach ($limits as $key => $limit) {
                $this->db->run('INSERT INTO login_limits (bucket, expires, attempts) VALUES (?, UTC_TIMESTAMP(), 0) ON DUPLICATE KEY UPDATE bucket = bucket', [$key]);
                $row = $this->db->one('SELECT attempts, expires > UTC_TIMESTAMP() AS valid FROM login_limits WHERE bucket = ? FOR UPDATE', [$key]);
                if ($row['valid'] && (int)$row['attempts'] >= $limit) {
                    throw new Rejected('Too many attempts. Try again in 15 minutes.', 429);
                }
                if ($row['valid']) {
                    $this->db->run('UPDATE login_limits SET attempts = attempts + 1 WHERE bucket = ?', [$key]);
                } else {
                    $this->db->run('UPDATE login_limits SET attempts = 1, expires = UTC_TIMESTAMP() + INTERVAL 15 MINUTE WHERE bucket = ?', [$key]);
                }
            }
        });
        if (random_int(1, 30) === 1) {
            $this->db->run('DELETE FROM login_limits WHERE expires < UTC_TIMESTAMP() - INTERVAL 1 HOUR LIMIT 1000');
        }
    }

    public function login(string $address): void
    {
        $name = username();
        $password = password();
        $this->loginQuota($name, $address);
        $user = $this->db->one('SELECT id, property_id, password_hash, active, session_version, demo_account FROM users WHERE username = ?', [$name]);
        // Unused timing hash for missing accounts; it is never accepted as a credential.
        $verified = password_verify($password, $user['password_hash'] ?? '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.');
        if (!$verified || !$user || !$user['active'] || ($user['demo_account'] && !$this->demoEnabled((int)$user['property_id']))) {
            throw new Rejected('Username or password is incorrect.', 401);
        }
        $this->db->transaction(function () use ($user, $password): void {
            $live = $this->db->one('SELECT password_hash, active, session_version FROM users WHERE id = ? FOR UPDATE', [(int)$user['id']]);
            if (!$live || !$live['active'] || (int)$live['session_version'] !== (int)$user['session_version'] || $live['password_hash'] !== $user['password_hash']) {
                throw new Rejected('Username or password is incorrect.', 401);
            }
            if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
                $this->db->run('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), (int)$user['id']]);
            }
            $this->audit((int)$user['property_id'], (int)$user['id'], 'session.login', (int)$user['id']);
        });
        session_regenerate_id(true);
        $_SESSION = ['uid' => (int)$user['id'], 'version' => (int)$user['session_version'],
            'started' => time(), 'seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
    }

    public function currentUser(): ?array
    {
        if (!isset($_SESSION['uid'])) {
            return null;
        }
        $user = $this->member($_SESSION['uid']);
        $now = time();
        if (!$user || ($user['demo_account'] && !$this->demoEnabled((int)$user['property_id'])) || (int)$user['session_version'] !== $_SESSION['version'] || $now - $_SESSION['seen'] > 1800 || $now - $_SESSION['started'] > 28800) {
            session_regenerate_id(true);
            $_SESSION = [];
            return null;
        }
        $_SESSION['seen'] = $now;
        return $user;
    }

    /** An active member of staff with their role and permissions, or null. */
    public function member(int $id): ?array
    {
        $user = $this->db->one('SELECT u.*, r.name AS role_name, r.protected_role FROM users u JOIN roles r ON r.id = u.role_id AND r.property_id = u.property_id WHERE u.id = ? AND u.active = 1', [$id]);
        if (!$user) {
            return null;
        }
        unset($user['password_hash']);
        return $user + ['grants' => $this->grants((int)$user['role_id'])];
    }

    private function grants(int $role): array
    {
        return array_column($this->db->all('SELECT permission_code FROM role_permissions WHERE role_id = ?', [$role]), 'permission_code');
    }

    /** @param string|string[] $permission any one of several permissions is enough */
    public static function allows(?array $user, string|array $permission, int $property): bool
    {
        if (is_array($permission)) {
            foreach ($permission as $one) {
                if (self::allows($user, $one, $property)) {
                    return true;
                }
            }
            return false;
        }
        return $user && (int)$user['property_id'] === $property && isset(self::PERMISSIONS[$permission])
            && ($permission === 'workspace.view' || empty($user['demo_account']))
            && (in_array($permission, self::SCOPED, true) || ($user['department_id'] === null && $user['outlet_id'] === null))
            && in_array($permission, $user['grants'], true);
    }

    /** Permissions this user may hand to a role: never more than their own. */
    public static function delegable(array $user): array
    {
        return array_values(array_diff(array_intersect(array_keys(self::PERMISSIONS), $user['grants']), ['workspace.view']));
    }

    private static function requestedGrants(array $user): array
    {
        $requested = $_POST['grants'] ?? [];
        $delegable = self::delegable($user);
        if (!is_array($requested) || count($requested) > count(self::PERMISSIONS)) {
            throw new Rejected('Invalid permission selection.');
        }
        foreach ($requested as $grant) {
            if (!is_string($grant) || !in_array($grant, $delegable, true)) {
                throw new Rejected('That permission cannot be delegated.', 403);
            }
        }
        return array_values(array_unique(['workspace.view', ...array_values($requested)]));
    }

    public function organization(array $user): array
    {
        return $this->organization->directory($user);
    }

    public function business(array $user): array
    {
        return $this->db->one('SELECT * FROM properties WHERE id = ?', [(int)$user['property_id']]);
    }

    /** Works before migration 006 too, because missing columns fall back to the built-in look. */
    public function theme(?array $user): string
    {
        $property = $this->db->one('SELECT * FROM properties WHERE id = ?', [(int)($user['property_id'] ?? 1)]);
        return Themes::pick($user['theme'] ?? null, $property['theme'] ?? null);
    }

    private function stepUp(array $user): void
    {
        $current = $this->db->one('SELECT password_hash FROM users WHERE id = ? AND active = 1', [(int)$user['id']]);
        if (!$current || !password_verify(password('confirm_password'), $current['password_hash'])) {
            throw new Rejected('Current password did not match.', 403);
        }
    }

    public function action(string $action, array $user): void
    {
        $property = (int)$user['property_id'];
        $actor = (int)$user['id'];
        $needed = match ($action) {
            'save-business', 'create-department', 'create-outlet', 'rename-department', 'rename-outlet' => 'property.manage',
            'create-role', 'update-role' => 'roles.create',
            'create-account', 'disable-account', 'reset-account', 'rescope-account', 'set-demo', 'check-updates', 'install-update' => 'accounts.manage',
            'add-starter-categories', 'save-category', 'decide-items' => 'catalog.manage',
            'save-item', 'withdraw-item' => ['catalog.manage', 'catalog.propose'],
            'adjust-stock', 'decide-stock' => 'stock.adjust',
            'request-stock' => 'stock.request',
            'set-business-theme' => 'property.manage',
            'change-password', 'logout', 'toggle-help', 'set-theme' => 'workspace.view',
            default => throw new Rejected('Unknown action.', 404),
        };
        if (!self::allows($user, $needed, $property)) {
            throw new Rejected('You do not have permission for this action.', 403);
        }
        if ((in_array($action, ['change-password', 'toggle-help', 'set-theme'], true) && $user['demo_account']) || ($action === 'set-demo' && !self::canManageDemo($user))
            || (in_array($action, ['check-updates', 'install-update'], true) && !Updates::allowed($user))) {
            throw new Rejected('This action is not available to this account.', 403);
        }
        if (in_array($action, ['change-password', 'create-role', 'update-role', 'create-account', 'disable-account', 'reset-account', 'rescope-account', 'set-demo', 'install-update'], true)) {
            $this->loginQuota('step-up:' . $actor, 'step-up:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'), 16);
        }
        $updateRequest = null;
        try {
            $this->db->retry(function () use ($action, $user, $actor, $property, &$updateRequest): void {
                // Serialize identity mutations and re-check the actor under the lock.
                $this->db->one('SELECT id FROM properties WHERE id = ? FOR UPDATE', [$property]);
                $live = $this->db->one('SELECT id FROM users WHERE id = ? AND active = 1 AND session_version = ?', [$actor, $_SESSION['version']]);
                if (!$live) {
                    throw new Rejected('Your session is no longer active.', 403);
                }
                $subject = $actor;
                switch ($action) {
                    case 'logout':
                        break;
                    case 'toggle-help':
                        $this->db->run('UPDATE users SET help_enabled = 1 - help_enabled WHERE id = ?', [$actor]);
                        break;
                    case 'set-theme':
                        $this->db->run('UPDATE users SET theme = ? WHERE id = ?', [($_POST['theme'] ?? '') === 'business' ? null : Themes::submitted(), $actor]);
                        break;
                    case 'set-business-theme':
                        $this->db->run('UPDATE properties SET theme = ? WHERE id = ?', [Themes::submitted(), $property]);
                        $subject = $property;
                        break;
                    case 'add-starter-categories':
                    case 'save-category':
                    case 'save-item':
                    case 'withdraw-item':
                    case 'decide-items':
                    case 'adjust-stock':
                    case 'request-stock':
                    case 'decide-stock':
                        $subject = (new Catalog($this->db))->write($action, $user, $this->business($user)['currency'],
                            array_map('intval', array_column($this->organization($user)['outlets'], 'id')));
                        break;
                    case 'set-demo':
                        $this->stepUp($user);
                        $enabled = input('demo_enabled', 1);
                        if (!in_array($enabled, ['0', '1'], true)) {
                            throw new Rejected('Invalid demo mode selection.');
                        }
                        if (!$this->db->one('SELECT id FROM users WHERE property_id = ? AND demo_account = 1 LIMIT 1', [$property])) {
                            throw new Rejected('Demo accounts must be initialized on a fresh demo installation.');
                        }
                        if ($enabled === '1') {
                            foreach (Demo::profiles() as $profile) {
                                $this->db->run('UPDATE users SET active = 1, password_hash = ?, session_version = session_version + 1 WHERE property_id = ? AND demo_account = 1 AND username = ?',
                                    [password_hash($profile['password'], PASSWORD_DEFAULT), $property, $profile['username']]);
                            }
                        } else {
                            $this->db->run('UPDATE users SET active = 0, session_version = session_version + 1 WHERE property_id = ? AND demo_account = 1', [$property]);
                        }
                        $this->db->run('UPDATE properties SET demo_preview = ? WHERE id = ?', [(int)$enabled, $property]);
                        $subject = (int)$enabled;
                        break;
                    case 'install-update':
                        $this->stepUp($user);
                        // no break
                    case 'check-updates':
                        $updateRequest = (new Updates())->validate($action);
                        break;
                    case 'change-password':
                        $this->stepUp($user);
                        $this->db->run('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?',
                            [password_hash(password('password', true), PASSWORD_DEFAULT), $actor]);
                        break;
                    case 'save-business':
                        $fields = self::propertyInput();
                        if ($fields[2] !== $this->business($user)['currency'] && $this->db->one('SELECT id FROM catalog_items WHERE property_id = ? LIMIT 1', [$property])) {
                            throw new Rejected('The currency cannot change once items have prices.', 409);
                        }
                        $this->db->run('UPDATE properties SET name = ?, contact = ?, currency = ?, timezone = ? WHERE id = ?', [...$fields, $property]);
                        $subject = $property;
                        break;
                    case 'create-department':
                    case 'create-outlet':
                    case 'rename-department':
                    case 'rename-outlet':
                        $subject = $this->organization->write($action, $property);
                        break;
                    case 'create-role':
                        $this->stepUp($user);
                        $subject = $this->addRole($property, input('role_name', 50), self::requestedGrants($user));
                        break;
                    case 'update-role':
                        $this->stepUp($user);
                        $subject = positiveId('role_id');
                        $role = $this->db->one('SELECT id FROM roles WHERE id = ? AND property_id = ? AND protected_role = 0', [$subject, $property]);
                        if (!$role || $subject === (int)$user['role_id'] || array_diff($this->grants($subject), $user['grants'])) {
                            throw new Rejected('That role cannot be changed.', 403);
                        }
                        $grants = self::requestedGrants($user);
                        $this->db->run('DELETE FROM role_permissions WHERE role_id = ?', [$subject]);
                        foreach ($grants as $grant) {
                            $this->db->run('INSERT INTO role_permissions (role_id, permission_code) VALUES (?, ?)', [$subject, $grant]);
                        }
                        break;
                    case 'create-account':
                        $this->stepUp($user);
                        $roleId = positiveId('role_id');
                        $role = $this->db->one('SELECT id FROM roles WHERE id = ? AND property_id = ? AND protected_role = 0', [$roleId, $property]);
                        if (!$role || array_diff($this->grants($roleId), $user['grants'])) {
                            throw new Rejected('That role cannot be assigned.', 403);
                        }
                        [$department, $outlet] = $this->organization->readScope($property);
                        $this->db->run('INSERT INTO users (property_id, role_id, name, username, password_hash, department_id, outlet_id) VALUES (?, ?, ?, ?, ?, ?, ?)',
                            [$property, $roleId, input('name', 100), username(), password_hash(password('password', true), PASSWORD_DEFAULT), $department, $outlet]);
                        $subject = $this->db->id();
                        break;
                    case 'disable-account':
                    case 'reset-account':
                    case 'rescope-account':
                        $this->stepUp($user);
                        $subject = positiveId('user_id');
                        $target = $this->db->one('SELECT u.role_id FROM users u JOIN roles r ON u.role_id = r.id WHERE u.id = ? AND u.property_id = ? AND u.active = 1 AND r.protected_role = 0', [$subject, $property]);
                        if (!$target || $subject === $actor || array_diff($this->grants((int)$target['role_id']), $user['grants'])) {
                            throw new Rejected('That account cannot be modified.', 403);
                        }
                        if ($action === 'disable-account') {
                            $this->db->run('UPDATE users SET active = 0, session_version = session_version + 1 WHERE id = ?', [$subject]);
                        } elseif ($action === 'reset-account') {
                            $this->db->run('UPDATE users SET password_hash = ?, session_version = session_version + 1 WHERE id = ?',
                                [password_hash(password('password', true), PASSWORD_DEFAULT), $subject]);
                        } else {
                            [$department, $outlet] = $this->organization->readScope($property);
                            $this->db->run('UPDATE users SET department_id = ?, outlet_id = ?, session_version = session_version + 1 WHERE id = ?',
                                [$department, $outlet, $subject]);
                        }
                        break;
                }
                $this->audit($property, $actor, $action, $subject);
            });
        } catch (\mysqli_sql_exception $error) {
            if ($error->getCode() === 1062) {
                throw new Rejected('That name or code is already in use.', 409);
            }
            throw $error;
        }
        if ($updateRequest) {
            // Only after the activity log entry is safely stored.
            (new Updates())->request($updateRequest);
        }
    }

    public function accounts(array $user): array
    {
        return $this->db->all('SELECT u.id, u.name, u.username, u.active, u.department_id, u.outlet_id, r.name AS role, r.protected_role,
            d.name AS department_name, o.name AS outlet_name, od.name AS outlet_department_name
            FROM users u JOIN roles r ON r.id = u.role_id
            LEFT JOIN departments d ON d.property_id = u.property_id AND d.id = u.department_id
            LEFT JOIN outlets o ON o.property_id = u.property_id AND o.id = u.outlet_id
            LEFT JOIN departments od ON od.property_id = o.property_id AND od.id = o.department_id
            WHERE u.property_id = ? ORDER BY u.id LIMIT 100', [(int)$user['property_id']]);
    }

    public function roles(array $user): array
    {
        $roles = $this->db->all('SELECT id, name FROM roles WHERE property_id = ? AND protected_role = 0 ORDER BY name', [(int)$user['property_id']]);
        foreach ($roles as &$role) {
            $role['grants'] = $this->grants((int)$role['id']);
        }
        return $roles;
    }

    public function events(array $user): array
    {
        return $this->db->all('SELECT a.*, u.username FROM audit_events a JOIN users u ON u.id = a.actor_id WHERE a.property_id = ? ORDER BY a.id DESC LIMIT 100', [(int)$user['property_id']]);
    }
}
