<?php
// delete_selected.php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('admin');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
  http_response_code(405);
  exit('Method not allowed');
}
csrf_verify();

$ids = $_POST['ids'] ?? $_POST['delete_ids'] ?? [];
if (!is_array($ids)) $ids = explode(',', (string)$ids);
$ids = array_map('intval', $ids);
$ids = array_values(array_filter($ids, fn($v)=>$v>0));

if (!$ids) {
  flash_set('err','Chưa chọn hồ sơ nào.');
  redirect('dashboard.php');
}

$in = implode(',', array_fill(0, count($ids), '?'));
$pdo = db();
$pdo->beginTransaction();
try {
  $stmt1 = $pdo->prepare("DELETE FROM ghi_chu_ho_so WHERE ho_so_id IN ($in)");
  $stmt1->execute($ids);

  $stmt2 = $pdo->prepare("DELETE FROM ho_so_tiep_nhan WHERE id IN ($in)");
  $stmt2->execute($ids);

  $pdo->commit();
  audit('bulk_delete_ho_so', ['ids'=>$ids, 'by'=>user_id()]);
  flash_set('msg', 'Đã xoá ' . count($ids) . ' hồ sơ (và ghi chú liên quan).');
} catch(Throwable $e){
  if ($pdo->inTransaction()) $pdo->rollBack();
  if (defined('DEBUG') && DEBUG) error_log($e->getMessage());
  flash_set('err','Lỗi hệ thống khi xoá nhiều hồ sơ.');
}
redirect('dashboard.php');
