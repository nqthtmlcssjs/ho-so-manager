<?php
// api/tra_ket_qua.php — API cho màn hình trả kết quả
// - action=update_gcn        : cập nhật phí ở vanphong_gcn
// - action=update_gcn_bulk   : cập nhật nhiều GCN cùng lúc
// - action=add_gcn           : thêm GCN mới + cập nhật vanphong_bangiao (linh hoạt schema)
// - action=tra_hoso          : tạo 1 lần trả vào ho_so_ket_qua (ngay_tra = NOW())
// - action=delete_gcn        : xóa 1 GCN (kèm gỡ tham chiếu ở vanphong_bangiao nếu có)
// - action=delete_gcn_bulk   : xóa nhiều GCN (kèm gỡ tham chiếu)
// - action=gcn_status        : trả 3 trạng thái (Đã có KQ / Đã trả GCN / Trả lại VP)
declare(strict_types=1);
require_once __DIR__ . '/../inc/bootstrap.php';
require_login();

header('Content-Type: application/json; charset=utf-8');

/* ======================= Helpers ======================= */
function json_ok(string $msg, array $extra = []): void {
  echo json_encode(['ok' => true, 'message' => $msg] + $extra, JSON_UNESCAPED_UNICODE);
  exit;
}
function json_err(string $msg, int $code = 400): void {
  http_response_code($code);
  echo json_encode(['ok' => false, 'message' => $msg], JSON_UNESCAPED_UNICODE);
  exit;
}
function require_post_and_csrf(): void {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_err('Method không được hỗ trợ.', 405);
  $token = (string)($_POST['csrf_token'] ?? '');
  if (function_exists('csrf_verify')) {
    if (!csrf_verify($token)) json_err('CSRF token không hợp lệ', 419);
  } else {
    if (!isset($_SESSION['csrf_token']) || $token !== $_SESSION['csrf_token']) json_err('CSRF token không hợp lệ', 419);
  }
}
/** Ép số nguyên từ chuỗi tiền (lọc mọi ký tự không phải số). */
function int_from_money(string $raw): int {
  $nums = preg_replace('/\D+/', '', $raw);
  return (int)($nums === '' ? 0 : $nums);
}
/** Transaction wrapper */
function with_tx(PDO $pdo, callable $fn) {
  try {
    $pdo->beginTransaction();
    $ret = $fn();
    $pdo->commit();
    return $ret;
  } catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
  }
}
/** Cache kiểm tra cột */
function has_column(PDO $pdo, string $table, string $column, string $dbname): bool {
  static $cache = [];
  $key = strtolower("$dbname|$table|$column");
  if (array_key_exists($key, $cache)) return $cache[$key];
  try {
    $stm = $pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1");
    $stm->execute([$dbname, $table, $column]);
    return $cache[$key] = (bool)$stm->fetchColumn();
  } catch (Throwable $e) {
    // môi trường cấm information_schema → bảo thủ
    return $cache[$key] = false;
  }
}

/** Danh mục phí chuẩn → thứ tự f0..f7. */
function fee_catalog(): array {
  return [
    'phi_dich_vu_cong',               // f0
    'phi_tham_dinh',                  // f1
    'phi_dang_ky_bien_dong',          // f2
    'phi_bo_sung_gcn',                // f3
    'phi_dang_ky_giao_dich_bao_dam',  // f4
    'phi_xoa_dang_ky_gdbd',           // f5
    'phi_dang_ky_tdnd',               // f6
    'phi_khai_thac',                  // f7
  ];
}

/** Lấy map: colName -> tồn_tại(bool) cho bảng vanphong_gcn theo fee_catalog */
function existing_fee_columns(PDO $pdo, string $dbname): array {
  $cols = fee_catalog();
  $out = [];
  foreach ($cols as $c) $out[$c] = has_column($pdo, 'vanphong_gcn', $c, $dbname);
  return $out;
}

/** đọc 8 giá trị f0..f7 thành mảng theo fee_catalog (int) */
function read_fee_values_from_post(): array {
  $vals = [];
  for ($i=0; $i<=7; $i++) $vals[$i] = int_from_money((string)($_POST['f'.$i] ?? '0'));
  return $vals;
}

