<?php
declare(strict_types=1);

// CSRF chuẩn: field name = csrf_token
function csrf_field(): string {
  if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
  }
  $token = $_SESSION['csrf_token'];
  return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
}

function csrf_verify(): void {
  if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (empty($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
      http_response_code(400);
      exit('CSRF token không hợp lệ.');
    }
    // Tùy chọn: reset token sau khi dùng
    // unset($_SESSION['csrf_token']);
  }
}
