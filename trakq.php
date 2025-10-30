<?php
// trakq.php — Danh sách hồ sơ đã trả + Flyout “TÌM & TRẢ” + Báo cáo gọn mở/tắt + Modal "Chi tiết thu–ra"
// 25/trang cố định; PHÂN TRANG cố định dưới màn hình (ngoài bảng) + chỉ hiện khi rê chuột xuống mép dưới

declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
header('X-Accel-Expires: 0');

$pdo = db();
$q        = trim((string)($_GET['q'] ?? ''));
$from     = trim((string)($_GET['from_date'] ?? ''));
$to       = trim((string)($_GET['to_date'] ?? ''));
$perPage  = 25;
$page     = max(1, (int)($_GET['page'] ?? 1));
$offset   = ($page-1) * $perPage;

/* Chuẩn hoá input ngày */
$from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : '';
$to   = preg_match('/^\d{4}-\d{2}-\d{2}$/',   $to)   ? $to   : '';

$q = mb_substr($q, 0, 64);

$__DBNAME = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();

/* ================= Helpers ================= */
if (!function_exists('e')) { function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); } }
function fm($n){ return number_format((float)$n, 0, ',', '.'); }
function looks_like_tail11(string $s): bool { return (bool)preg_match('/^\d{6}-\d{4}$/', $s); }
function has_column(PDO $pdo, string $table, string $column, string $dbname): bool {
  static $cache=[]; $key=strtolower("$dbname|$table|$column");
  if(array_key_exists($key,$cache)) return $cache[$key];
  try {
    $stm=$pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1");
    $stm->execute([$dbname,$table,$column]);
    return $cache[$key]=(bool)$stm->fetchColumn();
  } catch (Throwable $e) { return $cache[$key]=false; }
}
function tail_expr(PDO $pdo,string $alias,string $table,string $col='ma_ho_so',?string $dbname=null): string{
  static $memo=[]; $k=strtolower("$dbname|$table");
  if(!array_key_exists($k,$memo)) $memo[$k]=has_column($pdo,$table,'tail11',(string)$dbname);
  return $memo[$k] ? "{$alias}.tail11" : "RIGHT({$alias}.{$col},11)";
}
/* Biểu thức số: loại ., , rồi CAST UNSIGNED */
function sql_num_expr(string $expr): string {
  return "CAST(REPLACE(REPLACE($expr, '.', ''), ',', '') AS UNSIGNED)";
}
/* tail11 expr cho JOIN */
function tail11_sql(PDO $pdo, string $alias, string $table, string $dbname, string $col='ma_ho_so'): string {
  return has_column($pdo, $table, 'tail11', $dbname)
    ? "$alias.tail11"
    : "RIGHT($alias.$col, 11)";
}

/* ====== tìm hồ sơ để bật Trả/Trả lại ====== */
function find_tn(PDO $pdo,string $kw,string $dbname):?array{
  $tailExpr=tail_expr($pdo,'t','ho_so_tiep_nhan','ma_ho_so',$dbname);
  $st=$pdo->prepare("SELECT t.id tn_id,t.ma_ho_so tn_ma,t.ho_ten tn_ho_ten,t.dia_chi tn_dia_chi,{$tailExpr} tail11 FROM ho_so_tiep_nhan t WHERE t.ma_ho_so=? LIMIT 1");
  $st->execute([$kw]); if($row=$st->fetch()) return $row;
  if(looks_like_tail11($kw)){
    $st=$pdo->prepare("SELECT t.id tn_id,t.ma_ho_so tn_ma,t.ho_ten tn_ho_ten,t.dia_chi tn_dia_chi,{$tailExpr} tail11 FROM ho_so_tiep_nhan t WHERE {$tailExpr}=? ORDER BY t.id DESC LIMIT 1");
    $st->execute([$kw]); if($row=$st->fetch()) return $row;
  }
  $likeKey=$kw;
  if(strpos($kw,'-')!==false){ $p=array_values(array_filter(explode('-',$kw),'strlen')); if(count($p)>=2) $likeKey=$p[count($p)-2].'-'.$p[count($p)-1]; }
  $st=$pdo->prepare("SELECT t.id tn_id,t.ma_ho_so tn_ma,t.ho_ten tn_ho_ten,t.dia_chi tn_dia_chi,{$tailExpr} tail11 FROM ho_so_tiep_nhan t WHERE t.ma_ho_so LIKE ? ORDER BY t.id DESC LIMIT 1");
  $st->execute(["%{$likeKey}%"]); return $st->fetch()?:null;
}
function latest_kq_id_for_tn(PDO $pdo,int $tn_id,?string $tail11,string $dbname):?int{
  $st=$pdo->prepare("SELECT id FROM ho_so_ket_qua WHERE trang_thai='DA_TRA' AND ho_so_id=? ORDER BY ngay_tra DESC,id DESC LIMIT 1");
  $st->execute([$tn_id]); if($id=$st->fetchColumn()) return (int)$id;
  if($tail11){
    $tailExpr=tail_expr($pdo,'k','ho_so_ket_qua','ma_ho_so',$dbname);
    $st=$pdo->prepare("SELECT k.id FROM ho_so_ket_qua k WHERE k.trang_thai='DA_TRA' AND {$tailExpr}=? ORDER BY k.ngay_tra DESC,k.id DESC LIMIT 1");
    $st->execute([$tail11]); if($id=$st->fetchColumn()) return (int)$id;
  }
  return null;
}
function vp_status_by_tail(PDO $pdo,string $tail11,string $dbname):array{
  $out=['has_kq_vp'=>0,'so_gcn'=>0,'ngay_bg_dau_tien'=>null,'last_vp_id'=>null];
  $tailExpr=tail_expr($pdo,'v','vanphong_ho_so','ma_ho_so',$dbname);
  $st=$pdo->prepare("SELECT MAX(v.id) FROM vanphong_ho_so v WHERE {$tailExpr}=?");
  $st->execute([$tail11]); $vid=$st->fetchColumn(); if(!$vid) return $out; $out['last_vp_id']=(int)$vid;
  $st=$pdo->prepare("SELECT COUNT(*) FROM vanphong_gcn WHERE ho_so_id=?"); $st->execute([$vid]); $out['so_gcn']=(int)$st->fetchColumn();
  $out['has_kq_vp']=$out['so_gcn']>0?1:0;
  $st=$pdo->prepare("SELECT MIN(e.ngay) FROM vanphong_gcn_event e JOIN vanphong_gcn g ON g.id=e.gcn_id WHERE e.type='vp_to_ub' AND g.ho_so_id=?");
  $st->execute([$vid]); $out['ngay_bg_dau_tien']=$st->fetchColumn()?:null; return $out;
}

