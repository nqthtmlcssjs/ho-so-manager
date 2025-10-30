<?php
// api/check_has_tra.php — Kiểm tra hồ sơ đã từng "DA_TRA" chưa, trả về lần trả gần nhất (đúng hồ sơ)
declare(strict_types=1);
require_once __DIR__ . '/../inc/bootstrap.php';
require_login();

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/* ================= Helpers ================= */
function json_ok(array $data){ echo json_encode(['ok'=>true] + $data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function json_err(string $msg, int $code=400){ http_response_code($code); echo json_encode(['ok'=>false,'message'=>$msg], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
function looks_like_tail11(string $s): bool { return (bool)preg_match('/^\d{6}-\d{4}$/', $s); }

/** has_column với cache + fallback nếu không đọc được information_schema */
function has_column(PDO $pdo, string $table, string $column, string $dbname): bool {
  static $cache=[]; $key=strtolower("$dbname|$table|$column");
  if (array_key_exists($key,$cache)) return $cache[$key];
  try{
    $stm=$pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1");
    $stm->execute([$dbname,$table,$column]);
    return $cache[$key]=(bool)$stm->fetchColumn();
  }catch(Throwable $e){
    return $cache[$key]=false; // môi trường khoá information_schema
  }
}

/** tail_expr có memo theo (dbname, table) */
function tail_expr(PDO $pdo, string $alias, string $table, string $col='ma_ho_so', ?string $dbname=null): string {
  static $memo=[]; $k=strtolower((string)$dbname)."|".strtolower($table);
  if (!array_key_exists($k,$memo)) $memo[$k]=has_column($pdo,$table,'tail11',(string)$dbname);
  return $memo[$k] ? "{$alias}.tail11" : "RIGHT({$alias}.{$col},11)";
}

/* ================ Input & bootstrap ================ */
$pdo = db();
$ma  = trim((string)($_GET['ma'] ?? ''));
if ($ma === '') json_err('Thiếu tham số ma.');

$dbname = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();

/* ================ Resolve hồ sơ TN (exact → tail11 → LIKE đuôi) ================ */
/**
 * Trả về: [id, ma_ho_so, tail11] hoặc null
 * - Lấy luôn tail11 trong cùng câu SELECT khi có thể → giảm roundtrip
 */
function find_tn_with_tail(PDO $pdo, string $dbname, string $ma): ?array {
  // 1) exact (lấy luôn tail11)
  $tExpr = tail_expr($pdo, 't', 'ho_so_tiep_nhan', 'ma_ho_so', $dbname);
  $stm = $pdo->prepare("SELECT t.id, t.ma_ho_so, {$tExpr} AS tail11 FROM ho_so_tiep_nhan t WHERE t.ma_ho_so=? LIMIT 1");
  $stm->execute([$ma]);
  if ($row = $stm->fetch()) return ['id'=>(int)$row['id'],'ma_ho_so'=>(string)$row['ma_ho_so'],'tail11'=>(string)($row['tail11']??'')];

  // 2) tail11 từ input
  if (looks_like_tail11($ma)) {
    $stm = $pdo->prepare("SELECT t.id, t.ma_ho_so, {$tExpr} AS tail11 FROM ho_so_tiep_nhan t WHERE {$tExpr}=? ORDER BY t.id DESC LIMIT 1");
    $stm->execute([$ma]);
    if ($row = $stm->fetch()) return ['id'=>(int)$row['id'],'ma_ho_so'=>(string)$row['ma_ho_so'],'tail11'=>(string)($row['tail11']??$ma)];
  }

  // 3) LIKE theo 2 phần cuối
  $kw = $ma;
  if (strpos($ma, '-') !== false) {
    $p = array_values(array_filter(explode('-', $ma), 'strlen'));
    if (count($p)>=2) $kw = $p[count($p)-2].'-'.$p[count($p)-1];
  }
  $stm = $pdo->prepare("SELECT t.id, t.ma_ho_so, {$tExpr} AS tail11 FROM ho_so_tiep_nhan t WHERE t.ma_ho_so LIKE ? ORDER BY t.id DESC LIMIT 1");
  $stm->execute(['%'.$kw.'%']);
  if ($row = $stm->fetch()) return ['id'=>(int)$row['id'],'ma_ho_so'=>(string)$row['ma_ho_so'],'tail11'=>(string)($row['tail11']??'')];

  return null;
}

$tn = find_tn_with_tail($pdo, $dbname, $ma);
$hid   = $tn['id']        ?? null;
$maTN  = $tn['ma_ho_so']  ?? $ma;
$tail11= $tn['tail11']    ?? null;

/* ================ Truy vấn lần "DA_TRA" gần nhất ================ */
$kExpr = tail_expr($pdo, 'k', 'ho_so_ket_qua', 'ma_ho_so', $dbname);

$ors   = [];
$params= [];
if ($hid)       { $ors[] = "k.ho_so_id = ?"; $params[] = (int)$hid; }
$ors[] = "k.ma_ho_so = ?";                   $params[] = (string)$maTN;
if ($tail11)    { $ors[] = "{$kExpr} = ?";   $params[] = (string)$tail11; }

$sql = "
  SELECT k.id, k.ma_ho_so, k.ho_so_id, k.hinh_thuc_tra, k.ngay_tra
  FROM ho_so_ket_qua k
  WHERE k.trang_thai='DA_TRA'
    AND (".implode(' OR ', $ors).")
  ORDER BY k.ngay_tra DESC, k.id DESC
  LIMIT 1
";
$st = $pdo->prepare($sql);
$st->execute($params);
$last = $st->fetch();

if (!$last) json_ok(['hasTra'=>false]);

json_ok([
  'hasTra' => true,
  'last'   => [
    'id'            => (int)$last['id'],
    'ma_ho_so'      => (string)$last['ma_ho_so'],
    'ho_so_id'      => (int)$last['ho_so_id'],
    'hinh_thuc_tra' => $last['hinh_thuc_tra'],
    'ngay_tra'      => $last['ngay_tra'], // Y-m-d H:i:s
  ],
]);
