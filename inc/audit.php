<?php
// inc/audit.php
declare(strict_types=1);

function audit(string $action, array $data=[]): void {
  try {
    $pdo = db();
    $stmt = $pdo->prepare('INSERT INTO audit_log (action, data_json, user_id, created_at) VALUES (?, ?, ?, NOW())');
    $uid = $_SESSION['user']['id'] ?? null;
    $stmt->execute([$action, json_encode($data, JSON_UNESCAPED_UNICODE), $uid]);
  } catch (Throwable $e) {
    if (defined('DEBUG') && DEBUG) error_log('AUDIT ERROR: ' . $e->getMessage());
  }
}
