<?php
// upload_excel_vanphong.php — Import Excel VP (theo đuôi 11 ký tự, kiểm tra tiếp nhận, trùng file/DB, sự kiện vp_to_ub)
// - File Excel cột cố định: C mã hồ sơ (có thể là đuôi 11 ký tự), D họ tên, E địa chỉ, H số GCN (SERIAL), I ngày BG
//   K..R: các loại phí; Q/R fallback, nếu file gộp dùng P.
// - So khớp theo **đuôi 11 ký tự**: nnnnnn-nnnn (vd 250926-0016) = RIGHT(ma_ho_so, 11)
// - Báo lỗi nếu đuôi không tồn tại trong DS tiếp nhận (ho_so_tiep_nhan).
// - Báo lỗi đuôi mơ hồ (trùng nhiều hồ sơ trong tiếp nhận hoặc VP).
// - Bắt trùng trong file (đuôi + so_gcn) & trong DB (ho_so_id + so_gcn) với GCN đang hoạt động.
// - Nếu OK: upsert vanphong_ho_so theo đuôi, tạo phiên bàn giao, insert/update vanphong_gcn, ghi event vp_to_ub.
// - Nếu tổng tiền dòng upload = 0 → giữ nguyên tiền cũ; nếu >0 → cập nhật theo file.

declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_perm('vanphong','import');

/* ===== PhpSpreadsheet ===== */
$vendor = __DIR__ . '/vendor/autoload.php';
if (!file_exists($vendor)) {
  http_response_code(500);
  exit('Thiếu PhpSpreadsheet. Chạy: composer require phpoffice/phpspreadsheet:^2');
}
require_once $vendor;

use PhpOffice\PhpSpreadsheet\Reader\Xlsx;

/* ===== Helpers ===== */
function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function normalize_date($val): string {
  if ($val === null) return '';
  if (is_numeric($val)) {
    $base = \PhpOffice\PhpSpreadsheet\Shared\Date::excelToTimestamp((float)$val);
    return date('Y-m-d', $base);
  }
  $s = trim((string)$val); if ($s==='') return '';
  if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $s, $m)) {
    [$_, $d,$mth,$y] = $m;
    return sprintf('%04d-%02d-%02d', (int)$y,(int)$mth,(int)$d);
  }
  if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $s)) return $s;
  $t = strtotime($s); return $t ? date('Y-m-d',$t) : '';
}
function fnum($v): float {
  $s = trim((string)$v);
  $s = str_replace(['.',',',' '], ['', '', ''], $s);
  return is_numeric($s) ? (float)$s : 0.0;
}
function col(string $letter, array $row){
  return trim((string)($row[$letter] ?? ''));
}

// Đuôi 11 ký tự: nnnnnn-nnnn (vd 250926-0016)
function is_short_tail(string $ma): bool {
  return (bool)preg_match('/^\d{6}-\d{4}$/', $ma);
}
function short_tail(string $ma): string {
  if (is_short_tail($ma)) return $ma;
  if (preg_match('/(\d{6}-\d{4})$/', $ma, $m)) return $m[1];
  return '';
}

/* ===== back URL & CSRF & ngày ===== */
$back = trim((string)($_POST['back'] ?? ''));
if ($back === '') $back = url_base('vanphong.php');
csrf_verify();

$ngay_ban_giao = normalize_date($_POST['ngay_ban_giao'] ?? '');
if ($ngay_ban_giao==='') {
  flash_set('err','Ngày bàn giao không hợp lệ hoặc chưa chọn');
  header('Location: '.$back); exit;
}

