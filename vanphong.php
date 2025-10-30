<?php
// vanphong.php — Danh sách bàn giao VP ĐKĐT (bản tối ưu hoá truy vấn + phân trang)
// ------------------------------------------------------------------------------------
// * MIGRATION GỢI Ý (chạy 1 lần để tối ưu index cho join/filter):
//   -- Tạo cột tail11 (đuôi 11 ký tự) có chỉ mục để JOIN theo index:
//   ALTER TABLE vanphong_ho_so
//     ADD COLUMN tail11 CHAR(11) GENERATED ALWAYS AS (RIGHT(ma_ho_so,11)) STORED,
//     ADD INDEX idx_vp_tail11 (tail11),
//     ADD INDEX idx_vp_ma_id (ma_ho_so, id);
//
//   ALTER TABLE ho_so_tiep_nhan
//     ADD COLUMN tail11 CHAR(11) GENERATED ALWAYS AS (RIGHT(ma_ho_so,11)) STORED,
//     ADD INDEX idx_tn_tail11 (tail11);
//
//   -- VIEW GCN hợp lệ (không tính GCN “đang trả lại mở”)
//   CREATE OR REPLACE VIEW vp_gflt AS
//   SELECT g.id, g.ho_so_id, g.so_gcn,
//          g.phi_dich_vu_cong, g.phi_tham_dinh, g.phi_dang_ky_bien_dong,
//          g.phi_bo_sung_gcn, g.phi_dang_ky_giao_dich_bao_dam, g.phi_xoa_dang_ky_gdbd,
//          g.phi_dang_ky_tdnd, g.phi_khai_thac
//   FROM vanphong_gcn g
//   JOIN (SELECT gcn_id, MAX(ngay) AS last_send
//         FROM vanphong_gcn_event
//         WHERE type='vp_to_ub'
//         GROUP BY gcn_id) ls ON ls.gcn_id = g.id
//   LEFT JOIN (SELECT gcn_id, MAX(ngay_tra_lai) AS last_return
//              FROM vanphong_tra_lai_vp GROUP BY gcn_id) lr ON lr.gcn_id = g.id
//   WHERE lr.last_return IS NULL OR lr.last_return < ls.last_send;
//
//   -- VIEW tổng hợp theo hồ sơ
//   CREATE OR REPLACE VIEW vp_gagg AS
//   SELECT ho_so_id,
//          COUNT(*) AS so_gcn,
//          COALESCE(SUM(phi_dich_vu_cong + phi_tham_dinh + phi_dang_ky_bien_dong
//                      + phi_bo_sung_gcn + phi_dang_ky_giao_dich_bao_dam
//                      + phi_xoa_dang_ky_gdbd + phi_dang_ky_tdnd + phi_khai_thac),0) AS tong_phi
//   FROM vp_gflt GROUP BY ho_so_id;
//
//   -- VIEW ngày bàn giao đầu tiên
//   CREATE OR REPLACE VIEW vp_bg AS
//   SELECT g.ho_so_id, MIN(e.ngay) AS min_bg
//   FROM vanphong_gcn_event e
//   JOIN vanphong_gcn g ON g.id = e.gcn_id
//   WHERE e.type='vp_to_ub'
//   GROUP BY g.ho_so_id;
//
//   -- CHỈ MỤC NÊN CÓ (nếu chưa):
//   ALTER TABLE vanphong_gcn        ADD INDEX idx_vp_gcn_hoso (ho_so_id, so_gcn);
//   ALTER TABLE vanphong_gcn_event  ADD INDEX idx_vp_event_type (type, ngay, gcn_id);
//   ALTER TABLE vanphong_tra_lai_vp ADD INDEX idx_vp_return_gcn (gcn_id, ngay_tra_lai);
//   ALTER TABLE vanphong_ho_so      ADD INDEX idx_vp_mahoso (ma_ho_so);
//   ALTER TABLE ho_so_tiep_nhan     ADD INDEX idx_tn_mahoso (ma_ho_so);
// ------------------------------------------------------------------------------------

declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_perm('vanphong','view');

$user      = $_SESSION['user'] ?? [];
$isAdmin   = (strtolower((string)($user['role'] ?? 'user')) === 'admin');
$canDelete = $isAdmin || can('vanphong','delete');

$pdo = db();

/* ====== INPUT FILTERS ====== */
$q         = trim((string)($_GET['q'] ?? ''));          // Mã hồ sơ (full/tail) hoặc chuỗi bất kỳ
$so_gcn    = trim((string)($_GET['so_gcn'] ?? ''));     // Số GCN (LIKE)
$from_date = trim((string)($_GET['from_date'] ?? ''));  // Từ ngày bàn giao đầu tiên
$to_date   = trim((string)($_GET['to_date']   ?? ''));  // Đến ngày bàn giao đầu tiên
$limit     = max(5, min(100, (int)($_GET['limit'] ?? 25)));
$page      = max(1, (int)($_GET['page'] ?? 1));
$offset    = ($page - 1) * $limit;

/* ====== HELPERS ====== */
function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function normalize_date(?string $s): string {
  $s = trim((string)$s);
  if ($s === '') return '';
  $ts = strtotime($s);
  return $ts ? date('Y-m-d', $ts) : '';
}
function looks_like_tail11(string $s): bool {
  return (bool)preg_match('/^\d{6}-\d{4}$/', $s);
}

/* Chuẩn hoá ngày + hoán đổi nếu from > to */
$from_date = normalize_date($from_date);
$to_date   = normalize_date($to_date);
if ($from_date !== '' && $to_date !== '' && $from_date > $to_date) {
  [$from_date, $to_date] = [$to_date, $from_date];
}

/* ====== WHERE BUILDER (dùng tail11 để tận dụng index) ====== */
$where  = [];
$params = [];

if ($q !== '') {
  if (looks_like_tail11($q)) {
    // Lọc theo đuôi 11 ký tự đã có cột tail11
    $where[]  = "v.tail11 = ?";
    $params[] = $q;
  } else {
    // Tìm tự do theo mã VP/TN
    $where[]  = "(v.ma_ho_so LIKE ? OR h.ma_ho_so LIKE ?)";
    $kw = "%{$q}%"; $params[] = $kw; $params[] = $kw;
  }
}

if ($so_gcn !== '') {
  // Lọc theo số GCN trong tập GCN hợp lệ
  $where[]  = "EXISTS(SELECT 1 FROM vp_gflt gfind WHERE gfind.ho_so_id = v.id AND gfind.so_gcn LIKE ?)";
  $params[] = "%{$so_gcn}%";
}

if ($from_date !== '' && $to_date !== '') {
  $where[]  = "(bg.min_bg BETWEEN ? AND ?)";
  $params[] = $from_date; $params[] = $to_date;
} elseif ($from_date !== '') {
  $where[]  = "(bg.min_bg >= ?)";
  $params[] = $from_date;
} elseif ($to_date !== '') {
  $where[]  = "(bg.min_bg <= ?)";
  $params[] = $to_date;
}

$whereSql = $where ? ("WHERE " . implode(" AND ", $where)) : "";

/* ====== TRUY VẤN DỮ LIỆU (KHÔNG dùng SQL_CALC_FOUND_ROWS) ====== */
$dataSql = "
SELECT
  v.id                   AS last_vp_id,
  v.ma_ho_so             AS ma_ho_so_vp,
  h.id                   AS ho_so_id_tn,
  h.ma_ho_so             AS ma_ho_so_tn,
  h.ten_thu_tuc,
  h.ho_ten,
  h.dia_chi,
  bg.min_bg              AS ngay_ban_giao_dau_tien,
  COALESCE(g.so_gcn,0)   AS so_gcn,
  COALESCE(g.tong_phi,0) AS tong_phi,
  COALESCE(gn.so_ghi_chu,0) AS so_ghi_chu,
  gn.last_note_at
