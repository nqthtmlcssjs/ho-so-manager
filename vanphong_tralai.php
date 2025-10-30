<?php
// vanphong_tralai.php — Danh sách GCN trả lại VP (UI tối giản 2025)
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_perm('vanphong','view');

$pdo = db();

/* ===== INPUTS ===== */
$q         = trim((string)($_GET['q'] ?? ''));           // mã hồ sơ (VP/TN) hoặc số GCN
$from_date = trim((string)($_GET['from_date'] ?? ''));
$to_date   = trim((string)($_GET['to_date']   ?? ''));
$limit     = max(5, min(100, (int)($_GET['limit'] ?? 25)));
$page      = max(1, (int)($_GET['page'] ?? 1));
$offset    = ($page - 1) * $limit;

/* Helpers */
function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function normalize_date(?string $s): string {
  $s = trim((string)$s);
  if ($s === '') return '';
  $ts = strtotime($s);
  return $ts ? date('Y-m-d', $ts) : '';
}

$from_date = normalize_date($from_date);
$to_date   = normalize_date($to_date);
if ($from_date !== '' && $to_date !== '' && $from_date > $to_date) {
  [$from_date, $to_date] = [$to_date, $from_date];
}

/* ===== WHERE ===== */
$where = [];
$params = [];

if ($q !== '') {
  $where[] = "(v.ma_ho_so LIKE ? OR h.ma_ho_so LIKE ? OR g.so_gcn LIKE ?)";
  $kw = "%{$q}%";
  $params[] = $kw; $params[] = $kw; $params[] = $kw;
}
if ($from_date !== '' && $to_date !== '') {
  $where[]  = "(vtl.ngay_tra_lai BETWEEN ? AND ?)";
  $params[] = $from_date; $params[] = $to_date;
} elseif ($from_date !== '') {
  $where[]  = "(vtl.ngay_tra_lai >= ?)";
  $params[] = $from_date;
} elseif ($to_date !== '') {
  $where[]  = "(vtl.ngay_tra_lai <= ?)";
  $params[] = $to_date;
}
$whereSql = $where ? ('WHERE '.implode(' AND ', $where)) : '';

/* ===== COUNT ===== */
$countSql = "
  SELECT COUNT(*)
  FROM vanphong_tra_lai_vp vtl
  JOIN vanphong_gcn g ON g.id = vtl.gcn_id
  JOIN vanphong_ho_so v ON v.id = vtl.ho_so_id
  LEFT JOIN ho_so_tiep_nhan h ON h.ma_ho_so LIKE CONCAT('%', v.ma_ho_so, '%')
  $whereSql
";
$cstmt = $pdo->prepare($countSql);
$cstmt->execute($params);
$totalRows  = (int)$cstmt->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $limit));
$page       = min($page, $totalPages);
$offset     = ($page - 1) * $limit;

/* ===== MAIN LIST ===== */
$sql = "
  SELECT
    vtl.id,
    vtl.ho_so_id,
    vtl.gcn_id,
    v.ma_ho_so,
    g.so_gcn,
    g.chu_so_huu,
    vtl.ngay_tra_lai,
    vtl.ly_do,
    vtl.nguoi_thuc_hien,
    (
      SELECT MAX(e.ngay)
      FROM vanphong_gcn_event e
      WHERE e.gcn_id = vtl.gcn_id AND e.type='vp_to_ub' AND e.ngay > vtl.ngay_tra_lai
    ) AS last_send_after_return
  FROM vanphong_tra_lai_vp vtl
  JOIN vanphong_gcn g ON g.id = vtl.gcn_id
  JOIN vanphong_ho_so v ON v.id = vtl.ho_so_id
  LEFT JOIN ho_so_tiep_nhan h ON h.ma_ho_so LIKE CONCAT('%', v.ma_ho_so, '%')
  $whereSql
  ORDER BY vtl.ngay_tra_lai DESC, vtl.id DESC
  LIMIT $limit OFFSET $offset
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

