<?php
// admin.php — FULL PATCHED VERSION
declare(strict_types=1);

/**
 * Yêu cầu: inc/bootstrap.php phải cung cấp:
 * - db(), csrf_token(), csrf_verify(), require_login(), require_role(), audit(), BASE, DEBUG (optional)
 */
require_once __DIR__ . '/inc/bootstrap.php';

/* =======================
   Fallbacks (nếu thiếu)
   ======================= */
if (!function_exists('require_login')) {
  function require_login(): void {
    if (empty($_SESSION['user'])) {
      header('Location: ' . (defined('BASE') ? rtrim((string)BASE, '/') : '') . '/login.php');
      exit;
    }
  }
}
if (!function_exists('require_role')) {
  function require_role(string $role): void {
    $u = $_SESSION['user'] ?? [];
    $urole = strtolower((string)($u['role'] ?? ''));
    if ($urole !== strtolower($role)) {
      http_response_code(403);
      echo '<h1>403</h1><p>Bạn không có quyền truy cập trang này.</p>';
      exit;
    }
  }
}
if (!function_exists('audit')) {
  function audit(string $event, array $data = []): void {
    if (defined('DEBUG') && DEBUG) error_log("[AUDIT] $event " . json_encode($data, JSON_UNESCAPED_UNICODE));
  }
}
if (!function_exists('csrf_field')) {
  function csrf_field(): string {
    $t = csrf_token();
    return '<input type="hidden" name="csrf" value="'.htmlspecialchars($t, ENT_QUOTES, 'UTF-8').'">';
  }
}

/* =======================
   Helpers
   ======================= */

function status_to_bool($s): int {
  if (is_numeric($s)) return ((int)$s) ? 1 : 0;
  $s = strtolower((string)$s);
  // mở rộng các nhãn "đã duyệt"
  return in_array($s, ['approved','active','activated','enabled','1','ok'], true) ? 1 : 0;
}
function bool_to_label(int $b): string {
  return $b === 1 ? 'approved' : 'pending';
}

/* =======================
   Authz
   ======================= */
require_login();
require_role('admin');

/* =======================
   State chung
   ======================= */
$pdo = db();
$err = '';
$msg = '';

$currentUser = $_SESSION['user'] ?? null;
$currentUserId = (int)($currentUser['id'] ?? 0);
$currentUserRole = strtolower((string)($currentUser['role'] ?? ''));
$displayName = htmlspecialchars($currentUser['username'] ?? 'admin', ENT_QUOTES, 'UTF-8');
$isAdmin = ($currentUserRole === 'admin');

/* =======================
   POST actions (approve/delete) – PRG + flash
   ======================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_verify();

  $action = (string)($_POST['action'] ?? '');
  $id = (int)($_POST['id'] ?? 0);

  try {
    if ($action === 'approve' && $id > 0) {
      if (!$isAdmin) {
        $err = 'Bạn không có quyền duyệt.';
      } else {
        $stmt = $pdo->prepare("UPDATE users SET status = 'approved' WHERE id = ?");
        $stmt->execute([$id]);
        audit('user_approve', ['id' => $id, 'by' => $currentUserId]);
        $msg = 'Đã duyệt người dùng #' . $id;
      }
    } elseif ($action === 'delete' && $id > 0) {
      if (!$isAdmin) {
        $err = 'Bạn không có quyền xóa.';
      } elseif ($id === $currentUserId) {
        $err = 'Không thể tự xóa tài khoản đang đăng nhập!';
      } else {
        $stmtRole = $pdo->prepare("SELECT role FROM users WHERE id = ?");
        $stmtRole->execute([$id]);
        $targetRole = strtolower((string)$stmtRole->fetchColumn());

        if ($targetRole === 'admin') {
          $err = 'Không thể xóa tài khoản có quyền admin.';
        } else {
          $stmt = $pdo->prepare("DELETE FROM users WHERE id = ?");
          $stmt->execute([$id]);
          audit('user_delete', ['id' => $id, 'by' => $currentUserId]);
          $msg = 'Đã xóa người dùng #' . $id;
        }
      }
    } else {
      $err = 'Thao tác không hợp lệ.';
    }
  } catch (Throwable $e) {
    $err = 'Lỗi hệ thống khi xử lý thao tác.';
    if (defined('DEBUG') && DEBUG) error_log($e->getMessage());
  }

  // Flash + Redirect
  $_SESSION['flash_msg'] = $msg ?: ($err ? '' : 'Thao tác thành công.');
  $_SESSION['flash_err'] = $err ?: '';
  header('Location: ' . url_base('admin.php'));
  exit;
}

/* =======================
   Lọc tìm kiếm (GET)
   ======================= */
$q = trim((string)($_GET['q'] ?? ''));
$users = [];
try {
  if ($q !== '') {
    $like = '%' . $q . '%';
    $stmt = $pdo->prepare(
      "SELECT id, username, gmail, role, status, created_at
       FROM users
       WHERE username LIKE ? OR gmail LIKE ?
       ORDER BY id DESC"
    );
    $stmt->execute([$like, $like]);
  } else {
    $stmt = $pdo->query(
      "SELECT id, username, gmail, role, status, created_at
       FROM users
       ORDER BY id DESC"
    );
  }
  $users = $stmt->fetchAll();
} catch (Throwable $e) {
  $err = 'Không thể tải danh sách người dùng.';
  if (defined('DEBUG') && DEBUG) error_log($e->getMessage());
}

/* =======================
   Thống kê
   ======================= */
