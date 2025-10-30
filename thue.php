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
  <title>Thuế - Chuyển Thông báo thuế</title>
  <link rel="stylesheet" href="assets/dashboard.css">
</head>
<body>
<?php include 'navbar.php'; ?>

<div class="main-layout">
  <section class="center-panel" style="padding:20px;">
    <h2>💰 Thuế - Chuyển Thông báo thuế</h2>
    <p>Trang này sẽ hiển thị danh sách thông báo thuế đã chuyển.</p>
  </section>
</div>

</body>
</html>
