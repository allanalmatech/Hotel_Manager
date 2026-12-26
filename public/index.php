<?php
declare(strict_types=1);

use Hms\Catalog;
use Hms\Books;
use Hms\Db;
use Hms\Finance;
use Hms\Mailer;
use Hms\Pdf;
use Hms\Platform;
use Hms\Pos;
use Hms\Rejected;
use Hms\Reports;
use Hms\Updates;
use Hms\Visits;
use Hms\Smtp;
use Hms\Stays;
use function Hms\input;

require __DIR__ . '/../app/maintenance.php';
require __DIR__ . '/../app/Core.php';
require __DIR__ . '/../app/Organization.php';
require __DIR__ . '/../app/Demo.php';
require __DIR__ . '/../app/Money.php';
require __DIR__ . '/../app/Books.php';
require __DIR__ . '/../app/Catalog.php';
require __DIR__ . '/../app/Pos.php';
require __DIR__ . '/../app/Stays.php';
require __DIR__ . '/../app/Visits.php';
require __DIR__ . '/../app/Finance.php';
require __DIR__ . '/../app/Reports.php';
require __DIR__ . '/../app/Pdf.php';
require __DIR__ . '/../app/Updates.php';
require __DIR__ . '/../app/Platform.php';
require __DIR__ . '/../app/Themes.php';
require __DIR__ . '/../app/Smtp.php';
require __DIR__ . '/../app/Mailer.php';

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; connect-src 'self'; font-src 'self'; img-src 'self' blob:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

/** The POS submits in the background so that a lost connection never loses the basket. */
function wantsJson(): bool
{
    return ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json';
}

function queryId(string $key): int
{
    $value = $_GET[$key] ?? '';
    return is_string($value) && preg_match('/^[1-9][0-9]{0,8}$/D', $value) ? (int)$value : 0;
}

function queryText(string $key, string $pattern): string
{
    $value = $_GET[$key] ?? '';
    return is_string($value) && preg_match($pattern, trim($value)) ? trim($value) : '';
}

function queryDate(string $key): string
{
    $value = queryText($key, '/^20[0-9]{2}-[0-9]{2}-[0-9]{2}$/D');
    return $value !== '' && checkdate((int)substr($value, 5, 2), (int)substr($value, 8, 2), (int)substr($value, 0, 4)) ? $value : '';
}

/** Sends a file for saving. It never opens inside the application. */
function download(string $name, string $type, string $content): void
{
    header('Content-Type: ' . $type);
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) . '"');
    header('Content-Length: ' . strlen($content));
    exit($content);
}

function go(string $page): void
{
    if (wantsJson()) {
        header('Content-Type: application/json');
        exit(json_encode(['next' => '?page=' . $page], JSON_THROW_ON_ERROR));
    }
    header('Location: ?page=' . $page, true, 303);
    exit;
}

