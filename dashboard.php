<?php
// dashboard.php
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_perm('dashboard', 'view');

$user        = $_SESSION['user'] ?? [];
$isAdmin     = (strtolower((string)($user['role'] ?? 'user')) === 'admin');
$canDelete   = $isAdmin || can('dashboard','delete');

$pdo = db();

/* ================== BỘ LỌC ================== */
$where  = [];
$params = [];

$ma_ho_so     = trim((string)($_GET['ma_ho_so']     ?? ''));
$don_vi_xu_ly = trim((string)($_GET['don_vi_xu_ly'] ?? ''));
$hinh_thuc    = trim((string)($_GET['hinh_thuc']    ?? ''));
$from_date    = trim((string)($_GET['from_date']    ?? ''));
$to_date      = trim((string)($_GET['to_date']      ?? ''));
$q_note       = trim((string)($_GET['q_note']       ?? '')); // tìm trong ghi chú
$has_note     = (int)($_GET['has_note'] ?? 0);               // 1 = chỉ hồ sơ có ghi chú

if ($ma_ho_so !== '') {
  $where[]  = "h.ma_ho_so LIKE ?";
  $params[] = "%{$ma_ho_so}%";
}
if ($don_vi_xu_ly !== '') {
  $where[]  = "h.don_vi_xu_ly LIKE ?";
  $params[] = "%{$don_vi_xu_ly}%";
}
if ($hinh_thuc !== '') {
  $where[]  = "h.hinh_thuc = ?";
  $params[] = $hinh_thuc;
}
if ($from_date !== '' && $to_date !== '') {
  $where[]  = "DATE(h.ngay_nhan) BETWEEN ? AND ?";
  $params[] = $from_date;
  $params[] = $to_date;
} elseif ($from_date !== '') {
  $where[]  = "DATE(h.ngay_nhan) >= ?";
  $params[] = $from_date;
} elseif ($to_date !== '') {
  $where[]  = "DATE(h.ngay_nhan) <= ?";
  $params[] = $to_date;
}

// join bảng ghi chú để có thể lọc theo q_note và has_note
$joinNotes = "
LEFT JOIN (
  SELECT ho_so_id,
         COUNT(*) AS so_ghi_chu,
         MAX(ngay_tao) AS last_note_at,
         GROUP_CONCAT(ghi_chu SEPARATOR ' || ') AS all_notes
  FROM ghi_chu_ho_so
  GROUP BY ho_so_id
) gn ON gn.ho_so_id = h.id
";

if ($has_note === 1) {
  $where[] = "gn.so_ghi_chu > 0";
}
if ($q_note !== '') {
  $where[]  = "gn.all_notes LIKE ?";
  $params[] = "%{$q_note}%";
}

$whereSql = $where ? (" WHERE " . implode(" AND ", $where)) : "";

/* ================== THỐNG KÊ ================== */
$countSql = "
  SELECT
    COUNT(*) AS total,
    SUM(h.hinh_thuc='Trực tuyến') AS online,
    SUM(h.hinh_thuc='Trực tiếp')  AS offline
  FROM ho_so_tiep_nhan h
  $joinNotes
  {$whereSql}";
$countStmt = $pdo->prepare($countSql);
$countStmt->execute($params);
$counts  = $countStmt->fetch() ?: ['total'=>0,'online'=>0,'offline'=>0];

$total   = (int)($counts['total']   ?? 0);
$online  = (int)($counts['online']  ?? 0);
$offline = (int)($counts['offline'] ?? 0);

/* ================== PHÂN TRANG ================== */
$limit       = 25;
$totalPages  = max(1, (int)ceil($total / $limit));
$page        = max(1, min($totalPages, (int)($_GET['page'] ?? 1)));
$offset      = ($page - 1) * $limit;

/* ================== TRUY VẤN DỮ LIỆU ================== */
$dataSql = "
  SELECT h.*,
         COALESCE(gn.so_ghi_chu,0) AS so_ghi_chu,
         gn.last_note_at
  FROM ho_so_tiep_nhan h
  $joinNotes
  {$whereSql}
  ORDER BY h.id DESC
  LIMIT {$limit} OFFSET {$offset}";
$dataStmt = $pdo->prepare($dataSql);
$dataStmt->execute($params);
$rows = $dataStmt->fetchAll();