/** Tìm hồ sơ trong tiếp nhận theo mã: exact + fuzzy "đuôi" */
function find_tiep_nhan(PDO $pdo, string $ma): ?array {
  $tn = $pdo->prepare("SELECT id, ma_ho_so FROM ho_so_tiep_nhan WHERE ma_ho_so = ? LIMIT 1");
  $tn->execute([$ma]);
  $row = $tn->fetch();
  if ($row) return $row;

  // fuzzy: LIKE toàn chuỗi + 2 đoạn cuối nếu có dấu '-'
  $kw_like = "%{$ma}%";
  $kw_short = $ma;
  if (strpos($ma, '-') !== false) {
    $parts = array_values(array_filter(explode('-', $ma), 'strlen'));
    if (count($parts) >= 2) $kw_short = $parts[count($parts)-2] . '-' . $parts[count($parts)-1];
  }
  $tn2 = $pdo->prepare("
    SELECT id, ma_ho_so
    FROM ho_so_tiep_nhan
    WHERE ma_ho_so = :ma OR ma_ho_so LIKE :kw OR ma_ho_so LIKE CONCAT('%', :kw_short, '%')
    ORDER BY id DESC
    LIMIT 1
  ");
  $tn2->execute([':ma'=>$ma, ':kw'=>$kw_like, ':kw_short'=>$kw_short]);
  return $tn2->fetch() ?: null;
}

/** Tính 3 trạng thái cho danh sách gcn_id (dựa vào event bàn giao & sổ trả lại) */
function compute_gcn_status(PDO $pdo, array $gcnIds, ?int $tn_ho_so_id_for_da_tra = null): array {
  if (!$gcnIds) {
    return ['items'=>[], 'summary'=>['counts'=>['has_kq'=>0,'da_tra_gcn'=>0,'tra_lai_vp'=>0]]];
  }

  // Thông tin cơ bản + tổng phí để xác định "Đã có KQ"
  $in = implode(',', array_fill(0, count($gcnIds), '?'));
  $st = $pdo->prepare("
    SELECT id, so_gcn,
           COALESCE(phi_dich_vu_cong,0)+COALESCE(phi_tham_dinh,0)+COALESCE(phi_dang_ky_bien_dong,0)
         + COALESCE(phi_bo_sung_gcn,0)+COALESCE(phi_dang_ky_giao_dich_bao_dam,0)
         + COALESCE(phi_xoa_dang_ky_gdbd,0)+COALESCE(phi_dang_ky_tdnd,0)+COALESCE(phi_khai_thac,0) AS sum_fee
    FROM vanphong_gcn
    WHERE id IN ($in)
  ");
  $st->execute($gcnIds);
  $base = [];
  foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $base[(int)$r['id']] = [
      'so_gcn'  => (string)($r['so_gcn'] ?? ''),
      'sum_fee' => (int)($r['sum_fee'] ?? 0),
    ];
  }

  // last_send
  $st1 = $pdo->prepare("
    SELECT gcn_id, MAX(ngay) AS last_send
    FROM vanphong_gcn_event
    WHERE type='vp_to_ub' AND gcn_id IN ($in)
    GROUP BY gcn_id
  ");
  $st1->execute($gcnIds);
  $map_send=[]; foreach($st1->fetchAll(PDO::FETCH_ASSOC) as $r){ $map_send[(int)$r['gcn_id']] = $r['last_send']; }

  // last_return
  $st2 = $pdo->prepare("
    SELECT gcn_id, MAX(ngay_tra_lai) AS last_return
    FROM vanphong_tra_lai_vp
    WHERE gcn_id IN ($in)
    GROUP BY gcn_id
  ");
  $st2->execute($gcnIds);
  $map_ret=[]; foreach($st2->fetchAll(PDO::FETCH_ASSOC) as $r){ $map_ret[(int)$r['gcn_id']] = $r['last_return']; }

  // "Đã trả GCN" theo hồ sơ (nếu biết ho_so_id của tiếp nhận)
  $da_tra = false;
  if ($tn_ho_so_id_for_da_tra) {
    $ck = $pdo->prepare("SELECT 1 FROM ho_so_ket_qua WHERE ho_so_id=? AND trang_thai='DA_TRA' LIMIT 1");
    $ck->execute([$tn_ho_so_id_for_da_tra]);
    $da_tra = (bool)$ck->fetchColumn();
  }

  $items = []; $cnt = ['has_kq'=>0,'da_tra_gcn'=>0,'tra_lai_vp'=>0];
  foreach ($gcnIds as $id) {
    $id=(int)$id; if(!isset($base[$id])) continue;
    $so_gcn = $base[$id]['so_gcn'];
    $sum_fee= $base[$id]['sum_fee'];
    $last_send   = $map_send[$id] ?? null;
    $last_return = $map_ret[$id] ?? null;

    $tra_lai_vp = $last_return && (!$last_send || strtotime((string)$last_return) >= strtotime((string)$last_send));
    $has_kq     = ($so_gcn !== '') || ($sum_fee > 0);
    $da_tra_gcn = $da_tra;

    $cnt['has_kq']     += $has_kq ? 1 : 0;
    $cnt['da_tra_gcn'] += $da_tra_gcn ? 1 : 0;
    $cnt['tra_lai_vp'] += $tra_lai_vp ? 1 : 0;

    $items[] = [
      'gcn_id'      => $id,
      'so_gcn'      => $so_gcn,
      'has_kq'      => $has_kq,
      'da_tra_gcn'  => $da_tra_gcn,
      'tra_lai_vp'  => $tra_lai_vp,
      'last_send'   => $last_send,
      'last_return' => $last_return,
    ];
  }

  return ['items'=>$items, 'summary'=>['counts'=>$cnt]];
}

/* ======================= Bootstrap ======================= */
require_post_and_csrf();
$pdo    = db();
$action = (string)($_POST['action'] ?? '');
$DBNAME = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();

/* ======================= ACTIONS ======================= */

/* -------- update_gcn: cập nhật 1 bản ghi GCN -------- */
if ($action === 'update_gcn') {
  $id = (int)($_POST['id'] ?? 0);
  if ($id <= 0) json_err('Thiếu ID GCN.');

  $feeVals = read_fee_values_from_post();
  $exist = existing_fee_columns($pdo, $DBNAME);

  $set = []; $params = [];
  foreach (fee_catalog() as $idx => $col) {
    if (!empty($exist[$col])) { $set[] = "$col = ?"; $params[] = $feeVals[$idx]; }
  }
  if (!$set) json_err('Bảng vanphong_gcn không có cột phí nào phù hợp.', 500);

  $params[] = $id;

  try {
    $sql = "UPDATE vanphong_gcn SET ".implode(', ', $set)." WHERE id = ? LIMIT 1";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    json_ok('Đã lưu phí GCN.');
  } catch (Throwable $e) {
    json_err('Lỗi khi cập nhật GCN: '.$e->getMessage(), 500);
  }
}

/* -------- update_gcn_bulk: cập nhật nhiều GCN -------- */
if ($action === 'update_gcn_bulk') {
  $itemsJson = (string)($_POST['items'] ?? '');
  if ($itemsJson === '') json_err('Thiếu dữ liệu items.');
  $items = json_decode($itemsJson, true);
  if (!is_array($items)) json_err('Định dạng items không hợp lệ.');

  $exist = existing_fee_columns($pdo, $DBNAME);
  $set = []; $placeholders = [];
  foreach (fee_catalog() as $idx => $col) {
    if (!empty($exist[$col])) { $set[] = "$col = ?"; $placeholders[] = $idx; }
  }
  if (!$set) json_err('Bảng vanphong_gcn không có cột phí nào phù hợp.', 500);

  try {
    with_tx($pdo, function() use ($pdo, $items, $set, $placeholders) {
      $sql = "UPDATE vanphong_gcn SET ".implode(', ', $set)." WHERE id = ? LIMIT 1";
      $stmt = $pdo->prepare($sql);
      $cnt = 0;
      foreach ($items as $it) {
        $id   = (int)($it['id'] ?? 0);
        $fees = $it['fees'] ?? [];
        if ($id <= 0 || !is_array($fees)) continue;
        $params = [];
        foreach ($placeholders as $pi) {
          $val = $fees[$pi] ?? 0;
          $params[] = int_from_money((string)$val);
        }
        $params[] = $id;
        $stmt->execute($params);
        $cnt++;
      }
      json_ok("Đã lưu $cnt dòng GCN.");
      return null;
    });
  } catch (Throwable $e) {
    json_err('Lỗi khi lưu hàng loạt: '.$e->getMessage(), 500);
  }
}

/* -------- add_gcn: thêm GCN + bàn giao NOW() -------- */
if ($action === 'add_gcn') {
  $ho_so_id    = (int)($_POST['ho_so_id'] ?? 0);
  $so_gcn      = trim((string)($_POST['so_gcn'] ?? ''));
  $chu_so_huu  = trim((string)($_POST['chu_so_huu'] ?? ''));
  $dia_chi_thua= trim((string)($_POST['dia_chi_thua'] ?? ''));
  if ($ho_so_id <= 0 || $so_gcn === '') json_err('Thiếu thông tin bắt buộc.');

  $feeVals = read_fee_values_from_post();
  $exist   = existing_fee_columns($pdo, $DBNAME);

  $cols = ['ho_so_id','so_gcn','chu_so_huu','dia_chi_thua'];
  $vals = [$ho_so_id, $so_gcn, $chu_so_huu, $dia_chi_thua];
  foreach (fee_catalog() as $idx => $col) if (!empty($exist[$col])) { $cols[] = $col; $vals[] = $feeVals[$idx]; }

  $place = implode(',', array_fill(0, count($cols), '?'));
  $colStr = implode(',', $cols);

  try {
    $gcn_id = with_tx($pdo, function() use ($pdo, $colStr, $place, $vals, $DBNAME, $ho_so_id, $so_gcn) {
      // Insert GCN
      $ins = $pdo->prepare("INSERT INTO vanphong_gcn ($colStr) VALUES ($place)");
      $ins->execute($vals);
      $gcn_id = (int)$pdo->lastInsertId();

      // Bàn giao linh hoạt
      $has_bg = $pdo->query("SHOW TABLES LIKE 'vanphong_bangiao'")->fetchColumn();
      if ($has_bg) {
        $has_gcn_id = has_column($pdo, 'vanphong_bangiao', 'gcn_id', $DBNAME);
        $has_so_gcn = has_column($pdo, 'vanphong_bangiao', 'so_gcn', $DBNAME);
        $col_ngay   = has_column($pdo, 'vanphong_bangiao', 'ngay_bg', $DBNAME) ? 'ngay_bg'
                   : (has_column($pdo, 'vanphong_bangiao', 'ngay', $DBNAME) ? 'ngay' : null);
        if ($col_ngay) {
          if ($has_gcn_id) {
            $pdo->prepare("INSERT INTO vanphong_bangiao (ho_so_id, gcn_id, $col_ngay) VALUES (?, ?, NOW())")
                ->execute([$ho_so_id, $gcn_id]);
          } elseif ($has_so_gcn) {
            $pdo->prepare("INSERT INTO vanphong_bangiao (ho_so_id, so_gcn, $col_ngay) VALUES (?, ?, NOW())")
                ->execute([$ho_so_id, $so_gcn]);
          }
        }
      }

      // Event (nếu có bảng)
      $has_evt = $pdo->query("SHOW TABLES LIKE 'vanphong_gcn_event'")->fetchColumn();
      if ($has_evt) {
        $evt = $pdo->prepare("INSERT INTO vanphong_gcn_event (gcn_id, type, ngay) VALUES (?,'vp_to_ub',NOW())");
        $evt->execute([$gcn_id]);
      }

      return $gcn_id;
    });

    json_ok('Đã thêm GCN mới.', ['gcn_id' => $gcn_id]);

  } catch (Throwable $e) {
    json_err('Lỗi khi thêm GCN: ' . $e->getMessage(), 500);
  }
}

/* -------- tra_hoso: tạo bản ghi trả kết quả NOW() -------- */
if ($action === 'tra_hoso') {
  $ma = trim((string)($_POST['ma'] ?? ''));
  $hinh_thuc_tra = trim((string)($_POST['hinh_thuc_tra'] ?? '')); // optional
  if ($ma === '') json_err('Thiếu mã hồ sơ.');

  try {
    $row = find_tiep_nhan($pdo, $ma);
    if (!$row) json_err('Không tìm thấy hồ sơ trong Tiếp nhận. Vui lòng nhập hồ sơ vào Tiếp nhận trước.');

    $ho_so_id = (int)$row['id'];
    $ma_ho_so = (string)$row['ma_ho_so'];

    // chống trùng trong cùng ngày
    $ck = $pdo->prepare("
      SELECT id FROM ho_so_ket_qua
      WHERE ho_so_id = :hid AND trang_thai='DA_TRA' AND DATE(ngay_tra) = CURDATE()
      ORDER BY ngay_tra DESC, id DESC LIMIT 1
    ");
    $ck->execute([':hid'=>$ho_so_id]);
    if ($old = $ck->fetch()) {
      json_ok('Đã có bản ghi trả kết quả trong ngày hôm nay. Không tạo trùng.', ['kq_id'=>(int)$old['id']]);
    }

    $ins = $pdo->prepare("
      INSERT INTO ho_so_ket_qua
        (ho_so_id, ma_ho_so, trang_thai, hinh_thuc_tra, ngay_tra, nguoi_tra)
      VALUES
        (:hid, :ma, 'DA_TRA', :ht, NOW(), :uid)
    ");
    $ins->execute([
      ':hid' => $ho_so_id,
      ':ma'  => $ma_ho_so,
      ':ht'  => ($hinh_thuc_tra !== '' ? $hinh_thuc_tra : null),
      ':uid' => ($_SESSION['user']['id'] ?? null),
    ]);
    $kq_id = (int)$pdo->lastInsertId();
    json_ok('Đã tạo lần trả kết quả.', ['kq_id' => $kq_id]);

  } catch (Throwable $e) {
    json_err('Lỗi khi tạo lần trả: '.$e->getMessage(), 500);
  }
}

/* -------- delete_gcn: xóa 1 GCN + gỡ tham chiếu vanphong_bangiao -------- */
if ($action === 'delete_gcn') {
  $id = (int)($_POST['id'] ?? 0);
  if ($id <= 0) json_err('Thiếu ID GCN.');

  try {
    with_tx($pdo, function() use ($pdo, $id, $DBNAME) {
      // Lấy so_gcn để gỡ theo so_gcn nếu cần
      $info = $pdo->prepare("SELECT so_gcn FROM vanphong_gcn WHERE id=? LIMIT 1");
      $info->execute([$id]);
      $so_gcn = (string)($info->fetchColumn() ?: '');

      // Gỡ tham chiếu ở vanphong_bangiao
      $has_bg = $pdo->query("SHOW TABLES LIKE 'vanphong_bangiao'")->fetchColumn();
      if ($has_bg) {
        $has_gcn_id = has_column($pdo,'vanphong_bangiao','gcn_id',$DBNAME);
        $has_so_gcn = has_column($pdo,'vanphong_bangiao','so_gcn',$DBNAME);

        if ($has_gcn_id) {
          $pdo->prepare("DELETE FROM vanphong_bangiao WHERE gcn_id=?")->execute([$id]);
        } elseif ($has_so_gcn && $so_gcn!=='') {
          $pdo->prepare("DELETE FROM vanphong_bangiao WHERE so_gcn=?")->execute([$so_gcn]);
        }
      }

      // Xóa chính GCN
      $del = $pdo->prepare("DELETE FROM vanphong_gcn WHERE id=? LIMIT 1");
      $del->execute([$id]);
      if ($del->rowCount() < 1) json_err('Không tìm thấy hoặc không xóa được GCN.');
      json_ok('Đã xóa GCN.');
      return null;
    });
  } catch (Throwable $e) {
    json_err('Lỗi khi xóa GCN: '.$e->getMessage(), 500);
  }
}

/* -------- delete_gcn_bulk: xóa nhiều GCN + gỡ tham chiếu -------- */
if ($action === 'delete_gcn_bulk') {
  $ids = json_decode((string)($_POST['ids'] ?? '[]'), true) ?: [];
  if (!is_array($ids) || !$ids) json_err('Không có id để xóa.');
  $ids = array_values(array_unique(array_map('intval',$ids)));
  $ids = array_filter($ids, fn($x)=>$x>0);
  if (!$ids) json_err('Danh sách id không hợp lệ.');

  try {
    with_tx($pdo, function() use ($pdo, $ids, $DBNAME) {
      // Map id -> so_gcn
      $inMarks = implode(',', array_fill(0, count($ids), '?'));
      $stmt = $pdo->prepare("SELECT id, so_gcn FROM vanphong_gcn WHERE id IN ($inMarks)");
      $stmt->execute($ids);
      $map = $stmt->fetchAll(PDO::FETCH_KEY_PAIR); // [id => so_gcn]

      // Gỡ tham chiếu ở vanphong_bangiao
      $has_bg = $pdo->query("SHOW TABLES LIKE 'vanphong_bangiao'")->fetchColumn();
      if ($has_bg && $map) {
        $has_gcn_id = has_column($pdo,'vanphong_bangiao','gcn_id',$DBNAME);
        $has_so_gcn = has_column($pdo,'vanphong_bangiao','so_gcn',$DBNAME);

        if ($has_gcn_id) {
          $pdo->prepare("DELETE FROM vanphong_bangiao WHERE gcn_id IN ($inMarks)")->execute($ids);
        } elseif ($has_so_gcn) {
          $soList = array_values(array_filter(array_map(fn($x)=> (string)$x, array_values($map))));
          if ($soList) {
            $in2 = implode(',', array_fill(0, count($soList), '?'));
            $pdo->prepare("DELETE FROM vanphong_bangiao WHERE so_gcn IN ($in2)")->execute($soList);
          }
        }
      }

      // Xóa GCN
      $del = $pdo->prepare("DELETE FROM vanphong_gcn WHERE id IN ($inMarks)");
      $del->execute($ids);
      json_ok('Đã xóa các GCN đã chọn.', ['deleted' => (int)$del->rowCount()]);
      return null;
    });
  } catch (Throwable $e) {
    json_err('Lỗi khi xóa hàng loạt: '.$e->getMessage(), 500);
  }
}

/* -------- gcn_status: trả 3 trạng thái cho từng GCN -------- */
if ($action === 'gcn_status') {
  // Ưu tiên: gcn_ids[] → vp_id → ma
  $ids = json_decode((string)($_POST['gcn_ids'] ?? '[]'), true);
  if (!is_array($ids)) $ids = [];
  $ids = array_values(array_filter(array_map('intval', $ids)));

  $vp_id = (int)($_POST['vp_id'] ?? 0);
  $ma    = trim((string)($_POST['ma'] ?? ''));

  try{
    $tn_ho_so_id = null;

    if (!$ids && $vp_id > 0) {
      $st = $pdo->prepare("SELECT id FROM vanphong_gcn WHERE ho_so_id=? ORDER BY id ASC");
      $st->execute([$vp_id]);
      $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    if (!$ids && $ma !== '') {
      $tn = find_tiep_nhan($pdo, $ma);
      if ($tn) {
        $tn_ho_so_id = (int)$tn['id'];
        $tail11 = substr($tn['ma_ho_so'], -11);
        $vp = $pdo->prepare("SELECT id FROM vanphong_ho_so WHERE ma_ho_so=:m OR RIGHT(ma_ho_so,11)=:t ORDER BY id DESC LIMIT 1");
        $vp->execute([':m'=>$tn['ma_ho_so'], ':t'=>$tail11]);
        $vp_id2 = (int)($vp->fetchColumn() ?: 0);
        if ($vp_id2>0){
          $st = $pdo->prepare("SELECT id FROM vanphong_gcn WHERE ho_so_id=? ORDER BY id ASC");
          $st->execute([$vp_id2]);
          $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        }
      }
    }

    if (!$ids) json_ok('Không có GCN.', ['items'=>[], 'summary'=>['counts'=>['has_kq'=>0,'da_tra_gcn'=>0,'tra_lai_vp'=>0]]]);

    // Nếu chưa biết tn_ho_so_id, vẫn tính được 2 trạng thái kia
    $out = compute_gcn_status($pdo, $ids, $tn_ho_so_id);
    json_ok('OK', $out);

  }catch(Throwable $e){
    json_err('Lỗi khi tính trạng thái: '.$e->getMessage(), 500);
  }
}

json_err('Action không hợp lệ.', 400);
