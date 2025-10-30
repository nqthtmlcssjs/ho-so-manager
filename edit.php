<?php
// edit.php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$pdo = db();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('Thiếu id');
}

// check ownership or admin
$stmt = $pdo->prepare("SELECT id, full_name, email, phone, address, created_by FROM profiles WHERE id = ?");
$stmt->execute([$id]);
$profile = $stmt->fetch();
if (!$profile) {
    http_response_code(404);
    exit('Không tìm thấy hồ sơ');
}

if (user_role() !== 'admin' && (int)$profile['created_by'] !== user_id()) {
    http_response_code(403);
    exit('Forbidden');
}

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $full_name = trim($_POST['full_name'] ?? '');
    $email = filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL);
    $phone = preg_replace('/\D+/', '', (string)($_POST['phone'] ?? ''));
    $address = trim($_POST['address'] ?? '');

    if ($full_name === '' || !$email) {
        $err = 'Thiếu họ tên hoặc email hợp lệ.';
    } else {
        $stmt = $pdo->prepare("UPDATE profiles SET full_name = ?, email = ?, phone = ?, address = ?, updated_at = NOW() WHERE id = ?");
        $stmt->execute([$full_name, $email, $phone, $address, $id]);
        audit('update_profile', ['id'=>$id]);
        header('Location: /dashboard.php');
        exit;
    }
}
?>
<!doctype html>
<html>
<head><meta charset="utf-8"><title>Chỉnh sửa hồ sơ</title></head>
<body>
  <h1>Chỉnh sửa hồ sơ #<?= (int)$profile['id'] ?></h1>
  <?php if ($err): ?><div style="color:red"><?=htmlspecialchars($err,ENT_QUOTES,'UTF-8')?></div><?php endif; ?>
  <form method="post" action="edit.php">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= (int)$profile['id'] ?>">
    <label>Họ tên: <input name="full_name" value="<?=htmlspecialchars($profile['full_name'],ENT_QUOTES,'UTF-8')?>" required></label><br>
    <label>Email: <input name="email" type="email" value="<?=htmlspecialchars($profile['email'],ENT_QUOTES,'UTF-8')?>" required></label><br>
    <label>Phone: <input name="phone" value="<?=htmlspecialchars($profile['phone'],ENT_QUOTES,'UTF-8')?>"></label><br>
    <label>Address: <textarea name="address"><?=htmlspecialchars($profile['address'],ENT_QUOTES,'UTF-8')?></textarea></label><br>
    <button type="submit">Lưu</button>
  </form>
</body>
</html>