/* ===== File ===== */
if (!isset($_FILES['excel']) || ($_FILES['excel']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
  flash_set('err','Chưa chọn file hoặc upload thất bại'); header('Location: '.$back); exit;
}
$ext = strtolower(pathinfo((string)$_FILES['excel']['name'], PATHINFO_EXTENSION));
if ($ext!=='xlsx') {
  flash_set('err','Chỉ nhận .xlsx'); header('Location: '.$back); exit;
}

/* ===== Cấu hình cột cố định ===== */
$START_ROW = 2; // dữ liệu từ dòng 2
$COLS = [
  'ma_ho_so' => 'C',
  'ho_ten'   => 'D',
  'dia_chi'  => 'E',
  'so_gcn'   => 'H', // SỐ SERI
  'ngay_bg'  => 'I',

  'phi_dich_vu_cong'      => 'K',
  'phi_tham_dinh'         => 'L',
  'phi_dang_ky_bien_dong' => 'M',
  'phi_bo_sung_gcn'       => 'N',
  'phi_dang_ky_giao_dich_bao_dam' => 'O',
  'phi_xoa_dang_ky_gdbd'  => 'P',
];
// Fallback cho 2 cột cuối nếu file gộp/đẩy lệch
$COL_FALLBACK = [
  'phi_dang_ky_tdnd' => ['Q','P'],
  'phi_khai_thac'    => ['R','P'],
];

/* ===== Đọc Excel vào mảng thô ===== */
$reader = new Xlsx();
$reader->setReadDataOnly(true);
$sheet  = $reader->load($_FILES['excel']['tmp_name'])->getActiveSheet();
$rows   = $sheet->toArray(null, true, true, true);

/* ===== Gom bản ghi để kiểm tra ===== */
$items = [];              // các dòng hợp lệ để chuẩn bị insert
$filePairs = [];          // phát hiện trùng trong file: key = "short|so_gcn"
$dupInFile = [];          // danh sách vấn đề trong file (text)
$codesByShort = [];       // nhóm so_gcn theo đuôi (để check DB)
$allShortFromFile = [];   // set đuôi xuất hiện trong file

for ($r = $START_ROW; $r <= count($rows); $r++) {
  $row = $rows[$r] ?? null; if (!$row) continue;

  $ma  = col($COLS['ma_ho_so'], $row);
  $ten = col($COLS['ho_ten'],   $row);
  $dc  = col($COLS['dia_chi'],  $row);
  $so  = col($COLS['so_gcn'],   $row);
  $ng  = normalize_date($row[$COLS['ngay_bg']] ?? '');

  // Bỏ dòng rỗng hoàn toàn
  if ($ma==='' && $ten==='' && $so==='') continue;

  if ($ma==='')  { $dupInFile[] = "Dòng {$r}: thiếu mã hồ sơ"; continue; }

  $short = short_tail($ma);
  if ($short === '') {
    $dupInFile[] = "Dòng {$r}: mã hồ sơ không hợp lệ (không trích được đuôi 11 ký tự) — {$ma}";
    continue;
  }

  // Phí (đọc sạch số)
  $phi = [
    'phi_dich_vu_cong'      => fnum($row[$COLS['phi_dich_vu_cong']] ?? 0),
    'phi_tham_dinh'         => fnum($row[$COLS['phi_tham_dinh']] ?? 0),
    'phi_dang_ky_bien_dong' => fnum($row[$COLS['phi_dang_ky_bien_dong']] ?? 0),
    'phi_bo_sung_gcn'       => fnum($row[$COLS['phi_bo_sung_gcn']] ?? 0),
    'phi_dang_ky_giao_dich_bao_dam' => fnum($row[$COLS['phi_dang_ky_giao_dich_bao_dam']] ?? 0),
    'phi_xoa_dang_ky_gdbd'  => fnum($row[$COLS['phi_xoa_dang_ky_gdbd']] ?? 0),
  ];
  // Fallback Q/R -> P nếu trống
  $phi['phi_dang_ky_tdnd'] = fnum($row[$COL_FALLBACK['phi_dang_ky_tdnd'][0]] ?? ($row[$COL_FALLBACK['phi_dang_ky_tdnd'][1]] ?? 0));
  $phi['phi_khai_thac']    = fnum($row[$COL_FALLBACK['phi_khai_thac'][0]] ?? ($row[$COL_FALLBACK['phi_khai_thac'][1]] ?? 0));

  // Tổng tiền của dòng (để quyết định có update tiền hay giữ nguyên)
  $tong_tien_upload = 0.0;
  foreach ($phi as $v) $tong_tien_upload += (float)$v;

  // Ngày BG ưu tiên input form, nếu rỗng thì lấy trong file
  $ngay_bg_row = $ngay_ban_giao ?: $ng;

  // Bắt trùng trong file theo (đuôi, so_gcn) — chỉ khi có số
  if ($so!=='') {
    $key = $short.'|'.$so;
    if (isset($filePairs[$key])) {
      $dupInFile[] = "Trùng trong file: mã (đuôi) {$short} - GCN {$so} (dòng {$filePairs[$key]} & {$r})";
      continue;
    }
    $filePairs[$key] = $r;
    $codesByShort[$short][] = $so;
  }

  $items[] = [
    'row' => $r,
    'ma'  => $ma,      // để tham khảo/debug
    'short' => $short, // dùng cho mọi đối chiếu DB
    'ho_ten' => $ten,
    'dia_chi'=> $dc,
    'so_gcn' => $so,
    'ngay_bg'=> $ngay_bg_row,
    'tong_tien_upload' => $tong_tien_upload,
  ] + $phi;

  $allShortFromFile[$short] = true;
}

/* ===== Kết nối DB để kiểm tra ===== */
$pdo = db();

/* ===== Kiểm tra đuôi trong DS tiếp nhận ===== */
$issues = [];
$missingTN = [];   // đuôi chưa có trong tiếp nhận
$ambigTN   = [];   // đuôi mơ hồ: khớp >1 hồ sơ trong tiếp nhận

$shortSet = array_keys($allShortFromFile);
if ($shortSet) {
  $countsTN = []; // short => count
  foreach (array_chunk($shortSet, 800) as $group) {
    $ph = implode(',', array_fill(0, count($group), '?'));
    $st = $pdo->prepare("
      SELECT RIGHT(ma_ho_so,11) AS short, COUNT(*) AS cnt
      FROM ho_so_tiep_nhan
      WHERE RIGHT(ma_ho_so,11) IN ($ph)
      GROUP BY short
    ");
    $st->execute($group);
    foreach ($st->fetchAll() as $r) {
      $countsTN[(string)$r['short']] = (int)$r['cnt'];
    }
  }
  foreach ($shortSet as $short) {
    $cnt = $countsTN[$short] ?? 0;
    if ($cnt === 0) $missingTN[] = "Mã (đuôi) chưa có trong Tiếp nhận: {$short}";
    elseif ($cnt > 1) $ambigTN[] = "Mã (đuôi) {$short} khớp nhiều hồ sơ trong Tiếp nhận ({$cnt}). Cần mã đầy đủ.";
  }
}

/* ===== Check trùng với DB: (ho_so_id, so_gcn) — CHỈ coi là trùng nếu KHÔNG “trả lại mở” ===== */
$dupDB = []; // trùng trong DB (text)
$ambigVP = []; // đuôi mơ hồ trong VP

// 1) Ánh xạ đuôi → ho_so_id (bản mới nhất) và kiểm tra mơ hồ trong VP
$idMap  = []; // short -> ho_so_id
if (!empty($codesByShort)) {
  $shortListForPairs = array_keys($codesByShort);
  if ($shortListForPairs) {
    $ph = implode(',', array_fill(0, count($shortListForPairs), '?'));
    // Đếm theo short trong VP để phát hiện mơ hồ
    $stc = $pdo->prepare("
      SELECT RIGHT(ma_ho_so,11) AS short, COUNT(*) AS cnt
      FROM vanphong_ho_so
      WHERE RIGHT(ma_ho_so,11) IN ($ph)
      GROUP BY short
    ");
    $stc->execute($shortListForPairs);
    $cnts = [];
    foreach ($stc->fetchAll() as $r) $cnts[(string)$r['short']] = (int)$r['cnt'];
    foreach ($shortListForPairs as $s) {
      if (($cnts[$s] ?? 0) > 1) $ambigVP[] = "Mã (đuôi) {$s} khớp nhiều hồ sơ Văn phòng ({$cnts[$s]}). Cần mã đầy đủ.";
    }

    // Lấy id bản mới nhất cho mỗi short
    $stmt = $pdo->prepare("
      SELECT t.short, v.id
      FROM (
        SELECT RIGHT(ma_ho_so,11) AS short, MAX(id) AS last_id
        FROM vanphong_ho_so
        WHERE RIGHT(ma_ho_so,11) IN ($ph)
        GROUP BY short
      ) t
      JOIN vanphong_ho_so v ON v.id = t.last_id
    ");
    $stmt->execute($shortListForPairs);
    foreach ($stmt->fetchAll() as $row) $idMap[$row['short']] = (int)$row['id'];
  }
}

// 2) Gom pairs (ho_so_id, so_gcn) theo ĐUÔI để hỏi DB
$pairs = [];
foreach ($codesByShort as $short=>$listSo){
  $hid = $idMap[$short] ?? null;
  if (!$hid) continue;
  foreach ($listSo as $so) if ($so!=='') $pairs[] = [$hid, $so];
}

if ($pairs) {
  // Chia nhỏ để tránh quá nhiều placeholder
  foreach (array_chunk($pairs, 600) as $chunk) {
    $tpl  = implode(',', array_fill(0, count($chunk), '(?,?)'));
    $flat = [];
    foreach ($chunk as [$a,$b]){ $flat[]=$a; $flat[]=$b; }

    // Trả về CÁC GCN “đang hoạt động” (không phải trả lại mở) để coi là trùng
    $sql = "
      WITH
      ls AS (
        SELECT gcn_id, MAX(ngay) AS last_send
        FROM vanphong_gcn_event
        WHERE type='vp_to_ub'
        GROUP BY gcn_id
      ),
      lr AS (
        SELECT gcn_id, MAX(ngay_tra_lai) AS last_return
        FROM vanphong_tra_lai_vp
        GROUP BY gcn_id
      )
      SELECT g.ho_so_id, g.so_gcn, ls.last_send, lr.last_return
      FROM vanphong_gcn g
      LEFT JOIN ls ON ls.gcn_id = g.id
      LEFT JOIN lr ON lr.gcn_id = g.id
      WHERE (g.ho_so_id, g.so_gcn) IN ($tpl)
        AND NOT (lr.last_return IS NOT NULL AND (ls.last_send IS NULL OR lr.last_return >= ls.last_send))
    ";
    $st = $pdo->prepare($sql); $st->execute($flat);
    $rowsx = $st->fetchAll();

    // reverse idMap để in ra đuôi
    $rev = array_flip($idMap);
    foreach ($rowsx as $r){
      $short = $rev[(int)$r['ho_so_id']] ?? (string)$r['ho_so_id'];
      $dupDB[] = "Trùng trong CSDL: mã (đuôi) {$short} - GCN ".$r['so_gcn'];
    }
  }
}

/* ===== Nếu có bất kỳ vấn đề nào → render UI và dừng ===== */
$issues = array_values(array_unique(array_merge($dupInFile, $missingTN, $ambigTN, $ambigVP, $dupDB)));
if (!empty($issues)) {
  render_ui($issues, $back);
  exit;
}

/* ===== Không còn lỗi → ghi DB ===== */
$added=$updated=$skipped=0;
try{
  $pdo->beginTransaction();

  // UPSERT event vp_to_ub để không lỗi nếu đã có (cần unique key (gcn_id, ngay, type))
  $insEvent = $pdo->prepare("
    INSERT INTO vanphong_gcn_event (gcn_id, type, ngay)
    VALUES (?, 'vp_to_ub', ?)
    ON DUPLICATE KEY UPDATE type = VALUES(type)
  ");

  // Khử lặp event trong cùng một lô (gcn_id + ngày)
  $emitted = []; // key: "gcn_id|YYYY-MM-DD"

  foreach ($items as $it){
    $short = $it['short'];

    // upsert vanphong_ho_so theo ĐUÔI (tạo mới nếu VP chưa có)
    $stmt = $pdo->prepare("SELECT id, ma_ho_so FROM vanphong_ho_so WHERE RIGHT(ma_ho_so,11)=? ORDER BY id DESC LIMIT 1");
    $stmt->execute([$short]); $found = $stmt->fetch();
    if ($found){
      $ho_so_id = (int)$found['id'];
      $pdo->prepare("
        UPDATE vanphong_ho_so
           SET ho_ten = COALESCE(NULLIF(?,''), ho_ten),
               dia_chi = COALESCE(NULLIF(?,''), dia_chi)
         WHERE id=?")->execute([$it['ho_ten'],$it['dia_chi'],$ho_so_id]);
      $updated++;
    } else {
      // DS tiếp nhận đã có (vì ta đã check issues). Cho phép tạo VP theo đuôi.
      $pdo->prepare("INSERT INTO vanphong_ho_so(ma_ho_so,ho_ten,dia_chi) VALUES(?,?,?)")
          ->execute([$short,$it['ho_ten'],$it['dia_chi']]);
      $ho_so_id = (int)$pdo->lastInsertId();
      $added++;
    }

    // tạo phiên bàn giao nếu chưa có (bảng gom theo ngày)
    $ck = $pdo->prepare("SELECT id FROM vanphong_bangiao WHERE ho_so_id=? AND ngay_ban_giao=? LIMIT 1");
    $ck->execute([$ho_so_id, $it['ngay_bg'] ?: $ngay_ban_giao]);
    if (!$ck->fetch()){
      $pdo->prepare("INSERT INTO vanphong_bangiao(ho_so_id,ngay_ban_giao) VALUES(?,?)")
          ->execute([$ho_so_id, $it['ngay_bg'] ?: $ngay_ban_giao]);
    }

    // nếu có số GCN → insert/update + ghi event vp_to_ub
    if ($it['so_gcn']!==''){
      $gcn_id = null;

      $ckg = $pdo->prepare("SELECT id FROM vanphong_gcn WHERE ho_so_id=? AND so_gcn=? LIMIT 1");
      $ckg->execute([$ho_so_id, $it['so_gcn']]);
      if ($g = $ckg->fetch()){
        $gcn_id = (int)$g['id'];

        // Quyết định cập nhật tiền hay giữ nguyên:
        $hasMoney = ((float)$it['tong_tien_upload'] > 0);

        if ($hasMoney) {
          // Cập nhật cả phí + ngày
          $pdo->prepare("
            UPDATE vanphong_gcn
               SET ngay_ban_giao = NULLIF(?, ''), 
                   phi_dich_vu_cong=?, phi_tham_dinh=?, phi_dang_ky_bien_dong=?, phi_bo_sung_gcn=?,
                   phi_dang_ky_giao_dich_bao_dam=?, phi_xoa_dang_ky_gdbd=?, phi_dang_ky_tdnd=?, phi_khai_thac=?
             WHERE id=?")->execute([
               $it['ngay_bg'] ?: $ngay_ban_giao,
               $it['phi_dich_vu_cong'], $it['phi_tham_dinh'], $it['phi_dang_ky_bien_dong'], $it['phi_bo_sung_gcn'],
               $it['phi_dang_ky_giao_dich_bao_dam'], $it['phi_xoa_dang_ky_gdbd'], $it['phi_dang_ky_tdnd'], $it['phi_khai_thac'],
               $gcn_id
          ]);
        } else {
          // Chỉ cập nhật ngày, GIỮ nguyên các khoản phí cũ
          $pdo->prepare("
            UPDATE vanphong_gcn
               SET ngay_ban_giao = NULLIF(?, '')
             WHERE id=?")->execute([
               $it['ngay_bg'] ?: $ngay_ban_giao, $gcn_id
          ]);
        }
      } else {
        // Insert mới: ghi đúng giá trị theo file (có thể = 0 nếu không có tiền)
        $pdo->prepare("
          INSERT INTO vanphong_gcn(
            ho_so_id, so_gcn, ngay_ban_giao,
            phi_dich_vu_cong, phi_tham_dinh, phi_dang_ky_bien_dong, phi_bo_sung_gcn,
            phi_dang_ky_giao_dich_bao_dam, phi_xoa_dang_ky_gdbd, phi_dang_ky_tdnd, phi_khai_thac
          ) VALUES (?,?,NULLIF(?, ''),
            ?, ?, ?, ?,
            ?, ?, ?, ?
          )
        ")->execute([
          $ho_so_id, $it['so_gcn'], $it['ngay_bg'] ?: $ngay_ban_giao,
          $it['phi_dich_vu_cong'], $it['phi_tham_dinh'], $it['phi_dang_ky_bien_dong'], $it['phi_bo_sung_gcn'],
          $it['phi_dang_ky_giao_dich_bao_dam'], $it['phi_xoa_dang_ky_gdbd'], $it['phi_dang_ky_tdnd'], $it['phi_khai_thac'],
        ]);
        $gcn_id = (int)$pdo->lastInsertId();
      }

      // Ghi sự kiện vp_to_ub để “gửi lại” GCN (thoát trạng thái trả lại nếu có)
      if ($gcn_id) {
        $evDay = ($it['ngay_bg'] ?: $ngay_ban_giao); // Y-m-d
        $keyEv = $gcn_id . '|' . $evDay;
        if (!isset($emitted[$keyEv])) {
          $insEvent->execute([$gcn_id, $evDay]); // UPSERT
          $emitted[$keyEv] = true;
        }
      }
    }
  }

  $pdo->commit();
  flash_set('msg', "Import VP xong: thêm {$added}, cập nhật {$updated}, bỏ qua {$skipped}");
  header('Location: '.$back); exit;

} catch(Throwable $e){
  if ($pdo->inTransaction()) $pdo->rollBack();
  if (defined('DEBUG') && DEBUG) error_log($e->getMessage());
  flash_set('err','Import lỗi: '.e($e->getMessage()));
  header('Location: '.$back); exit;
}

/* ====== UI khi có vấn đề ====== */
function render_ui(array $dupList, string $backUrl): void {
  ?>
  <!doctype html>
  <html lang="vi">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <title>Phát hiện lỗi khi nhập VP</title>
    <link rel="stylesheet" href="<?= url_base('assets/dashboard.css') ?>">
    <style>
      :root{
        --bg:#0b1020; --card:#0f172a; --text:#e5e7eb; --muted:#9ca3af; --brand:#6ee7ff; --brand2:#38bdf8; --danger:#ef4444; --ring:rgba(110,231,255,.35);
      }
      body{background:linear-gradient(135deg,#0b1020 0%,#0a1226 100%);}
      .wrap{max-width:980px;margin:24px auto;padding:0 12px}
      .glass{background: linear-gradient(180deg,rgba(255,255,255,.06),rgba(255,255,255,.03));
        border: 1px solid rgba(255,255,255,.08); box-shadow: 0 10px 35px rgba(0,0,0,.45), inset 0 1px 0 rgba(255,255,255,.06);
        backdrop-filter: blur(10px); border-radius: 16px; padding:16px; color:var(--text);}
      .head{display:flex;align-items:center;justify-content:space-between}
      .badge{display:inline-flex;gap:6px;align-items:center;padding:4px 10px;border-radius:999px;font-size:12px;background:rgba(239,68,68,.12);color:#fecaca;border:1px solid rgba(239,68,68,.35)}
      .btn{padding:8px 12px;border-radius:10px;border:1px solid rgba(255,255,255,.08);background: rgba(255,255,255,.05); color:var(--text); cursor:pointer;transition:.2s; font-weight:600;}
      .btn:hover{transform:translateY(-1px); border-color:var(--brand2); box-shadow:0 6px 20px rgba(56,189,248,.12)}
      .btn.primary{background:linear-gradient(135deg,var(--brand),var(--brand2)); color:#05121f; border:0}
      .dup-list{max-height:360px;overflow:auto;margin-top:10px}
      .dup-item{display:flex;align-items:center;gap:10px;padding:8px 10px;margin:6px 0;border-radius:12px;background:rgba(255,255,255,.04);border:1px dashed rgba(255,255,255,.08);font-family:ui-monospace,Consolas,Menlo,monospace}
      .muted{color:var(--muted)}
    </style>
  </head>
  <body>
    <div class="wrap">
      <div class="glass">
        <div class="head">
          <div>
            <div style="font-weight:700;font-size:16px">Phát hiện lỗi khi nhập Văn phòng</div>
            <div class="muted">Hãy sửa file Excel rồi nhập lại. Bao gồm: dòng thiếu mã/đuôi, trùng trong file, <b>đuôi chưa có trong Tiếp nhận</b>, <b>đuôi mơ hồ</b>, và trùng trong CSDL (chỉ GCN đang hoạt động).</div>
          </div>
          <span class="badge"><?= count($dupList) ?> mục</span>
        </div>

        <div style="display:flex;gap:10px;margin:12px 0">
          <button class="btn" onclick="toggleList()">Ẩn/Hiện danh sách</button>
          <button class="btn" onclick="copyList()">Sao chép</button>
          <button class="btn primary" onclick="downloadCsv()">Tải CSV</button>
          <a class="btn" href="<?= e($backUrl) ?>">Về danh sách</a>
        </div>

        <div id="list" class="dup-list">
          <?php foreach ($dupList as $s): ?>
            <div class="dup-item"><?= e($s) ?></div>
          <?php endforeach; ?>
        </div>

        <div class="muted" style="margin-top:8px">Gợi ý: dùng đúng đuôi 11 ký tự (vd 250926-0016), loại bỏ ký tự lạ/khoảng trắng, và đảm bảo mã đã có trong Tiếp nhận.</div>
      </div>
    </div>

    <script>
      function toggleList(){
        const el=document.getElementById('list');
        el.style.display = el.style.display==='none' ? '' : 'none';
      }
      function copyList(){
        const items=[...document.querySelectorAll('#list .dup-item')].map(el=>el.textContent.trim());
        navigator.clipboard.writeText(items.join('\n')).then(()=>alert('Đã sao chép danh sách!')).catch(()=>alert('Không thể sao chép tự động.'));
      }
      function downloadCsv(){
        const items=[...document.querySelectorAll('#list .dup-item')].map(el=>el.textContent.trim());
        const csv='Issue\n'+items.join('\n');
        const blob=new Blob([csv],{type:'text/csv;charset=utf-8;'});
        const url=URL.createObjectURL(blob);
        const a=document.createElement('a'); a.href=url; a.download='vp_upload_issues.csv'; document.body.appendChild(a); a.click(); a.remove(); URL.revokeObjectURL(url);
      }
    </script>
  </body>
  </html>
  <?php
}
