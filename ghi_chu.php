<?php
// ghi_chu.php — Ghi chú & cập nhật hồ sơ (liên thông theo id hoặc ma_ho_so, theme tối hiện đại + toast)
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$pdo       = db();
$user      = $_SESSION['user'] ?? [];
$isAdmin   = (strtolower((string)($user['role'] ?? 'user')) === 'admin');
$userName  = (string)($user['username'] ?? 'Ẩn danh');

/* ====== Helpers ====== */
function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }

function same_host(string $url): bool {
  $host = $_SERVER['HTTP_HOST'] ?? '';
  $p = parse_url($url);
  if (!$p) return false;
  if (!isset($p['host'])) return true;
  return (strcasecmp($p['host'], $host) === 0);
}
function safe_return_url(string $ret): string {
  $base = rtrim(url_base(''), '/');
  $ret = trim($ret);
  if ($ret === '') return '';
  if (preg_match('~^https?://~i', $ret)) return same_host($ret) ? $ret : '';
  if ($base !== '' && str_starts_with($ret, $base)) return $ret;
  if (str_starts_with($ret, '/')) return $ret;
  if (preg_match('~^[A-Za-z0-9_./-]+(\?.*)?$~', $ret)) return $base . '/' . ltrim($ret, '/');
  return '';
}

/* ====== Resolve input (id hoặc ma_ho_so) ====== */
// NEW: chấp nhận cả ?ma=H26... để mở trang khi chỉ có mã
$ho_so_id   = (int)($_GET['id'] ?? 0);
$ma_ho_so_q = trim((string)($_GET['ma'] ?? ''));

if ($ho_so_id <= 0 && $ma_ho_so_q !== '') {
  // resolve ho_so_id từ ma_ho_so (exact → fallback tail LIKE)
  $st = $pdo->prepare("SELECT id FROM ho_so_tiep_nhan WHERE ma_ho_so=? LIMIT 1");
  $st->execute([$ma_ho_so_q]);
  $ho_so_id = (int)($st->fetchColumn() ?: 0);
  if ($ho_so_id <= 0 && strpos($ma_ho_so_q,'-') !== false) {
    $p = array_values(array_filter(explode('-',$ma_ho_so_q),'strlen'));
    if (count($p)>=2) {
      $last2 = $p[count($p)-2].'-'.$p[count($p)-1];
      $st = $pdo->prepare("SELECT id FROM ho_so_tiep_nhan WHERE ma_ho_so LIKE ? ORDER BY id DESC LIMIT 1");
      $st->execute(['%'.$last2.'%']);
      $ho_so_id = (int)($st->fetchColumn() ?: 0);
    }
  }
}

if ($ho_so_id <= 0) {
  http_response_code(400);
  exit('Hồ sơ không hợp lệ.');
}

/* ====== Resolve backUrl ====== */
$incomingReturn = (string)($_GET['return'] ?? $_POST['return'] ?? '');
$backUrl = safe_return_url($incomingReturn);
if ($backUrl === '' && !empty($_SERVER['HTTP_REFERER']) && same_host($_SERVER['HTTP_REFERER'])) {
  $backUrl = $_SERVER['HTTP_REFERER'];
}
if ($backUrl === '') $backUrl = url_base('dashboard.php');
$backQS = '&return=' . urlencode($backUrl);

/* ====== Lấy hồ sơ ====== */
$hStmt = $pdo->prepare("SELECT * FROM ho_so_tiep_nhan WHERE id = ?");
$hStmt->execute([$ho_so_id]);
$ho_so = $hStmt->fetch();
if (!$ho_so) {
  http_response_code(404);
  exit('Hồ sơ không tồn tại.');
}

