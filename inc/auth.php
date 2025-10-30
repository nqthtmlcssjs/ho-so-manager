<?php
// inc/auth.php
declare(strict_types=1);

function require_login(): void {
  if (empty($_SESSION['user'])) {
    header('Location: ' . BASE . '/login.php');
    exit;
  }
}
function require_role(string $role): void {
  if (empty($_SESSION['user']) || ($_SESSION['user']['role'] ?? 'user') !== $role) {
    http_response_code(403);
    exit('Truy cập bị từ chối');
  }
}