/* Base query for pagination + back URL */
$baseQuery = $_GET;
unset($baseQuery['page']);
$currUrl   = $_SERVER['REQUEST_URI'] ?? url_base('vanphong_tralai.php');
$backParam = rawurlencode($currUrl);
?>
<!doctype html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Danh sách GCN trả lại VP</title>
  <link rel="stylesheet" href="<?= url_base('assets/dashboard.css') ?>">
  <style>
    :root{
      --bg:#f7f8fb; --surface:#fff; --border:#e5e7eb;
      --ink:#0f172a; --muted:#64748b; --primary:#2563eb; --primary-700:#1e40af;
      --ok:#16a34a; --warn:#b45309; --chip:#f3f6ff;
      --radius:12px; --shadow:0 6px 20px rgba(0,0,0,.06);
      --row-py:8px; --row-font:13.5px;
    }
    .dark{
      --bg:#0b1020; --surface:#141a2e; --border:rgba(255,255,255,.10);
      --ink:#e8ecf8; --muted:#9aa6bf; --primary:#6ea8fe; --primary-700:#3f7cff;
      --chip:rgba(255,255,255,.06); --shadow:0 10px 30px rgba(0,0,0,.35);
    }
    *{box-sizing:border-box}
    body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.45 system-ui,-apple-system,'Segoe UI',Roboto,Arial,sans-serif}
    a{color:var(--primary);text-decoration:none}
    .container{max-width:1200px;margin:18px auto;padding:0 14px}
    .topbar{position:sticky;top:0;z-index:5;background:var(--surface);border-bottom:1px solid var(--border)}
    .topbar-inner{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:10px 14px}
    .title{display:flex;align-items:center;gap:10px}
    .title h1{font-size:18px;margin:0}
    .pill{background:var(--chip);border:1px solid var(--border);border-radius:999px;padding:6px 10px;font-weight:700}
    .card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:var(--shadow);padding:12px;margin:12px 0}
    .filters .row{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
    .input,.btn,.chip,.select{height:36px;border-radius:10px;border:1px solid var(--border);padding:0 12px;background:#fff;color:#111}
    body.dark .input, body.dark .select{background:#0f1427;color:var(--ink)}
    .input{min-width:240px}
    .date{width:150px}
    .select{padding-right:30px}
    .btn{cursor:pointer;font-weight:800}
    .btn.primary{background:var(--primary);border-color:var(--primary);color:#fff}
    .range{display:flex;gap:6px;align-items:center}
    .chip{background:var(--chip);border:1px dashed #cbd5e1;font-weight:700}
    .muted{color:var(--muted)}
    .table-wrap{border-radius:var(--radius);overflow:hidden}
    table{width:100%;border-collapse:collapse;table-layout:fixed;background:var(--surface)}
    thead th{position:sticky;top:0;z-index:1;color:#fff;font-weight:800;background:linear-gradient(0deg, var(--primary) 0, var(--primary-700) 100%)}
    th,td{border:1px solid #eef2f7;padding:var(--row-py) 8px;text-align:center;font-size:var(--row-font);word-break:break-word;vertical-align:middle}
    tbody tr:nth-child(even) td{background:rgba(2,6,23,.02)}
    body.dark tbody tr:nth-child(even) td{background:rgba(255,255,255,.02)}
    tbody tr:hover td{background:rgba(37,99,235,.06)}
    .text-left{text-align:left}
    .text-right{text-align:right}
    .code{font-family:ui-monospace,Menlo,Consolas,monospace}
    .tag{display:inline-block;padding:2px 8px;border:1px dashed #cbd5e1;border-radius:8px}
    .badge{display:inline-flex;align-items:center;gap:6px;padding:4px 10px;border-radius:999px;font-size:12px;font-weight:800;border:1px solid transparent}
    .badge.ok{background:#dcfce7;color:#166534;border-color:#bbf7d0}
    .badge.warn{background:#fef3c7;color:#92400e;border-color:#fde68a}
    .pagination{display:flex;gap:6px;justify-content:center;margin-top:12px;flex-wrap:wrap}
    .page{padding:8px 12px;background:#f3f4f6;border:1px solid var(--border);border-radius:999px;text-decoration:none;color:#111;font-weight:700}
    body.dark .page{background:#0f1427;color:var(--ink)}
    .page.active{background:var(--primary);color:#fff;border-color:var(--primary)}
    .page.info{pointer-events:none;background:transparent}
    .fab{position:fixed;right:16px;bottom:16px;z-index:20;}
    .fab-btn{width:48px;height:48px;border-radius:50%;border:none;cursor:pointer;background:var(--primary);color:#fff;font-size:24px;font-weight:900;box-shadow:var(--shadow)}
    .fab-menu{position:absolute;right:0;bottom:56px;display:none;flex-direction:column;gap:8px;min-width:180px;background:var(--surface);border:1px solid var(--border);border-radius:12px;box-shadow:var(--shadow);padding:8px}
    .fab-menu.show{display:flex}
    .act{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:8px;border:1px solid transparent;color:var(--ink);text-decoration:none;cursor:pointer}
    .act:hover{background:rgba(37,99,235,.08);border-color:var(--border)}
    .act i{width:18px;text-align:center}
    .mini-btn{margin-left:6px;border:1px dashed #cbd5e1;background:var(--chip);border-radius:8px;padding:2px 6px;font-size:12px;cursor:pointer}
    .mini-btn:hover{background:rgba(37,99,235,.08)}
    @media (max-width: 900px){
      .input{min-width:180px}
      .date{width:130px}
      th:nth-child(6), td:nth-child(6){display:none}
    }
  </style>
</head>
<body>
<?php $navbar = __DIR__ . '/navbar.php'; if (is_file($navbar)) include $navbar; ?>

<div class="topbar">
  <div class="topbar-inner container">
    <div class="title">
      <h1>Danh sách GCN trả lại VP</h1>
      <span class="pill">Tổng: <b><?= (int)$totalRows ?></b></span>
      <?php if($from_date || $to_date): ?><span class="pill">Khoảng: <b><?= e($from_date ?: '—') ?></b> → <b><?= e($to_date ?: '—') ?></b></span><?php endif; ?>
      <?php if($q!==''): ?><span class="pill">Từ khóa: “<b><?= e($q) ?></b>”</span><?php endif; ?>
    </div>
    <span class="muted">Bấm <b>Số GCN</b> để mở & sửa chi tiết</span>
  </div>
</div>

<div class="container">
  <div class="card filters">
    <form id="filterForm" method="get" action="<?= url_base('vanphong_tralai.php') ?>" autocomplete="off">
      <div class="row">
        <input class="input" type="text" name="q" placeholder="🔎 Mã hồ sơ hoặc Số GCN" value="<?= e($q) ?>">
        <div class="range">
          <span class="chip" data-range="today">Hôm nay</span>
          <span class="chip" data-range="7d">7 ngày</span>
          <span class="chip" data-range="month">Tháng này</span>
        </div>
        <input class="input date" type="date" name="from_date" value="<?= e($from_date) ?>">
        <input class="input date" type="date" name="to_date" value="<?= e($to_date) ?>">
        <select class="select" name="limit" onchange="document.getElementById('filterForm').requestSubmit()">
          <?php foreach([25,50,100] as $opt): ?>
            <option value="<?= $opt ?>" <?= $opt==$limit?'selected':'' ?>><?= $opt ?>/trang</option>
          <?php endforeach; ?>
        </select>
      </div>
    </form>
    <div class="muted" style="margin-top:6px">Gợi ý: bấm <b>Số GCN</b> để mở chi tiết & sửa · nút <b>Copy</b> sao chép nhanh.</div>
  </div>

  <div class="card table-wrap" style="padding:0">
    <table>
      <thead>
        <tr>
          <th style="width:64px">STT</th>
          <th style="width:12ch">Mã hồ sơ</th>
          <th style="width:18ch">Số GCN</th>
          <th class="text-left">Chủ sở hữu</th>
          <th style="width:12ch">Ngày trả lại</th>
          <th class="text-left">Lý do</th>
          <th style="width:14ch">Người thực hiện</th>
          <th style="width:12ch">Trạng thái</th>
        </tr>
      </thead>
      <tbody>
      <?php if($rows): $i=$offset+1; foreach($rows as $r):
        $done = !empty($r['last_send_after_return']);
        $lydo = (string)($r['ly_do'] ?? '');
        $editUrl = url_base('vanphong_chitiet.php'
          . '?id=' . (int)$r['ho_so_id']
          . '&gcn_id=' . (int)$r['gcn_id']
          . '&action=edit_gcn'
          . '&back=' . $backParam
        );
      ?>
        <tr>
          <td><?= $i++ ?></td>
          <td class="text-right">
            <a href="<?= url_base('vanphong.php?q='.rawurlencode((string)$r['ma_ho_so'])) ?>" style="font-weight:800"><?= e($r['ma_ho_so']) ?></a>
          </td>
          <td>
            <a class="tag code" href="<?= e($editUrl) ?>" title="Mở chi tiết GCN để sửa"><?= e($r['so_gcn']) ?></a>
            <button type="button" class="mini-btn copy-gcn" data-gcn="<?= e($r['so_gcn']) ?>" title="Copy Số GCN">Copy</button>
          </td>
          <td class="text-left"><?= e($r['chu_so_huu'] ?? '') ?></td>
          <td><?= e(date('d/m/Y', strtotime((string)$r['ngay_tra_lai']))) ?></td>
          <td class="text-left">
            <?php if($lydo===''): ?><span class="muted">—</span>
            <?php else: ?><span class="tag" title="<?= e($lydo) ?>"><?= e(mb_strimwidth($lydo,0,40,'…','UTF-8')) ?></span><?php endif; ?>
          </td>
          <td><?= e($r['nguoi_thuc_hien'] ?? '') ?></td>
          <td><?= $done ? '<span class="badge ok">✔ Đã sửa</span>' : '<span class="badge warn">↩ Đang trả lại</span>' ?></td>
        </tr>
      <?php endforeach; else: ?>
        <tr><td colspan="8"><i class="muted">Chưa có bản ghi trả lại</i></td></tr>
      <?php endif; ?>
      </tbody>
    </table>
  </div>

  <?php if ($totalPages > 1): ?>
  <div class="pagination" id="pager">
    <?php
      $firstUrl = '?' . http_build_query(array_merge($baseQuery, ['page'=>1]));
      $prevUrl  = '?' . http_build_query(array_merge($baseQuery, ['page'=>max(1, $page-1)]));
      $nextUrl  = '?' . http_build_query(array_merge($baseQuery, ['page'=>min($totalPages, $page+1)]));
      $lastUrl  = '?' . http_build_query(array_merge($baseQuery, ['page'=>$totalPages]));
    ?>
    <span class="page info">Trang <b><?= $page ?></b>/<b><?= $totalPages ?></b> — <?= number_format($totalRows,0,',','.') ?> bản ghi</span>
    <a class="page" href="<?= $firstUrl ?>">« Đầu</a>
    <a class="page" href="<?= $prevUrl ?>">‹ Trước</a>
    <?php
      $start = max(1, $page - 2);
      $end   = min($totalPages, $page + 2);
      if ($start > 1) echo "<span class='page info'>…</span>";
      for ($p = $start; $p <= $end; $p++):
        $pUrl = '?' . http_build_query(array_merge($baseQuery, ['page'=>$p]));
    ?>
      <a class="page <?= $p==$page?'active':'' ?>" href="<?= $pUrl ?>"><?= $p ?></a>
    <?php endfor; if ($end < $totalPages) echo "<span class='page info'>…</span>"; ?>
    <a class="page" href="<?= $nextUrl ?>">Sau ›</a>
    <a class="page" href="<?= $lastUrl ?>">Cuối »</a>
  </div>
  <?php endif; ?>
</div>

<!-- FAB -->
<div class="fab" id="fab">
  <button class="fab-btn" type="button" aria-label="Hành động">+</button>
  <div class="fab-menu" id="fabMenu" role="menu" aria-hidden="true">
    <button class="act" data-act="submit"  type="button"><i>🔎</i><span>Áp dụng lọc</span></button>
    <a     class="act" href="<?= url_base('vanphong_tralai.php') ?>"><i>↺</i><span>Reset bộ lọc</span></a>
    <button class="act" data-act="density" type="button"><i>↔</i><span>Chế độ Gọn/Thoáng</span></button>
    <button class="act" data-act="theme"   type="button"><i>🌓</i><span>Dark/Light</span></button>
    <button class="act" data-act="top"     type="button"><i>⤴</i><span>Lên đầu trang</span></button>
  </div>
</div>

<!-- Toast -->
<div id="toast" style="position:fixed;left:50%;transform:translateX(-50%);bottom:72px;background:#111827;color:#fff;padding:10px 14px;border-radius:10px;box-shadow:0 8px 26px rgba(0,0,0,.2);opacity:0;pointer-events:none;transition:opacity .2s ease;z-index:30;font-weight:700">Đã sao chép!</div>

<script>
(function(){ // theme
  const root = document.body, key='vp_theme', saved=localStorage.getItem(key);
  if(saved==='dark') root.classList.add('dark');
  document.querySelector('[data-act="theme"]')?.addEventListener('click', ()=>{
    root.classList.toggle('dark');
    localStorage.setItem(key, root.classList.contains('dark')?'dark':'light');
    closeMenu();
  });
})();
(function(){ // density
  const key='vp_density', curr=localStorage.getItem(key)||'compact';
  if(curr==='cozy'){ document.documentElement.style.setProperty('--row-py','12px'); document.documentElement.style.setProperty('--row-font','14px'); }
  document.querySelector('[data-act="density"]')?.addEventListener('click', ()=>{
    const cozy = getComputedStyle(document.documentElement).getPropertyValue('--row-py').trim()!=='8px';
    if(cozy){ document.documentElement.style.setProperty('--row-py','8px'); document.documentElement.style.setProperty('--row-font','13.5px'); localStorage.setItem(key,'compact'); }
    else    { document.documentElement.style.setProperty('--row-py','12px'); document.documentElement.style.setProperty('--row-font','14px');   localStorage.setItem(key,'cozy'); }
    closeMenu();
  });
})();
(function(){ // quick ranges
  const chips=document.querySelectorAll('.chip[data-range]'), form=document.getElementById('filterForm');
  const from=form.querySelector('input[name="from_date"]'), to=form.querySelector('input[name="to_date"]');
  const fmt=d=>d.toISOString().slice(0,10), atLocal=d=>new Date(d.getFullYear(),d.getMonth(),d.getDate());
  chips.forEach(ch=>ch.addEventListener('click', ()=>{
    const k=ch.getAttribute('data-range'), today=atLocal(new Date());
    if(k==='today'){ from.value=fmt(today); to.value=fmt(today); }
    else if(k==='7d'){ const a=new Date(today); a.setDate(a.getDate()-6); from.value=fmt(a); to.value=fmt(today); }
    else if(k==='month'){ const a=new Date(today.getFullYear(),today.getMonth(),1); from.value=fmt(a); to.value=fmt(today); }
    form.requestSubmit();
  }));
})();
(function(){ // copy Số GCN
  const btns=document.querySelectorAll('.copy-gcn'), toast=document.getElementById('toast');
  const show=t=>{ toast.textContent=t||'Đã sao chép!'; toast.style.opacity='1'; setTimeout(()=>toast.style.opacity='0',1200); };
  btns.forEach(b=>b.addEventListener('click', async ()=>{
    const t=b.getAttribute('data-gcn')||''; try{ await navigator.clipboard.writeText(t); show('Đã sao chép: '+t); }catch(e){ show('Không sao chép được'); }
  }));
})();
(function(){ // FAB
  const fab=document.getElementById('fab'), btn=fab.querySelector('.fab-btn'), menu=document.getElementById('fabMenu');
  function toggle(){ menu.classList.toggle('show'); menu.setAttribute('aria-hidden', menu.classList.contains('show')?'false':'true'); }
  window.closeMenu = ()=>{ menu.classList.remove('show'); menu.setAttribute('aria-hidden','true'); };
  btn.addEventListener('click', toggle);
  document.addEventListener('click', e=>{ if(!fab.contains(e.target)) closeMenu(); });
  const form=document.getElementById('filterForm');
  menu.querySelector('[data-act="submit"]')?.addEventListener('click', ()=>{ form.requestSubmit(); closeMenu(); });
  menu.querySelector('[data-act="top"]')?.addEventListener('click', ()=>{ window.scrollTo({top:0,behavior:'smooth'}); closeMenu(); });
})();
</script>
</body>
</html>
