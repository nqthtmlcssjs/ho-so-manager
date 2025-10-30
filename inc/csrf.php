<?php
declare(strict_types=1);

// ===== CSRF core =====
function csrf_token(): string {
  if (session_status() !== PHP_SESSION_ACTIVE) session_start();
  if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
  }
  return $_SESSION['csrf'];
}

/**
 * Trả về TRUE nếu token hợp lệ.
 * Chấp nhận: POST['csrf'] hoặc POST['csrf_token'] hoặc header 'X-CSRF-Token'
 */
function csrf_check_bool(): bool {
  if (session_status() !== PHP_SESSION_ACTIVE) session_start();

  $tokenClient =
    $_POST['csrf'] ??
    $_POST['csrf_token'] ??
    ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');

  $tokenSess = $_SESSION['csrf'] ?? '';

  return $tokenClient !== '' && $tokenSess !== '' && hash_equals((string)$tokenSess, (string)$tokenClient);
}

/**
 * Dùng cho form bình thường (HTML). Nếu sai → 403 và thoát bằng text.
 */
function csrf_verify(): void {
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return; // chỉ kiểm tra POST
  if (!csrf_check_bool()) {
    http_response_code(403);
    exit('CSRF failed');
  }
}

/**
 * Dùng cho API trả JSON. Nếu sai → 403 và trả JSON.
 */
function csrf_verify_json(): void {
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return; // chỉ kiểm tra POST
  if (!csrf_check_bool()) {
    http_response_code(403);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => false, 'message' => 'Token CSRF không hợp lệ hoặc đã hết hạn']);
    exit;
  }
}

/**
 * Input hidden cho form HTML (name=csrf)
 */
function csrf_field(): string {
  return '<input type="hidden" name="csrf" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}
