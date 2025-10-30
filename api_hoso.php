<?php
// api_hoso.php
require_once __DIR__ . '/inc/bootstrap.php';
require_login();
header('Content-Type: application/json; charset=UTF-8');

$pdo = db();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// helper: only admin OR owner
function can_modify_hoso(PDO $pdo, int $id): bool {
    if (user_role() === 'admin') return true;
    $stmt = $pdo->prepare("SELECT created_by FROM profiles WHERE id = ?");
    $stmt->execute([$id]);
    $r = $stmt->fetch();
    return $r && (int)$r['created_by'] === user_id();
}

switch ($method) {
    case 'GET':
        // list or single
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if ($id > 0) {
            $stmt = $pdo->prepare("SELECT * FROM profiles WHERE id = ?");
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if (!$row) {
                echo json_encode(['ok'=>false,'message'=>'Not found'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            echo json_encode(['ok'=>true,'data'=>$row], JSON_UNESCAPED_UNICODE);
            exit;
        } else {
            // basic list (limit 200)
            $stmt = $pdo->prepare("SELECT id, full_name, email, phone, address, created_by, created_at FROM profiles ORDER BY id DESC LIMIT 200");
            $stmt->execute();
            $rows = $stmt->fetchAll();
            echo json_encode(['ok'=>true,'data'=>$rows], JSON_UNESCAPED_UNICODE);
            exit;
        }

    case 'POST':
        // create — set owner to current user
        csrf_verify();
        $full_name = trim($_POST['full_name'] ?? '');
        $email = filter_var(trim($_POST['email'] ?? ''), FILTER_VALIDATE_EMAIL);
        $phone = preg_replace('/\D+/', '', (string)($_POST['phone'] ?? ''));
        $address = trim($_POST['address'] ?? '');

        if ($full_name === '' || !$email) {
            echo json_encode(['ok'=>false,'message'=>'Invalid input'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $stmt = $pdo->prepare("INSERT INTO profiles (full_name, email, phone, address, created_by, created_at) VALUES (?, ?, ?, ?, ?, NOW())");
        $stmt->execute([$full_name, $email, $phone, $address, user_id()]);
        $id = (int)$pdo->lastInsertId();
        audit('api_create_profile', ['id'=>$id]);
        echo json_encode(['ok'=>true,'id'=>$id], JSON_UNESCAPED_UNICODE);
        exit;

    case 'PUT':
        // Update: read raw body
        parse_str(file_get_contents('php://input'), $data);
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) { echo json_encode(['ok'=>false,'message'=>'Missing id'], JSON_UNESCAPED_UNICODE); exit; }
        if (!can_modify_hoso($pdo, $id)) { echo json_encode(['ok'=>false,'message'=>'Forbidden'], JSON_UNESCAPED_UNICODE); exit; }

        $full_name = trim($data['full_name'] ?? '');
        $email = filter_var(trim($data['email'] ?? ''), FILTER_VALIDATE_EMAIL);
        $phone = preg_replace('/\D+/', '', (string)($data['phone'] ?? ''));
        $address = trim($data['address'] ?? '');

        $stmt = $pdo->prepare("UPDATE profiles SET full_name=?, email=?, phone=?, address=?, updated_at=NOW() WHERE id=?");
        $stmt->execute([$full_name, $email, $phone, $address, $id]);
        audit('api_update_profile', ['id'=>$id]);
        echo json_encode(['ok'=>true], JSON_UNESCAPED_UNICODE);
        exit;

    case 'DELETE':
        parse_str(file_get_contents('php://input'), $data);
        $id = (int)($data['id'] ?? 0);
        if ($id <= 0) { echo json_encode(['ok'=>false,'message'=>'Missing id'], JSON_UNESCAPED_UNICODE); exit; }
        if (!can_modify_hoso($pdo, $id)) { echo json_encode(['ok'=>false,'message'=>'Forbidden'], JSON_UNESCAPED_UNICODE); exit; }

        $stmt = $pdo->prepare("DELETE FROM profiles WHERE id = ?");
        $stmt->execute([$id]);
        audit('api_delete_profile', ['id'=>$id]);
        echo json_encode(['ok'=>true], JSON_UNESCAPED_UNICODE);
        exit;

    default:
        http_response_code(405);
        echo json_encode(['ok'=>false,'message'=>'Method not allowed'], JSON_UNESCAPED_UNICODE);
        exit;
}
