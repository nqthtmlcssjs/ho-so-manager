<?php
// add.php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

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
        $pdo = db();
        $stmt = $pdo->prepare("INSERT INTO profiles (full_name, email, phone, address, created_by, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$full_name, $email, $phone, $address, user_id()]);
        $insertId = (int)$pdo->lastInsertId();
        audit('create_profile', ['id'=>$insertId]);
        header('Location: /dashboard.php');
        exit;
    }
}
?>
<!doctype html>
<html>
<head><meta charset="utf-8"><title>Thêm hồ sơ</title></head>
<body>
  <h1>Thêm hồ sơ</h1>
  <?php if ($err): ?><div style="color:red"><?=htmlspecialchars($err,ENT_QUOTES,'UTF-8')?></div><?php endif; ?>
  <form method="post" action="add.php">
    <?= csrf_field() ?>
    <label>Họ tên: <input name="full_name" required></label><br>
    <label>Email: <input name="email" type="email" required></label><br>
    <label>Phone: <input name="phone"></label><br>
    <label>Address: <textarea name="address"></textarea></label><br>
    <button type="submit">Thêm</button>
  </form>
</body>
</html>