/* ================= enable Trả / Trả lại ================= */
$hoso=null; $enable_tra=false; $enable_tralai=false; $href_tra=$href_tralai='#';
$has_kq = false; $has_kq_vp = false;
if($q!==''){
  $hoso=find_tn($pdo,$q,$__DBNAME);
  if($hoso){
    $kq_id=latest_kq_id_for_tn($pdo,(int)$hoso['tn_id'],(string)($hoso['tail11']??''),$__DBNAME);
    $has_kq = (bool)$kq_id;
    if(!$has_kq && !empty($hoso['tail11'])){
      $vp=vp_status_by_tail($pdo,(string)$hoso['tail11'],$__DBNAME);
      $has_kq_vp=(int)$vp['has_kq_vp']===1;
    }
    if($has_kq || $has_kq_vp){
      $enable_tra=$enable_tralai=true;
      $href_tra   ="trakq_chitiet.php?ma=".urlencode($hoso['tn_ma'])."&action=tra";
      $href_tralai="trakq_chitiet.php?ma=".urlencode($hoso['tn_ma'])."&action=tralai";
    }
  }
}

/* ================== Báo cáo + DS ================== */
list($condFrom,$condTo)=[$from!=='',$to!==''];
$paramsKK=[]; if($condFrom)$paramsKK[]=$from; if($condTo)$paramsKK[]=$to;

$colBL = has_column($pdo,'vanphong_ho_so','bien_lai_viettel',$__DBNAME) ? 'v.bien_lai_viettel' : 'NULL';
$colHD = has_column($pdo,'vanphong_ho_so','hoa_don_minvoice',$__DBNAME) ? 'v.hoa_don_minvoice' : 'NULL';
$hasNotes=(bool)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=".$pdo->quote($__DBNAME)." AND TABLE_NAME='ghi_chu_ho_so'")->fetchColumn();

/* ===== CỘT PHÍ DƯỚI DẠNG BIỂU THỨC SỐ + JOIN VP THEO tail11 ===== */
$tTail = tail11_sql($pdo, 't', 'ho_so_tiep_nhan', $__DBNAME);
$vTail = tail11_sql($pdo, 'v', 'vanphong_ho_so', $__DBNAME);
function resolve_num(PDO $pdo, string $table, string $alias, array $candidates, string $dbname): string {
  foreach ($candidates as $col) if (has_column($pdo, $table, $col, $dbname)) return sql_num_expr("$alias.$col");
  return "0";
}
$C = [];
$C['phi_dvc']    = resolve_num($pdo,'vanphong_gcn','g',['phi_dich_vu_cong','phi_dvc','phi_dichvu'], $__DBNAME);
$C['phi_td']     = resolve_num($pdo,'vanphong_gcn','g',['phi_tham_dinh','phi_thamdinh','phi_td'], $__DBNAME);
$C['phi_dkbd']   = resolve_num($pdo,'vanphong_gcn','g',['phi_dang_ky_bien_dong','phi_dkbd','phi_dangky_biendong'], $__DBNAME);
$C['phi_bosung'] = resolve_num($pdo,'vanphong_gcn','g',['phi_bo_sung_gcn','phi_bo_sung','phi_bosung'], $__DBNAME);
$C['phi_gdbd']   = resolve_num($pdo,'vanphong_gcn','g',['phi_dang_ky_giao_dich_bao_dam','phi_gdbd','phi_giaodich_baodam'], $__DBNAME);
$C['phi_xoa']    = resolve_num($pdo,'vanphong_gcn','g',['phi_xoa_dang_ky_gdbd','phi_xoa_gdbd','phi_xoa'], $__DBNAME);
$C['phi_tdnd']   = resolve_num($pdo,'vanphong_gcn','g',['phi_dang_ky_tdnd','phi_tdnd'], $__DBNAME);
$C['phi_kt']     = resolve_num($pdo,'vanphong_gcn','g',['phi_khai_thac','phi_khaithac','phi_kt'], $__DBNAME);

$SUM_TONG = "IFNULL(SUM({$C['phi_dvc']} + {$C['phi_td']} + {$C['phi_dkbd']} + {$C['phi_bosung']} + {$C['phi_gdbd']} + {$C['phi_xoa']} + {$C['phi_tdnd']} + {$C['phi_kt']}),0)";
$SUMS = "
  IFNULL(SUM({$C['phi_dvc']}),0) phi_dvc,
  IFNULL(SUM({$C['phi_td']}),0) phi_thamdinh,
  IFNULL(SUM({$C['phi_dkbd']}),0) phi_dkbd,
  IFNULL(SUM({$C['phi_bosung']}),0) phi_bosung,
  IFNULL(SUM({$C['phi_gdbd']}),0) phi_gdbd,
  IFNULL(SUM({$C['phi_xoa']}),0) phi_xoa,
  IFNULL(SUM({$C['phi_tdnd']}),0) phi_tdnd,
  IFNULL(SUM({$C['phi_kt']}),0) phi_khaithac,
  {$SUM_TONG} tong_phi
";

/* JOIN VP theo tail11 hoặc bằng mã + loại trừ GCN “đang trả lại (mở)” */
$JOIN_VP = "
LEFT JOIN vanphong_ho_so v
  ON (
      v.ma_ho_so = t.ma_ho_so
      OR RIGHT(v.ma_ho_so,11) = RIGHT(t.ma_ho_so,11)
      OR $vTail = $tTail
     )
LEFT JOIN vanphong_gcn g
  ON g.ho_so_id = v.id
 AND NOT EXISTS (
   SELECT 1
   FROM vanphong_gcn_event er
   WHERE er.gcn_id = g.id
     AND er.type   = 'vp_return_vp'
     AND NOT EXISTS (
       SELECT 1
       FROM vanphong_gcn_event es
       WHERE es.gcn_id = g.id
         AND es.type   = 'vp_to_ub'
         AND es.ngay   > er.ngay
     )
 )
";

/* ======= TỐI ƯU BÁO CÁO: gom KPI trong một truy vấn ======= */
$statSql="
  WITH kk AS (
    SELECT ho_so_id, MAX(ngay_tra) AS ngay_tra_moi_nhat
    FROM ho_so_ket_qua
    WHERE trang_thai='DA_TRA'
      ".($condFrom?" AND DATE(ngay_tra)>=?":"")."
      ".($condTo  ?" AND DATE(ngay_tra)<=?":"")."
    GROUP BY ho_so_id
  )
  SELECT
    {$SUM_TONG}          AS tong_tien,
    COUNT(DISTINCT t.id) AS so_hs,
    COUNT(DISTINCT g.id) AS so_gcn
  FROM kk
  JOIN ho_so_tiep_nhan t ON t.id=kk.ho_so_id
  {$JOIN_VP}