/* ====== POST HANDLERS ====== */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  csrf_verify();

  // NEW: cho phép POST ghi chú bằng ma_ho_so (từ form ngoài trang khác)
  if (isset($_POST['ma_ho_so']) && !$ho_so_id) {
    $ma_in = trim((string)$_POST['ma_ho_so']);
    if ($ma_in !== '') {
      $st = $pdo->prepare("SELECT id FROM ho_so_tiep_nhan WHERE ma_ho_so=? LIMIT 1");
      $st->execute([$ma_in]);
      $ho_so_id = (int)($st->fetchColumn() ?: 0);
    }
  }

  // Cập nhật hồ sơ (admin)
  if (isset($_POST['update_ho_so']) && $isAdmin) {
    $ten_thu_tuc   = trim((string)($_POST['ten_thu_tuc'] ?? ''));
    $ho_ten        = trim((string)($_POST['ho_ten'] ?? ''));
    $dia_chi       = trim((string)($_POST['dia_chi'] ?? ''));
    $don_vi_xu_ly  = trim((string)($_POST['don_vi_xu_ly'] ?? ''));

    $chk = $pdo->prepare("SELECT COUNT(*) FROM ho_so_tiep_nhan WHERE id=?");
    $chk->execute([$ho_so_id]);
    if ((int)$chk->fetchColumn() === 0) {
      flash_set('err', '❌ Hồ sơ này đã bị xóa hoặc không tồn tại.');
      header('Location: ' . $backUrl);
      exit;
    }

    $uStmt = $pdo->prepare("
      UPDATE ho_so_tiep_nhan
         SET ten_thu_tuc=?, ho_ten=?, dia_chi=?, don_vi_xu_ly=?
       WHERE id=?
    ");
    $uStmt->execute([$ten_thu_tuc, $ho_ten, $dia_chi, $don_vi_xu_ly, $ho_so_id]);
    flash_set('msg', '✅ Đã lưu thay đổi hồ sơ.');
    header('Location: ' . url_base('ghi_chu.php?id=' . $ho_so_id . $backQS));
    exit;
  }

  // Thêm ghi chú
  if (isset($_POST['ghi_chu'])) {
    $ghi_chu = trim((string)$_POST['ghi_chu']);
    if ($ghi_chu !== '') {
      $pdo->prepare("
        INSERT INTO ghi_chu_ho_so (ho_so_id, user_name, ghi_chu, ngay_tao)
        VALUES (?, ?, ?, NOW())
      ")->execute([$ho_so_id, $userName, $ghi_chu]);
      flash_set('msg', '💬 Đã thêm ghi chú.');
    }
    header('Location: ' . url_base('ghi_chu.php?id=' . $ho_so_id . $backQS));
    exit;
  }

  // Sửa ghi chú
  if (isset($_POST['edit_note_id']) && $isAdmin) {
    $note_id = (int)$_POST['edit_note_id'];
    $ghi_chu = trim((string)($_POST['edit_ghi_chu'] ?? ''));
    $pdo->prepare("UPDATE ghi_chu_ho_so SET ghi_chu=? WHERE id=? AND ho_so_id=?")
        ->execute([$ghi_chu, $note_id, $ho_so_id]);
    flash_set('msg', '✏️ Đã cập nhật ghi chú.');
    header('Location: ' . url_base('ghi_chu.php?id=' . $ho_so_id . $backQS));
    exit;
  }

  // Xóa ghi chú
  if (isset($_POST['delete_note']) && $isAdmin) {
    $note_id = (int)$_POST['delete_note'];
    $pdo->prepare("DELETE FROM ghi_chu_ho_so WHERE id=? AND ho_so_id=?")->execute([$note_id, $ho_so_id]);
    flash_set('msg', '🗑 Đã xóa ghi chú.');
    header('Location: ' . url_base('ghi_chu.php?id=' . $ho_so_id . $backQS));
    exit;
  }

  header('Location: ' . url_base('ghi_chu.php?id=' . $ho_so_id . $backQS));
  exit;
}

/* ====== Lấy ghi chú ====== */
$nStmt = $pdo->prepare("
  SELECT id, user_name, ghi_chu, ngay_tao
  FROM ghi_chu_ho_so
  WHERE ho_so_id=?
  ORDER BY ngay_tao DESC, id DESC
");
$nStmt->execute([$ho_so_id]);
$notes = $nStmt->fetchAll();
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <title>Ghi chú hồ sơ <?= e($ho_so['ma_ho_so'] ?? '') ?></title>
  <link rel="stylesheet" href="<?= url_base('assets/ghi_chu.css') ?>">
  <style>
    /* NEW: vài tinh chỉnh nhỏ cho thống nhất với vanphong.php */
    .notes-panel .note-form textarea { border:1px solid #e5e7eb; border-radius:8px; padding:8px 10px; }
    .notes-panel .btn-save{ background:var(--primary,#2563eb); color:#fff; border:none; border-radius:8px; padding:8px 12px; font-weight:600; cursor:pointer; }
    .notes-list .note-card{ border:1px solid #e5e7eb; border-radius:10px; padding:10px 12px; background:#fff; }
    .note-header{ display:flex; justify-content:space-between; color:#334155; font-size:13px; margin-bottom:4px;}
    .note-body{ white-space:pre-line; }
    .btn-link{ background:none; border:none; color:#2563eb; cursor:pointer; }
    .btn-link.danger{ color:#dc2626; }
    .back-btn{ position:fixed; bottom:16px; left:16px; background:#111827; color:#fff; padding:8px 12px; border-radius:999px; text-decoration:none; }
    .alert{ display:none; } /* ẩn alert gốc, dùng toast dưới */
    .toast{ position:fixed; right:16px; top:16px; background:#111827; color:#fff; border-radius:10px; padding:10px 14px; box-shadow:0 4px 12px rgba(0,0,0,.15); transition:.3s; }
    .toast .title{ font-weight:700; margin-bottom:2px; }
  </style>
</head>
<body>

<?php if ($m = flash_get('msg')): ?><div class="alert success"><?= e($m) ?></div><?php endif; ?>
<?php if ($err = flash_get('err')): ?><div class="alert danger"><?= e($err) ?></div><?php endif; ?>

<div class="ghi-chu-layout">

  <!-- Panel trái -->
  <aside class="left-panel">
    <?php if ($isAdmin): ?>
      <h3>✏️ Cập nhật hồ sơ</h3>
      <form method="post" class="update-form" action="<?= url_base('ghi_chu.php?id='.$ho_so_id) ?>">
        <?= csrf_field() ?>
        <input type="hidden" name="return" value="<?= e($backUrl) ?>">

        <label>Tên thủ tục</label>
        <textarea name="ten_thu_tuc" rows="2"><?= e($ho_so['ten_thu_tuc'] ?? '') ?></textarea>

        <label>Họ tên</label>
        <textarea name="ho_ten" rows="2"><?= e($ho_so['ho_ten'] ?? '') ?></textarea>

        <label>Địa chỉ</label>
        <textarea name="dia_chi" rows="3"><?= e($ho_so['dia_chi'] ?? '') ?></textarea>

        <label>Đơn vị xử lý</label>
        <input type="text" name="don_vi_xu_ly" value="<?= e($ho_so['don_vi_xu_ly'] ?? '') ?>">

        <button type="submit" name="update_ho_so" value="1" class="btn-save">💾 Lưu thay đổi</button>
      </form>
    <?php endif; ?>
  </aside>

  <!-- Panel ghi chú -->
  <section class="notes-panel">
    <h3>📜 Ghi chú hồ sơ: <?= e($ho_so['ma_ho_so'] ?? '') ?></h3>

    <form method="post" class="note-form" action="<?= url_base('ghi_chu.php?id='.$ho_so_id) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="return" value="<?= e($backUrl) ?>">
      <!-- NEW: để form ngoài có thể reuse, chấp nhận cả ma_ho_so -->
      <input type="hidden" name="ma_ho_so" value="<?= e($ho_so['ma_ho_so'] ?? '') ?>">
      <textarea name="ghi_chu" rows="3" placeholder="Nhập ghi chú mới..."></textarea>
      <button type="submit" class="btn-save">💾 Lưu ghi chú</button>
    </form>

    <div class="notes-list">
      <?php if ($notes): foreach ($notes as $n): ?>
        <div class="note-card">
          <div class="note-header">
            <span>👤 <?= e($n['user_name'] ?: 'Ẩn danh') ?></span>
            <span>🕒 <?= e(date('d/m/Y H:i', strtotime((string)$n['ngay_tao']))) ?></span>
          </div>
          <div class="note-body"><?= nl2br(e($n['ghi_chu'])) ?></div>
          <?php if ($isAdmin): ?>
            <div class="note-actions" style="margin-top:6px">
              <button type="button" class="btn-link" data-note-id="<?= (int)$n['id'] ?>" data-note-text="<?= e($n['ghi_chu']) ?>" onclick="editNote(this)">✏ Sửa</button>
              <form method="post" action="<?= url_base('ghi_chu.php?id='.$ho_so_id) ?>" style="display:inline" onsubmit="return confirm('Xóa ghi chú này?')">
                <?= csrf_field() ?>
                <input type="hidden" name="return" value="<?= e($backUrl) ?>">
                <input type="hidden" name="delete_note" value="<?= (int)$n['id'] ?>">
                <button type="submit" class="btn-link danger">🗑 Xóa</button>
              </form>
            </div>
          <?php endif; ?>
        </div>
      <?php endforeach; else: ?>
        <p><i>Chưa có ghi chú nào.</i></p>
      <?php endif; ?>
    </div>

    <?php if ($isAdmin): ?>
    <form method="post" id="edit-note-form" class="note-edit-form" style="display:none;" action="<?= url_base('ghi_chu.php?id='.$ho_so_id) ?>">
      <?= csrf_field() ?>
      <input type="hidden" name="return" value="<?= e($backUrl) ?>">
      <input type="hidden" name="edit_note_id" id="edit_note_id">
      <textarea name="edit_ghi_chu" id="edit_ghi_chu" rows="3"></textarea>
      <div class="note-edit-actions" style="margin-top:6px">
        <button type="submit" class="btn-save">💾 Lưu</button>
        <button type="button" class="btn-cancel btn-link danger" onclick="cancelEdit()">Hủy</button>
      </div>
    </form>
    <?php endif; ?>
  </section>

</div>

<a href="<?= e($backUrl) ?>" class="back-btn">⬅ Quay lại danh sách</a>

<script>
// Toast effect cho flash message
(function(){
  const ok = document.querySelector('.alert.success');
  const er = document.querySelector('.alert.danger');
  function showToast(text, type){
    const t = document.createElement('div');
    t.className = 'toast ' + (type || 'success');
    t.innerHTML = `<div class="title">${type === 'error' ? 'Lỗi' : 'Thành công'}</div>
                   <div class="desc">${text}</div>`;
    document.body.appendChild(t);
    setTimeout(()=> t.style.opacity='0', 2400);
    setTimeout(()=> t.remove(), 2800);
  }
  if (ok){ showToast(ok.textContent.trim(), 'success'); ok.remove(); }
  if (er){ showToast(er.textContent.trim(), 'error');   er.remove(); }
})();

function editNote(btn) {
  const id   = btn.getAttribute('data-note-id');
  const text = btn.getAttribute('data-note-text');
  document.getElementById('edit_note_id').value = id;
  document.getElementById('edit_ghi_chu').value = text;
  document.getElementById('edit-note-form').style.display = 'block';
  document.getElementById('edit-note-form').scrollIntoView({behavior:'smooth', block:'center'});
}
function cancelEdit() {
  const form = document.getElementById('edit-note-form');
  form.style.display = 'none';
  document.getElementById('edit_note_id').value = '';
  document.getElementById('edit_ghi_chu').value = '';
}
</script>

</body>
</html>
