<?php
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
if (empty($_SESSION['user'])) { header('Location: '.BASE.'/login.php'); exit; }
$user = $_SESSION['user'];
$displayName = htmlspecialchars($user['username'] ?? 'Người dùng', ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Trang chính - HCC10</title>
<link rel="stylesheet" href="<?= BASE ?>/assets/dashboard.css">
<style>
.home-container{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:24px;padding:40px 30px;max-width:1200px;margin:0 auto}
.home-card{background:#fff;border-radius:10px;box-shadow:0 2px 10px rgba(0,0,0,.1);padding:35px 20px;text-align:center;text-decoration:none;color:#222;transition:.25s;min-height:160px}
.home-card:hover{transform:translateY(-6px) scale(1.02);box-shadow:0 8px 20px rgba(0,0,0,.1)}
.home-card h2{font-size:22px;color:#1877f2;margin:0 0 10px}
.home-card p{font-size:14px;color:#555;margin:0}
</style>
</head>
<body>
<?php include __DIR__ . '/navbar.php'; ?>
<div class="home-container">
  <?php if (can('dashboard','view')): ?>
  <a href="<?= BASE ?>/dashboard.php" class="home-card">
    <h2>📑 Hồ sơ tiếp nhận</h2><p>Xem, lọc và quản lý hồ sơ đã tiếp nhận.</p>
  </a><?php endif; ?>

  <?php if (can('vanphong','view')): ?>
  <a href="<?= BASE ?>/vanphong.php" class="home-card">
    <h2>🏢 VP Đăng ký Đất</h2><p>Quản lý hồ sơ trả kết quả từ VP đăng ký đất.</p>
  </a><?php endif; ?>

  <?php if (can('thue','view')): ?>
  <a href="<?= BASE ?>/thue.php" class="home-card">
    <h2>💰 Thuế - Thông báo</h2><p>Danh sách thông báo thuế, xử lý và chuyển thông báo.</p>
  </a><?php endif; ?>

  <?php if (can('nopthue','view')): ?>
  <a href="<?= BASE ?>/nopthue.php" class="home-card">
    <h2>👨‍👩‍👧‍👦 Công dân nộp thuế</h2><p>Ghi nhận thông tin nộp thuế từ công dân.</p>
  </a><?php endif; ?>

  <?php if (can('trakq','view')): ?>
  <a href="<?= BASE ?>/trakq.php" class="home-card">
    <h2>📬 Trả kết quả</h2><p>Danh sách hồ sơ đã trả kết quả và người nhận.</p>
  </a><?php endif; ?>
</div>
</body>
</html>