";
$st=$pdo->prepare($statSql); $st->execute($paramsKK);
$stat=$st->fetch()?:['tong_tien'=>0,'so_hs'=>0,'so_gcn'=>0];

$tong_tien = (int)($stat['tong_tien']??0);
$so_hs     = (int)($stat['so_hs']??0);
$so_gcn    = (int)($stat['so_gcn']??0);
$tb_hs     = $so_hs  > 0 ? (int)floor($tong_tien / $so_hs)  : 0;
$tb_gcn    = $so_gcn > 0 ? (int)floor($tong_tien / $so_gcn) : 0;

/* ===== Tổng theo từng khoản phí cho modal (Chi tiết) ===== */
$aggSql="
  WITH kk AS (
    SELECT ho_so_id, MAX(ngay_tra) AS ngay_tra_moi_nhat
    FROM ho_so_ket_qua
    WHERE trang_thai='DA_TRA'
      ".($condFrom?" AND DATE(ngay_tra)>=?":"")."
      ".($condTo  ?" AND DATE(ngay_tra)<=?":"")."
    GROUP BY ho_so_id
  )
  SELECT
    IFNULL(SUM({$C['phi_dvc']}),0)    AS sum_dvc,
    IFNULL(SUM({$C['phi_td']}),0)     AS sum_td,
    IFNULL(SUM({$C['phi_dkbd']}),0)   AS sum_dkbd,
    IFNULL(SUM({$C['phi_bosung']}),0) AS sum_bosung,
    IFNULL(SUM({$C['phi_gdbd']}),0)   AS sum_gdbd,
    IFNULL(SUM({$C['phi_xoa']}),0)    AS sum_xoa,
    IFNULL(SUM({$C['phi_tdnd']}),0)   AS sum_tdnd,
    IFNULL(SUM({$C['phi_kt']}),0)     AS sum_kt
  FROM kk
  JOIN ho_so_tiep_nhan t ON t.id=kk.ho_so_id
  {$JOIN_VP}
";
$st=$pdo->prepare($aggSql);
$st->execute($paramsKK);
$agg=$st->fetch(PDO::FETCH_ASSOC) ?: [
  'sum_dvc'=>0,'sum_td'=>0,'sum_dkbd'=>0,'sum_bosung'=>0,
  'sum_gdbd'=>0,'sum_xoa'=>0,'sum_tdnd'=>0,'sum_kt'=>0
];

/* Đếm & trang */
$countSql="
  WITH kk AS (
    SELECT ho_so_id, MAX(ngay_tra) AS ngay_tra_moi_nhat
    FROM ho_so_ket_qua
    WHERE trang_thai='DA_TRA'
      ".($condFrom?" AND DATE(ngay_tra)>=?":"")."
      ".($condTo  ?" AND DATE(ngay_tra)<=?":"")."
    GROUP BY ho_so_id
  )
  SELECT COUNT(*) FROM (
    SELECT t.id
    FROM kk
    JOIN ho_so_tiep_nhan t ON t.id=kk.ho_so_id
    {$JOIN_VP}
    GROUP BY t.id
  ) x
";
$st=$pdo->prepare($countSql); $st->execute($paramsKK); $totalRows=(int)$st->fetchColumn();
$totalPages=max(1,(int)ceil($totalRows/$perPage)); $page=min($page,$totalPages); $offset=($page-1)*$perPage;

/* Danh sách */
$noteAggJoin = $hasNotes ? "
  LEFT JOIN (
    SELECT ho_so_id, COUNT(*) AS so_ghi_chu, MAX(ngay_tao) AS last_note_at
    FROM ghi_chu_ho_so GROUP BY ho_so_id
  ) gn ON gn.ho_so_id=t.id
" : "";
$listSql="
  WITH kk AS (
    SELECT ho_so_id, MAX(ngay_tra) AS ngay_tra_moi_nhat
    FROM ho_so_ket_qua
    WHERE trang_thai='DA_TRA'
      ".($condFrom?" AND DATE(ngay_tra)>=?":"")."
      ".($condTo  ?" AND DATE(ngay_tra)<=?":"")."
    GROUP BY ho_so_id
  )
  SELECT
    t.id tn_id, t.ma_ho_so, t.ho_ten, t.dia_chi,
    kk.ngay_tra_moi_nhat ngay_tra,
    {$colBL} bien_lai_viettel, {$colHD} hoa_don_minvoice,
    {$SUMS}
    ".($hasNotes?", COALESCE(gn.so_ghi_chu,0) so_ghi_chu":" , 0 so_ghi_chu")."
  FROM kk
  JOIN ho_so_tiep_nhan t ON t.id=kk.ho_so_id
  {$JOIN_VP}
  {$noteAggJoin}
  GROUP BY t.id, kk.ngay_tra_moi_nhat
  ORDER BY kk.ngay_tra_moi_nhat DESC, t.id DESC
  LIMIT {$perPage} OFFSET {$offset}
";
$st=$pdo->prepare($listSql); $st->execute($paramsKK); $listTra=$st->fetchAll();

