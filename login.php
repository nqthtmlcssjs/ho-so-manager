<?php
require_once __DIR__ . '/inc/bootstrap.php';

$err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  csrf_verify();
  $account  = trim($_POST['account'] ?? '');
  $password = (string)($_POST['password'] ?? '');

  if (!$account || !$password) {
    $err = 'Vui lòng nhập đầy đủ thông tin.';
  } else {
    $pdo = db();
    $stmt = $pdo->prepare("SELECT * FROM users WHERE username=? OR gmail=? LIMIT 1");
    $stmt->execute([$account, $account]);
    $u = $stmt->fetch();

    if (!$u) {
      $err = 'Thông tin đăng nhập không hợp lệ.';
    } elseif (!password_verify($password, $u['password'])) {
      $err = 'Thông tin đăng nhập không hợp lệ.';
    } elseif (!in_array($u['status'], ['approved', 'active', '1'], true)) {
      $err = 'Tài khoản của bạn đang chờ quản trị viên phê duyệt.';
    } else {
      $_SESSION['user'] = $u;
      header('Location: ' . BASE . '/home.php');
      exit;
    }
  }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Đăng nhập - HCC10</title>

<style>
/* ========== BIẾN MÀU & NỀN ========== */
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

/* ========== BỐ CỤC & TIÊU ĐỀ ========== */
.container{
  min-height: 100svh;                 /* svh tránh thanh URL mobile */
  display: flex;
  flex-direction: column;
  align-items: center;                 /* Căn giữa ngang CHẮC CHẮN */
  justify-content: flex-start;         /* Đẩy lên trên */
  gap: 8px;
  padding-inline: clamp(16px, 3vw, 32px);
  padding-top: clamp(64px, 12vh, 120px);
  padding-bottom: clamp(24px, 4vh, 64px);
}

.brand{
  color:var(--primary);
  font-weight:800;
  text-transform:uppercase;
  letter-spacing:.4px;
  text-align:center;
  margin-bottom:6px;
  font-size:clamp(24px,2.2vw,32px);
}
.subtitle{
  color:var(--muted);
  text-align:center;
  font-size:clamp(13px,1.2vw,15px);
  margin-bottom:18px;
}

/* ========== KHỐI LOGIN BOX ========== */
.login-box{
  width:min(420px,92vw);
  position:relative;
  background:color-mix(in srgb, var(--card) 92%, transparent);
  border-radius:16px;
  border:1px solid rgba(148,163,184,.18);
  box-shadow:0 18px 40px rgba(2,6,23,.22), 0 2px 6px rgba(2,6,23,.16);
  padding:clamp(18px,2.6vw,28px);
  backdrop-filter:saturate(120%) blur(8px);
}
.login-box::before{
  content:"";
  position:absolute;
  inset:0;
  border-radius:16px;
  padding:1px;
  background:linear-gradient(145deg,
               rgba(96,165,250,.55),
               rgba(52,211,153,.35) 55%,
               rgba(148,163,184,.25));
  -webkit-mask:
    linear-gradient(#000 0 0) content-box,
    linear-gradient(#000 0 0);
  -webkit-mask-composite:xor;
          mask-composite:exclude;
  pointer-events:none;
}

/* ========== INPUT & BUTTON ========== */
form{display:grid;gap:12px;}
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
  background:var(--primary);
  cursor:pointer;
  transition:background-color .15s, transform .05s;
}
button:hover{background:var(--primary-hover);}
button:active{transform:translateY(1px);}
button:focus-visible{box-shadow:var(--ring);}

.create-btn{
  display:block;
  text-align:center;
  margin-top:6px;
  width:100%;
  padding:12px;
  border-radius:12px;
  font-weight:700;
  background:var(--success);
  color:#fff;
  text-decoration:none;
  transition:background-color .15s, transform .05s;
}
.create-btn:hover{background:var(--success-hover);}
.create-btn:active{transform:translateY(1px);}
.create-btn:focus-visible{box-shadow:var(--ring);}

/* ========== LỖI & PHỤ CHÚ ========== */
.error{
  background:rgba(239,68,68,.1);
  color:var(--danger);
  border:1px solid rgba(239,68,68,.3);
  padding:10px;
  border-radius:12px;
  text-align:center;
  font-size:14px;
}
.small{
  color:var(--muted);
  font-size:12px;
  text-align:center;
  margin-top:6px;
}

/* ========== MOBILE ========== */
@media(max-width:360px){
  .container{padding-top:72px;}
  .brand{font-size:20px;}
  .login-box{padding:16px;}
}
</style>
</head>

<body>
<div class="container">
  <div class="brand">HỆ THỐNG QUẢN TRỊ NỘI BỘ HCC10</div>
  <div class="subtitle">Đăng nhập để truy cập hệ thống</div>
  <form class="login-box" method="post">
    <?= csrf_field() ?>
    <?php if ($err): ?><div class="error"><?= htmlspecialchars($err) ?></div><?php endif; ?>
    <input type="text" name="account" placeholder="Email hoặc tên đăng nhập" required>
    <input type="password" name="password" placeholder="Mật khẩu" required>
    <button type="submit">Đăng nhập</button>
    <a href="register.php" class="create-btn">Tạo tài khoản mới</a>
    <div class="small">Quên mật khẩu? Liên hệ quản trị viên để được hỗ trợ.</div>
  </form>
</div>
</body>
</html>