try {
  $all = $pdo->query("SELECT status FROM users")->fetchAll(PDO::FETCH_COLUMN);
  $total = is_array($all) ? count($all) : 0;
  $approved = 0; $pending = 0;
  foreach ((array)$all as $st) {
    status_to_bool($st) ? $approved++ : $pending++;
  }
  $admins = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE LOWER(role)='admin'")->fetchColumn();
} catch (Throwable $e) {
  $total = $pending = $approved = $admins = 0;
  if (defined('DEBUG') && DEBUG) error_log($e->getMessage());
}

/* =======================
   Flash lấy ra để hiển thị
   ======================= */
$flashMsg = $_SESSION['flash_msg'] ?? '';
$flashErr = $_SESSION['flash_err'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_err']);

?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Quản trị người dùng</title>
  <link rel="stylesheet" href="<?= url_base('assets/admin.css') ?>">
</head>
<body>
<div class="app">
  <header class="header">
    <div class="h-left">
      <div class="brand"><div class="badge">A</div> Admin Console</div>
      <nav class="h-nav">
        <a href="<?= url_base('home.php') ?>">Menu</a>
        <a href="<?= url_base('admin.php') ?>" class="active">Người dùng</a>
      </nav>
    </div>
    <div class="h-right">
      <div class="user-chip">Người dùng: <?= $displayName ?></div>
      <a class="btn-logout" href="<?= url_base('logout.php') ?>">Đăng xuất</a>
    </div>
  </header>

  <aside class="sidebar">
    <div class="sb-title">Điều hướng</div>
    <nav class="nav">
      <a href="<?= url_base('home.php') ?>"><span class="dot"></span> Menu</a>
      <a class="active" href="<?= url_base('admin.php') ?>"><span class="dot"></span> Quản lý người dùng</a>
    </nav>
  </aside>

  <main class="main">
    <?php if ($flashMsg): ?>
      <div class="alert success"><?= htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($flashErr || $err): /* $err vẫn hiển thị nếu có lỗi khi load GET */ ?>
      <div class="alert danger"><?= htmlspecialchars($flashErr ?: $err, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <section class="cards">
      <div class="card"><div class="label">Tổng người dùng</div><div class="value"><?= (int)$total ?></div></div>
      <div class="card"><div class="label">Đang chờ duyệt</div><div class="value"><?= (int)$pending ?></div></div>
      <div class="card"><div class="label">Đã duyệt</div><div class="value"><?= (int)$approved ?></div></div>
      <div class="card"><div class="label">Quản trị viên</div><div class="value"><?= (int)$admins ?></div></div>
    </section>

    <form class="filters" method="get" action="<?= url_base('admin.php') ?>" autocomplete="off">
      <input class="input" type="text" name="q" placeholder="Tìm username/email..." value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>">
      <button class="btn" type="submit">Tìm</button>
      <a class="btn" href="<?= url_base('admin.php') ?>">Reset</a>
      <span class="spacer"></span><span class="small">Duyệt/Xóa: POST + CSRF & kiểm tra quyền</span>
    </form>

    <section class="table-wrap">
      <div class="table-head">
        <h3>Danh sách người dùng</h3>
        <div class="table-actions"><a class="btn" href="<?= url_base('admin.php') ?>">Làm mới</a></div>
      </div>
      <table>
        <thead>
          <tr><th>ID</th><th>Username</th><th>Email</th><th>Quyền</th><th>Trạng thái</th><th>Thao tác</th></tr>
        </thead>
        <tbody>
          <?php foreach ($users as $u):
            $sid = (int)$u['id'];
            $uname = htmlspecialchars((string)$u['username'], ENT_QUOTES, 'UTF-8');
            $gmail = htmlspecialchars((string)($u['gmail'] ?? ''), ENT_QUOTES, 'UTF-8');
            $role  = htmlspecialchars((string)$u['role'], ENT_QUOTES, 'UTF-8');
            $roleLower = strtolower((string)$u['role']);
            $stBool = status_to_bool($u['status']);
            $stLabel = bool_to_label($stBool);
          ?>
          <tr>
            <td data-th="ID">#<?= $sid ?></td>
            <td data-th="Username"><?= $uname ?></td>
            <td data-th="Email"><?= $gmail ?></td>
            <td data-th="Quyền"><span class="badge <?= $roleLower==='admin'?'approved':'' ?>"><?= $role ?></span></td>
            <td data-th="Trạng thái"><span class="badge <?= $stBool===1?'approved':'pending' ?>"><?= $stLabel ?></span></td>
            <td data-th="Thao tác" class="flex">
              <?php if ($stBool === 0 && $isAdmin): ?>
                <form method="post" style="display:inline" action="<?= url_base('admin.php') ?>">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="approve">
                  <input type="hidden" name="id" value="<?= $sid ?>">
                  <button class="btn primary" type="submit">Duyệt</button>
                </form>
              <?php endif; ?>

              <?php if ($isAdmin && $sid !== $currentUserId && $roleLower !== 'admin'): ?>
                <form method="post" style="display:inline" action="<?= url_base('admin.php') ?>" onsubmit="return confirm('Xóa user này?');">
                  <?= csrf_field() ?>
                  <input type="hidden" name="action" value="delete">
                  <input type="hidden" name="id" value="<?= $sid ?>">
                  <button class="btn btn-danger" type="submit">Xóa</button>
                </form>
              <?php endif; ?>

              <?php if (defined('DEBUG') && DEBUG): ?>
                <small class="muted" style="margin-left:8px;">
                  isAdmin=<?= $isAdmin?1:0 ?> |
                  selfRow=<?= ($sid===$currentUserId)?1:0 ?> |
                  targetRole=<?= htmlspecialchars($roleLower, ENT_QUOTES, 'UTF-8') ?> |
                  stBool=<?= (int)$stBool ?>
                </small>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$users): ?>
            <tr><td colspan="6" style="text-align:center;color:#777;">Không có dữ liệu</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </section>
  </main>
</div>
</body>
</html>