function e($v){return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');}
$ref = $_SERVER['QUERY_STRING'] ?? '';
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Danh sách hồ sơ đã tiếp nhận</title>
  <link rel="stylesheet" href="<?= BASE ?>/assets/dashboard.css">
  <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
  <style>
    .text-left { text-align: left; }
    .link-ma-ho-so { color: var(--primary); text-decoration: none; }
    .link-ma-ho-so:hover { text-decoration: underline; } /* sửa đúng selector */
    .note-count { white-space: nowrap; }
    .main-layout { display: grid; grid-template-columns: 340px 1fr 280px; gap: 18px; padding: 18px; }
    @media (max-width: 1100px){ .main-layout { grid-template-columns: 1fr; } }
    .filter-card { background: var(--card-bg); border-radius: var(--radius); box-shadow: var(--shadow); padding: 16px; margin-bottom: 16px; }
    .filter-form input, .filter-form select, .filter-form textarea { width: 100%; margin: 6px 0 10px; }
    .scroll-table { background: var(--card-bg); border-radius: var(--radius); box-shadow: var(--shadow); padding: 0; overflow: auto; }
    table { width: 100%; border-collapse: collapse; }
    thead th { position: sticky; top: 0; background: var(--bg); z-index: 1; }
    th, td { padding: 10px 12px; border-bottom: 1px solid #eee; }
    .pagination { display:flex; gap:6px; padding:12px; justify-content:center; }
    .pagination .page { padding: 6px 10px; border-radius: 6px; text-decoration:none; background:#f2f2f2; color:#333; }
    .pagination .active { background: var(--primary); color:#fff; }
    .stats .card { background: var(--card-bg); border-radius: var(--radius); box-shadow: var(--shadow); padding: 14px; margin-bottom:10px; }

    /* Bulk delete */
    .bulk-actions{display:flex;gap:8px;align-items:center;margin:10px 0}
    .btn-danger{background:#dc2626;color:#fff;border:none;padding:8px 12px;border-radius:8px;cursor:pointer}
    .btn-danger:disabled{opacity:.5;cursor:not-allowed}
    .checkbox-cell{width:42px;text-align:center}
    .badge-soft{background:#f3f4f6;border:1px solid #e5e7eb;border-radius:6px;padding:4px 8px;color:#374151;font-size:12px}
  </style>
</head>
<body>

<?php include __DIR__ . '/navbar.php'; ?>

<div class="main-layout">
  <!-- CỘT TRÁI -->
  <aside class="left-panel">
    <div class="filter-card title-card">
      <h2>📑 Danh sách hồ sơ tiếp nhận</h2>
    </div>

    <div class="filter-card filter-block">
      <h3>Bộ lọc</h3>
      <form method="get" class="filter-form" action="<?= BASE ?>/dashboard.php" autocomplete="off">
        <input type="text" name="ma_ho_so" placeholder="Mã hồ sơ" value="<?= e($ma_ho_so) ?>">
        <input type="text" name="don_vi_xu_ly" placeholder="Đơn vị xử lý" value="<?= e($don_vi_xu_ly) ?>">
        <select name="hinh_thuc">
          <option value="">-- Hình thức --</option>
          <option value="Trực tiếp"  <?= $hinh_thuc==='Trực tiếp' ? 'selected' : '' ?>>Trực tiếp</option>
          <option value="Trực tuyến" <?= $hinh_thuc==='Trực tuyến'? 'selected' : '' ?>>Trực tuyến</option>
        </select>
        <label for="from_date">Từ ngày:</label>
        <input type="date" name="from_date" id="from_date" value="<?= e($from_date) ?>">
        <label for="to_date">Đến ngày:</label>
        <input type="date" name="to_date" id="to_date" value="<?= e($to_date) ?>">

        <hr>
        <label>Tìm trong ghi chú</label>
        <input type="text" name="q_note" placeholder="Nội dung ghi chú..." value="<?= e($q_note) ?>">
        <label style="display:flex;gap:8px;align-items:center">
          <input type="checkbox" name="has_note" value="1" <?= $has_note===1?'checked':'' ?>>
          Chỉ hiển thị hồ sơ có ghi chú
        </label>

        <button class="btn-primary" type="submit">Lọc</button>
        <a href="<?= BASE ?>/dashboard.php" class="btn-secondary">Reset</a>
      </form>
    </div>

    <!-- Import / Export -->
    <div class="filter-card import-export">
      <h3>📊 Nhập / Xuất Excel</h3>

      <!-- Upload -->
      <form method="post" enctype="multipart/form-data" action="<?= BASE ?>/upload_excel.php">
        <?= csrf_field() ?>
        <input type="file" name="excel" id="excel-upload" hidden>
        <label for="excel-upload" class="file-label">📂 Chọn tệp</label>
        <div id="file-name" class="file-name">Chưa có tệp nào được chọn</div>
        <button type="submit" class="btn-upload">Upload Excel</button>
      </form>

      <!-- Export: dùng y nguyên bộ lọc hiện tại -->
      <form method="get" action="<?= BASE ?>/export_excel.php">
        <input type="hidden" name="ma_ho_so" value="<?= e($ma_ho_so) ?>">
        <input type="hidden" name="don_vi_xu_ly" value="<?= e($don_vi_xu_ly) ?>">
        <input type="hidden" name="hinh_thuc" value="<?= e($hinh_thuc) ?>">
        <input type="hidden" name="from_date" value="<?= e($from_date) ?>">
        <input type="hidden" name="to_date" value="<?= e($to_date) ?>">
        <input type="hidden" name="q_note" value="<?= e($q_note) ?>">
        <input type="hidden" name="has_note" value="<?= (int)$has_note ?>">
        <button type="submit" class="btn-export">Xuất Excel</button>
      </form>
      <?php if ($canDelete): ?>
        <div style="margin-top:8px" class="badge-soft">Quyền xoá nhiều: bật</div>
      <?php endif; ?>
    </div>
  </aside>

  <!-- Bảng hồ sơ -->
  <section class="center-panel">

    <?php if ($canDelete): ?>
    <!-- Thanh hành động xoá nhiều -->
    <div class="bulk-actions">
      <label><input type="checkbox" id="check-all"> Chọn tất cả</label>
      <form id="bulk-form" method="post" action="<?= BASE ?>/delete_selected.php" style="display:inline">
        <?= csrf_field() ?>
        <button type="submit" id="btn-bulk-delete" class="btn-danger" disabled>🗑 Xoá đã chọn</button>
      </form>
      <span id="sel-count" style="color:#555;font-size:13px"></span>
    </div>
    <?php endif; ?>

    <div class="scroll-table">
      <table>
        <thead>
          <tr>
            <?php if ($canDelete): ?><th class="checkbox-cell">✔</th><?php endif; ?>
            <th>STT</th><th>Mã HS</th>
            <th class="text-left">Tên thủ tục</th>
            <th class="text-left">Họ tên</th>
            <th class="text-left">Địa chỉ</th>
            <th class="text-left">Đơn vị</th>
            <th>Hình thức</th><th>Ngày nhận</th><th>Ngày hoàn thành</th>
            <th>Ghi chú</th>
          </tr>
        </thead>
        <tbody>
          <?php $i = 1 + $offset; foreach ($rows as $row): $rowId=(int)$row['id']; ?>
          <tr>
            <?php if ($canDelete): ?>
              <td class="checkbox-cell">
                <input type="checkbox" class="row-check" data-id="<?= $rowId ?>">
              </td>
            <?php endif; ?>
            <td><?= $i++ ?></td>
            <td>
              <a href="<?= BASE ?>/ghi_chu.php?id=<?= $rowId ?>&ref=<?= urlencode($ref) ?>" class="link-ma-ho-so">
                <?= e($row['ma_ho_so'] ?? '') ?>
              </a>
            </td>
            <td class="text-left"><?= e($row['ten_thu_tuc']   ?? '') ?></td>
            <td class="text-left"><?= e($row['ho_ten']        ?? '') ?></td>
            <td class="text-left"><?= e($row['dia_chi']       ?? '') ?></td>
            <td class="text-left"><?= e($row['don_vi_xu_ly']  ?? '') ?></td>
            <td><?= e($row['hinh_thuc'] ?? '') ?></td>
            <td><?= !empty($row['ngay_nhan'])        ? date('d/m/Y', strtotime((string)$row['ngay_nhan'])) : '' ?></td>
            <td><?= !empty($row['ngay_hoan_thanh'])  ? date('d/m/Y', strtotime((string)$row['ngay_hoan_thanh'])) : '' ?></td>
            <td>
              <?php if ((int)($row['so_ghi_chu'] ?? 0) > 0): ?>
                <a href="<?= BASE ?>/ghi_chu.php?id=<?= $rowId ?>&ref=<?= urlencode($ref) ?>" class="note-count">
                  <?= (int)$row['so_ghi_chu'] ?> 📝
                </a>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$rows): ?>
          <tr><td colspan="<?= $canDelete?11:10 ?>" style="text-align:center;color:#777;">Không có dữ liệu</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>

    <!-- Phân trang -->
    <?php if ($totalPages > 1): ?>
    <div class="pagination">
      <a href="?<?= http_build_query(array_merge($_GET, ['page'=>1])) ?>" class="page first">« Đầu</a>
      <a href="?<?= http_build_query(array_merge($_GET, ['page'=>max(1, $page-1)])) ?>" class="page prev">‹</a>
      <?php
        $start = max(1, $page - 2);
        $end   = min($totalPages, $page + 2);
        if ($start > 1) echo "<span class='page'>...</span>";
        for ($p = $start; $p <= $end; $p++):
      ?>
        <a href="?<?= http_build_query(array_merge($_GET, ['page'=>$p])) ?>" class="page <?= $p==$page?'active':'' ?>"><?= $p ?></a>
      <?php endfor;
        if ($end < $totalPages) echo "<span class='page'>...</span>";
      ?>
      <a href="?<?= http_build_query(array_merge($_GET, ['page'=>min($totalPages, $page+1)])) ?>" class="page next">›</a>
      <a href="?<?= http_build_query(array_merge($_GET, ['page'=>$totalPages])) ?>" class="page last">Cuối »</a>
    </div>
    <?php endif; ?>
  </section>

  <!-- Báo cáo -->
  <aside class="right-panel">
    <div class="stats">
      <div class="card total">Tổng hồ sơ: <?= $total ?></div>
      <div class="card pending">Trực tuyến: <?= $online ?></div>
      <div class="card done">Trực tiếp: <?= $offline ?></div>
    </div>
  </aside>
</div>

<script>
document.querySelectorAll(".pagination a").forEach(el=>{
  el.addEventListener("click",()=>window.scrollTo({top:0,behavior:"smooth"}));
});

// BULK DELETE JS
(function(){
  const canDelete = <?= $canDelete ? 'true':'false' ?>;
  if (!canDelete) return;

  const checkAll = document.getElementById('check-all');
  const rowChecks = Array.from(document.querySelectorAll('.row-check'));
  const btnDelete = document.getElementById('btn-bulk-delete');
  const form = document.getElementById('bulk-form');
  const selCount = document.getElementById('sel-count');

  function updateState(){
    const selected = rowChecks.filter(c => c.checked).map(c => c.dataset.id);
    btnDelete.disabled = selected.length === 0;
    selCount.textContent = selected.length ? `Đã chọn ${selected.length} hồ sơ` : '';
    form.querySelectorAll('input[name="ids[]"]').forEach(n=>n.remove());
    selected.forEach(id=>{
      const inp = document.createElement('input');
      inp.type = 'hidden'; inp.name = 'ids[]'; inp.value = id;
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
        html: `Bạn sắp xoá <b>${count}</b> hồ sơ. Toàn bộ ghi chú liên quan cũng sẽ bị xoá.`,
        icon: 'warning', showCancelButton: true,
        confirmButtonText: 'Xoá', cancelButtonText: 'Huỷ'
      }).then(r=>{ if (r.isConfirmed) form.submit(); });
    } else {
      if (!confirm(`Xoá ${count} hồ sơ?`)) e.preventDefault();
    }
  });

  updateState();
})();

const up = document.getElementById('excel-upload');
if (up) {
  up.addEventListener('change', function(){
    const fileName = this.files && this.files[0] ? this.files[0].name : "Chưa có tệp nào được chọn";
    const out = document.getElementById('file-name');
    if (out) out.textContent = fileName;
  });
}
</script>

<?php if ($m = flash_get('msg')): ?>
<script>Swal.fire({title:'Thông báo', html: <?= json_encode($m) ?>, icon:'success'});</script>
<?php endif; ?>
<?php if ($m = flash_get('err')): ?>
<script>Swal.fire({title:'Thông báo', html: <?= json_encode($m) ?>, icon:'error'});</script>
<?php endif; ?>

</body>
</html>
