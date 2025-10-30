<?php
// return_gcn_vp.php — Ghi nhận trả lại GCN cho VP ĐKĐ (không dùng cột trang_thai)
// - Input: csrf / csrf_token, ho_so_id, ngay_tra_lai (Y-m-d), ly_do (optional), gcn_ids[] (optional)
// - Nếu không gửi gcn_ids[] -> mặc định trả lại TẤT CẢ GCN thuộc hồ sơ
// - Ghi vào vanphong_tra_lai_vp(gcn_id, ho_so_id, ngay_tra_lai, ly_do, nguoi_thuc_hien)
// - Khuyến nghị UNIQUE (gcn_id, ngay_tra_lai) để chống ghi trùng cùng ngày.

declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';

// ===== Polyfill: đảm bảo luôn có csrf_verify_json() =====
if (!function_exists('csrf_verify_json')) {
  if (!function_exists('csrf_check_bool')) {
    function csrf_check_bool(): bool {
      if (session_status() !== PHP_SESSION_ACTIVE) session_start();
      $client = $_POST['csrf'] ?? ($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
      $sess   = $_SESSION['csrf'] ?? '';
      return $client !== '' && $sess !== '' && hash_equals((string)$sess, (string)$client);
    }
  }
  function csrf_verify_json(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') return;
    // Nếu dự án đã có csrf_verify(), tận dụng:
    if (function_exists('csrf_verify')) {
      csrf_verify(); // sẽ exit 403 nếu fail
      return;
    }
    // Fallback tự kiểm:
    if (!csrf_check_bool()) {
      http_response_code(403);
      header('Content-Type: application/json; charset=utf-8');
      echo json_encode(['ok'=>false,'message'=>'Token CSRF không hợp lệ hoặc đã hết hạn']);
      exit;
    }
  }
}

header('Content-Type: application/json; charset=utf-8');

try {
  // Chỉ cho POST
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok'=>false, 'message'=>'Phương thức không được phép']); exit;
  }

  require_login();
  require_perm('vanphong','update');
  csrf_verify_json();

  $pdo = db();

  $ho_so_id     = (int)($_POST['ho_so_id'] ?? 0);
  $ngay_tra_lai = trim((string)($_POST['ngay_tra_lai'] ?? ''));
  $ly_do        = trim((string)($_POST['ly_do'] ?? ''));
  $gcn_ids      = $_POST['gcn_ids'] ?? [];

  if ($ho_so_id <= 0) throw new RuntimeException('Thiếu/ sai ho_so_id');
  if ($ngay_tra_lai === '') throw new RuntimeException('Vui lòng chọn ngày trả lại');
  // Kiểm tra format ngày đơn giản (Y-m-d)
  if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $ngay_tra_lai)) {
    throw new RuntimeException('Định dạng ngày trả lại không hợp lệ (Y-m-d)');
  }

  // Lấy mã hồ sơ để build redirect
  $stInfo = $pdo->prepare("SELECT ma_ho_so FROM vanphong_ho_so WHERE id=? LIMIT 1");
  $stInfo->execute([$ho_so_id]);
  $ma_ho_so = (string)($stInfo->fetchColumn() ?: '');
  if ($ma_ho_so === '') throw new RuntimeException('Không tìm thấy mã hồ sơ');

  // Nếu không chọn danh sách GCN, lấy toàn bộ GCN thuộc hồ sơ
  if (empty($gcn_ids) || !is_array($gcn_ids)) {
    $stAll = $pdo->prepare("SELECT id FROM vanphong_gcn WHERE ho_so_id=?");
    $stAll->execute([$ho_so_id]);
    $gcn_ids = array_map(fn($r)=> (int)$r['id'], $stAll->fetchAll());
  } else {
    // làm sạch mảng
    $gcn_ids = array_values(array_unique(array_map('intval', $gcn_ids)));
  }

  if (!$gcn_ids) throw new RuntimeException('Không có GCN nào để ghi nhận trả lại');

  $user = $_SESSION['user'] ?? [];
  $who  = (string)($user['username'] ?? 'unknown');

  $pdo->beginTransaction();

  // Yêu cầu có UNIQUE KEY (gcn_id, ngay_tra_lai)
  $ins = $pdo->prepare("
    INSERT INTO vanphong_tra_lai_vp (gcn_id, ho_so_id, ngay_tra_lai, ly_do, nguoi_thuc_hien)
    VALUES (?, ?, ?, ?, ?)
    ON DUPLICATE KEY UPDATE
      ly_do = VALUES(ly_do),
      nguoi_thuc_hien = VALUES(nguoi_thuc_hien)
  ");

  $count = 0;
  foreach ($gcn_ids as $gid) {
    $ins->execute([$gid, $ho_so_id, $ngay_tra_lai, $ly_do, $who]);
    $count++;
  }

  $pdo->commit();

  echo json_encode([
    'ok' => true,
    'message' => "Đã ghi nhận trả lại {$count} GCN cho VP.",
    'redirect_url' => url_base('vanphong_tralai.php?q=' . rawurlencode($ma_ho_so)),
  ]);
} catch (Throwable $e) {
  if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
  echo json_encode([
    'ok' => false,
    'message' => $e->getMessage(),
  ]);
}