// Page => label, permission (any one of a list), menu icon. Pages without an icon stay out of the menu.
$pages = [
    'home' => ['Home', 'workspace.view', 'home'],
    'pos' => ['Sell', 'orders.create', 'pos'],
    'orders' => ['Orders', ['orders.create', 'payments.collect', 'orders.cancel.approve', 'refunds.execute'], 'list'],
    'order' => ['Order', ['orders.create', 'payments.collect', 'orders.cancel.approve', 'refunds.execute'], ''],
    'receipt' => ['Receipt', 'payments.collect', ''],
    'till' => ['My till', ['payments.collect', 'refunds.execute', 'tills.review'], 'till'],
    'rooms' => ['Rooms', ['bookings.manage', 'rooms.clean'], 'bed'],
    'bookings' => ['Bookings', 'bookings.manage', 'event'],
    'book' => ['New guest or booking', 'bookings.manage', ''],
    'stay' => ['Booking', ['bookings.manage', 'refunds.execute', 'orders.cancel.approve'], ''],
    'times' => ['Service times', ['sessions.manage', 'catalog.manage'], 'clock'],
    'visit' => ['Visit', 'sessions.manage', ''],
    'timesetup' => ['Set up service times', 'catalog.manage', ''],
    'sales' => ['Sales', 'reports.view', 'chart'],
    'reports' => ['Reports & ledgers', ['reports.view', 'ledgers.view'], 'trend'],
    'mail' => ['Reports by email', 'reports.send', 'send'],
    'expenses' => ['Expenses', ['expenses.record', 'expenses.approve', 'ledgers.view'], 'bill'],
    'expense' => ['Expense', ['expenses.record', 'expenses.approve', 'ledgers.view'], ''],
    'paper' => ['Receipt or invoice', ['expenses.record', 'expenses.approve', 'ledgers.view'], ''],
    'banking' => ['Banking', ['money.move', 'expenses.approve'], 'bank'],
    'budgets' => ['Budgets & closing', 'books.close', 'scale'],
    'stock' => ['Stock', ['stock.adjust', 'stock.request'], 'box'],
    'catalog' => ['Products & services', ['catalog.manage', 'catalog.propose'], 'tag'],
    'image' => ['Picture', 'workspace.view', ''],
    'roomsetup' => ['Room setup', 'rooms.manage', 'bed'],
    'business' => ['Business profile', 'property.manage', 'building'],
    'organization' => ['Departments & outlets', 'property.manage', 'map'],
    'accounts' => ['Staff accounts', 'accounts.manage', 'people'],
    'roles' => ['Roles', 'roles.create', 'shield'],
    'demo' => ['Demo mode', 'accounts.manage', 'eye'],
    'updates' => ['Updates', 'accounts.manage', 'download'],
    'audit' => ['Activity log', 'audit.view', 'clock'],
    'theme' => ['Look and colours', 'workspace.view', 'palette'],
    'password' => ['Password', 'workspace.view', 'key'],
];
$page = 'unavailable';
$errorMessage = '';
$user = $property = null;
$flash = '';
$csrf = '';
$data = [];
$pos = null;
$theme = Hms\Themes::FALLBACK;
$finance = null;
$stays = null;
$visits = null;