?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>📤 Trả kết quả hồ sơ</title>
<link rel="stylesheet" href="<?= BASE ?>/assets/dashboard.css">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
  :root{--primary:#2563eb; --fab-size:44px}

  body.with-fixed-pager .main-layout{ padding-bottom:78px; }

  .main-layout{display:grid;grid-template-columns:1fr;gap:0px;padding:16px}
  .card{background:#fff;border:1px solid #e5e7eb;border-radius:12px;box-shadow:0 3px 10px rgba(0,0,0,.04)}
  .hidden{display:none !important}

  /* ====== Khối Báo cáo gọn (collapsible) ====== */
  .report-card{ padding:0;
  height:105px; max-height:none; }
  .report-head{
    display:flex;align-items:center;gap:8px;justify-content:space-between;
    padding:8px 10px;border-bottom:1px solid #eef2f7;
  }
  .report-head .title{font-weight:800;color:#1e40af}
  /* --- trước: .report-wrap.open { max-height: 200px; } --- */
/* Giữ mặc định đóng */
.report-wrap{
  overflow:hidden;
  max-height:0;
  transition:max-height .22s ease;
}

/* Thanh báo cáo 1 dòng, cuộn ngang */
.report-bar{
  --h: 24px;
  height: var(--h);
  min-height: 0;
  padding: 4px 8px;           /* giảm padding */
  display:flex; align-items:center; gap:6px;
  flex-wrap: nowrap;          /* ép 1 dòng */
  line-height:1;
  overflow:auto; scrollbar-width:none;
}
.report-bar::-webkit-scrollbar{ display:none }

/* Chip & input càng mảnh càng tốt */
.qr .chip{
  height:20px; padding:0 8px; font-size:12px; line-height:1;
  border-radius:999px; border:1px dashed #cbd5e1; background:#fff; cursor:pointer; user-select:none;
}
.filters-compact{
  height: var(--h);
  margin-left:auto; display:flex; align-items:center; gap:6px;
}
.filters-compact input[type=date]{
  height:20px; padding:0 8px; font-size:12px; line-height:1;
  border:1px solid #e5e7eb; border-radius:8px;
  -webkit-appearance:none; appearance:none;
}
.filters-compact .btn{
  height:20px; padding:0 10px; font-size:12px; line-height:1; border-radius:999px; font-weight:700;
}
.btn.ghost-mini{ height:20px; padding:0 10px; font-size:12px; line-height:1; border-radius:999px; }

  .report-wrap.open{ max-height: 200px; } /* đủ cho thanh mỏng */
  .report-bar{
    --h: 12px;
    height: var(--h);
    min-height: 0;
    padding: 6px 8px 8px 8px;
    display:flex; align-items:center; gap:6px;
    flex-wrap:wrap; line-height:1;
    overflow:auto; scrollbar-width:none;
  }
  .report-bar::-webkit-scrollbar{ display:none }

  .kpi{
    display:inline-flex; align-items:center; gap:6px;
    height: 20px; padding: 0 10px;
    border:1px solid #e5e7eb; border-radius:999px; background:#f8fafc;
    font-size:12px; line-height:1; white-space:nowrap;
  }
  .kpi b{ font-size:15px; font-weight:800; color:#1e40af; line-height:1 }
  .kpi .sub{ opacity:.8 }

  .qr{ display:flex; gap:4px }
  .qr .chip{
    display:flex; align-items:center; justify-content:center;
    height:20px; padding:0 8px; font-size:12px; line-height:1;
    border-radius:999px; border:1px dashed #cbd5e1; background:#fff; cursor:pointer; user-select:none;
  }
  .qr .chip:hover{ background:#f1f5f9 }

  .filters-compact{
    height: var(--h);
    margin-left:auto; display:flex; align-items:center; gap:6px;
  }
  .filters-compact input[type=date]{
    height:20px; padding:0 8px; font-size:12px; line-height:1;
    border:1px solid #e5e7eb; border-radius:8px;
    -webkit-appearance:none; appearance:none;
  }
  .filters-compact .btn{
    height:20px; padding:0 10px; font-size:12px; line-height:1; border-radius:999px; font-weight:700;
  }
  .btn.ghost-mini{
    background:#fff; color:#111; border:1px dashed #e5e7eb;
    height:20px; padding:0 10px; font-size:12px; line-height:1; border-radius:999px;
  }

  /* Danh sách + FAB */
  .scroll-card{position:relative; padding:px 14px 0; display:flex; flex-direction:column;}
  .scroll-head{display:flex;justify-content:space-between;align-items:center;margin:0 2px 8px 2px; position:relative}
  .scroll-head h3{margin:0}
  .fab{
    width:var(--fab-size);height:var(--fab-size);border:none;border-radius:999px;cursor:pointer;
    background:#1e40af;color:#fff;font-size:22px;line-height:44px;text-align:center;
    box-shadow:0 6px 16px rgba(0,0,0,.2);transition:transform .08s ease,box-shadow .2s ease, background .18s ease;
  }
  .fab:hover{transform:translateY(-1px);box-shadow:0 10px 20px rgba(0,0,0,.22)}
  .fab.active{background:#0ea5e9}

  /* Flyout tìm & trả */
  .search-fly{
    position:absolute; top:50%; right:calc(var(--fab-size) + 12px);
    transform:translateY(-50%) scaleX(0.001); transform-origin:right center;
    opacity:0; pointer-events:none; transition:transform .18s ease, opacity .18s ease;
    z-index:4; max-width:min(92vw, 720px);
  }
  .search-fly.open{ transform:translateY(-50%) scaleX(1); opacity:1; pointer-events:auto; }
  .search-box{
    display:flex; gap:8px; align-items:center; flex-wrap:wrap;
    padding:10px 12px; border:1px dashed #c7d2fe; border-radius:12px;
    background:#f8fafc; box-shadow:0 8px 20px rgba(15,23,42,.1);
  }
  .search-box .search-input{ padding:8px 12px; border:1px solid #e5e7eb; border-radius:999px; min-width:280px; background:#fff }

  .search-status{ margin-top:8px; padding:8px 10px; border-radius:10px; font-weight:600 }
  .search-status.ok{ background:#dcfce7; color:#166534 }
  .search-status.none{ background:#fee2e2; color:#991b1b }
  .search-status.warn{ background:#fef9c3; color:#854d0e }

  .btn{background:var(--primary);color:#fff;border:none;border-radius:999px;padding:8px 14px;font-weight:700;cursor:pointer}
  .btn.secondary{background:#9ca3af}
  .btn.warn{background:#f59e0b}
  .btn.disabled{opacity:.45;pointer-events:none;filter:grayscale(40%)}

  /* ====== BẢNG ====== */
  table{width:100%;border-collapse:collapse;table-layout:fixed}
  thead th, td{padding:6px 6px;border-bottom:1px solid #eef2f7;}
  thead th{position:sticky;top:0;background:linear-gradient(0deg,#2563eb 0,#1e40af 100%);color:#fff;z-index:2;text-align:center}

  /* Compact */
  table.table-compact{ font-size:13px; line-height:1.15; }
  table.table-compact th, table.table-compact td{ padding:6px 6px; }

  tr:nth-child(even){background:#f9fafb}

  .text-left{text-align:left}
  .nowrap{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}

  /* bóp Họ tên / Địa chỉ mạnh hơn */
  th.thin-name, td.thin-name { width:14ch; max-width:14ch; }
  th.thin-addr, td.thin-addr { width:22ch; max-width:22ch; }

  /* cột tiền */
  th.num, td.num { white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  td.num { text-align:right !important; padding-left:8px; }

  /* chứng từ/ngày/ghi chú */
  th.doc, td.doc  { max-width:12rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  th.date, td.date{ text-align:center; max-width:7.5rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
  th.note, td.note{ max-width:9rem;  white-space:nowrap; overflow:hidden; text-overflow:ellipsis; text-align:left; }

  /* Mã hồ sơ: cho phép xuống dòng để luôn hiển thị đầy đủ */
  .code-col{
    text-align:left !important;
    white-space:normal;
    overflow:visible;
    text-overflow:clip;
    word-break:break-word;
  }

  .note-chip{display:inline-flex;align-items:center;gap:6px;padding:4px 8px;border:1px solid #e5e7eb;border-radius:999px;background:#fff;font-size:12px;color:#374151;text-decoration:none}
  .note-chip.has{border-color:#dbeafe;background:#eff6ff;color:#1d4ed8}

  /* Khung cuộn nội bộ (giữ ~25 dòng) */
  .scroll-wrap{
    overflow:auto;
    max-height: calc(100vh - 260px);
  }

  /* ======= PHÂN TRANG CỐ ĐỊNH DƯỚI MÀN HÌNH ======= */
  .fixed-pager{
    position:fixed; left:50%; bottom:8px; transform:translateX(-50%);
    display:flex; align-items:center; gap:6px; justify-content:center;
    padding:8px 10px; background:#fff; border:1px solid #e5e7eb; border-radius:999px;
    box-shadow:0 6px 22px rgba(0,0,0,.12); z-index:50; transition:opacity .18s ease, transform .18s ease;
  }
  .fixed-pager.hidden{ opacity:0; pointer-events:none; transform:translate(-50%, 8px) scale(.98); }
  .fixed-pager .page{
    padding:6px 10px; border-radius:999px; text-decoration:none; background:#f2f2f2; color:#333; font-weight:600;
  }
  .fixed-pager .page.active{ background:var(--primary); color:#fff }
  .fixed-pager .ellipsis{ padding:0 2px; color:#777 }

  /* ===== Modal báo cáo (Chi tiết) ===== */
  .report-modal{display:none;position:fixed;inset:0;z-index:1000;align-items:center;justify-content:center}
  .report-modal.open{display:flex}
  .report-modal .overlay{position:absolute;inset:0;background:rgba(0,0,0,.35)}
  .report-modal .panel{
    position:relative;z-index:1;background:#fff;border-radius:14px;border:1px solid #e5e7eb;
    box-shadow:0 12px 30px rgba(0,0,0,.22); padding:16px 18px; width:min(820px, 94vw);
  }
  .report-modal h3{margin:0 0 10px 0;font-size:16px;font-weight:800;color:#1e40af}
  .report-grid{display:grid;grid-template-columns:1fr 1fr;gap:12px}
  @media (max-width:800px){ .report-grid{ grid-template-columns:1fr } }
  .r-card{border:1px solid #e5e7eb;border-radius:12px;background:#f8fafc;padding:10px}
  .r-card h4{margin:0 0 8px 0;font-size:14px}
  .r-table{width:100%;border-collapse:collapse;font-size:13px}
  .r-table td{padding:6px 6px;border-bottom:1px dashed #e5e7eb}
  .r-table tr:last-child td{border-bottom:none}
  .r-table .num{text-align:right;white-space:nowrap}
  .r-total{font-weight:800;color:#1e40af}
  .report-actions{display:flex;justify-content:flex-end;gap:8px;margin-top:12px}
  .btn.line{background:#fff;color:#111;border:1px solid #e5e7eb;border-radius:10px;padding:8px 12px;font-weight:700}
  /* ========= PHÓNG TO BÁO CÁO NHANH (đọc rõ hơn) ========= */
.report-bar{
  --h: 36px;                 /* cao hơn: 24px -> 36px */
  height: var(--h);
  padding: 6px 10px;         /* đệm lớn hơn */
  gap: 10px;                 /* giãn các mục */;
}

/* Thẻ KPI (Tổng thu, HS có KQ, GCN đã trả, TB/HS, TB/GCN, Khoảng) */
.kpi{
  height: 28px;              /* 20px -> 28px */
  padding: 6px 12px;           /* 0 8px -> 0 12px */
  font-size: 14px;           /* 12px -> 14px */
  white-space: nowrap;
  border-radius: 999px;
}
.kpi .sub{ opacity:.85; }
.kpi b{
  font-size: 18px;           /* 15px -> 18px */
  line-height: 1;
  font-weight: 800;
  color: #1e40af;
}

/* Chip chọn khoảng nhanh */
.qr .chip{
  height: 28px;              /* 20px -> 28px */
  padding: 0 12px;           /* 0 8px -> 0 12px */
  font-size: 13px;           /* 12px -> 13px */
  border-radius: 999px;
}

/* Bộ lọc ngày + nút "Áp dụng" to hơn */
.filters-compact{
  gap: 10px;                 /* giãn nút & input */
}
.filters-compact input[type="date"]{
  height: 28px;              /* 20px -> 28px */
  padding: 0 12px;           /* 0 8px -> 0 12px (chữ "dd/mm/yyyy" không bị cắt) */
  font-size: 14px;           /* 12px -> 14px */
  border-radius: 10px;
}
.filters-compact .btn{
  height: 28px;              /* 20px -> 28px */
  padding: 0 12px;           /* 0 10px -> 0 12px */
  font-size: 14px;           /* 12px -> 14px */
  border-radius: 999px;
  font-weight: 800;
}

/* Nút ghost-mini (Hiện/Ẩn, Chi tiết) to hơn cho đồng bộ */
.btn.ghost-mini{
  height: 28px;              /* 20px -> 28px */
  padding: 0 12px;
  font-size: 14px;
  line-height: 1;
  border-radius: 999px;
}

/* Nếu màn nhỏ, cho phép xuống 2 dòng để chữ không chật */
@media (max-width: 980px){
  .report-bar{
    flex-wrap: wrap;         /* Desktop: 1 dòng cuộn ngang; Mobile: cho wrap */
    row-gap: 8px;
  }
}

</style>
</head>

<body class="<?= $totalPages>1 ? 'with-fixed-pager' : '' ?>">
<?php include __DIR__ . '/navbar.php'; ?>

<div class="main-layout">

  <!-- BÁO CÁO (nút mở/tắt + thanh mỏng + bộ lọc) -->
  <div class="card report-card">
    <div class="report-head">
      <span class="title">📊 Báo cáo nhanh</span>
      <div style="display:flex;gap:6px;align-items:center">
        <button class="btn ghost-mini" id="btnToggleReport" aria-expanded="false" title="Mở/tắt báo cáo">Hiện</button>
        <button class="btn ghost-mini" id="btnReportModal" title="Xem chi tiết">Chi tiết</button>
      </div>
    </div>

    <div class="report-wrap" id="reportWrap" aria-hidden="true">
      <div class="report-bar" aria-label="Thanh báo cáo nhanh">
        <div class="kpi">💰 <span class="sub">Tổng thu</span> <b><?= fm($tong_tien) ?></b></div>
        <div class="kpi">📁 <span class="sub">HS có KQ</span> <b><?= (int)$so_hs ?></b></div>
        <div class="kpi">📜 <span class="sub">GCN đã trả</span> <b><?= (int)$so_gcn ?></b></div>
        <div class="kpi">➗ <span class="sub">TB/HS</span> <b><?= fm($tb_hs) ?></b></div>
        <div class="kpi">➗ <span class="sub">TB/GCN</span> <b><?= fm($tb_gcn) ?></b></div>
        <div class="kpi">⏱️ <span class="sub">Khoảng</span>
          <b><?= $from?e(date('d/m',strtotime($from))):'—' ?> → <?= $to?e(date('d/m',strtotime($to))):'—' ?></b>
        </div>

        <div class="qr" role="group" aria-label="Khoảng nhanh">
          <span class="chip" data-range="today"  title="Hôm nay">Hôm nay</span>
          <span class="chip" data-range="7d"     title="7 ngày">7 ngày</span>
          <span class="chip" data-range="month"  title="Tháng này">Tháng này</span>
        </div>

        <form class="filters-compact" method="get" id="reportFilter">
          <input type="hidden" name="q" value="<?= e($q) ?>">
          <input type="date" name="from_date" value="<?= e($from) ?>" aria-label="Từ ngày">
          <input type="date" name="to_date"   value="<?= e($to)   ?>" aria-label="Đến ngày">
          <button class="btn" type="submit">Áp dụng</button>
          <?php if ($from || $to): ?>
            <a class="btn ghost-mini" href="trakq.php" title="Xóa lọc ngày">Xóa lọc</a>
          <?php endif; ?>
        </form>
      </div>
    </div>
  </div>

  <!-- DANH SÁCH + FLYOUT -->
  <div class="card scroll-card">
    <div class="scroll-head">
      <h3>📋 Danh sách hồ sơ đã trả</h3>

      <div class="search-fly" id="searchFly">
        <div class="search-box">
          <strong>📤 TÌM & TRẢ</strong>
          <form method="get" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
            <input class="search-input" type="text" name="q" value="<?= e($q) ?>" placeholder="Nhập mã hồ sơ (hoặc đuôi 250926-0016)…" aria-label="Tìm hồ sơ">
            <input type="hidden" name="from_date" value="<?= e($from) ?>">
            <input type="hidden" name="to_date" value="<?= e($to) ?>">
            <button class="btn" type="submit">🔎 Tra cứu</button>
            <a class="btn secondary" href="trakq.php" onclick="localStorage.setItem('trakq_search_open','0')">⟳ Reset</a>
            <?php if ($enable_tra && $enable_tralai): ?>
              <a href="<?= e($href_tra) ?>" class="btn">✅ Trả kết quả</a>
              <a href="<?= e($href_tralai) ?>" class="btn warn">↩ Trả lại</a>
            <?php endif; ?>
          </form>

          <?php if ($q !== ''): ?>
            <?php if (!$hoso): ?>
              <div class="search-status warn" role="status" aria-live="polite">⚠️ Không tìm thấy hồ sơ nào khớp “<?= e($q) ?>”.</div>
            <?php elseif ($enable_tra): ?>
              <?php $kq_source = $has_kq ? 'TIẾP NHẬN' : 'VĂN PHÒNG'; ?>
              <div class="search-status ok" role="status" aria-live="polite">
                ✅ Hồ sơ <strong><?= e($hoso['tn_ma']) ?></strong> đã có kết quả <em>(nguồn: <?= e($kq_source) ?>)</em> — sẵn sàng Trả/Trả lại.
              </div>
            <?php else: ?>
              <div class="search-status none" role="status" aria-live="polite">❌ Hồ sơ <strong><?= e($hoso['tn_ma']) ?></strong> chưa có kết quả để trả.</div>
            <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>

      <button class="fab" id="btnFab" title="Hiện/ẩn TÌM & TRẢ" aria-expanded="false">+</button>
    </div>

    <div class="scroll-wrap" id="scrollWrap">
      <table aria-label="Bảng hồ sơ đã trả" class="table-compact">
        <thead>
          <tr>
            <th scope="col" class="code-col">Mã hồ sơ</th>
            <th scope="col" class="text-left thin-name nowrap">Họ tên</th>
            <th scope="col" class="text-left thin-addr nowrap">Địa chỉ</th>

            <th scope="col" class="nowrap num">Phí DVC</th>
            <th scope="col" class="nowrap num">Thẩm định</th>
            <th scope="col" class="nowrap num">ĐKBD</th>
            <th scope="col" class="nowrap num">Bổ sung</th>
            <th scope="col" class="nowrap num">GDBĐ</th>
            <th scope="col" class="nowrap num">Xóa GDBĐ</th>
            <th scope="col" class="nowrap num">TĐND</th>
            <th scope="col" class="nowrap num">Khai thác</th>
            <th scope="col" class="nowrap num">Tổng phí</th>

            <th scope="col" class="nowrap doc">Biên lai Viettel</th>
            <th scope="col" class="nowrap doc">Hóa đơn Minvoice</th>
            <th scope="col" class="nowrap date">Ngày trả</th>
            <th scope="col" class="nowrap note">Ghi chú</th>
          </tr>
        </thead>
        <tbody>
        <?php if(!$listTra): ?>
          <tr><td colspan="16" style="text-align:center;color:#777">Không có dữ liệu.</td></tr>
        <?php else: foreach($listTra as $r): $hid=(int)$r['tn_id']; ?>
          <?php
            $qs = $_SERVER['QUERY_STRING'] ?? '';
            $back = 'trakq.php'.($qs ? ('?'.$qs) : '');
            $detailUrl = 'trakq_chitiet.php?ma='.rawurlencode($r['ma_ho_so']).'&return='.rawurlencode($back);
          ?>
          <tr>
            <td class="code-col nowrap">
              <a href="<?= e($detailUrl) ?>" style="color:#2563eb;font-weight:600">
                <?= e($r['ma_ho_so']) ?>
              </a>
            </td>

            <td class="text-left thin-name nowrap"><?= e($r['ho_ten'] ?? '-') ?></td>
            <td class="text-left thin-addr nowrap"><?= e($r['dia_chi'] ?? '-') ?></td>

            <td class="nowrap num"><?= fm($r['phi_dvc']) ?></td>
            <td class="nowrap num"><?= fm($r['phi_thamdinh']) ?></td>
            <td class="nowrap num"><?= fm($r['phi_dkbd']) ?></td>
            <td class="nowrap num"><?= fm($r['phi_bosung']) ?></td>
            <td class="nowrap num"><?= fm($r['phi_gdbd']) ?></td>
            <td class="nowrap num"><?= fm($r['phi_xoa']) ?></td>
            <td class="nowrap num"><?= fm($r['phi_tdnd']) ?></td>
            <td class="nowrap num"><?= fm($r['phi_khaithac']) ?></td>
            <td class="nowrap num" style="font-weight:700;color:#2563eb"><?= fm($r['tong_phi']) ?></td>

            <td class="nowrap doc" title="<?= e($r['bien_lai_viettel'] ?? '') ?>"><?= e($r['bien_lai_viettel'] ?? '') ?></td>
            <td class="nowrap doc" title="<?= e($r['hoa_don_minvoice'] ?? '') ?>"><?= e($r['hoa_don_minvoice'] ?? '') ?></td>
            <td class="nowrap date"><?= !empty($r['ngay_tra']) ? date('d/m/Y', strtotime((string)$r['ngay_tra'])) : '-' ?></td>

            <td class="nowrap note">
              <?php
                $noteCount=(int)($r['so_ghi_chu'] ?? 0);
                $hasNote=$noteCount>0;
                $title=$hasNote?('Xem ghi chú ('.$noteCount.')'):'Chưa có ghi chú';
                $ghiChuUrl=$hid ? url_base('ghi_chu.php?id='.$hid.'&return='.rawurlencode($back)) : 'javascript:void(0)';
              ?>
              <?php if($hasNotes && $hid): ?>
                <a class="note-chip <?= $hasNote?'has':'' ?>" href="<?= $ghiChuUrl ?>" title="<?= e($title) ?>">📝 <?= $noteCount ?></a>
              <?php else: ?>
                <span class="note-chip" title="Không có bảng ghi chú hoặc không xác định được hồ sơ">📝 0</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<?php if ($totalPages > 1): ?>
  <div class="fixed-pager hidden" id="fixedPager" aria-label="Điều hướng trang">
    <?php
      $qs=$_GET; unset($qs['page']);
      $mk=function($p)use($qs){return '?'.http_build_query($qs+['page'=>$p]);};
      $start=max(1,$page-2); $end=min($totalPages,$page+2);
    ?>
    <span class="page" style="pointer-events:none;background:#fff;color:#111;border:1px solid #e5e7eb">Trang <?= $page ?>/<?= $totalPages ?> — <?= fm($totalRows) ?></span>
    <a class="page" href="<?= $mk(1) ?>">« Đầu</a>
    <a class="page" href="<?= $mk(max(1,$page-1)) ?>">‹</a>
    <?php if($start>1): ?><span class="ellipsis">…</span><?php endif; ?>
    <?php for($p=$start;$p<=$end;$p++): ?>
      <a class="page <?= $p==$page?'active':'' ?>" href="<?= $mk($p) ?>"><?= $p ?></a>
    <?php endfor; ?>
    <?php if($end<$totalPages): ?><span class="ellipsis">…</span><?php endif; ?>
    <a class="page" href="<?= $mk(min($totalPages,$page+1)) ?>">›</a>
    <a class="page" href="<?= $mk($totalPages) ?>">Cuối »</a>
  </div>
<?php endif; ?>

<!-- Modal Chi tiết thu–ra -->
<div class="report-modal" id="reportModal" aria-hidden="true" role="dialog" aria-label="Chi tiết thu–ra">
  <div class="overlay" data-close></div>
  <div class="panel">
    <h3>📊 Chi tiết thu–ra <?= $from?e(date('d/m/Y',strtotime($from))):'—' ?> → <?= $to?e(date('d/m/Y',strtotime($to))):'—' ?></h3>
    <div class="report-grid">
      <div class="r-card">
        <h4>THU (tổng hợp theo khoản)</h4>
        <table class="r-table" id="tblThu">
          <tbody>
            <tr><td>Phí DVC</td>           <td class="num"><?= fm($agg['sum_dvc']) ?></td></tr>
            <tr><td>Thẩm định</td>         <td class="num"><?= fm($agg['sum_td']) ?></td></tr>
            <tr><td>Đăng ký biến động</td> <td class="num"><?= fm($agg['sum_dkbd']) ?></td></tr>
            <tr><td>Bổ sung GCN</td>       <td class="num"><?= fm($agg['sum_bosung']) ?></td></tr>
            <tr><td>Giao dịch bảo đảm</td> <td class="num"><?= fm($agg['sum_gdbd']) ?></td></tr>
            <tr><td>Xóa GDBĐ</td>          <td class="num"><?= fm($agg['sum_xoa']) ?></td></tr>
            <tr><td>TĐND</td>              <td class="num"><?= fm($agg['sum_tdnd']) ?></td></tr>
            <tr><td>Khai thác</td>         <td class="num"><?= fm($agg['sum_kt']) ?></td></tr>
            <tr><td class="r-total">TỔNG THU</td><td class="num r-total"><?= fm($tong_tien) ?></td></tr>
          </tbody>
        </table>
      </div>
      <div class="r-card">
        <h4>RA (vận hành)</h4>
        <table class="r-table" id="tblRa">
          <tbody>
            <tr><td>Hồ sơ đã trả</td>    <td class="num"><?= fm($so_hs) ?></td></tr>
            <tr><td>GCN đã trả</td>      <td class="num"><?= fm($so_gcn) ?></td></tr>
            <tr><td>Trung bình/HS</td>   <td class="num"><?= fm($tb_hs) ?></td></tr>
            <tr><td>Trung bình/GCN</td>  <td class="num"><?= fm($tb_gcn) ?></td></tr>
          </tbody>
        </table>
      </div>
    </div>
    <div class="report-actions">
      <button class="btn line" data-close>Đóng</button>
      <button class="btn" id="btnExportCsv">⬇️ Xuất CSV</button>
    </div>
  </div>
</div>

<script>
// ===== Toggle Báo cáo (mở/tắt phần báo cáo + bộ lọc) =====
(function(){
  const wrap = document.getElementById('reportWrap');
  const btn  = document.getElementById('btnToggleReport');
  const KEY  = 'trakq_report_open';

  function setOpen(open){
    wrap.classList.toggle('open', open);
    wrap.setAttribute('aria-hidden', open ? 'false' : 'true');
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    btn.textContent = open ? 'Ẩn' : 'Hiện';
    localStorage.setItem(KEY, open ? '1' : '0');
  }

  // Khôi phục trạng thái
  const saved = localStorage.getItem(KEY) === '1';
  setOpen(saved);

  btn.addEventListener('click', ()=> setOpen(!wrap.classList.contains('open')));
})();

// ===== Nút mở Modal Chi tiết =====
document.getElementById('btnReportModal')?.addEventListener('click', ()=>{
  const modal = document.getElementById('reportModal');
  modal?.classList.add('open');
  modal?.setAttribute('aria-hidden','false');
});

// Đóng modal
(function(){
  const modal = document.getElementById('reportModal');
  function close(){ modal?.classList.remove('open'); modal?.setAttribute('aria-hidden','true'); }
  document.addEventListener('click', (e)=>{ if(e.target?.hasAttribute?.('data-close')) close(); });
  document.addEventListener('keydown', (e)=>{ if(e.key==='Escape' && modal?.classList.contains('open')) close(); });
})();

// Flyout TÌM & TRẢ
const fab = document.getElementById('btnFab');
const fly = document.getElementById('searchFly');
const STORAGE_KEY = 'trakq_search_open';
(function(){ const saved=localStorage.getItem(STORAGE_KEY)==='1'; fly.classList.toggle('open',saved); fab.classList.toggle('active',saved); fab?.setAttribute('aria-expanded', saved?'true':'false'); })();
fab?.addEventListener('click', ()=>{
  fly.classList.toggle('open');
  const isOpen = fly.classList.contains('open');
  fab.classList.toggle('active', isOpen);
  fab?.setAttribute('aria-expanded', isOpen?'true':'false');
  localStorage.setItem(STORAGE_KEY, isOpen ? '1' : '0');
  if(isOpen){ fly.querySelector('input[name="q"]')?.focus(); }
});
document.addEventListener('keydown', e=>{
  if(e.key==='Escape' && fly.classList.contains('open')) fab.click();
  if(e.key==='/' && !e.ctrlKey && !e.metaKey && !e.altKey){ e.preventDefault(); if(!fly.classList.contains('open')) fab.click(); fly.querySelector('input[name="q"]')?.focus(); }
});

// Chặn submit nếu ô tìm kiếm trống
fly.querySelector('form')?.addEventListener('submit', e=>{
  const v = fly.querySelector('input[name="q"]')?.value.trim();
  if(!v) { e.preventDefault(); }
});

// Toast nếu ok=1
(function(){
  const params=new URLSearchParams(location.search);
  if(params.get('ok')==='1'){
    Swal.fire({toast:true,position:'top-end',icon:'success',title:'Đã trả kết quả',showConfirmButton:false,timer:1800});
    params.delete('ok');
    history.replaceState(null,'',location.pathname+(params.toString()?('?'+params.toString()):'')); }
})();

// Quick ranges
(function(){
  const container=document.querySelector('.qr'); if(!container) return;
  function submitRange(a,b){
    const url=new URL(location.href);
    if(a) url.searchParams.set('from_date',a); else url.searchParams.delete('from_date');
    if(b) url.searchParams.set('to_date',b);   else url.searchParams.delete('to_date');
    url.searchParams.delete('page');
    location.href=url.toString();
  }
  function fmt(d){ return d.toISOString().slice(0,10); }
  function atLocal(d){ return new Date(d.getFullYear(), d.getMonth(), d.getDate()); }
  container.addEventListener('click', e=>{
    const chip=e.target.closest('.chip'); if(!chip) return;
    const k=chip.getAttribute('data-range'); const today=atLocal(new Date());
    if(k==='today'){ submitRange(fmt(today), fmt(today)); }
    else if(k==='7d'){ const a=new Date(today); a.setDate(a.getDate()-6); submitRange(fmt(a), fmt(today)); }
    else if(k==='month'){ const a=new Date(today.getFullYear(), today.getMonth(), 1); submitRange(fmt(a), fmt(today)); }
  });
})();

// Phân trang hiện khi gần chạm đáy
(function(){
  const pager = document.getElementById('fixedPager');
  if(!pager) return;
  const SHOW_ZONE_PX = 120;
  let visible = false;

  function docShorterThanViewport(){
    return document.documentElement.scrollHeight <= window.innerHeight + 2;
  }
  function setVisible(v){
    if(v === visible) return;
    visible = v;
    pager.classList.toggle('hidden', !v);
  }
  function refresh(){
    if (docShorterThanViewport()) { setVisible(false); return; }
    const scBottom = window.scrollY + window.innerHeight;
    const docH = document.documentElement.scrollHeight;
    setVisible((docH - scBottom) < SHOW_ZONE_PX);
  }
  window.addEventListener('scroll', refresh, {passive:true});
  window.addEventListener('resize', refresh);
  window.addEventListener('mousemove', (e)=>{
    if (docShorterThanViewport()) { setVisible(false); return; }
    const fromBottom = window.innerHeight - e.clientY;
    if(fromBottom <= SHOW_ZONE_PX) setVisible(true);
    else refresh();
  });
  refresh();
})();

/* Modal Chi tiết + Xuất CSV */
(function(){
  const modal   = document.getElementById('reportModal');
  const btnCsv  = document.getElementById('btnExportCsv');

  function tableToCsv(){
    const rows = [];
    rows.push(['NHÓM','CHỈ TIÊU','GIÁ TRỊ']);
    // Thu
    const thu = [
      ['THU','Phí DVC',          '<?= (int)$agg['sum_dvc'] ?>'],
      ['THU','Thẩm định',        '<?= (int)$agg['sum_td'] ?>'],
      ['THU','Đăng ký biến động','<?= (int)$agg['sum_dkbd'] ?>'],
      ['THU','Bổ sung GCN',      '<?= (int)$agg['sum_bosung'] ?>'],
      ['THU','Giao dịch bảo đảm','<?= (int)$agg['sum_gdbd'] ?>'],
      ['THU','Xóa GDBĐ',         '<?= (int)$agg['sum_xoa'] ?>'],
      ['THU','TĐND',             '<?= (int)$agg['sum_tdnd'] ?>'],
      ['THU','Khai thác',        '<?= (int)$agg['sum_kt'] ?>'],
      ['THU','TỔNG THU',         '<?= (int)$tong_tien ?>'],
    ];
    const ra = [
      ['RA','Hồ sơ đã trả',      '<?= (int)$so_hs ?>'],
      ['RA','GCN đã trả',        '<?= (int)$so_gcn ?>'],
      ['RA','Trung bình/HS',     '<?= (int)$tb_hs ?>'],
      ['RA','Trung bình/GCN',    '<?= (int)$tb_gcn ?>'],
    ];
    thu.concat(ra).forEach(r=>rows.push(r));
    const csv = rows.map(r=>r.map(x=>`"${String(x).replace(/"/g,'""')}"`).join(',')).join('\r\n');
    const blob = new Blob([csv], {type:'text/csv;charset=utf-8;'});
    const a = document.createElement('a');
    const from = '<?= $from ?: '' ?>', to='<?= $to ?: '' ?>';
    a.href = URL.createObjectURL(blob);
    a.download = `baocao_thu_ra_${from||'all'}_${to||'all'}.csv`;
    document.body.appendChild(a); a.click(); a.remove();
  }

  btnCsv?.addEventListener('click', tableToCsv);
})();
</script>

</body>
</html>
