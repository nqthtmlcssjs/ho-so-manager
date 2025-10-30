<?php
require_once __DIR__ . '/inc/bootstrap.php';

$err = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_verify();

  // Nhận & chuẩn hoá dữ liệu
  $username = trim((string)($_POST['username'] ?? ''));
  $emailRaw = trim((string)($_POST['email'] ?? ''));
  $email = filter_var(strtolower($emailRaw), FILTER_VALIDATE_EMAIL);
  $password = (string)($_POST['password'] ?? '');

  // Luật nhẹ nhàng: username 3–32 ký tự, a-z0-9._-, pass >= 8
  $validUsername = $username !== '' &&
                   mb_strlen($username) >= 3 &&
                   mb_strlen($username) <= 32 &&
                   preg_match('/^[a-z0-9._-]+$/i', $username);

  if (!$validUsername || !$email || strlen($password) < 8) {
    $err = 'Vui lòng nhập đúng định dạng: Tên (3–32 ký tự, a-z0-9._-), email hợp lệ và mật khẩu ≥ 8 ký tự.';
  } else {
    try {
      $pdo = db();
      $hash = password_hash($password, PASSWORD_DEFAULT);

      // Khuyến nghị: đảm bảo có UNIQUE INDEX cho username và gmail
      $stmt = $pdo->prepare(
        "INSERT INTO users (username, gmail, password, role, status, created_at)
         VALUES (?, ?, ?, 'user', 'pending', NOW())"
      );
      $stmt->execute([$username, $email, $hash]);

      $success = 'Đăng ký thành công! Tài khoản đang chờ quản trị viên phê duyệt. Bạn có thể quay lại trang đăng nhập.';
    } catch (Throwable $e) {
      // Không lộ chi tiết, chỉ log nếu bật DEBUG
      if (defined('DEBUG') && DEBUG) error_log($e->getMessage());
      $err = 'Không thể tạo tài khoản (có thể email hoặc tên đã tồn tại).';
    }
  }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Đăng ký - HCC10</title>

<style>
/* ======= BIẾN MÀU & NỀN (đồng bộ trang đăng nhập) ======= */
:root{
  --bg: #0b1320;
  --card: #0f172a;
  --text: #e6eaf2;
  --muted: #94a3b8;
  --primary: #60a5fa;
  --primary-hover:#3b82f6;
  --success:#34d399;
  --success-hover:#10b981;
  --danger:#f87171;
  --ring: 0 0 0 3px rgba(59,130,246,.35);
  --shadow: 0 12px 34px rgba(0,0,0,.35), 0 1px 2px rgba(0,0,0,.25);
  --border: 1px solid rgba(148,163,184,.2);
}

*{box-sizing:border-box;margin:0;padding:0;}
html,body{height:100%;}
body{
  font-family: "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
  color: var(--text);
  background:
    radial-gradient(1200px 500px at 10% -10%, rgba(24,119,242,.10), transparent 60%),
    radial-gradient(900px 400px at 110% 110%, rgba(52,211,153,.10), transparent 60%),
    var(--bg);
}

/* ======= BỐ CỤC ======= */
.container{
  min-height: 100svh;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: flex-start;
  gap: 8px;
  padding-inline: clamp(16px, 3vw, 32px);
  padding-top: clamp(64px, 12vh, 120px);
  padding-bottom: clamp(24px, 4vh, 64px);
}
.brand{
  color: var(--primary);
  font-weight: 800;
  text-transform: uppercase;
  letter-spacing: .4px;
  text-align: center;
  font-size: clamp(24px, 2.2vw, 32px);
  margin-bottom: 6px;
}
.subtitle{
  color: var(--muted);
  text-align: center;
  font-size: clamp(13px, 1.2vw, 15px);
  margin-bottom: 18px;
}

/* ======= CARD FORM ======= */
.form-box{
  margin-inline: auto;
  width: min(460px, 92vw);
  position: relative;
  background: color-mix(in srgb, var(--card) 92%, transparent);
  border-radius: 16px;
  border: 1px solid rgba(148,163,184,.18);
  box-shadow: 0 18px 40px rgba(2,6,23,.22), 0 2px 6px rgba(2,6,23,.16);
  padding: clamp(18px, 2.6vw, 28px);
  backdrop-filter: saturate(120%) blur(8px);
}
.form-box::before{
  content:"";
  position:absolute; inset:0; border-radius:16px; padding:1px;
  background: linear-gradient(145deg,
               rgba(96,165,250,.55),
               rgba(52,211,153,.35) 55%,
               rgba(148,163,184,.25));
  -webkit-mask:
    linear-gradient(#000 0 0) content-box,
    linear-gradient(#000 0 0);
  -webkit-mask-composite: xor;
          mask-composite: exclude;
  pointer-events:none;
}

/* ======= FORM ELEMENTS ======= */
form{display:grid; gap:12px;}
input{
  width:100%;
  padding:14px;
  border-radius:12px;
  border:1px solid rgba(148,163,184,.25);
  background:transparent;
  color:var(--text);
  outline:none;
  transition:border-color .2s, box-shadow .2s, background-color .2s;
}
input::placeholder{color:var(--muted);}
input:focus{
  border-color:transparent;
  box-shadow:var(--ring);
  background:rgba(255,255,255,0.05);
}

button{
  width:100%;
  border:0;
  border-radius:12px;
  padding:14px;
  font-weight:700;
  font-size:15px;
  color:#fff;
  background:var(--success);
  cursor:pointer;
  transition:background-color .15s, transform .05s;
}
button:hover{background:var(--success-hover);}
button:active{transform:translateY(1px);}
button:focus-visible{box-shadow:var(--ring);}

a{
  display:block;
  text-align:center;
  margin-top:8px;
  color: var(--primary);
  text-decoration:none;
  font-weight:600;
}
a:hover{text-decoration:underline;}

/* ======= MESSAGE ======= */
.message{
  text-align:center;
  margin-bottom:10px;
  padding:10px 12px;
  border-radius:12px;
  font-size:14px;
}
.error{
  background: rgba(239,68,68,.1);
  color: var(--danger);
  border: 1px solid rgba(239,68,68,.3);
}
.success{
  background: rgba(16,185,129,.12);
  color: #10b981;
  border: 1px solid rgba(16,185,129,.35);
}

/* ======= MOBILE ======= */
@media(max-width:360px){
  .container{padding-top:72px;}
  .brand{font-size:20px;}
  .form-box{padding:16px; width: 94vw;}
}
</style>
</head>

<body>
<div class="container">
  <div class="brand">HỆ THỐNG QUẢN TRỊ NỘI BỘ HCC10</div>
  <div class="subtitle">Đăng ký tài khoản mới</div>

  <div class="form-box">
    <?php if ($err): ?>
      <div class="message error"><?= htmlspecialchars($err, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
      <div class="message success"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <form method="post" autocomplete="off" novalidate>
      <?= csrf_field() ?>
      <input type="text" name="username" placeholder="Tên người dùng (a-z 0-9 . _ -)" required minlength="3" maxlength="32" pattern="[A-Za-z0-9._-]+">
      <input type="email" name="email" placeholder="Email" required inputmode="email" autocomplete="email">
      <input type="password" name="password" placeholder="Mật khẩu (≥ 8 ký tự)" required minlength="8" autocomplete="new-password">
      <button type="submit">Đăng ký</button>
      <a href="login.php">← Quay lại đăng nhập</a>
    </form>
  </div>
</div>
</body>
</html>