try {
    $secure = !empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off';
    $localHost = preg_match('/^(?:localhost|127\.0\.0\.1|\[::1\])(?::[0-9]{1,5})?$/iD', $_SERVER['HTTP_HOST'] ?? '');
    $localClient = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    if (!$secure && !(getenv('HMS_ALLOW_LOOPBACK_HTTP') === '1' && $localHost && $localClient)) {
        throw new Rejected('Use the HTTPS address for this installation.', 403);
    }
    session_name($secure ? '__Host-HMS' : 'HMS_LOCAL');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_set_cookie_params(['path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
    $csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(32));

    $db = new Db();
    $platform = new Platform($db);
    $installed = $platform->installed();
    $user = $installed ? $platform->currentUser() : null;
    $theme = $installed ? $platform->theme($user) : $theme;
    if (!Platform::canManageDemo($user)) {
        unset($pages['demo']);
    }
    if (!Updates::allowed($user)) {
        unset($pages['updates']);
    }
    if (!empty($user['demo_account'])) {
        unset($pages['password'], $pages['theme']);
    }
    $csrf = $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $requested = $_GET['page'] ?? ($installed ? ($user ? 'home' : 'login') : 'setup');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'HEAD', 'POST'], true)) {
        header('Allow: GET, HEAD, POST');
        throw new Rejected('Method not allowed.', 405);
    }

    if (!$installed) {
        $page = 'setup';
        if ($requested !== 'setup') {
            $page = 'unavailable';
            throw new Rejected('Complete installation first.', 404);
        }
    } elseif ($requested === 'setup') {
        throw new Rejected('Setup is no longer available.', 404);
    } elseif ($requested === 'address') {
        // Opened from a message, with or without being signed in. Opening the link changes nothing; the button does.
        $user = null;
        $page = 'address';
        $do = queryText('do', '/^(confirm|stop)$/D');
        $key = queryText('key', '/^[0-9a-f]{32,64}$/D');
        $data = $do === '' && isset($_SESSION['answered']) ? ['done' => $_SESSION['answered']] : ['do' => $do, 'person' => (new Mailer($db))->person($do, queryId('id'), $key)];
        if (!isset($data['done']) && !$data['person']) {
            throw new Rejected('This link is no longer valid. Ask the hotel to send a new one.', 404);
        }
    } elseif (!$user) {
        if ($requested !== 'login') {
            if ($method === 'POST') {
                throw new Rejected('Sign in before submitting changes.', 403);
            }
            go('login');
        }
        $page = 'login';
        $data['demo_profiles'] = $platform->publicDemoProfiles();
    } else {
        if ($requested === 'login') {
            go('home');
        }
        if (!is_string($requested) || !isset($pages[$requested])) {
            throw new Rejected('Page not found.', 404);
        }
        if (!Platform::allows($user, $pages[$requested][1], (int)$user['property_id'])) {
            throw new Rejected('You do not have permission for this page.', 403);
        }
        $page = $requested;
        $property = $platform->business($user);
        if ($page === 'accounts') {
            $data = $platform->organization($user) + ['accounts' => $platform->accounts($user), 'roles' => $platform->roles($user)];
        } elseif ($page === 'home' || $page === 'organization') {
            $data = $platform->organization($user);
        } elseif ($page === 'catalog') {
            $catalog = new Catalog($db);
            $data = $platform->organization($user) + ['categories' => $catalog->categories((int)$property['id']), 'items' => $catalog->items((int)$property['id'], Platform::allows($user, 'catalog.manage', (int)$property['id']) ? null : (int)$user['id']), 'edit' => queryId('item')];
        } elseif ($page === 'stock') {
            $catalog = new Catalog($db);
            $ids = array_map('intval', array_column($platform->organization($user)['outlets'], 'id'));
            $adjust = Platform::allows($user, 'stock.adjust', (int)$property['id']);
            $data = ['stock' => $catalog->stock((int)$property['id'], $ids), 'movements' => $adjust ? $catalog->movements((int)$property['id'], $ids) : [],
                'requests' => $catalog->requests((int)$property['id'], $ids, $adjust ? null : (int)$user['id'])];
        } elseif ($page === 'image' && $method !== 'POST') {
            session_write_close();
            $jpeg = (new Catalog($db))->image((int)$property['id'], queryId('id'));
            if ($jpeg === null) {
                throw new Rejected('Picture not found.', 404);
            }
            header('Content-Type: image/jpeg');
            header('Cache-Control: private, max-age=31536000, immutable');
            exit($jpeg);
        } elseif ($page === 'roles') {
            $data = ['roles' => $platform->roles($user)];
        } elseif ($page === 'updates') {
            $data = (new Updates())->view();
        } elseif ($page === 'audit') {
            $data = ['events' => $platform->events($user)];
        }
    }

    if ($user && $property && empty($user['demo_account'])) {
        $outlets = $platform->organization($user)['outlets'];
        $stays = new Stays($db, $user, $property, $outlets);
        $stays->catchUp();
        $visits = new Visits($db, $user, $property, $outlets);
        $today = (new Books($db))->today((int)$property['id']);
        if ($page === 'times') {
            $services = $visits->services();
            $service = array_column($services, null, 'id')[queryId('service')] ?? $services[0] ?? null;
            $day = queryDate('day') ?: $today;
            $find = is_string($_GET['find'] ?? null) && mb_check_encoding($_GET['find'], 'UTF-8') ? mb_substr(trim($_GET['find']), 0, 60) : '';
            $looks = Platform::allows($user, 'sessions.manage', (int)$property['id']);
            $data = ['services' => $services, 'service' => $service, 'day' => $day, 'today' => $today, 'slots' => $service && $looks ? $visits->day($service, $day) : [], 'inside' => $looks ? $visits->inside() : [],
                'time' => queryText('time', '/^[0-2][0-9]:[0-5][0-9]$/D'), 'find' => $find, 'found' => $find !== '' && $looks ? $visits->find($find) : [], 'guests' => Stays::inHouse($db, (int)$property['id'])];
            if (count($data['found']) === 1 && $method === 'GET') {
                go('visit&id=' . $data['found'][0]['id']);
            }
        } elseif ($page === 'visit') {
            $data = $visits->visit(queryId('id'));
            $day = queryDate('day') ?: max(substr($data['starts'], 0, 10), $today);
            $service = array_column($visits->services(), null, 'id')[$data['service_id']] ?? null;
            $data += ['day' => $day, 'today' => $today, 'slots' => $service && $data['status'] === 'booked' ? $visits->day($service, $day) : []];
        } elseif ($page === 'timesetup') {
            $data = ['services' => $visits->services(true), 'candidates' => $visits->candidates(), 'outlets' => $outlets];
        } elseif ($page === 'rooms') {
            $show = queryText('show', '/^(free|arriving|leaving|dirty)$/D');
            $data = ['rooms' => $stays->rooms(), 'today' => $today, 'show' => $show];
        } elseif ($page === 'bookings') {
            $from = queryDate('from') ?: (new DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
            $to = (new DateTimeImmutable($from))->modify('+13 days')->format('Y-m-d');
            $find = is_string($_GET['find'] ?? null) && mb_check_encoding($_GET['find'], 'UTF-8') ? mb_substr(trim($_GET['find']), 0, 60) : '';
            $data = ['from' => $from, 'to' => $to, 'today' => $today, 'rooms' => $stays->rooms(), 'nights' => $stays->calendar($from, $to), 'find' => $find, 'found' => $find === '' ? [] : $stays->find($find)];
        } elseif ($page === 'book') {
            $arrive = max(queryDate('arrive') ?: $today, $today);
            $leave = queryDate('leave');
            $leave = $leave > $arrive ? $leave : (new DateTimeImmutable($arrive))->modify('+1 day')->format('Y-m-d');
            $data = ['arrive' => $arrive, 'leave' => $leave, 'today' => $today, 'free' => $stays->free($arrive, $leave), 'room' => queryId('room')];
        } elseif ($page === 'stay') {
            $data = $stays->booking(queryId('id'));
            $data += ['today' => $today, 'outlets' => array_column($outlets, 'id'), 'free' => in_array($data['status'], ['held', 'booked', 'in'], true) ? $stays->free(max($data['arrive'], $today), max($data['leave'], (new DateTimeImmutable(max($data['arrive'], $today)))->modify('+1 day')->format('Y-m-d')), (int)$data['id']) : []];
        } elseif ($page === 'roomsetup') {
            $data = ['types' => $stays->types(), 'rooms' => $stays->rooms(true), 'closures' => $stays->closures(), 'outlets' => $outlets, 'today' => $today];
        }
    }

    if ($user && $property && Platform::allows($user, [...$pages['orders'][1], ...$pages['till'][1], 'reports.view'], (int)$property['id'])) {
        $pos = new Pos($db, $user, $property, $platform->organization($user)['outlets']);
        if ($page === 'pos') {
            $outlets = $platform->organization($user)['outlets'];
            $chosen = isset($_GET['outlet']) ? queryId('outlet') : ($_SESSION['outlet'] ?? 0);
            if (!in_array($chosen, $pos->outletIds(), true)) {
                $chosen = count($outlets) === 1 ? (int)$outlets[0]['id'] : 0;
            }
            $_SESSION['outlet'] = $chosen;
            $data = ['guests' => Stays::inHouse($db, (int)$property['id']), 'outlets' => $outlets, 'outlet' => $chosen, 'menu' => $chosen ? (new Catalog($db))->menu((int)$property['id'], $chosen) : [], 'shift' => $pos->openShift(),
                'timed' => $visits && Platform::allows($user, 'sessions.manage', (int)$property['id']) ? array_filter($visits->services(), static fn(array $service): bool => (int)$service['outlet_id'] === $chosen) : []];
        } elseif ($page === 'orders') {
            $view = $_GET['show'] ?? 'today';
            $data = ['view' => is_string($view) && in_array($view, ['today', 'unpaid', 'cancel', 'refund', 'find'], true) ? $view : 'today'];
            $paidBy = queryText('method', '/^[a-z_]{1,20}$/D');
            $data['find'] = ['number' => queryText('number', '/^R?[0-9]{1,9}$/Di'), 'from' => queryDate('from'), 'to' => queryDate('to'),
                'method' => isset(Pos::METHODS[$paidBy]) ? $paidBy : '', 'sheet' => queryId('sheet') ?: 1];
            $data['orders'] = $pos->orders($data['view'], $data['view'] === 'find' ? $data['find'] : []);
            $data['sum'] = $data['view'] === 'find' ? $pos->ordersTotal($data['find']) : null;
        } elseif ($page === 'sales') {
            $today = $pos->businessDate();
            $to = queryDate('to') ?: $today;
            $from = min(queryDate('from') ?: substr($today, 0, 8) . '01', $to);
            $data = $pos->sales($from, $to) + ['from' => $from, 'to' => $to];
        } elseif ($page === 'order') {
            $data = $pos->order(queryId('id')) + ['shift' => $pos->openShift()];
        } elseif ($page === 'stay') {
            $data['shift'] = $pos->openShift();
        } elseif ($page === 'receipt') {
            $data = $pos->receipt(queryId('id'));
            // One-time: reloading the page prints a copy, never a second original.
            $data['print'] = $method === 'GET' && ($_SESSION['print'][0] ?? 0) === (int)$data['id'] ? $_SESSION['print'][1] : '';
            unset($_SESSION['print']);
        } elseif ($page === 'till') {
            $data = ['shift' => $pos->openShift(), 'shifts' => $pos->shifts(), 'outlets' => $platform->organization($user)['outlets']];
            $data['totals'] = $data['shift'] ? $pos->shiftTotals((int)$data['shift']['id']) : [];
        }
    }

    if ($user && $property && Platform::allows($user, [...$pages['expenses'][1], ...$pages['banking'][1], 'reports.view', 'books.close'], (int)$property['id'])) {
        $places = $platform->organization($user);
        $finance = new Finance($db, $user, $property, $places['departments']);
        $books = new Books($db);
        $today = $books->today((int)$property['id']);
        $to = queryDate('to') ?: $today;
        $from = min(queryDate('from') ?: substr($today, 0, 8) . '01', $to);
        if ($page === 'expenses') {
            $status = queryText('status', '/^(asked|approved)$/D');
            $data = ['find' => ['from' => $from, 'to' => $to, 'category' => queryId('category'), 'status' => $status, 'sheet' => queryId('sheet') ?: 1], 'today' => $today, 'departments' => $places['departments'],
                'categories' => $finance->categories(), 'check' => Platform::allows($user, 'expenses.approve', (int)$property['id']) ? $finance->worthChecking() : [],
                'budgets' => $finance->wholeHotel() && Platform::allows($user, ['expenses.approve', 'ledgers.view'], (int)$property['id']) ? $finance->budgets($today) : [], 'shift' => $pos?->openShift()];
            $data['expenses'] = $finance->expenses($data['find']);
        } elseif ($page === 'expense') {
            $data = $finance->expense(queryId('id')) + ['shift' => $pos?->openShift()];
        } elseif ($page === 'paper' && $method !== 'POST') {
            $file = $finance->paper(queryId('id'));
            download('expense-' . queryId('id') . ($file['mime'] === 'application/pdf' ? '.pdf' : '.jpg'), $file['mime'], $file['data']);
        } elseif ($page === 'banking') {
            $data = ['moves' => $finance->moves(), 'today' => $today, 'money' => Platform::allows($user, 'ledgers.view', (int)$property['id']) ? $books->money((int)$property['id']) : []];
        } elseif ($page === 'budgets') {
            $data = ['budgets' => $finance->budgets($today), 'today' => $today];
        } elseif ($page === 'reports') {
            $reports = new Reports($db, $user, $property, $places['outlets']);
            $available = $reports->available();
            $name = queryText('report', '/^[a-z]{1,20}$/D');
            $name = isset($available[$name]) ? $name : (string)array_key_first($available);
            $chosen = is_array($_GET['categories'] ?? null) ? array_values(array_unique(array_filter(array_map(static fn($id): int => is_string($id) && preg_match('/^[1-9][0-9]{0,8}$/D', $id) ? (int)$id : 0, $_GET['categories'])))) : [];
            $filter = ['from' => $from, 'to' => $to, 'account' => queryId('account'), 'department' => queryId('department'), 'categories' => array_slice($chosen, 0, 100)];
            $report = $reports->make($name, $filter);
            $format = queryText('format', '/^(pdf|csv)$/D');
            if ($format !== '' && $method !== 'POST') {
                $file = strtolower($report['title']) . '-' . $filter['from'] . '-' . $filter['to'] . '.' . $format;
                $made = 'Made ' . (new DateTimeImmutable('now', new DateTimeZone($property['timezone'])))->format('j M Y, H:i') . ' by ' . $user['name'] . '. Amounts in ' . $property['currency'] . '.';
                $format === 'csv' ? download($file, 'text/csv; charset=UTF-8', $reports->csv($report)) : download($file, 'application/pdf', Pdf::render($reports->text($report), $property['name'], $made));
            }
            $data = ['name' => $name, 'available' => $available, 'filter' => $filter, 'report' => $reports->text($report), 'today' => $today, 'departments' => $places['departments'],
                'accounts' => $name === 'ledger' ? $books->accounts((int)$property['id']) : [], 'categories' => $name === 'services' ? (new Catalog($db))->categories((int)$property['id']) : []];
        }
    }

    if ($page === 'mail' && $user && $property) {
        $reports = (new Reports($db, $user, $property, $platform->organization($user)['outlets']))->available();
        $mailer = new Mailer($db);
        $data = ['reports' => $reports, 'ready' => Smtp::configured() !== null, 'schedules' => $mailer->schedules((int)$property['id'], $reports), 'sends' => $mailer->sends((int)$property['id'], $reports),
            'categories' => (new Catalog($db))->categories((int)$property['id']), 'today' => (new Books($db))->today((int)$property['id'])];
    }

    if ($method === 'POST') {
        $submitted = $_POST['csrf'] ?? null;
        if (!is_string($submitted) || !hash_equals($csrf, $submitted)) {
            throw new Rejected('This form has expired. Reload the page and try again.', 403);
        }
        $action = input('action', 40);
        if ($page === 'setup' && $action === 'install') {
            $platform->install();
            $_SESSION['flash'] = 'Business created. Sign in with your Super Admin account.';
            go('login');
        }
        if ($page === 'login' && $action === 'login') {
            $platform->login($_SERVER['REMOTE_ADDR'] ?? 'unknown');
            go('home');
        }
        if ($page === 'address' && $action === $data['do']) {
            $_SESSION['answered'] = (new Mailer($db))->answer($action, queryId('id'), $key);
            go('address');
        }
        if (!$user) {
            throw new Rejected('Unknown action.', 404);
        }
        if ($page === 'mail' && in_array($action, Mailer::ACTIONS, true)) {
            $_SESSION['flash'] = $mailer->action($action, $user, $property, $reports);
            go('mail');
        }
        if (isset(Pos::ACTIONS[$action])) {
            if (!$pos) {
                throw new Rejected('You do not have permission for this action.', 403);
            }
            $next = $pos->action($action);
            $_SESSION['print'] = $pos->print;
            go($next);
        }
        if (isset(Stays::ACTIONS[$action])) {
            if (!$stays) {
                throw new Rejected('You do not have permission for this action.', 403);
            }
            $next = $stays->action($action);
            if ($stays->print) {
                $_SESSION['print'] = $stays->print;
            } else {
                $_SESSION['flash'] = 'Saved.';
            }
            go($next);
        }
        if (isset(Visits::ACTIONS[$action])) {
            if (!$visits) {
                throw new Rejected('You do not have permission for this action.', 403);
            }
            $next = $visits->action($action);
            $_SESSION['flash'] = 'Saved.';
            go($next);
        }
        if (isset(Finance::ACTIONS[$action])) {
            if (!$finance) {
                throw new Rejected('You do not have permission for this action.', 403);
            }
            $next = $finance->action($action);
            $_SESSION['flash'] = 'Saved.';
            go($next);
        }
        $platform->action($action, $user);
        if ($action === 'logout' || $action === 'change-password') {
            session_regenerate_id(true);
            $_SESSION = $action === 'logout' ? [] : ['flash' => 'Password updated. Sign in again.'];
            go('login');
        }
        $_SESSION['flash'] = in_array($action, ['toggle-help', 'check-updates', 'install-update'], true) ? '' : 'Changes saved.';
        go($page . (in_array($page, ['order', 'receipt'], true) ? '&id=' . queryId('id') : ''));
    }
    $flash = $_SESSION['flash'] ?? '';
    unset($_SESSION['flash']);
} catch (Rejected $error) {
    http_response_code($error->status);
    if ($error->status === 429) {
        header('Retry-After: 900');
    }
    $errorMessage = $error->getMessage();
} catch (Throwable $error) {
    http_response_code(503);
    $requestId = bin2hex(random_bytes(8));
    error_log('[HMS ' . $requestId . '] ' . get_class($error) . ' (' . $error->getCode() . ')');
    $errorMessage = 'The application could not complete this request. Reference: ' . $requestId . '.';
    $page = 'unavailable';
}

if (wantsJson()) {
    header('Content-Type: application/json');
    exit(json_encode(['error' => $errorMessage], JSON_THROW_ON_ERROR));
}
$till = $pos?->openShift();
require __DIR__ . '/../app/views.php';
