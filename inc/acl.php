<?php
declare(strict_types=1);

/**
 * RBAC: module → actions theo role
 * module: dashboard, vanphong, thue, nopthue, trakq
 * actions: view, create, update, delete, import, export
 */

const ACL_PERMS = [
  'admin' => [
    'dashboard' => ['view','create','update','delete','import','export'],
    'vanphong'  => ['view','create','update','delete','import','export'],
    'thue'      => ['view','create','update','delete','import','export'],
    'nopthue'   => ['view','create','update','delete','import','export'],
    'trakq'     => ['view','create','update','delete','import','export'],
  ],
  'user' => [
  'dashboard' => ['view','create','update','delete','import','export'],
  'vanphong'  => ['view','create','update','delete','import','export'],
  'thue'      => ['view','create','update','delete','import','export'],
  'nopthue'   => ['view','create','update','delete','import','export'],
  'trakq'     => ['view','create','update','delete','import','export'],
],

];

function current_role(): string {
  $role = $_SESSION['user']['role'] ?? 'user';
  return is_string($role) ? $role : 'user';
}

function can(string $module, string $action): bool {
  $role = current_role();
  $map = ACL_PERMS[$role] ?? [];
  $allow = $map[$module] ?? [];
  return in_array($action, $allow, true);
}

function require_perm(string $module, string $action): void {
  if (!can($module, $action)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    exit("Không đủ quyền: {$module}.{$action}");
  }
}
