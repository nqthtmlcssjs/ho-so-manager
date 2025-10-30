<?php
// delete.php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('admin');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}
csrf_verify();

$id = (int)($_POST['id'] ?? 0);
if ($id <= 0) {
    http_response_code(400);
    exit('Thiếu id');
}

$pdo = db();
$stmt = $pdo->prepare("DELETE FROM profiles WHERE id = ?");
$stmt->execute([$id]);
audit('delete_profile', ['id'=>$id, 'deleted_by'=>user_id()]);
header('Location: /dashboard.php');
exit;