FROM (
  SELECT ma_ho_so, tail11, MAX(id) AS last_vp_id
  FROM vanphong_ho_so
  GROUP BY ma_ho_so, tail11
) lv
JOIN vanphong_ho_so v ON v.id = lv.last_vp_id
LEFT JOIN vp_gagg g    ON g.ho_so_id = v.id
LEFT JOIN vp_bg  bg    ON bg.ho_so_id = v.id
LEFT JOIN ho_so_tiep_nhan h ON h.tail11 = v.tail11
LEFT JOIN (
  SELECT ho_so_id, COUNT(*) AS so_ghi_chu, MAX(ngay_tao) AS last_note_at
  FROM ghi_chu_ho_so
  GROUP BY ho_so_id
) gn ON gn.ho_so_id = h.id
{$whereSql}
ORDER BY v.id DESC
LIMIT {$limit} OFFSET {$offset}
";
$stmt = $pdo->prepare($dataSql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

/* ====== TRUY VẤN ĐẾM TRANG + ĐẾM HỒ SƠ CÓ GCN (1 phát) ====== */
$countSql = "
SELECT
  COUNT(*) AS total_rows,
  SUM(CASE WHEN COALESCE(g.so_gcn,0) > 0 THEN 1 ELSE 0 END) AS total_gcn
FROM (
  SELECT ma_ho_so, tail11, MAX(id) AS last_vp_id
  FROM vanphong_ho_so
  GROUP BY ma_ho_so, tail11
) lv
JOIN vanphong_ho_so v ON v.id = lv.last_vp_id
LEFT JOIN vp_gagg g    ON g.ho_so_id = v.id
LEFT JOIN vp_bg  bg    ON bg.ho_so_id = v.id
LEFT JOIN ho_so_tiep_nhan h ON h.tail11 = v.tail11
{$whereSql}
";
$cstmt = $pdo->prepare($countSql);
$cstmt->execute($params);
list($totalRows, $totalGCN) = array_map('intval', $cstmt->fetch(PDO::FETCH_NUM));

$totalPages = max(1, (int)ceil($totalRows / $limit));
$page       = min($page, $totalPages);

/* URL hiện tại (để build back tương đối) */
$qstr = $_SERVER['QUERY_STRING'] ?? '';
$backRelative = 'vanphong.php' . ($qstr ? ('?'.$qstr) : '');

/* Base query giữ filter để build phân trang (không đụng tới 'page') */
$baseQuery = $_GET;
unset($baseQuery['page']);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Văn phòng Đăng ký Đất - Trả kết quả</title>
  <link rel="stylesheet" href="<?= url_base('assets/dashboard.css') ?>">
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <style>
    .vp-filters{display:grid;grid-template-columns:repeat(12,1fr);gap:10px 12px;}
    .vp-input{height:38px;padding:0 10px;border:1px solid #d1d5db;border-radius:8px;background:#fff;font-size:14px;width:100%;box-sizing:border-box;}
    .vp-input:focus{border-color:var(--primary);box-shadow:0 0 0 3px rgba(37,99,235,.2);outline:none;}
    .full{grid-column:1 / span 12;} .half{grid-column:auto / span 6;}
    .vp-btn{height:34px;border-radius:8px;font-size:13px;font-weight:600;border:1px solid transparent;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;transition:background .2s,transform .1s,border-color .2s;width:100%;box-sizing:border-box;}
    .vp-btn.primary{background:var(--primary);color:#fff;} .vp-btn.ghost{background:#fff;color:#374151;border-color:#d1d5db;}
    table th,table td{padding:6px 10px;}
    td.ten-thu-tuc{max-width:220px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
    td.tong-phi{min-width:110px;font-weight:bold;text-align:right;white-space:nowrap;}
    td.ghichu{white-space:nowrap;}
    .link-ma-ho-so{text-decoration:none;color:var(--primary);font-weight:600;}
    .link-ma-ho-so:hover{text-decoration:underline;}
    .note-chip{display:inline-flex;align-items:center;gap:6px;padding:4px 8px;border:1px solid #e5e7eb;border-radius:999px;background:#fff;font-size:12px;color:#374151;text-decoration:none;}
    .note-chip.has{border-color:#dbeafe;background:#eff6ff;color:#1d4ed8;}
    .filter-card{background:var(--card-bg);border-radius:var(--radius);box-shadow:var(--shadow);padding:16px;}
    .small-muted{color:#666;font-size:12px;}
    .pagination{display:flex;gap:6px;padding:12px;justify-content:center;}
    .pagination .page{padding:6px 10px;border-radius:6px;text-decoration:none;background:#f2f2f2;color:#333;}
    .pagination .active{background:var(--primary);color:#fff;}
    .bulk-actions{display:flex;gap:8px;align-items:center;margin:10px 0}
    .btn-danger{background:#dc2626;color:#fff;border:none;padding:8px 12px;border-radius:8px;cursor:pointer}
    .btn-danger:disabled{opacity:.5;cursor:not-allowed}
    .checkbox-cell{width:42px;text-align:center}
    /* Import/Export */
    .file-label{
      display:block;width:100%;background:#fff;border:1px dashed #d1d5db;color:#374151;border-radius:10px;
      padding:10px 12px;text-align:center;font-weight:600;cursor:pointer;transition:background .15s, border-color .15s, transform .08s;
    }
    .file-label:hover{ background:#f8fafc; border-color:#9ca3af; }
    .file-name{ font-size:12px; color:#6b7280; margin:6px 0 10px; }
    .ie-date{
      width:100%;height:36px;padding:0 10px;border:1px solid #d1d5db;border-radius:8px;background:#fff;font-size:14px;box-sizing:border-box;margin-bottom:10px;
    }
    .ie-date:focus{ border-color:var(--primary); box-shadow:0 0 0 3px rgba(37,99,235,.18); outline:none; }
    .btn-upload, .btn-export{
      width:100%;height:36px;border-radius:8px;border:none;font-weight:700;cursor:pointer;
      transition:transform .08s ease, box-shadow .2s ease, background .15s;margin-top:6px;
    }
    .btn-upload{ background:var(--primary); color:#fff; }
    .btn-upload:hover{ background:var(--primary-hover); transform:translateY(-1px); box-shadow:0 6px 14px rgba(37,99,235,.25); }
    .btn-export{ background:#16a34a; color:#fff; }
    .btn-export:hover{ background:#15803d; transform:translateY(-1px); box-shadow:0 6px 14px rgba(21,128,61,.22); }
  </style>
</head>
<body>
<?php
$navbar = __DIR__ . '/navbar.php';
if (is_file($navbar)) include $navbar;
?>

<div class="main-layout">
  <!-- CỘT TRÁI: Bộ lọc + Nhập/Xuất -->
  <aside class="left-panel">
    <div class="filter-card filter-block">
      <h3>Bộ lọc</h3>
      <form method="get" action="<?= url_base('vanphong.php') ?>" autocomplete="off" class="vp-filters"
            onsubmit="Swal.fire({title:'Đang tải...',allowOutsideClick:false,showConfirmButton:false});">
        <input class="vp-input full" type="text" name="q" placeholder="Mã hồ sơ (VP/TN hoặc đuôi 250926-0016)" value="<?= e($q) ?>">
        <input class="vp-input full" type="text" name="so_gcn" placeholder="Số GCN" value="<?= e($so_gcn) ?>">
        <input class="vp-input half" type="date" name="from_date" value="<?= e($from_date) ?>">
        <input class="vp-input half" type="date" name="to_date" value="<?= e($to_date) ?>">

        <button class="vp-btn primary half" type="submit">Lọc</button>
        <a class="vp-btn ghost half" href="<?= url_base('vanphong.php') ?>">Reset</a>
      </form>
    </div>

    <a class="vp-btn ghost half" href="<?= url_base('vanphong_tralai.php?status=open') ?>">DS trả lại (đang mở)</a>

    <!-- NHẬP / XUẤT EXCEL -->
    <div class="filter-card import-export">
      <h3>📊 Nhập / Xuất Excel</h3>

      <!-- Upload -->
      <form method="post" enctype="multipart/form-data" action="<?= url_base('upload_excel_vanphong.php') ?>" autocomplete="off"
            onsubmit="Swal.fire({title:'Đang nhập...',html:'Đang xử lý file Excel',allowOutsideClick:false,showConfirmButton:false});">
        <?= csrf_field() ?>
        <input type="hidden" name="back" value="<?= e($backRelative) ?>">

        <input type="file" id="excel-vp" name="excel" accept=".xlsx" hidden required>
        <label for="excel-vp" class="file-label" id="file-label-vp">📂 Chọn tệp .xlsx</label>
        <div id="file-name-vp" class="file-name">Chưa có tệp nào được chọn</div>

        <label for="ngay_ban_giao_vp" style="display:block;font-weight:600;margin:8px 0 6px;">Ngày bàn giao</label>
        <input type="date" id="ngay_ban_giao_vp" name="ngay_ban_giao" class="ie-date" required>

        <button type="submit" class="btn-upload">📤 Upload Excel</button>
      </form>

      <!-- Export: giữ nguyên bộ lọc hiện tại -->
      <form method="get" action="<?= url_base('export_excel_vanphong.php') ?>">
        <input type="hidden" name="q"         value="<?= e($q) ?>">
        <input type="hidden" name="so_gcn"    value="<?= e($so_gcn) ?>">
        <input type="hidden" name="from_date" value="<?= e($from_date) ?>">
        <input type="hidden" name="to_date"   value="<?= e($to_date) ?>">
        <input type="hidden" name="limit"     value="<?= (int)$limit ?>">
        <button type="submit" class="btn-export">⬇️ Xuất Excel</button>
      </form>

      <p class="small-muted">Ngày bàn giao áp dụng cho cả lô import.</p>
    </div>
  </aside>

  <!-- CỘT GIỮA: Bảng -->
  <section class="center-panel">

    <?php if ($canDelete): ?>
    <!-- Thanh hành động xoá nhiều -->
    <div class="bulk-actions">
      <label><input type="checkbox" id="check-all"> Chọn tất cả</label>
      <form id="bulk-form" method="post" action="<?= url_base('delete_selected_vp.php') ?>" style="display:inline">
        <?= csrf_field() ?>
        <input type="hidden" name="back" value="<?= e($backRelative) ?>">
        <button type="submit" id="btn-bulk-delete" class="btn-danger" disabled>🗑 Xoá đã chọn</button>
        <span id="sel-count" style="color:#555;font-size:13px"></span>
      </form>
    </div>
    <?php endif; ?>

    <div class="scroll-table">
      <table>
        <thead>
          <tr>
            <?php if ($canDelete): ?><th class="checkbox-cell">✔</th><?php endif; ?>
            <th>STT</th>
            <th>Mã hồ sơ</th>
            <th>Tên thủ tục</th>
            <th>Họ và tên</th>
            <th>Địa chỉ</th>
            <th>Ngày bàn giao đầu tiên</th>
            <th>Số GCN</th>
            <th>Tổng phí</th>
            <th>Ghi chú</th>
          </tr>
        </thead>
        <tbody>
        <?php if ($rows): $i=$offset+1; foreach ($rows as $row): ?>
          <tr>
            <?php if ($canDelete): ?>
            <td class="checkbox-cell">
              <input class="row-check" type="checkbox" data-id="<?= (int)$row['last_vp_id'] ?>">
            </td>
            <?php endif; ?>
            <td><?= $i++ ?></td>
            <td>
              <a href="<?= url_base('vanphong_chitiet.php?id='.(int)$row['last_vp_id']) ?>" class="link-ma-ho-so" title="Xem chi tiết văn phòng">
                <?= e($row['ma_ho_so_tn'] ?: $row['ma_ho_so_vp']) ?>
              </a>
            </td>
            <td class="ten-thu-tuc"><?= e($row['ten_thu_tuc'] ?? '-') ?></td>
            <td><?= e($row['ho_ten'] ?? '-') ?></td>
            <td><?= e($row['dia_chi'] ?? '-') ?></td>
            <td><?= !empty($row['ngay_ban_giao_dau_tien']) ? date('d/m/Y', strtotime((string)$row['ngay_ban_giao_dau_tien'])) : '-' ?></td>
            <td><?= (int)($row['so_gcn'] ?? 0) ?></td>
            <td class="tong-phi"><?= number_format((float)($row['tong_phi'] ?? 0), 0, ',', '.') ?>&nbsp;đ</td>
            <td class="ghichu">
              <?php
                $noteCount = (int)($row['so_ghi_chu'] ?? 0);
                $hasNote   = $noteCount > 0;
                $title     = $hasNote
                  ? ('Xem ghi chú (' . $noteCount . '), cập nhật gần nhất: ' . ($row['last_note_at'] ? date('d/m/Y H:i', strtotime((string)$row['last_note_at'])) : '—'))
                  : 'Chưa có ghi chú';
                $ghiChuUrl = $row['ho_so_id_tn']
                  ? url_base('ghi_chu.php?id='.(int)$row['ho_so_id_tn'].'&back='.rawurlencode($backRelative))
                  : 'javascript:void(0)';
              ?>
              <?php if ($row['ho_so_id_tn']): ?>
                <a class="note-chip <?= $hasNote ? 'has':'' ?>" href="<?= $ghiChuUrl ?>" title="<?= e($title) ?>">
                  📝 <?= $noteCount ?>
                </a>
              <?php else: ?>
                <span class="note-chip" title="Không tìm thấy hồ sơ tiếp nhận khớp mã để hiển thị ghi chú">📝 0</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; else: ?>
          <tr><td colspan="<?= $canDelete?10:9 ?>" style="text-align:center"><i>Chưa có dữ liệu</i></td></tr>
        <?php endif; ?>
        </tbody>
      </table>
    </div>

    <?php if ($totalPages > 1): ?>
    <div class="pagination">
      <?php
        $firstUrl = '?' . http_build_query(array_merge($baseQuery, ['page'=>1]));
        $prevUrl  = '?' . http_build_query(array_merge($baseQuery, ['page'=>max(1, $page-1)]));
        $nextUrl  = '?' . http_build_query(array_merge($baseQuery, ['page'=>min($totalPages, $page+1)]));
        $lastUrl  = '?' . http_build_query(array_merge($baseQuery, ['page'=>$totalPages]));
      ?>
      <a class="page first" href="<?= $firstUrl ?>">« Đầu</a>
      <a class="page prev"  href="<?= $prevUrl ?>">‹</a>
      <?php
        $start = max(1, $page - 2);
        $end   = min($totalPages, $page + 2);
        if ($start > 1) echo "<span class='page'>...</span>";
        for ($p = $start; $p <= $end; $p++):
          $pUrl = '?' . http_build_query(array_merge($baseQuery, ['page'=>$p]));
      ?>
        <a href="<?= $pUrl ?>" class="page <?= $p==$page?'active':'' ?>"><?= $p ?></a>
      <?php endfor;
        if ($end < $totalPages) echo "<span class='page'>...</span>";
      ?>
      <a class="page next" href="<?= $nextUrl ?>">›</a>
      <a class="page last" href="<?= $lastUrl ?>">Cuối »</a>
    </div>
    <?php endif; ?>
  </section>

  <!-- CỘT PHẢI: Thống kê -->
  <aside class="right-panel">
    <div class="stats">
      <div class="card total">Tổng dòng (lọc): <?= (int)$totalRows ?></div>
      <div class="card pending">Có GCN (lọc): <?= (int)$totalGCN ?></div>
    </div>
  </aside>
</div>

<script>
  // Preview tên file sau khi chọn
  (function(){
    const f = document.getElementById('excel-vp');
    const nameEl = document.getElementById('file-name-vp');
    const labelEl = document.getElementById('file-label-vp');
    if (!f) return;
    f.addEventListener('change', function(){
      const file = this.files && this.files[0] ? this.files[0] : null;
      if (file) {
        if (nameEl) nameEl.textContent = file.name;
        if (labelEl) labelEl.textContent='✅ Đã chọn tệp';
        if (window.Swal) Swal.fire({title:'Đã chọn tệp', html:'<b>'+file.name+'</b>', icon:'info', timer:1500, showConfirmButton:false});
      } else {
        if (nameEl) nameEl.textContent = 'Chưa có tệp nào được chọn';
        if (labelEl) labelEl.textContent = '📂 Chọn tệp .xlsx';
      }
    });
  })();

  // BULK DELETE JS
  (function(){
    const canDelete = <?= $canDelete ? 'true':'false' ?>;
    if (!canDelete) return;

    const checkAll  = document.getElementById('check-all');
    const rowChecks = Array.from(document.querySelectorAll('.row-check'));
    const btnDelete = document.getElementById('btn-bulk-delete');
    const form      = document.getElementById('bulk-form');
    const selCount  = document.getElementById('sel-count');

    function updateState(){
      const selected = rowChecks.filter(c => c.checked).map(c => c.dataset.id);
      btnDelete.disabled = selected.length === 0;
      selCount.textContent = selected.length ? `Đã chọn ${selected.length} hồ sơ` : '';
      // clear cũ
      form.querySelectorAll('input[name="ids[]"]').forEach(n=>n.remove());
      // đổ ids[]
      selected.forEach(id=>{
        const inp = document.createElement('input');
        inp.type='hidden'; inp.name='ids[]'; inp.value=id;
        form.appendChild(inp);
      });
    }

    checkAll?.addEventListener('change', ()=>{
      rowChecks.forEach(c=>{ c.checked = checkAll.checked; });
      updateState();
    });
    rowChecks.forEach(c=> c.addEventListener('change', ()=>{
      if (!c.checked) checkAll.checked = false;
      updateState();
    }));

    form.addEventListener('submit', (e)=>{
      const count = form.querySelectorAll('input[name="ids[]"]').length;
      if (!count){ e.preventDefault(); return; }
      if (window.Swal){
        e.preventDefault();
        Swal.fire({
          title: 'Xoá các hồ sơ đã chọn?',
          html: `Bạn sắp xoá <b>${count}</b> hồ sơ VP (kèm GCN & bàn giao liên quan).`,
          icon: 'warning', showCancelButton: true,
          confirmButtonText: 'Xoá', cancelButtonText: 'Huỷ'
        }).then(r=>{ if (r.isConfirmed) form.submit(); });
      } else {
        if (!confirm(`Xoá ${count} hồ sơ?`)) e.preventDefault();
      }
    });

    updateState();
  })();

  // Cuộn về đầu khi đổi trang
  document.querySelectorAll(".pagination a").forEach(el=>{
    el.addEventListener("click",()=>window.scrollTo({top:0,behavior:"smooth"}));
  });
</script>

<?php if ($m = flash_get('msg')): ?>
<script>Swal.fire({title:'Thông báo', html: <?= json_encode($m) ?>, icon:'success'});</script>
<?php endif; ?>
<?php if ($m = flash_get('err')): ?>
<script>Swal.fire({title:'Thông báo', html: <?= json_encode($m) ?>, icon:'error'});</script>
<?php endif; ?>

</body>
</html>
