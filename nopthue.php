<?php

if (!isset($_SESSION['user'])) {
  header("Location: login.php");
  exit;
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Công dân - Nộp thông báo thuế</title>
  <link rel="stylesheet" href="assets/dashboard.css">
</head>
<body>
<?php include 'navbar.php'; ?>

<div class="main-layout">
  <section class="center-panel" style="padding:20px;">
    <h2>👨‍👩‍👧‍👦 Công dân nộp thông báo thuế - Giấy nộp tiền</h2>
    <p>Trang này sẽ hiển thị danh sách hồ sơ công dân đã nộp thông báo thuế.</p>
  </section>
</div>

</body>
</html>
