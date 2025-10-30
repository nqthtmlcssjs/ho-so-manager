<?php
// trakq_chitiet.php — DẠNG DỌC: header GCN (Số GCN · Chủ sở hữu · Địa chỉ) + nút [+]/[–] ẩn/hiện phí
// Có checkbox để bật sửa / xóa; hỗ trợ xóa/lưu hàng loạt
declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$pdo  = db();
$ma   = trim((string)($_GET['ma'] ?? ''));
$mode = (string)($_GET['action'] ?? ''); // 'tra' | 'tralai' | ''
if ($ma === '') { http_response_code(400); exit('Thiếu mã hồ sơ.'); }

function e($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function money0($x){ return number_format((int)$x, 0, ',', '.'); }

/* ===== Helpers chống vấp schema ===== */
function has_column(PDO $pdo, string $table, string $column, string $dbname): bool {
  static $cache=[]; $key=strtolower("$dbname|$table|$column");
  if(array_key_exists($key,$cache)) return $cache[$key];
  try{
    $stm=$pdo->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=? AND TABLE_NAME=? AND COLUMN_NAME=? LIMIT 1");
    $stm->execute([$dbname,$table,$column]);
    return $cache[$key]=(bool)$stm->fetchColumn();
  }catch(Throwable $e){ return $cache[$key]=false; }
}
function tail_expr(PDO $pdo, string $alias, string $table, string $col, string $dbname): string {
  return has_column($pdo,$table,'tail11',$dbname) ? "{$alias}.tail11" : "RIGHT({$alias}.{$col},11)";
}
function resolve_fee_columns(PDO $pdo, string $dbname): array {
  $cands = [
    'phi_dvc'   => ['phi_dich_vu_cong','phi_dvc','phi_dichvu'],
    'phi_td'    => ['phi_tham_dinh','phi_thamdinh','phi_td'],
    'phi_dkbd'  => ['phi_dang_ky_bien_dong','phi_dkbd','phi_dangky_biendong'],
    'phi_bosung'=> ['phi_bo_sung_gcn','phi_bo_sung','phi_bosung'],
    'phi_gdbd'  => ['phi_dang_ky_giao_dich_bao_dam','phi_gdbd','phi_giaodich_baodam'],
    'phi_xoa'   => ['phi_xoa_dang_ky_gdbd','phi_xoa_gdbd','phi_xoa'],
    'phi_tdnd'  => ['phi_dang_ky_tdnd','phi_tdnd'],
    'phi_kt'    => ['phi_khai_thac','phi_khaithac','phi_kt'],
  ];
  $out=[];
  foreach ($cands as $std=>$list) {
    $found=null;
    foreach ($list as $col) { if (has_column($pdo,'vanphong_gcn',$col,$dbname)) { $found=$col; break; } }
    $out[$std]=$found;
  }
  return $out;
}

/* ===== Lấy tiếp nhận + tail11 ===== */
$tn = $pdo->prepare("
  SELECT t.id, t.ma_ho_so, t.ho_ten, t.dia_chi, t.ten_thu_tuc, t.ngay_nhan, t.ngay_hoan_thanh
  FROM ho_so_tiep_nhan t WHERE t.ma_ho_so = :ma LIMIT 1
");
$tn->execute([':ma'=>$ma]);
$hoso = $tn->fetch();
if (!$hoso) { http_response_code(404); exit('Không tìm thấy hồ sơ trong Tiếp nhận.'); }
$tn_id    = (int)$hoso['id'];
$__DBNAME = (string)$pdo->query("SELECT DATABASE()")->fetchColumn();

$tExprTN  = tail_expr($pdo,'t','ho_so_tiep_nhan','ma_ho_so',$__DBNAME);
$stTail   = $pdo->prepare("SELECT {$tExprTN} AS tail11 FROM ho_so_tiep_nhan t WHERE t.id=? LIMIT 1");
$stTail->execute([$tn_id]);
$tail11 = (string)($stTail->fetchColumn() ?: substr($ma,-11));

/* ===== Tìm vanphong_ho_so theo ma/tail11 ===== */
$vpConds = ["v.ma_ho_so = :m", "RIGHT(v.ma_ho_so,11) = :t"];
$params  = [':m'=>$ma, ':t'=>$tail11];
if (has_column($pdo,'vanphong_ho_so','tail11',$__DBNAME)) { $vpConds[] = "v.tail11 = :t2"; $params[':t2']=$tail11; }
$vp = $pdo->prepare("SELECT v.id FROM vanphong_ho_so v WHERE (".implode(' OR ',$vpConds).") ORDER BY v.id DESC LIMIT 1");
$vp->execute($params);
$vp_id = (int)($vp->fetchColumn() ?: 0);

/* ===== Cột phí & lấy GCN ===== */
$feeMap = resolve_fee_columns($pdo,$__DBNAME);
$selectFee = [];
foreach ($feeMap as $std=>$col) { $selectFee[] = $col ? "COALESCE($col,0) AS $std" : "0 AS $std"; }

$gcns=[];
if ($vp_id>0) {
  $sql = "SELECT id, so_gcn, chu_so_huu, dia_chi_thua, ".implode(", ", $selectFee)." FROM vanphong_gcn WHERE ho_so_id=:hid ORDER BY id ASC";
  $gstm = $pdo->prepare($sql);
  $gstm->execute([':hid'=>$vp_id]);
  $gcns = $gstm->fetchAll(PDO::FETCH_ASSOC);
}

/* ===== Lần trả gần nhất ===== */
$kq = $pdo->prepare("
  SELECT id, ngay_tra, hinh_thuc_tra
  FROM ho_so_ket_qua
  WHERE (ho_so_id=:hid OR ma_ho_so=:ma) AND trang_thai='DA_TRA'
  ORDER BY ngay_tra DESC, id DESC LIMIT 1
");
$kq->execute([':hid'=>$tn_id, ':ma'=>$ma]);
$last_kq        = $kq->fetch();
$da_tra_truoc   = $last_kq ? 1 : 0;
$last_ngay_tra  = $last_kq ? (string)$last_kq['ngay_tra'] : null;
$last_hinh_thuc = $last_kq['hinh_thuc_tra'] ?? null;

/* ===== Trạng thái 'Trả lại VP' theo từng GCN (gom truy vấn) ===== */
$map_last_send = $map_last_return = [];
if ($gcns && count($gcns)) {
  $ids = array_map(fn($r)=>(int)$r['id'], $gcns);
  $in  = implode(',', array_fill(0, count($ids), '?'));

  // last_send: sự kiện bàn giao ra UBND
  $st1 = $pdo->prepare("
    SELECT e.gcn_id, MAX(e.ngay) AS last_send
    FROM vanphong_gcn_event e
    WHERE e.type='vp_to_ub' AND e.gcn_id IN ($in)
    GROUP BY e.gcn_id
  ");
  $st1->execute($ids);
  foreach ($st1->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $map_last_send[(int)$r['gcn_id']] = $r['last_send'];
  }

  // last_return: trả lại văn phòng
  $st2 = $pdo->prepare("
    SELECT r.gcn_id, MAX(r.ngay_tra_lai) AS last_return
    FROM vanphong_tra_lai_vp r
    WHERE r.gcn_id IN ($in)
    GROUP BY r.gcn_id
  ");
  $st2->execute($ids);
  foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $map_last_return[(int)$r['gcn_id']] = $r['last_return'];
  }
}

/* ===== Tổng ban đầu ===== */
$tongTatCa = 0;
$feeTotals = ['phi_dvc'=>0,'phi_td'=>0,'phi_dkbd'=>0,'phi_bosung'=>0,'phi_gdbd'=>0,'phi_xoa'=>0,'phi_tdnd'=>0,'phi_kt'=>0];
foreach ($gcns as $g) { foreach ($feeTotals as $k=>$_) { $v=(int)($g[$k]??0); $feeTotals[$k]+=$v; } }
$tongTatCa = array_sum($feeTotals);
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<title>Trả kết quả: <?= e($ma) ?></title>
<link rel="stylesheet" href="assets/dashboard.css">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<style>
:root{
  --primary:#2563eb; --primary-700:#1e40af; --primary-50:#eff6ff;
  --warning:#f59e0b;
  --ink:#0f172a; --ink-2:#334155;
  --bg:#f6f8fb; --surface:#ffffff;
  --border:#e5e7eb; --radius:14px;
}
html,body{height:100%}
body{
  margin:0;background:var(--bg);color:var(--ink);
  font:14px/1.45 system-ui,-apple-system,"Segoe UI",Roboto,Helvetica,Arial,sans-serif;
}

/* Appbar */
.appbar{position:sticky;top:0;z-index:40;background:rgba(255,255,255,.94);
  backdrop-filter:saturate(1.05) blur(6px);border-bottom:1px solid var(--border)}
.appbar .inner{max-width:1400px;margin:0 auto;padding:10px 16px;display:flex;align-items:center;gap:10px}
.app-title{margin:0;font-size:16px;font-weight:800;color:var(--primary)}
.app-actions{display:flex;gap:8px;flex-wrap:wrap;margin-left:auto;align-items:center}
.btn{
  border:1px solid var(--border);border-radius:10px;background:#fff;color:#111;
  cursor:pointer;padding:8px 14px;font-weight:700;font-size:13px;line-height:1;
  transition:filter .15s ease, transform .1s ease;
}
.btn:hover{filter:brightness(0.97)}
.btn:active{transform:translateY(1px)}
.btn.small{padding:7px 12px}
.btn.alt{background:#f1f5f9}
.btn.warn{background:var(--warning);color:#111}
.btn.ghost{background:#fff;color:#111;border:1px solid var(--border)}
.btn.icon{width:28px;height:28px;display:inline-flex;align-items:center;justify-content:center;padding:0;border-radius:8px}
.btn[disabled]{opacity:.6;cursor:not-allowed}

/* Layout */
.shell{max-width:1400px;margin:12px auto;padding:0 16px}
.grid{display:grid;grid-template-columns:minmax(600px,1fr) 330px;gap:14px}
@media (max-width:1100px){.grid{grid-template-columns:1fr}}
.card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius)}
.card .hd{padding:12px 14px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;gap:8px}
.card .bd{padding:12px 14px}

/* KPIs */
.kpis{display:flex;gap:8px;flex-wrap:wrap}
.kpi{display:flex;align-items:center;gap:6px;background:#f8fafc;border:1px dashed #dbe2ea;border-radius:999px;padding:6px 9px;font-size:12.5px;color:#334155}
.kpi b{color:#1e40af}

/* GCN list */
.tools{display:flex;gap:8px;flex-wrap:wrap}
.gcn-list{display:flex;flex-direction:column;gap:10px}
.gcn-card{border:1px solid var(--border);border-radius:12px;background:#fff;overflow:hidden;transition:box-shadow .2s ease,border-color .2s ease}
.gcn-card:hover{border-color:#cbd5e1;box-shadow:0 6px 18px rgba(0,0,0,.05)}
.gcn-card.selected{ border-color:#94a3b8; box-shadow:0 6px 18px rgba(15,23,42,.08) }
.gcn-card .head{display:grid;grid-template-columns:1fr auto;gap:10px;padding:10px 12px;background:#f8fafc;border-bottom:1px solid var(--border);align-items:center}
.head-left{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.meta{display:flex;gap:6px;flex-wrap:wrap}
.meta .kv{background:#fff;border:1px solid #e2e8f0;color:#0f172a;border-radius:10px;padding:5px 9px;font-weight:600;max-width:360px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
@media (max-width:1100px){.meta .kv{max-width:220px}}
.meta .kv.muted{background:#f1f5f9;color:#475569}
.head-right{display:flex;align-items:center;gap:8px}
.chk{display:inline-flex;align-items:center;gap:5px;color:#334155;font-size:13px}

.gcn-card .body{padding:8px 12px;display:none}
.gcn-card.expanded .body{display:block}

/* BẢNG PHÍ — COMPACT + RÕ SỐ */
.vtable{width:100%;border-collapse:separate;border-spacing:0}
.vtable td{padding:5px 4px}
.vtable tr+tr td{border-top:1px dashed #e5e7eb}
.vtable td.label{width:160px;color:#334155;font-weight:600;padding-right:6px;text-align:left}
.vtable td.input{text-align:left;padding-left:0}

/* Ô tiền: căn TRÁI + dễ đọc */
input.money{
  width:160px;
  text-align:left;
  padding:5px 10px;
  border:1px solid var(--border);
  border-radius:8px;
  background:#fff;
  font-variant-numeric:tabular-nums;
}
/* KHÔNG “MẤT CHỮ” KHI DISABLED */
.gcn-card input.money,
.gcn-card input.money:disabled{
  color:#0f172a !important;
  -webkit-text-fill-color:#0f172a !important;
  opacity:1 !important;
  background:#f8fafc;
}
input.money:focus{outline:2px solid rgba(37,99,235,.25)}
.row-total{background:#fbfdff}
.row-total b{color:#1e40af}
.sumbar{display:flex;justify-content:space-between;align-items:center;margin-top:8px}

/* Summary panel */
.summary .row{display:flex;justify-content:space-between;align-items:center;padding:7px 0;border-bottom:1px dashed #dbe2ea}
.summary .row:last-child{border-bottom:none}
.summary .label{font-size:13px;color:#334155}
.summary .value{font-weight:800;color:#1e40af}
#grandTotalAside b{font-size:16px}

/* Action bar grouping */
.app-actions .sep{ width:10px; display:inline-block }
.badge{
  display:inline-flex; align-items:center; justify-content:center;
  min-width:18px; height:18px; padding:0 6px; margin-left:6px;
  border-radius:999px; border:1px solid var(--border); font-size:12px;
  background:#f8fafc; color:#0f172a; font-weight:700;
}
.btn[disabled] .badge{ opacity:.7 }

/* Chip trạng thái (nhẹ) */
.meta .kv.status{border:0;font-weight:800}
.meta .kv.s-kq   {background:#e0f2fe; color:#075985;}  /* Đã có KQ */
.meta .kv.s-tra  {background:#dcfce7; color:#166534;}  /* Đã trả GCN */
.meta .kv.s-rl   {background:#fee2e2; color:#991b1b;}  /* Trả lại VP */

/* Ẩn sticky cũ vì đã có appbar */
.sticky-actions{display:none!important}
</style>

</head>
<body>

<!-- App Bar -->
<div class="appbar">
  <div class="inner">
    <h1 class="app-title">📄 Trả kết quả: <?= e($ma) ?></h1>
    <div class="app-actions">
      <a class="btn alt" href="<?= url_base('trakq.php?q='.rawurlencode($ma)) ?>">⬅ Quay lại</a>

      <?php if ($vp_id): ?>
        <button class="btn small" id="btnAddGcn">➕ Thêm GCN</button>
      <?php endif; ?>

      <span class="sep"></span>

      <button class="btn small" id="btnSaveSelected" title="Ctrl+S" disabled>
        💾 Lưu đã chọn <span class="badge" id="selCount">0</span>
      </button>
      <button class="btn small" id="btnDeleteSelected" disabled>🗑 Xóa đã chọn</button>

      <span class="sep"></span>

      <?php if ($mode === 'tralai'): ?>
        <button class="btn warn" id="btnTraNgay" title="Ctrl+Enter" disabled>↩️ Xác nhận trả lại</button>
      <?php else: ?>
        <button class="btn warn" id="btnTraNgay" title="Ctrl+Enter" disabled>✅ Xác nhận trả ngay</button>
      <?php endif; ?>

      <button class="btn ghost" id="btnCancel" title="Esc">✖ Hủy</button>
    </div>
  </div>
</div>

<div class="shell">
  <div class="grid">

    <!-- LEFT: danh sách GCN dạng dọc -->
    <div class="card">
      <div class="hd">
        <div class="kpis">
          <div class="kpi">👤 Chủ: <b><?= e($hoso['ho_ten'] ?? '-') ?></b></div>
          <div class="kpi" title="<?= e($hoso['dia_chi'] ?? '-') ?>">📍 <?= e($hoso['dia_chi'] ?? '-') ?></div>
          <div class="kpi">📥 Tiếp nhận: <b><?= !empty($hoso['ngay_nhan']) ? e(date('d/m/Y', strtotime((string)$hoso['ngay_nhan']))) : '-' ?></b></div>
          <?php if (!empty($hoso['ngay_hoan_thanh'])): ?>
            <div class="kpi">🗓️ Hẹn trả: <b><?= e(date('d/m/Y', strtotime((string)$hoso['ngay_hoan_thanh']))) ?></b></div>
          <?php endif; ?>
          <?php if ($da_tra_truoc): ?>
            <div class="kpi">✅ <b><?= e(date('d/m/Y H:i', strtotime((string)$last_ngay_tra))) ?></b><?= $last_hinh_thuc ? ' · '.e($last_hinh_thuc) : '' ?></div>
          <?php else: ?>
            <div class="kpi">⏳ Chưa có lần trả</div>
          <?php endif; ?>
        </div>
        <?php if ($vp_id): ?>
          <a class="btn ghost small" href="vanphong_chitiet.php?id=<?= $vp_id ?>">🗂️ Văn phòng</a>
        <?php endif; ?>
      </div>

      <div class="bd">
        <div class="gcn-list" id="gcnList">
          <?php
            $labels=[
              'phi_dvc'=>'Phí DVC','phi_td'=>'Thẩm định','phi_dkbd'=>'Đăng ký biến động',
              'phi_bosung'=>'Bổ sung GCN','phi_gdbd'=>'Giao dịch bảo đảm',
              'phi_xoa'=>'Xóa GDBĐ','phi_tdnd'=>'TĐND','phi_kt'=>'Khai thác'
            ];
          ?>
          <?php if ($gcns && count($gcns)): foreach ($gcns as $g):
            $f=[
              'phi_dvc'=>(int)($g['phi_dvc']??0),
              'phi_td' =>(int)($g['phi_td']??0),
              'phi_dkbd'=>(int)($g['phi_dkbd']??0),
              'phi_bosung'=>(int)($g['phi_bosung']??0),
              'phi_gdbd'=>(int)($g['phi_gdbd']??0),
              'phi_xoa'  =>(int)($g['phi_xoa']??0),
              'phi_tdnd' =>(int)($g['phi_tdnd']??0),
              'phi_kt'   =>(int)($g['phi_kt']??0),
            ];
            $sumRow = array_sum($f);

// === Trạng thái per GCN (chỉ 1 trạng thái duy nhất) ===
$idG = (int)$g['id'];
$last_send   = $map_last_send[$idG]   ?? null;
$last_return = $map_last_return[$idG] ?? null;
$traLaiVP    = $last_return && (!$last_send || strtotime((string)$last_return) >= strtotime((string)$last_send));
$hasKQ       = (trim((string)($g['so_gcn'] ?? '')) !== '') || ($sumRow > 0);
$daTraGCN    = (bool)$da_tra_truoc;

// Ưu tiên: Trả lại VP > Đã trả GCN > Đã có KQ
$statusClass = '';
$statusTxt   = '';
if ($traLaiVP) {
  $statusClass = 's-rl';
  $statusTxt   = 'Trả lại VP';
} elseif ($daTraGCN) {
  $statusClass = 's-tra';
  $statusTxt   = 'Đã trả GCN';
} elseif ($hasKQ) {
  $statusClass = 's-kq';
  $statusTxt   = 'Đã có KQ';
}

          ?>
          <div class="gcn-card" data-id="<?= (int)$g['id'] ?>">
            <div class="head">
              <div class="head-left">
                <button class="btn icon toggleBtn" aria-label="Mở phí" aria-expanded="false">+</button>
                <label class="chk">
                  <input type="checkbox" class="sel"> Chọn
                </label>
                <div class="meta">
                  <div class="kv" title="<?= e($g['so_gcn']) ?>">Số GCN: <?= e($g['so_gcn']) ?></div>
                  <div class="kv muted" title="<?= e($g['chu_so_huu']) ?>">Chủ sở hữu: <?= e($g['chu_so_huu']) ?></div>
                  <div class="kv muted" title="<?= e($g['dia_chi_thua']) ?>">Địa chỉ: <?= e($g['dia_chi_thua']) ?></div>

                  <?php
// Hiển thị 1 trạng thái duy nhất theo thứ tự ưu tiên
if ($traLaiVP): ?>
  <div class="kv status s-rl" title="GCN đang trong trạng thái trả lại, chưa bàn giao lại UBND">Trả lại VP</div>
<?php elseif ($daTraGCN): ?>
  <div class="kv status s-tra" title="Hồ sơ đã được trả kết quả">Đã trả GCN</div>
<?php elseif ($hasKQ): ?>
  <div class="kv status s-kq" title="GCN đã có dữ liệu/chi phí trên hệ thống">Đã có KQ</div>
<?php endif; ?>

                </div>
              </div>
              <div class="head-right">
                <?php
                  $statusTxt = $daTraGCN ? 'ĐÃ TRẢ' : ($traLaiVP ? 'TRẢ LẠI' : ($hasKQ ? 'CÓ KQ' : ''));
                  $statusClass = $daTraGCN ? 's-tra' : ($traLaiVP ? 's-rl' : ($hasKQ ? 's-kq' : ''));
                  if ($statusClass):
                ?>
                  <div class="kv status <?= $statusClass ?>" style="margin-right:8px"><?= e($statusTxt) ?></div>
                <?php endif; ?>
                <button class="btn small saveBtn" disabled>💾 Lưu dòng</button>
                <button class="btn small" style="display:none" data-del>🗑 Xóa</button>
              </div>
            </div>
            <div class="body">
              <table class="vtable">
                <?php foreach ($labels as $k=>$lab): ?>
                  <tr>
                    <td class="label"><?= e($lab) ?></td>
                    <td class="input"><input class="money" data-col="<?= $k ?>" value="<?= money0((int)$f[$k]) ?>" disabled></td>
                  </tr>
                <?php endforeach; ?>
                <tr class="row-total">
                  <td class="label"><b>Tổng GCN này</b></td>
                  <td class="input sum"><b><?= money0($sumRow) ?></b></td>
                </tr>
              </table>
              <div class="sumbar">
                <span></span>
                <div><i>Chỉ mục đang mở: </i><b><?= e($g['so_gcn']) ?></b></div>
              </div>
            </div>
          </div>
          <?php endforeach; else: ?>
            <div class="gcn-card">
              <div class="head">
                <div class="head-left">
                  <button class="btn icon" disabled>+</button>
                  <div class="meta"><div class="kv">Chưa có GCN</div></div>
                </div>
                <?php if ($vp_id): ?>
                <div class="head-right"><button class="btn small" id="btnAddGcnEmpty">➕ Thêm dòng GCN</button></div>
                <?php endif; ?>
              </div>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <!-- RIGHT: tổng hợp -->
    <div class="card">
      <div class="hd"><b>Tổng hợp phí</b><span class="muted">Realtime</span></div>
      <div class="bd summary" id="summaryPanel">
        <div class="row"><span class="label">Phí đăng ký, cấp GCN QSDĐ, lập hồ sơ địa chính</span><span class="value" data-sum="phi_dvc"><?= money0($feeTotals['phi_dvc']) ?></span></div>
        <div class="row"><span class="label">Phí thẩm định hồ sơ cấp GCN QSDĐ</span><span class="value" data-sum="phi_td"><?= money0($feeTotals['phi_td']) ?></span></div>
        <div class="row"><span class="label">Đăng ký biến động</span><span class="value" data-sum="phi_dkbd"><?= money0($feeTotals['phi_dkbd']) ?></span></div>
        <div class="row"><span class="label">CĐ, CL, xác nhận bổ sung GCN</span><span class="value" data-sum="phi_bosung"><?= money0($feeTotals['phi_bosung']) ?></span></div>
        <div class="row"><span class="label">Đăng ký giao dịch bảo đảm</span><span class="value" data-sum="phi_gdbd"><?= money0($feeTotals['phi_gdbd']) ?></span></div>
        <div class="row"><span class="label">Xoá đăng ký GDBĐ</span><span class="value" data-sum="phi_xoa"><?= money0($feeTotals['phi_xoa']) ?></span></div>
        <div class="row"><span class="label">Đăng ký TĐND GDBD đã đăng ký</span><span class="value" data-sum="phi_tdnd"><?= money0($feeTotals['phi_tdnd']) ?></span></div>
        <div class="row"><span class="label">Phí khai thác sử dụng tài liệu đất đai</span><span class="value" data-sum="phi_kt"><?= money0($feeTotals['phi_kt']) ?></span></div>
        <div class="row" style="border-top:1px solid var(--border);margin-top:8px;padding-top:12px">
          <span class="label"><b>TỔNG CỘNG</b></span>
          <span class="value" id="grandTotalAside"><b><?= money0($tongTatCa) ?></b></span>
        </div>
      </div>
    </div>

  </div>
</div>

<script>
const CSRF  = '<?= e(csrf_token()) ?>';
const MA    = '<?= e($ma) ?>';
const VP_ID = '<?= $vp_id ?>';
const DA_TRA_TRUOC = <?= $da_tra_truoc ? 'true' : 'false' ?>;
const LAST_TRA = '<?= $last_ngay_tra ? e(date('d/m/Y H:i', strtotime($last_ngay_tra))) : '' ?>';

function parseMoney(v){ v=(v||'').toString().replace(/\D/g,''); return v?parseInt(v,10):0; }
function fmtMoney(n){ return (n||0).toLocaleString('vi-VN'); }

/* ===== Card wiring ===== */
function wireCard(card){
  const toggleBtn = card.querySelector('.toggleBtn');
  const sel = card.querySelector('.sel');
  const inputs = card.querySelectorAll('input.money');
  const saveBtn = card.querySelector('.saveBtn');
  const delBtn = card.querySelector('[data-del]');

  // Toggle mở/đóng phí
  toggleBtn?.addEventListener('click', ()=>{
    const exp = card.classList.toggle('expanded');
    toggleBtn.textContent = exp ? '–' : '+';
    toggleBtn.setAttribute('aria-expanded', exp ? 'true' : 'false');
  });

  // Tích chọn để bật sửa + hiện nút xóa + highlight
  sel?.addEventListener('change', ()=>{
    const on = sel.checked;
    inputs.forEach(i=>i.disabled = !on);
    if (saveBtn) saveBtn.disabled = !on;
    if (delBtn)  delBtn.style.display = on ? '' : 'none';
    card.classList.toggle('selected', on);
    updateActionBar();
  });

  // Realtime tổng card + tổng toàn bộ
  inputs.forEach(inp=>{
    inp.addEventListener('focus', e=>e.target.select());
    inp.addEventListener('input', e=>{
      const val=e.target.value.replace(/\D/g,'');
      e.target.value = val ? Number(val).toLocaleString('vi-VN') : '';
      recalcCard(card); recalcTotals();
    });
    inp.addEventListener('blur', e=>{
      const val=e.target.value.replace(/\D/g,'');
      e.target.value = val ? Number(val).toLocaleString('vi-VN') : '';
    });
    // Enter => nhảy ô kế tiếp
    inp.addEventListener('keydown', e=>{
      if(e.key==='Enter'){
        e.preventDefault();
        const all=[...card.querySelectorAll('input.money')];
        const i = all.indexOf(inp);
        const next = all[i+1] || all[0];
        next.focus(); next.select();
      }
    });
  });

  // Lưu dòng
  saveBtn?.addEventListener('click', ()=> saveRow(card, saveBtn));

  // Xóa 1 dòng
  delBtn?.addEventListener('click', ()=> deleteRow(card));
}

// Mở sẵn card đầu tiên (gợi ý thao tác)
function openFirstCard(){
  const first = document.querySelector('.gcn-card[data-id]');
  if (first && !first.classList.contains('expanded')) {
    first.classList.add('expanded');
    const t = first.querySelector('.toggleBtn');
    if (t){ t.textContent = '–'; t.setAttribute('aria-expanded','true'); }
  }
}

function cardFees(card){
  const m = {phi_dvc:0,phi_td:0,phi_dkbd:0,phi_bosung:0,phi_gdbd:0,phi_xoa:0,phi_tdnd:0,phi_kt:0};
  card.querySelectorAll('input.money[data-col]').forEach(i=>{
    const k=i.getAttribute('data-col'); m[k]=parseMoney(i.value);
  });
  return m;
}
function recalcCard(card){
  const m=cardFees(card);
  const sum=Object.values(m).reduce((a,b)=>a+b,0);
  const td=card.querySelector('.sum'); if(td) td.innerHTML='<b>'+fmtMoney(sum)+'</b>';
  return sum;
}
function recalcTotals(){
  const totals = {phi_dvc:0,phi_td:0,phi_dkbd:0,phi_bosung:0,phi_gdbd:0,phi_xoa:0,phi_tdnd:0,phi_kt:0};
  let grand = 0;
  document.querySelectorAll('.gcn-card[data-id]').forEach(card=>{
    const m=cardFees(card);
    for(const k in totals) totals[k]+=m[k]||0;
    grand += Object.values(m).reduce((a,b)=>a+b,0);
  });
  for(const k in totals){
    const el=document.querySelector('[data-sum="'+k+'"]');
    if(el) el.textContent=fmtMoney(totals[k]);
  }
  const g2=document.getElementById('grandTotalAside'); if(g2) g2.innerHTML='<b>'+fmtMoney(grand)+'</b>';
  updateActionBar();
}

/* ===== Action bar state (KHÔNG ràng buộc “tổng phí > 0”) ===== */
function selectionCount(){
  return [...document.querySelectorAll('.gcn-card[data-id] .sel:checked')].length;
}
function hasRows(){
  return document.querySelector('.gcn-card[data-id]') !== null;
}
function updateActionBar(){
  const cnt = selectionCount();
  const badge = document.getElementById('selCount');
  if (badge) badge.textContent = String(cnt);

  const btnSave = document.getElementById('btnSaveSelected');
  const btnDel  = document.getElementById('btnDeleteSelected');
  if (btnSave) btnSave.disabled = (cnt === 0);
  if (btnDel)  btnDel.disabled  = (cnt === 0);

  const btnTra = document.getElementById('btnTraNgay');
  if (btnTra) btnTra.disabled = !hasRows(); // chỉ cần có ít nhất 1 GCN là cho phép
}

/* ===== Lưu / Xóa ===== */
async function saveRow(card, btn){
  const id=card.dataset.id;
  const m=cardFees(card);
  const order=['phi_dvc','phi_td','phi_dkbd','phi_bosung','phi_gdbd','phi_xoa','phi_tdnd','phi_kt'];
  const fd=new FormData();
  fd.append('csrf_token',CSRF);
  fd.append('action','update_gcn');
  fd.append('id',id);
  order.forEach((k,i)=>fd.append('f'+i, m[k]||0));
  btn.disabled=true;
  try{
    const res=await fetch('api/tra_ket_qua.php',{method:'POST',body:fd});
    const j=await res.json().catch(()=>({ok:false,message:'Lỗi JSON'}));
    if(j.ok){ Swal.fire('✅', j.message||'Đã lưu dòng', 'success'); }
    else { Swal.fire('❌', j.message||'Không thể lưu', 'error'); }
  }catch{ Swal.fire('❌','Không thể kết nối máy chủ','error'); }
  finally{ btn.disabled=false; }
}

async function deleteRow(card){
  const id=card.dataset.id;
  const r=await Swal.fire({icon:'warning',title:'Xóa GCN?',text:'Hành động này không thể hoàn tác.',showCancelButton:true,confirmButtonText:'Xóa',cancelButtonText:'Huỷ'});
  if(!r.isConfirmed) return;
  const fd=new FormData();
  fd.append('csrf_token',CSRF);
  fd.append('action','delete_gcn');
  fd.append('id',id);
  try{
    const res=await fetch('api/tra_ket_qua.php',{method:'POST',body:fd});
    const j=await res.json().catch(()=>({ok:false,message:'Lỗi JSON'}));
    if(j.ok){
      card.remove(); recalcTotals();
      Swal.fire('🗑','Đã xóa GCN','success');
    } else {
      Swal.fire('❌', j.message||'Không thể xóa', 'error');
    }
  }catch{ Swal.fire('❌','Không thể kết nối máy chủ','error'); }
}

/* ===== Bulk actions (chặn spam) ===== */
let savingBulk = false, deletingBulk = false;

async function saveSelected(){
  if (savingBulk) return;
  const order=['phi_dvc','phi_td','phi_dkbd','phi_bosung','phi_gdbd','phi_xoa','phi_tdnd','phi_kt'];
  const items=[];
  document.querySelectorAll('.gcn-card[data-id]').forEach(card=>{
    if(card.querySelector('.sel')?.checked){
      const m=cardFees(card);
      items.push({id: card.dataset.id, fees: order.map(k=>m[k]||0)});
    }
  });
  if(items.length===0){ Swal.fire('ℹ️','Chưa chọn GCN nào.','info'); return; }
  const fd=new FormData();
  fd.append('csrf_token',CSRF);
  fd.append('action','update_gcn_bulk');
  fd.append('items', JSON.stringify(items));
  savingBulk = true;
  try{
    const res=await fetch('api/tra_ket_qua.php',{method:'POST',body:fd});
    const j=await res.json().catch(()=>({ok:false,message:'Lỗi JSON'}));
    if(j.ok){ Swal.fire('✅', j.message||'Đã lưu các mục đã chọn', 'success'); }
    else { Swal.fire('❌', j.message||'Không thể lưu', 'error'); }
  }catch{ Swal.fire('❌','Không thể kết nối máy chủ','error'); }
  finally{ savingBulk = false; }
}
async function deleteSelected(){
  if (deletingBulk) return;
  const ids=[...document.querySelectorAll('.gcn-card[data-id] .sel:checked')].map(chk=>chk.closest('.gcn-card').dataset.id);
  if(ids.length===0){ Swal.fire('ℹ️','Chưa chọn GCN nào để xóa.','info'); return; }
  const r=await Swal.fire({icon:'warning',title:'Xóa các GCN đã chọn?',text:`Số lượng: ${ids.length}`,showCancelButton:true,confirmButtonText:'Xóa',cancelButtonText:'Hủy'});
  if(!r.isConfirmed) return;
  const fd=new FormData();
  fd.append('csrf_token',CSRF);
  fd.append('action','delete_gcn_bulk');
  fd.append('ids', JSON.stringify(ids));
  deletingBulk = true;
  try{
    const res=await fetch('api/tra_ket_qua.php',{method:'POST',body:fd});
    const j=await res.json().catch(()=>({ok:false,message:'Lỗi JSON'}));
    if(j.ok){
      document.querySelectorAll('.gcn-card[data-id]').forEach(card=>{ if(ids.includes(card.dataset.id)) card.remove(); });
      recalcTotals();
      Swal.fire('🗑','Đã xóa các GCN đã chọn','success');
    }else{
      if((j.message||'').includes('unknown action')){
        for(const id of ids){
          const fd1=new FormData(); fd1.append('csrf_token',CSRF); fd1.append('action','delete_gcn'); fd1.append('id',id);
          await fetch('api/tra_ket_qua.php',{method:'POST',body:fd1}).catch(()=>{});
        }
        document.querySelectorAll('.gcn-card[data-id]').forEach(card=>{ if(ids.includes(card.dataset.id)) card.remove(); });
        recalcTotals();
        Swal.fire('🗑','Đã cố gắng xóa từng GCN','success');
      } else {
        Swal.fire('❌', j.message||'Không thể xóa', 'error');
      }
    }
  }catch{ Swal.fire('❌','Không thể kết nối máy chủ','error'); }
  finally{ deletingBulk = false; }
}

/* ===== Add new (vertical) ===== */
function addNewCard(){
  if(!VP_ID || VP_ID==='0'){ Swal.fire('⚠️','Chưa có bản ghi Văn phòng phù hợp để gắn GCN.','warning'); return; }
  const div=document.createElement('div');
  div.className='gcn-card expanded';
  const feeKeys=['phi_dvc','phi_td','phi_dkbd','phi_bosung','phi_gdbd','phi_xoa','phi_tdnd','phi_kt'];
  const feeLabels={'phi_dvc':'Phí DVC','phi_td':'Thẩm định','phi_dkbd':'Đăng ký biến động','phi_bosung':'Bổ sung GCN','phi_gdbd':'Giao dịch bảo đảm','phi_xoa':'Xóa GDBĐ','phi_tdnd':'TĐND','phi_kt':'Khai thác'};
  div.innerHTML=`
    <div class="head">
      <div class="head-left">
        <button class="btn icon toggleBtn" aria-expanded="true">–</button>
        <label class="chk"><input type="checkbox" class="sel" checked> Chọn</label>
        <div class="meta">
          <div class="kv">Số GCN: <input type="text" name="so_gcn" placeholder="Nhập số GCN" style="width:160px"></div>
          <div class="kv muted">Chủ sở hữu: <input type="text" name="csh" placeholder="Nhập chủ sở hữu" style="width:200px"></div>
          <div class="kv muted">Địa chỉ: <input type="text" name="addr" placeholder="Địa chỉ thửa đất" style="width:260px"></div>
        </div>
      </div>
      <div class="head-right">
        <button class="btn small saveBtn">💾 Lưu dòng</button>
        <button class="btn small" data-del style="display:none">🗑 Xóa</button>
      </div>
    </div>
    <div class="body">
      <table class="vtable">
        ${feeKeys.map(k=>`
          <tr>
            <td class="label">${feeLabels[k]}</td>
            <td class="input"><input class="money" data-col="${k}" value=""></td>
          </tr>
        `).join('')}
        <tr class="row-total"><td class="label"><b>Tổng GCN này</b></td><td class="input sum"><b>0</b></td></tr>
      </table>
    </div>
  `;
  document.getElementById('gcnList').prepend(div);
  wireCard(div);
  recalcCard(div); recalcTotals();
  updateActionBar();

  div.querySelector('.saveBtn')?.addEventListener('click', async()=>{
    const so_gcn=div.querySelector('input[name="so_gcn"]')?.value.trim()||'';
    const chu_so_huu=div.querySelector('input[name="csh"]')?.value.trim()||'';
    const dia_chi_thua=div.querySelector('input[name="addr"]')?.value.trim()||'';
    if(!so_gcn){ Swal.fire('⚠️','Vui lòng nhập Số GCN.','warning'); return; }
    const m=cardFees(div);
    const order=['phi_dvc','phi_td','phi_dkbd','phi_bosung','phi_gdbd','phi_xoa','phi_tdnd','phi_kt'];
    const fd=new FormData();
    fd.append('csrf_token',CSRF);
    fd.append('action','add_gcn');
    fd.append('ho_so_id', VP_ID);
    fd.append('so_gcn', so_gcn);
    fd.append('chu_so_huu', chu_so_huu);
    fd.append('dia_chi_thua', dia_chi_thua);
    order.forEach((k,i)=>fd.append('f'+i, m[k]||0));
    try{
      const res=await fetch('api/tra_ket_qua.php',{method:'POST',body:fd});
      const j=await res.json().catch(()=>({ok:false,message:'Lỗi JSON'}));
      if(j.ok){ await Swal.fire('✅','Đã thêm GCN','success'); location.reload(); }
      else { Swal.fire('❌', j.message || 'Không thể thêm GCN', 'error'); }
    }catch{ Swal.fire('❌','Không thể kết nối máy chủ','error'); }
  });
}

/* ===== Bootstrapping ===== */
document.querySelectorAll('.gcn-card').forEach(wireCard);
openFirstCard();
updateActionBar();

document.getElementById('btnAddGcn')?.addEventListener('click', addNewCard);
document.getElementById('btnAddGcnEmpty')?.addEventListener('click', addNewCard);
document.getElementById('btnSaveSelected')?.addEventListener('click', saveSelected);
document.getElementById('btnDeleteSelected')?.addEventListener('click', deleteSelected);

/* ===== Cancel / Trả ngay ===== */
document.getElementById('btnCancel')?.addEventListener('click', async()=>{
  const r=await Swal.fire({icon:'question',title:'Hủy thao tác?',text:'Các thay đổi phí chưa lưu sẽ mất.',
    showCancelButton:true,confirmButtonText:'Hủy bỏ ngay',cancelButtonText:'Tiếp tục chỉnh',reverseButtons:true});
  if(!r.isConfirmed) return;
  location.href='trakq.php?q='+encodeURIComponent(MA)+'&_ts='+Date.now();
});
document.getElementById('btnTraNgay')?.addEventListener('click', doTraNgay);

async function doTraNgay(){
  const btn=document.getElementById('btnTraNgay');
  if(DA_TRA_TRUOC){
    const r=await Swal.fire({icon:'warning',title:'Hồ sơ đã từng trả',
      html:`Đã trả gần nhất vào <b>${LAST_TRA}</b>.<br>Tiếp tục thực hiện?`,
      showCancelButton:true,confirmButtonText:'Tiếp tục',cancelButtonText:'Hủy'});
    if(!r.isConfirmed) return;
  }
  btn.disabled=true;
  try{
    const fd=new FormData();
    fd.append('csrf_token',CSRF);
    fd.append('action','tra_hoso');   // server tự hiểu 'tralai' qua $mode nếu cần
    fd.append('ma',MA);
    const res=await fetch('api/tra_ket_qua.php',{method:'POST',body:fd});
    const j=await res.json().catch(()=>({ok:false,message:'Lỗi JSON'}));
    if(j.ok){
      await Swal.fire({icon:'success',title:'Đã thực hiện',timer:1100,showConfirmButton:false});
      location.href='trakq.php?ok=1&q='+encodeURIComponent(MA)+'&_ts='+Date.now();
    } else { Swal.fire('Lỗi', j.message||'Không thể thực hiện', 'error'); }
  }catch{ Swal.fire('❌','Không thể kết nối máy chủ','error'); }
  finally{ btn.disabled=false; }
}

/* ===== Hotkeys ===== */
document.addEventListener('keydown', (e)=>{
  const tag=(e.target&&e.target.tagName)||'';
  const editing = tag==='INPUT' || tag==='TEXTAREA';
  if ((e.ctrlKey||e.metaKey) && e.key.toLowerCase()==='s'){ e.preventDefault(); document.getElementById('btnSaveSelected')?.click(); }
  if (!editing && (e.ctrlKey||e.metaKey) && e.key==='Enter'){ e.preventDefault(); document.getElementById('btnTraNgay')?.click(); }
  if (!editing && e.key==='Escape'){ e.preventDefault(); document.getElementById('btnCancel')?.click(); }
});
</script>
</body>
</html>
