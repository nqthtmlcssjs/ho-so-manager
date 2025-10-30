<?php
// inc/protect.php
declare(strict_types=1);

if (!defined('BASE')) define('BASE','/ho-so-manager');

/**
 * Map file => quyền yêu cầu
 * - 'user'  : chỉ cần đăng nhập
 * - 'admin' : yêu cầu role admin
 */
$ACL = [
  BASE . '/home.php'     => 'user',
  BASE . '/dashboard.php'=> 'user',
  BASE . '/vanphong.php' => 'user',
  BASE . '/thue.php'     => 'user',
  BASE . '/nopthue.php'  => 'user',
  BASE . '/trakq.php'    => 'user',

  BASE . '/admin.php'    => 'admin',
  BASE . '/register.php' => 'admin',
  // thêm các trang admin-only khác tại đây
];

$script = $_SERVER['SCRIPT_NAME'] ?? '';
if (isset($ACL[$script]) && $ACL[$script] === 'admin') {
  if (($_SESSION['user']['role'] ?? 'user') !== 'admin') {
    http_response_code(403);
    exit('Truy cập bị từ chối');
  }
}
