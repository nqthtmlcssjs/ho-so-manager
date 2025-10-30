<?php
require_once __DIR__ . '/inc/bootstrap.php';

// Mật khẩu mới cho admin (đổi chuỗi này nếu muốn)
$newPlain = 'admin1234';

// Tạo hash Bcrypt chuẩn (60 ký tự)
$hash = password_hash($newPlain, PASSWORD_DEFAULT);

echo "<pre>New hash length: ".strlen($hash)."\n$hash\n";

// Cập nhật DB
$pdo = db();
$stmt = $pdo->prepare("UPDATE users SET password = ? WHERE username = 'admin' OR gmail = 'admin@example.local'");
$stmt->execute([$hash]);

// Kiểm tra lại
$row = $pdo->query("SELECT username, LENGTH(password) AS len, password FROM users WHERE username='admin'")->fetch();
var_dump($row);

echo "Verify test: ";
var_dump(password_verify($newPlain, $row['password']));
