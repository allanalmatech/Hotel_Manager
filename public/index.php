<?php
declare(strict_types=1);

use Hms\Db;
use Hms\Platform;
use Hms\Rejected;
use function Hms\input;

require __DIR__ . '/../app/Core.php';
require __DIR__ . '/../app/Organization.php';
require __DIR__ . '/../app/Demo.php';
require __DIR__ . '/../app/Platform.php';

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('Content-Type: text/html; charset=UTF-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

function go(string $page): void
{
    header('Location: ?page=' . $page, true, 303);
    exit;
}

$pages = [
    'home' => ['Workspace', 'workspace.view'],
    'business' => ['Business profile', 'property.manage'],
    'organization' => ['Departments & outlets', 'property.manage'],
    'accounts' => ['Staff accounts', 'accounts.manage'],
    'roles' => ['Custom roles', 'roles.create'],
    'demo' => ['Demo mode', 'accounts.manage'],
    'audit' => ['Activity log', 'audit.view'],
    'password' => ['Password', 'workspace.view'],
];
$page = 'unavailable';
$errorMessage = '';
$user = $property = null;
$flash = '';
$csrf = '';
$data = [];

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

    $platform = new Platform(new Db());
    $installed = $platform->installed();
    $user = $installed ? $platform->currentUser() : null;
    if (!Platform::canManageDemo($user)) {
        unset($pages['demo']);
    }
    if (!empty($user['demo_account'])) {
        unset($pages['password']);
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
        } elseif ($page === 'roles') {
            $data = ['roles' => $platform->roles($user)];
        } elseif ($page === 'audit') {
            $data = ['events' => $platform->events($user)];
        }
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
        if (!$user) {
            throw new Rejected('Unknown action.', 404);
        }
        $platform->action($action, $user);
        if ($action === 'logout' || $action === 'change-password') {
            session_regenerate_id(true);
            $_SESSION = $action === 'logout' ? [] : ['flash' => 'Password updated. Sign in again.'];
            go('login');
        }
        $_SESSION['flash'] = 'Changes saved.';
        go($page);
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

require __DIR__ . '/../app/views.php';
