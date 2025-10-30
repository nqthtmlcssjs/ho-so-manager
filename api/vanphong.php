<?php
// api/vanphong.php — CRUD Văn phòng ĐKĐT (admin-only + JSON API + đồng bộ tiếp nhận, mã hồ sơ đầy đủ)
declare(strict_types=1);

require_once __DIR__ . '/../inc/bootstrap.php';
header('Content-Type: application/json; charset=UTF-8');

$pdo    = db();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function respond(bool $ok, string $message = 'OK', $data = null, int $code = 200): void {
  http_response_code($code);
  echo json_encode(['ok'=>$ok, 'message'=>$message, 'data'=>$data], JSON_UNESCAPED_UNICODE);
  exit;
}

if (in_array($method, ['POST','PUT','DELETE'], true)) {
  if (user_role() !== 'admin') respond(false, 'Forbidden', null, 403);
  csrf_verify();
}

$action = (string)($_REQUEST['action'] ?? '');

try {
  if ($method !== 'POST') respond(false, 'Unsupported method', null, 405);

  /* ==========================================================
   * 1. CẬP NHẬT HỒ SƠ — kiểm tra tồn tại trong TIẾP NHẬN
   * ========================================================== */
  if ($action === 'update_hoso') {
    $id = (int)($_POST['ho_so_id'] ?? 0);
    if ($id <= 0) respond(false, 'Thiếu ho_so_id', null, 400);

    $ma_ho_so    = trim((string)($_POST['ma_ho_so'] ?? ''));
    $ten_thu_tuc = trim((string)($_POST['ten_thu_tuc'] ?? ''));
    $ho_ten      = trim((string)($_POST['ho_ten'] ?? ''));
    $dia_chi     = trim((string)($_POST['dia_chi'] ?? ''));
    $ngay_nhan   = trim((string)($_POST['ngay_nhan'] ?? ''));
    $ngay_ht     = trim((string)($_POST['ngay_hoan_thanh'] ?? ''));

    if ($ma_ho_so === '') respond(false, 'Thiếu mã hồ sơ', null, 400);

    // 🔍 Kiểm tra tồn tại trong bảng tiếp nhận (theo mã đầy đủ)
    $chk = $pdo->prepare("SELECT COUNT(*) FROM ho_so_tiep_nhan WHERE ma_ho_so = ?");
    $chk->execute([$ma_ho_so]);
    if ((int)$chk->fetchColumn() === 0) {
      respond(false, "❌ Mã hồ sơ [$ma_ho_so] không tồn tại trong Tiếp nhận.", null, 400);
    }

    $pdo->beginTransaction();
    try {
      // Cập nhật bảng Văn phòng
      $stmt = $pdo->prepare("
        UPDATE vanphong_ho_so
           SET ma_ho_so=?, ten_thu_tuc=?, ho_ten=?, dia_chi=?,
               ngay_nhan=NULLIF(?,''), ngay_hoan_thanh=NULLIF(?, '')
         WHERE id=?
      ");
      $stmt->execute([$ma_ho_so, $ten_thu_tuc, $ho_ten, $dia_chi, $ngay_nhan, $ngay_ht, $id]);

      // Đồng bộ sang bảng Tiếp nhận (theo mã đầy đủ)
      $sqlSync = "
        UPDATE ho_so_tiep_nhan
           SET ten_thu_tuc = CASE WHEN ? <> '' THEN ? ELSE ten_thu_tuc END,
               ho_ten      = CASE WHEN ? <> '' THEN ? ELSE ho_ten      END,
               dia_chi     = CASE WHEN ? <> '' THEN ? ELSE dia_chi     END
         WHERE ma_ho_so = ?";
      $pdo->prepare($sqlSync)->execute([
        $ten_thu_tuc, $ten_thu_tuc,
        $ho_ten,      $ho_ten,
        $dia_chi,     $dia_chi,
        $ma_ho_so
      ]);

      $pdo->commit();
      respond(true, "✅ Đã cập nhật hồ sơ [$ma_ho_so] (đồng bộ tiếp nhận).");
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      respond(false, 'Lỗi CSDL: '.$e->getMessage(), null, 500);
    }
  }

  /* ==========================================================
   * 2. QUẢN LÝ BÀN GIAO
   * ========================================================== */
  if ($action === 'add_bangiao') {
    $ho_so_id = (int)($_POST['ho_so_id'] ?? 0);
    $date     = trim((string)($_POST['ngay_ban_giao'] ?? ''));
    if ($ho_so_id <= 0 || $date === '') respond(false, 'Thiếu dữ liệu', null, 400);
    $pdo->prepare("INSERT INTO vanphong_bangiao (ho_so_id, ngay_ban_giao) VALUES (?, ?)")->execute([$ho_so_id, $date]);
    respond(true, 'Đã thêm ngày bàn giao.');
  }

  if ($action === 'update_bangiao') {
    $id   = (int)($_POST['id'] ?? 0);
    $date = trim((string)($_POST['ngay_ban_giao'] ?? ''));
    if ($id <= 0 || $date === '') respond(false, 'Thiếu dữ liệu', null, 400);
    $pdo->prepare("UPDATE vanphong_bangiao SET ngay_ban_giao=? WHERE id=?")->execute([$date, $id]);
    respond(true, 'Đã cập nhật ngày bàn giao.');
  }

  if ($action === 'delete_bangiao') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) respond(false, 'Thiếu id', null, 400);
    $pdo->prepare("DELETE FROM vanphong_bangiao WHERE id=?")->execute([$id]);
    respond(true, 'Đã xóa ngày bàn giao.');
  }

  /* ==========================================================
   * 3. GCN (INSERT / UPDATE / DELETE)
   * ========================================================== */
  if ($action === 'save_gcn') {
    $gcn_id   = (int)($_POST['gcn_id'] ?? 0);
    $ho_so_id = (int)($_POST['ho_so_id'] ?? 0);
    if ($ho_so_id <= 0) respond(false, 'Thiếu ho_so_id', null, 400);

    $so_gcn   = trim((string)($_POST['so_gcn'] ?? ''));
    if ($so_gcn === '') respond(false, 'Thiếu số GCN', null, 400);

    $chu      = trim((string)($_POST['chu_so_huu'] ?? ''));
    $dia_thua = trim((string)($_POST['dia_chi_thua'] ?? ''));
    $ngay_bg  = trim((string)($_POST['ngay_ban_giao'] ?? ''));
    $ghi_chu  = isset($_POST['ghi_chu']) ? trim((string)$_POST['ghi_chu']) : null;

    $phi_dvc  = (int)($_POST['phi_dich_vu_cong'] ?? 0);
    $phi_td   = (int)($_POST['phi_tham_dinh'] ?? 0);
    $phi_bd   = (int)($_POST['phi_dang_ky_bien_dong'] ?? 0);
    $phi_cbcl = (int)($_POST['phi_bo_sung_gcn'] ?? 0);
    $phi_gdbd = (int)($_POST['phi_dang_ky_giao_dich_bao_dam'] ?? 0);
    $phi_xoa  = (int)($_POST['phi_xoa_dang_ky_gdbd'] ?? 0);
    $phi_tdnd = (int)($_POST['phi_dang_ky_tdnd'] ?? 0);
    $phi_kx   = (int)($_POST['phi_khai_thac'] ?? 0);

    $pdo->beginTransaction();
    try {
      if ($gcn_id > 0) {
        $stmt = $pdo->prepare("
          UPDATE vanphong_gcn
             SET so_gcn=?, chu_so_huu=?, dia_chi_thua=?,
                 phi_dich_vu_cong=?, phi_tham_dinh=?, phi_dang_ky_bien_dong=?, phi_bo_sung_gcn=?,
                 phi_dang_ky_giao_dich_bao_dam=?, phi_xoa_dang_ky_gdbd=?, phi_dang_ky_tdnd=?, phi_khai_thac=?
           WHERE id=? AND ho_so_id=?
        ");
        $stmt->execute([
          $so_gcn, $chu, $dia_thua,
          $phi_dvc, $phi_td, $phi_bd, $phi_cbcl,
          $phi_gdbd, $phi_xoa, $phi_tdnd, $phi_kx,
          $gcn_id, $ho_so_id
        ]);
        $pdo->commit();
        respond(true, 'Đã cập nhật GCN.');
      } else {
        $stmt = $pdo->prepare("
          INSERT INTO vanphong_gcn
            (ho_so_id, so_gcn, chu_so_huu, dia_chi_thua,
             phi_dich_vu_cong, phi_tham_dinh, phi_dang_ky_bien_dong, phi_bo_sung_gcn,
             phi_dang_ky_giao_dich_bao_dam, phi_xoa_dang_ky_gdbd, phi_dang_ky_tdnd, phi_khai_thac)
          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
          $ho_so_id, $so_gcn, $chu, $dia_thua,
          $phi_dvc, $phi_td, $phi_bd, $phi_cbcl,
          $phi_gdbd, $phi_xoa, $phi_tdnd, $phi_kx
        ]);
        $pdo->commit();
        respond(true, 'Đã thêm GCN.');
      }
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      respond(false, 'Lỗi CSDL: '.$e->getMessage(), null, 500);
    }
  }

  if ($action === 'delete_gcn') {
    $id = (int)($_POST['id'] ?? 0);
    if ($id <= 0) respond(false, 'Thiếu id', null, 400);
    $pdo->beginTransaction();
    try {
      $pdo->prepare("DELETE FROM vanphong_gcn_event WHERE gcn_id=?")->execute([$id]);
      $pdo->prepare("DELETE FROM vanphong_tra_lai_vp WHERE gcn_id=?")->execute([$id]);
      $pdo->prepare("DELETE FROM vanphong_gcn WHERE id=?")->execute([$id]);
      $pdo->commit();
      respond(true, 'Đã xóa GCN.');
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) $pdo->rollBack();
      respond(false, 'Không xoá được: '.$e->getMessage(), null, 500);
    }
  }

  respond(false, 'Unknown action', null, 400);

} catch (Throwable $e) {
  if (defined('DEBUG') && DEBUG) error_log('[api_vanphong] '.$e->getMessage());
  respond(false, 'Server error', null, 500);
}
