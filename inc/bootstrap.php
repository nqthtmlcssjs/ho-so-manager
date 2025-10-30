<?php
// inc/bootstrap.php
declare(strict_types=1);
// Composer autoload (PhpSpreadsheet, etc.)
require_once __DIR__ . '/../vendor/autoload.php';

/* =========================
   1) BASE & DEBUG
   ========================= */
// Nếu app chạy ở http://localhost/ho-so-manager/ → BASE = '/ho-so-manager'
// Nếu app chạy ở root vhost (http://localhost/) → BASE = ''
if (!defined('BASE')) {
  define('BASE', '/ho-so-manager');
}

if (!defined('DEBUG')) {
  define('DEBUG', true);
}
if (DEBUG) {
  ini_set('display_errors', '1');
  error_reporting(E_ALL);
  ini_set('log_errors', '1');
  ini_set('error_log', __DIR__ . '/../php_error.log');
} else {
  ini_set('display_errors', '0');
  ini_set('log_errors', '1');
}

/* =========================
   2) SESSION
   ========================= */
if (session_status() !== PHP_SESSION_ACTIVE) {
  session_name('intra_sid');
  session_set_cookie_params([
    'lifetime' => 0,
    // cookie path theo BASE để mọi file trong project dùng chung session
    'path'     => BASE ?: '/',
    'secure'   => false, // true nếu dùng HTTPS
    'httponly' => true,
    'samesite' => 'Lax',
  ]);
  session_start();
}

/* =========================
   3) HELPERS CHUNG
   ========================= */
if (!function_exists('url_base')) {
  /**
   * url_base(): build URL an toàn
   * - absolute URL (http/https)  -> giữ nguyên
   * - absolute path bắt đầu "/"  -> giữ nguyên
   * - relative path               -> ghép với BASE
   */
  function url_base(string $path = ''): string {
    $p = trim($path);
    if ($p === '') return BASE ?: '/';
    if (preg_match('~^https?://~i', $p)) return $p;
    if ($p[0] === '/') return $p;
    $base = rtrim((string)BASE, '/');
    $p    = ltrim($p, '/');
    return ($base === '' ? '/' : $base.'/') . $p;
  }
}
if (!function_exists('e')) {
  function e($v): string { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('flash_set')) {
  function flash_set(string $type, string $msg): void { $_SESSION['flash_'.$type] = $msg; }
}
if (!function_exists('flash_get')) {
  function flash_get(string $type): string {
    $k = 'flash_'.$type;
    $m = (string)($_SESSION[$k] ?? '');
    unset($_SESSION[$k]);
    return $m;
  }
}
if (!function_exists('redirect')) {
  /**
   * redirect(): không nhân đôi BASE
   */
  function redirect(string $to): never {
    $loc = $to;
    if (!preg_match('~^https?://~i', $to)) {
      if (!isset($to[0]) || $to[0] !== '/') $loc = url_base($to);
    }
    header('Location: ' . $loc);
    exit;
  }
}
if (!function_exists('json_response')) {
  function json_response(int $code, array $payload): never {
    http_response_code($code);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
  }
}

/* =========================
   4) DB (PDO)
   ========================= */
if (!function_exists('db')) {
  function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $dsn  = "mysql:host=127.0.0.1;port=3306;dbname=ho_so_manager;charset=utf8mb4";
    $user = 'root'; $pass = '';
    $opt  = [
      PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
      PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
      PDO::ATTR_EMULATE_PREPARES   => false,
    ];
    $pdo = new PDO($dsn, $user, $pass, $opt);
    return $pdo;
  }
}

/* =========================
   5) CSRF
   ========================= */
if (!function_exists('csrf_token')) {
  function csrf_token(): string {
    if (empty($_SESSION['csrf_token'])) {
      $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string)$_SESSION['csrf_token'];
  }
}
if (!function_exists('csrf_field')) {
  function csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="'.e(csrf_token()).'">';
  }
}
/**
 * csrf_verify:
 * - Cho phép truyền $token; nếu null sẽ lấy từ $_POST['csrf_token']
 * - $throw=true: sai token sẽ 400 + exit
 * - $throw=false: trả về true/false để tự xử lý
 */
if (!function_exists('csrf_verify')) {
  function csrf_verify(?string $token = null, bool $throw = true): bool {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if ($method !== 'POST') return true;
    $tok  = $token ?? (string)($_POST['csrf_token'] ?? '');
    $sess = (string)($_SESSION['csrf_token'] ?? '');
    $ok   = ($tok && $sess && hash_equals($sess, $tok));
    if (!$ok && $throw) {
      http_response_code(400);
      exit('CSRF token không hợp lệ.');
    }
    return $ok;
  }
}

/* =========================
   6) AUTH & ACL
   ========================= */
if (!function_exists('current_user')) {
  function current_user(): array { return (array)($_SESSION['user'] ?? []); }
}
if (!function_exists('user_id')) {
  function user_id(): int { return (int)((current_user()['id'] ?? 0)); }
}
if (!function_exists('user_role')) {
  function user_role(): string { return strtolower((string)(current_user()['role'] ?? 'user')); }
}
if (!function_exists('require_login')) {
  function require_login(): void {
    if (empty($_SESSION['user'])) { redirect('login.php'); }
  }
}
if (!function_exists('require_role')) {
  function require_role(string $role): void {
    require_login();
    if (user_role() !== strtolower($role)) {
      http_response_code(403);
      echo '<h1>403</h1><p>Bạn không có quyền truy cập trang này.</p>';
      exit;
    }
  }
}
if (!function_exists('can')) {
  function can(string $resource, ?string $action = null): bool {
    if (user_role() === 'admin') return true;
    $key = $action ? "$resource:$action" : $resource;
    $perms = $_SESSION['perms'] ?? [];
    return is_array($perms) && in_array($key, $perms, true);
  }
}
if (!function_exists('require_perm')) {
  function require_perm(string $resource, string $action = 'view'): void {
    require_login();
    if (user_role() === 'admin') return;
    if (!can($resource, $action)) {
      http_response_code(403);
      echo '<h1>403</h1><p>Bạn không có quyền truy cập: '.e("$resource:$action").'</p>';
      exit;
    }
  }
}

/* =========================
   7) LOG/AUDIT
   ========================= */
if (!function_exists('audit')) {
  function audit(string $event, array $data = []): void {
    if (DEBUG) error_log('[AUDIT] '.$event.' '.json_encode($data, JSON_UNESCAPED_UNICODE));
  }
}
