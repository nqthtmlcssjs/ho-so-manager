<?php
// _dev_scan.php — Quét mã nguồn “ảnh chụp nhanh” cho dự án PHP thuần
// In ra báo cáo dạng text: includes, API map, SQL tables, nguy cơ bảo mật, form thiếu CSRF.

declare(strict_types=1);

$root = __DIR__;
$rii = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$files = [];
foreach ($rii as $f) {
  $path = str_replace('\\','/',$f->getPathname());
  if (preg_match('~/(vendor|\.git|assets/js|assets/.*\.(png|jpg|svg|ico))~i', $path)) continue;
  if (preg_match('~\.(php|phtml|inc)$~i', $path)) $files[] = $path;
}
sort($files);

$includes = [];
$routes   = []; // page -> calls(api)
$sqlHits  = [];
$tables   = [];
$risks    = [];
$forms    = [];

function add(&$arr, $k, $v){ $arr[$k][] = $v; }

foreach ($files as $file) {
  $code = @file_get_contents($file) ?: '';
  $rel  = ltrim(str_replace($root,'',$file),'/');

  // 1) includes
  if (preg_match_all('~\b(require|include)(_once)?\s*\(?\s*[\'"]([^\'"]+)~i', $code, $m, PREG_SET_ORDER)) {
    foreach ($m as $mm) add($includes, $rel, $mm[3]);
  }

  // 2) API map (thô): các URL trong fetch/XHR hoặc action=/api/*.php
  if (preg_match_all('~/(api/[a-zA-Z0-9_\/\-]+\.php)~', $code, $m)) {
    foreach (array_unique($m[1]) as $u) add($routes, $rel, $u);
  }

  // 3) SQL và bảng
  if (preg_match_all('~\b(SELECT|UPDATE|INSERT|DELETE)\b.+?;~is', $code, $m)) {
    foreach ($m[0] as $q) {
      $q1 = preg_replace('/\s+/', ' ', $q);
      add($sqlHits, $rel, trim($q1));
      if (preg_match_all('~\bFROM\s+([a-zA-Z0-9_]+)|\bJOIN\s+([a-zA-Z0-9_]+)|\bINTO\s+([a-zA-Z0-9_]+)|\bUPDATE\s+([a-zA-Z0-9_]+)~i', $q, $tm)) {
        foreach ($tm[0] as $ix => $_) {
          $t = $tm[1][$ix] ?? $tm[2][$ix] ?? $tm[3][$ix] ?? $tm[4][$ix] ?? '';
          if ($t) $tables[$t] = true;
        }
      }
    }
  }

  // 4) Rủi ro phổ biến
  if (preg_match('~\bDELETE\s+FROM\b~i', $code) && !preg_match('~csrf_token|X-CSRF-Token~i', $code)) {
    add($risks, 'delete_without_csrf', $rel);
  }
  if (preg_match('~\bUPDATE\s+[a-z0-9_]+\b~i', $code) && !preg_match('~csrf_token|X-CSRF-Token~i', $code)) {
    add($risks, 'update_without_csrf', $rel);
  }
  if (preg_match('~\bPDO::PARAM_~', $code) && preg_match('~IN\s*\(\s*\?\s*(,|\))~', $code) && preg_match('~:\w+~', $code)) {
    add($risks, 'mixed_named_positional', $rel); // dễ ra HY093
  }
  if (preg_match('~\bexec\(|shell_exec\(|system\(|passthru\(|proc_open\(~', $code)) {
    add($risks, 'shell_calls', $rel);
  }
  if (preg_match('~\bpassword\b~i', $code) && preg_match('~=(\s*)["\'].*["\']~', $code)) {
    add($risks, 'hardcoded_password_like', $rel);
  }
  if (preg_match('~\b(_probe\.php|_set_admin_pass\.php|delete_selected(?:_vp)?\.php|delete\.php)\b~', $rel)) {
    add($risks, 'sensitive_entrypoints', $rel);
  }

  // 5) Form thiếu CSRF
  if (preg_match_all('~<form[^>]+method=["\']post["\'][^>]*>~i', $code, $fm, PREG_OFFSET_CAPTURE)) {
    $missing = false;
    // đơn giản: nếu file có form POST mà không thấy _csrf hoặc csrf_token
    if (!preg_match('~name=[\'"]?_csrf[\'"]?|csrf_token\(~i', $code)) $missing = true;
    if ($missing) add($forms, 'post_without_csrf', $rel);
  }
}

echo "=== FILE COUNT ===\n".count($files)."\n\n";

echo "=== INCLUDES (file -> targets) ===\n";
foreach ($includes as $f=>$arr){ echo "[$f]\n  - ".implode("\n  - ", array_unique($arr))."\n"; }
echo "\n";

echo "=== ROUTE MAP (page -> api) ===\n";
foreach ($routes as $f=>$arr){ echo "[$f]\n  - ".implode("\n  - ", array_unique($arr))."\n"; }
echo "\n";

echo "=== TABLES (detected) ===\n";
ksort($tables);
echo implode(", ", array_keys($tables))."\n\n";

echo "=== RISK SPOTS ===\n";
foreach ($risks as $k=>$arr){ echo "$k:\n  - ".implode("\n  - ", array_unique($arr))."\n"; }
echo "\n";

echo "=== FORMS missing CSRF ===\n";
foreach ($forms as $k=>$arr){ echo "$k:\n  - ".implode("\n  - ", array_unique($arr))."\n"; }
echo "\n";

echo "=== SAMPLE SQL HITS (first 2 per file) ===\n";
foreach ($sqlHits as $f=>$arr){
  echo "[$f]\n";
  $n = 0;
  foreach ($arr as $q){
    echo "  ".substr($q,0,220).(strlen($q)>220?'…':'')."\n";
    if (++$n>=2) break;
  }
}
