<?php
require_once __DIR__ . '/inc/bootstrap.php';

$pdo = db();
echo "<pre>DB: ";
var_dump($pdo->query('SELECT DATABASE()')->fetchColumn());

$stmt = $pdo->prepare('SELECT id, username, gmail, password, role, status FROM users WHERE username = ? OR gmail = ? LIMIT 1');
$stmt->execute(['admin','admin@example.local']);
$user = $stmt->fetch();
echo "User:\n";
var_dump($user);

$check = password_verify('admin1234', $user['password'] ?? '');
echo "password_verify('admin1234'): ";
var_dump($check);
