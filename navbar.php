<?php
if (session_status() === PHP_SESSION_NONE) session_start();
require_once __DIR__ . '/inc/bootstrap.php';
$user = $_SESSION['user'] ?? null;
$current = basename($_SERVER['PHP_SELF']);
?>
<nav class="navbar" style="display:flex;gap:12px;align-items:center;justify-content:space-between;background:#fff;padding:10px 14px;box-shadow:0 1px 4px rgba(0,0,0,.06)">
  <a href="<?= url_base('home.php') ?>" class="logo" style="text-decoration:none;color:#1877f2;font-weight:700">🏠 Hệ thống HCC10</a>
  <div class="nav-links" style="display:flex;gap:10px">
    <?php if ($user && can('dashboard','view')): ?>
      <a href="<?= url_base('dashboard.php') ?>" class="<?= $current==='dashboard.php'?'active':'' ?>">Hồ sơ tiếp nhận</a>
    <?php endif; ?>
    <?php if ($user && can('vanphong','view')): ?>
      <a href="<?= url_base('vanphong.php') ?>" class="<?= $current==='vanphong.php'?'active':'' ?>">VP Đăng ký Đất</a>
    <?php endif; ?>
    <?php if ($user && can('thue','view')): ?>
      <a href="<?= url_base('thue.php') ?>" class="<?= $current==='thue.php'?'active':'' ?>">Thuế</a>
    <?php endif; ?>
    <?php if ($user && can('nopthue','view')): ?>
      <a href="<?= url_base('nopthue.php') ?>" class="<?= $current==='nopthue.php'?'active':'' ?>">Công dân</a>
    <?php endif; ?>
    <?php if ($user && can('trakq','view')): ?>
      <a href="<?= url_base('trakq.php') ?>" class="<?= $current==='trakq.php'?'active':'' ?>">Trả kết quả</a>
    <?php endif; ?>
    <?php if (($user['role'] ?? 'user') === 'admin'): ?>
      <a href="<?= url_base('admin.php') ?>" class="<?= $current==='admin.php'?'active':'' ?>">⚙ Quản trị</a>
    <?php endif; ?>
  </div>
  <div class="nav-user">
    <?php if ($user): ?>
      <span class="username">👤 <?= e($user['username'] ?? '') ?></span>
      <a href="<?= url_base('logout.php') ?>" class="logout-btn">Đăng xuất</a>
    <?php endif; ?>
  </div>
</nav>
