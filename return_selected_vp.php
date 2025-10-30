<?php
// return_gcn_vp.php — Trả lại KQ sai cho VP từ trang chi tiết hồ sơ (chọn GCN)
// Input: ho_so_id (bắt buộc), gcn_ids[] (tuỳ chọn; nếu trống => tất cả GCN của hồ sơ), ngay_tra_lai (YYYY-MM-DD), ly_do, nguoi_thuc_hien
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_perm('vanphong','import');

header('Content-Type: application/json; charset=utf-8');

function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function nd($s){ $s=trim((string)$s); if($s==='')return ''; $ts=strtotime($s); return $ts?date('Y-m-d',$ts):''; }

try{
  csrf_verify();

  $ho_so_id = (int)($_POST['ho_so_id'] ?? 0);
  if ($ho_so_id<=0) throw new RuntimeException('Thiếu ho_so_id');

  $ngay_tra_lai    = nd($_POST['ngay_tra_lai'] ?? '');
  $ly_do           = trim((string)($_POST['ly_do'] ?? ''));
  $nguoi_thuc_hien = trim((string)($_POST['nguoi_thuc_hien'] ?? ''));
  if ($ngay_tra_lai==='') throw new RuntimeException('Ngày trả lại không hợp lệ');

  $gcn_ids = $_POST['gcn_ids'] ?? [];
  if (!is_array($gcn_ids)) $gcn_ids = [];
  $gcn_ids = array_values(array_unique(array_map('intval', $gcn_ids)));

  $pdo = db();

  // Nếu không truyền gcn_ids => lấy toàn bộ GCN của hồ sơ
  if (!$gcn_ids){
    $st = $pdo->prepare("SELECT id FROM vanphong_gcn WHERE ho_so_id=?");
    $st->execute([$ho_so_id]);
    $gcn_ids = array_map('intval', array_column($st->fetchAll(), 'id'));
  }
  if (!$gcn_ids) throw new RuntimeException('Hồ sơ chưa có GCN nào');

  // Lấy bản ghi GCN để snapshot
  $ph = implode(',', array_fill(0, count($gcn_ids), '?'));
  $st = $pdo->prepare("SELECT * FROM vanphong_gcn WHERE id IN ($ph)");
  $st->execute($gcn_ids);
  $gcns = $st->fetchAll();
  if (!$gcns) throw new RuntimeException('Không tìm thấy GCN tương ứng');

  // Helper snapshot
  $build_snapshot = function(array $g){
    return [
      'chu_so_huu'   => (string)($g['chu_so_huu'] ?? ''),
      'dia_chi_thua' => (string)($g['dia_chi_thua'] ?? ''),
      'phi' => [
        'dvc'       => (int)($g['phi_dich_vu_cong'] ?? 0),
        'tham_dinh' => (int)($g['phi_tham_dinh'] ?? 0),
        'bd'        => (int)($g['phi_dang_ky_bien_dong'] ?? 0),
        'cbcl'      => (int)($g['phi_bo_sung_gcn'] ?? 0),
        'gdbd'      => (int)($g['phi_dang_ky_giao_dich_bao_dam'] ?? 0),
        'xoa'       => (int)($g['phi_xoa_dang_ky_gdbd'] ?? 0),
        'tdnd'      => (int)($g['phi_dang_ky_tdnd'] ?? 0),
        'kt'        => (int)($g['phi_khai_thac'] ?? 0),
      ],
    ];
  };

  $pdo->beginTransaction();

  $cek = $pdo->prepare("SELECT id FROM vanphong_tra_lai_vp WHERE gcn_id=? AND ngay_tra_lai=? LIMIT 1");
  $ins = $pdo->prepare("
    INSERT INTO vanphong_tra_lai_vp
      (gcn_id, ho_so_id, ngay_tra_lai, ly_do, nguoi_thuc_hien, snapshot_json, created_by)
    VALUES (?,?,?,?,?,?,?)
  ");
  $upd = $pdo->prepare("
    UPDATE vanphong_tra_lai_vp
       SET ly_do = COALESCE(NULLIF(?,''), ly_do),
           nguoi_thuc_hien = COALESCE(NULLIF(?,''), nguoi_thuc_hien),
           snapshot_json = ?
     WHERE id=?
  ");

  $added=0; $updated=0;
  foreach ($gcns as $g){
    $gcn_id = (int)$g['id'];
    $snap   = json_encode($build_snapshot($g), JSON_UNESCAPED_UNICODE);

    $cek->execute([$gcn_id, $ngay_tra_lai]);
    if ($row = $cek->fetch()){
      $upd->execute([$ly_do, $nguoi_thuc_hien, $snap, (int)$row['id']]);
      $updated++;
    } else {
      $ins->execute([$gcn_id, $ho_so_id, $ngay_tra_lai, $ly_do, $nguoi_thuc_hien, $snap, ($_SESSION['user']['id'] ?? null)]);
      $added++;
    }
  }

  $pdo->commit();
  echo json_encode(['ok'=>true, 'message'=>"Đã ghi nhận trả lại: thêm {$added}, cập nhật {$updated}", 'added'=>$added, 'updated'=>$updated]);
} catch(Throwable $e){
  if (!headers_sent()) http_response_code(400);
  if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
  if (defined('DEBUG') && DEBUG) error_log($e->getMessage());
  echo json_encode(['ok'=>false, 'message'=>$e->getMessage()]);
}
