<?php
declare(strict_types=1);

/**
 * Guard nạp trước mọi file PHP (qua .htaccess).
 * - Chặn truy cập /inc/*
 * - Cho qua public pages (login, register, logout)
 * - Mọi trang khác: phải đăng nhập
 */

if (session_status() !== PHP_SESSION_ACTIVE) {
  session_name('intra_sid');
  session_start();
}
if (!defined('BASE')) define('BASE', '/ho-so-manager');

$PUBLIC = [
  BASE . '/login.php',
  BASE . '/register.php',
  BASE . '/logout.php',
  BASE . '/index.php',
];
$STATIC = [BASE . '/assets/', BASE . '/css/', BASE . '/js/'];

$path   = $_SERVER['SCRIPT_NAME'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

# 1) Chặn /inc
if (strpos($path, BASE . '/inc/') === 0) {
  http_response_code(403);
  exit('Forbidden');
}

# 2) Cho qua static
foreach ($STATIC as $dir) {
  if (strpos($path, $dir) === 0) return;
}

# 3) Cho qua public
if (in_array($path, $PUBLIC, true)) return;

# 4) Cần đăng nhập
if (empty($_SESSION['user'])) {
  if ($method === 'GET') {
    header('Location: ' . BASE . '/login.php');
  } else {
    http_response_code(401);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Bạn cần đăng nhập.';
  }
  exit;
}

/* 5) (Tùy chọn) Nếu muốn áp ACL tự động theo route, có thể require protect.php ở đây */
$protect = __DIR__ . '/protect.php';
if (is_file($protect)) require_once $protect;
