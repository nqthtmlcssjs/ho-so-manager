<?php
// delete_selected_vp.php — Xoá nhiều hồ sơ VP + dữ liệu liên quan (có CSRF fallback)
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_perm('vanphong','delete');

// CSRF: hỗ trợ cả dự án có/không có csrf_verify_or_throw()
if (function_exists('csrf_verify_or_throw')) {
  csrf_verify_or_throw();
} elseif (function_exists('csrf_verify')) {
  if (!csrf_verify()) {
    flash_set('err', 'CSRF không hợp lệ.');
    redirect('vanphong.php');
  }
} // nếu cả hai không tồn tại, tạm chấp nhận (tuỳ dự án bạn đã xử sẵn trong middleware)

$back = trim((string)($_POST['back'] ?? 'vanphong.php'));
if ($back === '') $back = 'vanphong.php';

$ids = $_POST['ids'] ?? [];
if (!$ids || !is_array($ids)) {
  flash_set('err', 'Danh sách xoá trống.');
  redirect($back);
}

$ids = array_values(array_unique(array_map('intval', $ids)));
$ids = array_filter($ids, fn($x)=>$x>0);
if (!$ids) {
  flash_set('err', 'Danh sách xoá không hợp lệ.');
  redirect($back);
}

$in  = implode(',', $ids);
$pdo = db();

try {
  $pdo->beginTransaction();

  // Xoá dữ liệu liên quan: GCN + Bàn giao + chính hồ sơ VP
  $pdo->exec("DELETE FROM vanphong_gcn     WHERE ho_so_id IN ($in)");
  $pdo->exec("DELETE FROM vanphong_bangiao WHERE ho_so_id IN ($in)");
  $pdo->exec("DELETE FROM vanphong_ho_so   WHERE id IN ($in)");

  $pdo->commit();
  flash_set('msg', 'Đã xoá '.count($ids).' hồ sơ VP.');
} catch (Throwable $e) {
  $pdo->rollBack();
  flash_set('err', 'Lỗi khi xoá: '.$e->getMessage());
}

redirect($back);
