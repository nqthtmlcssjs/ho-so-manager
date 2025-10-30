<?php
// vanphong_chitiet.php — Chi tiết VP dạng “thẻ dọc” (vertical), đồng bộ với trang trả kết quả.
// Giữ nguyên chức năng: thêm/sửa/xóa GCN (API cũ), lọc GCN đang trả lại, chọn hàng loạt & ↩️ Trả lại VP.
// ĐÃ SỬA lỗi “Sửa hồ sơ”: luôn gửi cả id và ho_so_id cho API update_hoso.

declare(strict_types=1);
require_once __DIR__ . '/inc/bootstrap.php';
require_login();

$pdo      = db();
$isAdmin  = (user_role() === 'admin');
$ho_so_id = (int)($_GET['id'] ?? 0);
if ($ho_so_id <= 0) { http_response_code(400); exit('ID không hợp lệ'); }

$show_returned = isset($_GET['show_returned']) && $_GET['show_returned'] === '1';

/* Hồ sơ */
$infoStmt = $pdo->prepare("
  SELECT v.id, v.ma_ho_so, v.ten_thu_tuc, v.ho_ten, v.dia_chi, v.ngay_nhan, v.ngay_hoan_thanh,
         h.ten_thu_tuc AS tn_ten_thu_tuc, h.ho_ten AS tn_ho_ten, h.dia_chi AS tn_dia_chi
  FROM vanphong_ho_so v
  LEFT JOIN ho_so_tiep_nhan h ON h.ma_ho_so LIKE CONCAT('%', v.ma_ho_so, '%')
  WHERE v.id = ? LIMIT 1
");
$infoStmt->execute([$ho_so_id]);
$info = $infoStmt->fetch(PDO::FETCH_ASSOC) ?: null;
if (!$info) { http_response_code(404); exit('Không tìm thấy hồ sơ'); }

/* GCN + trạng thái trả lại mở + “đã trả kết quả” (từ ho_so_ket_qua) */
$sqlGcn = "
  SELECT g.*,
         ls.last_send   AS ngay_ban_giao_hienthi,
         lr.last_return,
         CASE
           WHEN lr.last_return IS NOT NULL AND (ls.last_send IS NULL OR lr.last_return >= ls.last_send)
             THEN 1 ELSE 0
         END AS is_return_open,
         kq.ngay_tra AS ngay_tra_kq
  FROM vanphong_gcn g
  LEFT JOIN (
    SELECT gcn_id, MAX(ngay) AS last_send
    FROM vanphong_gcn_event
    WHERE type = 'vp_to_ub'
    GROUP BY gcn_id
  ) ls ON ls.gcn_id = g.id
  LEFT JOIN (
    SELECT gcn_id, MAX(ngay_tra_lai) AS last_return
    FROM vanphong_tra_lai_vp
    GROUP BY gcn_id
  ) lr ON lr.gcn_id = g.id
  LEFT JOIN ho_so_ket_qua kq ON kq.ho_so_id = g.ho_so_id
  WHERE g.ho_so_id = ?
";
if (!$show_returned){
  $sqlGcn .= " AND NOT (lr.last_return IS NOT NULL AND (ls.last_send IS NULL OR lr.last_return >= ls.last_send))";
}
$sqlGcn .= " ORDER BY g.id ASC";
$gcnStmt = $pdo->prepare($sqlGcn);
$gcnStmt->execute([$ho_so_id]);
$gcnList = $gcnStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

/* Lịch sử bàn giao (gom theo ngày) */
$bgStmt = $pdo->prepare("
  SELECT MIN(e.id) AS id, e.ngay AS ngay_ban_giao
  FROM vanphong_gcn_event e
  JOIN vanphong_gcn g ON g.id = e.gcn_id
  WHERE g.ho_so_id = ? AND e.type='vp_to_ub'
  GROUP BY e.ngay
  ORDER BY e.ngay DESC, id DESC
");
$bgStmt->execute([$ho_so_id]);
$bangiaoList = $bgStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

function e2($v){ return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); }
function money0($x){ return number_format((int)$x, 0, ',', '.'); }
?>
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<title>VP: <?= e2($info['ma_ho_so'] ?? '') ?></title>
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/@sweetalert2/theme-default/default.css">
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<link rel="stylesheet" href="<?= url_base('assets/dashboard.css') ?>">
<meta name="csrf-token" content="<?= e(csrf_token()) ?>">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">

<style>
:root{
  --primary:#2563eb; --primary-700:#1e40af; --primary-50:#eff6ff;
  --warning:#f59e0b; --danger:#dc2626;
  --ink:#0f172a; --muted:#64748b;
  --bg:#f6f8fb; --surface:#ffffff; --border:#e5e7eb;
  --radius:14px;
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
.btn.tiny{padding:5px 10px;font-size:12px;border-radius:8px}
.btn.alt{background:#f1f5f9}
.btn.warn{background:var(--warning);color:#111}
.btn.danger{background:var(--danger);color:#fff;border-color:var(--danger)}
.btn.ghost{background:#fff;color:#111;border:1px solid var(--border)}
.btn.icon{width:28px;height:28px;display:inline-flex;align-items:center;justify-content:center;padding:0;border-radius:8px}
.btn[disabled]{opacity:.6;cursor:not-allowed}
.app-actions .sep{width:10px;display:inline-block}
.badge{
  display:inline-flex;align-items:center;justify-content:center;
  min-width:18px;height:18px;padding:0 6px;margin-left:6px;border-radius:999px;border:1px solid var(--border);
  font-size:12px;background:#f8fafc;color:#0f172a;font-weight:700;
}

/* Shell & layout */
.shell{max-width:1400px;margin:12px auto;padding:0 16px}
.grid{display:grid;grid-template-columns:minmax(600px,1fr) 330px;gap:14px}
@media (max-width:1100px){.grid{grid-template-columns:1fr}}
.card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);box-shadow:0 4px 12px rgba(0,0,0,.05)}
.card .hd{padding:12px 14px;border-bottom:1px solid var(--border);display:flex;align-items:center;justify-content:space-between;gap:8px}
.card .bd{padding:12px 14px}

/* KPIs */
.kpis{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.kpi{display:flex;align-items:center;gap:6px;background:#f8fafc;border:1px dashed #dbe2ea;border-radius:999px;padding:6px 9px;font-size:12.5px;color:#334155}
.kpi b{color:#1e40af}
.inline-actions{display:flex;align-items:center;gap:8px}
.inline-actions .btn,
.inline-actions label.btn{margin:0}
.inline-actions input[type="checkbox"]{transform:translateY(1px)}
.inline-actions .hint{font-size:12px;color:#64748b}

/* GCN vertical list */
.gcn-list{display:flex;flex-direction:column;gap:10px}
.gcn-card{border:1px solid var(--border);border-radius:12px;background:#fff;overflow:hidden;transition:box-shadow .2s ease,border-color .2s ease}
.gcn-card:hover{border-color:#cbd5e1;box-shadow:0 6px 18px rgba(0,0,0,.05)}
.gcn-card.selected{ border-color:#94a3b8; box-shadow:0 6px 18px rgba(15,23,42,.08) }
.gcn-card .head{display:grid;grid-template-columns:1fr auto;gap:10px;padding:10px 12px;background:#f8fafc;border-bottom:1px solid var(--border);align-items:center}
.head-left{display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.meta{display:flex;gap:6px;flex-wrap:wrap}
.meta .kv{background:#fff;border:1px solid #e2e8f0;color:#0f172a;border-radius:10px;padding:5px 9px;font-weight:700;max-width:360px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
@media (max-width:1100px){.meta .kv{max-width:220px}}
.meta .kv.muted{background:#f1f5f9;color:#475569}

/* Status chips */
.meta .kv.status{border:0;font-weight:800}
.meta .kv.s-kq   {background:#e0f2fe; color:#075985;}  /* Đã có KQ */
.meta .kv.s-tra  {background:#dcfce7; color:#166534;}  /* Đã trả GCN */
.meta .kv.s-rl   {background:#fee2e2; color:#991b1b;}  /* Trả lại VP */

.head-right{display:flex;align-items:center;gap:8px}
.chk{display:inline-flex;align-items:center;gap:5px;color:#334155;font-size:13px}

.gcn-card .body{padding:8px 12px;display:none}
.gcn-card.expanded .body{display:block}

/* Fee table (compact) */
.vtable{width:100%;border-collapse:separate;border-spacing:0}
.vtable td{padding:5px 4px}
.vtable tr+tr td{border-top:1px dashed #e5e7eb}
.vtable td.label{width:180px;color:#334155;font-weight:600;padding-right:6px;text-align:left}
.vtable td.input{text-align:left;padding-left:0}

/* Money input */
input.money{
  width:160px;
  text-align:left;
  padding:5px 10px;
  border:1px solid var(--border);
  border-radius:8px;
  background:#fff;
  font-variant-numeric:tabular-nums;
}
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

/* Summary panel (sticky) */
@media (min-width:1100px){
  .grid > .card:last-child { position: sticky; top: 72px; }
}
.summary .row{display:flex;justify-content:space-between;align-items:center;padding:7px 0;border-bottom:1px dashed #dbe2ea}
.summary .row:last-child{border-bottom:none}
.summary .label{font-size:13px;color:#334155}
.summary .value{font-weight:800;color:#1e40af}
#grandTotalAside b{font-size:16px}

/* Chips */
.chips{display:flex;gap:8px;flex-wrap:wrap}
.chip{display:inline-flex;align-items:center;gap:6px;padding:6px 10px;border:1px dashed #cbd5e1;border-radius:999px;background:#f8fafc;font-size:12.5px;color:#334155}
.chip b{color:var(--primary-700)}
.muted{color:#64748b}

/* Modal tweaks */
.modal{display:none;position:fixed;inset:0;z-index:1000;align-items:center;justify-content:center;}
.modal.open{display:flex;}
.modal .overlay{position:absolute;inset:0;background:rgba(0,0,0,.35);}
.modal .panel{
  position:relative;z-index:10;background:#fff;
  border-radius:14px;box-shadow:0 10px 30px rgba(0,0,0,.25);
  padding:24px 26px;min-width:440px;max-width:520px;width:90%;
}
.modal h3{margin-top:0;margin-bottom:14px;font-size:18px;font-weight:800;color:#1e40af;}
.modal .grid-2{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-bottom:12px;}
.modal .field label{display:block;font-size:13px;margin-bottom:4px;color:#334155;}
.modal .field input{
  width:100%;padding:8px 10px;border:1px solid #cbd5e1;border-radius:8px;
  background:#f9fafb;font-size:14px;
}
.modal .actions{display:flex;justify-content:flex-end;gap:10px;margin-top:16px;}
.btn.ghost{background:#fff;border:1px solid var(--border);}
.btn.warn{background:var(--warning);border-color:var(--warning);color:#111;}

.sticky-actions{display:none!important}
</style>
</head>
<body>

<!-- App Bar -->
<div class="appbar">
  <div class="inner">
    <h1 class="app-title">🗂️ Chi tiết VP · <?= e2($info['ma_ho_so']) ?></h1>
    <div class="app-actions">
      <?php if($isAdmin): ?>
        <button class="btn small" id="btnAddGcn">➕ Thêm GCN</button>
      <?php endif; ?>

      <a class="btn small alt" id="btnToggleReturned"
         href="<?= url_base('vanphong_chitiet.php?id='.(int)$ho_so_id.'&show_returned=' . ($show_returned ? '0' : '1')) ?>">
        <?= $show_returned ? '👁️ Ẩn GCN đang trả lại' : '👁️ Hiện cả GCN đang trả lại' ?>
      </a>

      <?php if($isAdmin): ?>
        <button class="btn danger small" id="btnReturnVp">↩️ Trả lại VP
          <span class="badge" id="selCount">0</span>
        </button>
      <?php endif; ?>

      <a class="btn alt" href="<?= url_base('vanphong.php') ?>">⬅ Quay lại</a>
    </div>
  </div>
</div>

<div class="shell">
  <div class="grid">

    <!-- LEFT: danh sách GCN dạng dọc -->
    <div class="card">
      <div class="hd">
        <div class="kpis">
          <!-- MÃ HỒ SƠ + thao tác -->
          <div class="kpi kpi-mahs">Mã HS: <b><?= e2($info['ma_ho_so']) ?></b></div>
          <div class="inline-actions">
            <?php if($isAdmin): ?>
              <label class="btn tiny ghost" style="display:flex;align-items:center;gap:8px">
                <input type="checkbox" id="check-all-gcn"> Chọn tất cả
              </label>
              <button class="btn tiny ghost" type="button" onclick="openModal('hosoModal')">✏ Sửa hồ sơ</button>
            <?php else: ?>
              <span class="hint">Bạn không có quyền chỉnh sửa</span>
            <?php endif; ?>
          </div>

          <!-- KPI khác -->
          <div class="kpi">Thủ tục: <b><?= e2($info['tn_ten_thu_tuc'] ?? $info['ten_thu_tuc']) ?></b></div>
          <div class="kpi">Chủ: <b><?= e2($info['tn_ho_ten'] ?? $info['ho_ten']) ?></b></div>
          <div class="kpi" title="<?= e2($info['tn_dia_chi'] ?? $info['dia_chi']) ?>">📍 <?= e2($info['tn_dia_chi'] ?? $info['dia_chi']) ?></div>
          <div class="kpi">📥 Tiếp nhận: <b><?= !empty($info['ngay_nhan']) ? date('d/m/Y', strtotime((string)$info['ngay_nhan'])) : '-' ?></b></div>
          <div class="kpi">🗓️ Hẹn trả: <b><?= !empty($info['ngay_hoan_thanh']) ? date('d/m/Y', strtotime((string)$info['ngay_hoan_thanh'])) : '-' ?></b></div>
        </div>
      </div>

      <div class="bd">
        <!-- chips: lịch sử bàn giao -->
        <div class="chips" style="margin-bottom:10px">
          <?php if ($bangiaoList): foreach($bangiaoList as $bg): ?>
            <div class="chip">Bàn giao: <b><?= e2(date('d/m/Y', strtotime((string)$bg['ngay_ban_giao']))) ?></b></div>
          <?php endforeach; else: ?>
            <div class="muted">Chưa có bàn giao</div>
          <?php endif; ?>
          <a class="btn small alt" href="<?= url_base('vanphong_tralai.php?q='.rawurlencode((string)$info['ma_ho_so'])) ?>">↩️ Xem sổ trả lại</a>
        </div>

        <div class="gcn-list" id="gcnList">
          <?php
            $labels=[
              'phi_dich_vu_cong'=>'Phí DVC','phi_tham_dinh'=>'Thẩm định','phi_dang_ky_bien_dong'=>'Đăng ký biến động',
              'phi_bo_sung_gcn'=>'Bổ sung GCN','phi_dang_ky_giao_dich_bao_dam'=>'Giao dịch bảo đảm',
              'phi_xoa_dang_ky_gdbd'=>'Xóa GDBĐ','phi_dang_ky_tdnd'=>'TĐND','phi_khai_thac'=>'Khai thác'
            ];
          ?>
          <?php if ($gcnList): foreach ($gcnList as $g):
            $f=[
              'phi_dich_vu_cong'=>(int)($g['phi_dich_vu_cong']??0),
              'phi_tham_dinh'   =>(int)($g['phi_tham_dinh']??0),
              'phi_dang_ky_bien_dong'=>(int)($g['phi_dang_ky_bien_dong']??0),
              'phi_bo_sung_gcn' =>(int)($g['phi_bo_sung_gcn']??0),
              'phi_dang_ky_giao_dich_bao_dam'=>(int)($g['phi_dang_ky_giao_dich_bao_dam']??0),
              'phi_xoa_dang_ky_gdbd'=>(int)($g['phi_xoa_dang_ky_gdbd']??0),
              'phi_dang_ky_tdnd'=>(int)($g['phi_dang_ky_tdnd']??0),
              'phi_khai_thac'   =>(int)($g['phi_khai_thac']??0),
            ];
            $sumRow = array_sum($f);

            // === Trạng thái ===
            $hasKQ     = (trim((string)($g['so_gcn'] ?? '')) !== '') || ($sumRow > 0); // đã có dữ liệu/chi phí
            $daTraGCN  = !empty($g['ngay_tra_kq']);     // hồ sơ đã trả kết quả
            $traLaiVP  = !empty($g['is_return_open']);  // đang trả lại (mở)
          ?>
          <div class="gcn-card" data-id="<?= (int)$g['id'] ?>">
            <div class="head">
              <div class="head-left">
                <button class="btn icon toggleBtn" aria-label="Mở phí" aria-expanded="false" title="Mở phí">+</button>
                <?php if($isAdmin): ?>
                  <label class="chk"><input type="checkbox" class="sel"> Chọn</label>
                <?php endif; ?>
                <div class="meta">
                  <div class="kv">Số GCN: <b><?= e2($g['so_gcn']) ?></b></div>
                  <div class="kv muted">Chủ sở hữu: <?= e2($g['chu_so_huu'] ?? '') ?></div>
                  <div class="kv muted">Địa chỉ: <?= e2($g['dia_chi_thua'] ?? '') ?></div>
                  <div class="kv">Bàn giao gần nhất: <b><?= !empty($g['ngay_ban_giao_hienthi']) ? e2(date('d/m/Y', strtotime((string)$g['ngay_ban_giao_hienthi']))) : '-' ?></b></div>

                  <?php
// Hiển thị duy nhất 1 trạng thái theo ưu tiên: Trả lại VP > Đã trả GCN > Đã có KQ
if ($traLaiVP): ?>
  <div class="kv status s-rl" title="GCN đang trong trạng thái trả lại, chưa bàn giao lại UBND">Trả lại VP</div>
<?php elseif ($daTraGCN): ?>
  <div class="kv status s-tra" title="Hồ sơ đã được trả kết quả">Đã trả GCN</div>
<?php elseif ($hasKQ): ?>
  <div class="kv status s-kq" title="GCN đã có dữ liệu/chi phí trên VP">Đã có KQ</div>
<?php endif; ?>

                </div>
              </div>
              <div class="head-right">
                <?php
                  $statusTxt = $daTraGCN ? 'ĐÃ TRẢ' : ($traLaiVP ? 'TRẢ LẠI' : ($hasKQ ? 'CÓ KQ' : ''));
                  $statusClass = $daTraGCN ? 's-tra' : ($traLaiVP ? 's-rl' : ($hasKQ ? 's-kq' : ''));
                  if ($statusClass):
                ?>
                  <div class="kv status <?= $statusClass ?>" style="margin-right:8px"><?= e2($statusTxt) ?></div>
                <?php endif; ?>
                <?php if($isAdmin): ?>
                  <button class="btn small saveBtn" disabled>💾 Lưu dòng</button>
                  <button class="btn small danger" style="display:none" data-del>🗑 Xóa</button>
                <?php endif; ?>
              </div>
            </div>
            <div class="body">
              <table class="vtable">
                <tr>
                  <td class="label">Số GCN</td>
                  <td class="input"><input type="text" class="text" data-col="so_gcn" value="<?= e2($g['so_gcn']) ?>" <?= $isAdmin?'disabled':'' ?> style="width:200px;padding:6px 10px;border:1px solid var(--border);border-radius:8px"></td>
                </tr>
                <tr>
                  <td class="label">Chủ sở hữu</td>
                  <td class="input"><input type="text" class="text" data-col="chu_so_huu" value="<?= e2($g['chu_so_huu'] ?? '') ?>" <?= $isAdmin?'disabled':'' ?> style="width:260px;padding:6px 10px;border:1px solid var(--border);border-radius:8px"></td>
                </tr>
                <tr>
                  <td class="label">Địa chỉ thửa đất</td>
                  <td class="input"><input type="text" class="text" data-col="dia_chi_thua" value="<?= e2($g['dia_chi_thua'] ?? '') ?>" <?= $isAdmin?'disabled':'' ?> style="width:360px;padding:6px 10px;border:1px solid var(--border);border-radius:8px"></td>
                </tr>
                <tr>
                  <td class="label">Ngày bàn giao (đặt vào GCN)</td>
                  <td class="input"><input type="date" class="text" data-col="ngay_ban_giao" value="<?= !empty($g['ngay_ban_giao_hienthi']) ? e2(date('Y-m-d', strtotime((string)$g['ngay_ban_giao_hienthi']))) : '' ?>" <?= $isAdmin?'disabled':'' ?> style="padding:6px 10px;border:1px solid var(--border);border-radius:8px"></td>
                </tr>
                <?php foreach ($labels as $k=>$lab): ?>
                  <tr>
                    <td class="label"><?= e2($lab) ?></td>
                    <td class="input"><input class="money" data-col="<?= e2($k) ?>" value="<?= money0((int)($f[$k] ?? 0)) ?>" <?= $isAdmin?'disabled':'' ?>></td>
                  </tr>
                <?php endforeach; ?>
                <tr class="row-total">
                  <td class="label"><b>Tổng GCN này</b></td>
                  <td class="input sum"><b><?= money0($sumRow) ?></b></td>
                </tr>
              </table>
              <?php if($isAdmin): ?>
              <div class="sumbar">
                <div class="muted">Chọn để bật sửa & xóa</div>
                <div><i>Đang mở: </i><b><?= e2($g['so_gcn']) ?></b></div>
              </div>
              <?php endif; ?>
            </div>
          </div>
          <?php endforeach; else: ?>
            <div class="gcn-card">
              <div class="head">
                <div class="head-left">
                  <button class="btn icon" disabled>+</button>
                  <div class="meta"><div class="kv">Chưa có GCN</div></div>
                </div>
                <?php if ($isAdmin): ?>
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
        <?php
          $sum_all = [
            'phi_dich_vu_cong'=>0,'phi_tham_dinh'=>0,'phi_dang_ky_bien_dong'=>0,
            'phi_bo_sung_gcn'=>0,'phi_dang_ky_giao_dich_bao_dam'=>0,
            'phi_xoa_dang_ky_gdbd'=>0,'phi_dang_ky_tdnd'=>0,'phi_khai_thac'=>0
          ];
          foreach($gcnList as $g){
            foreach($sum_all as $k=>$_) $sum_all[$k]+=(int)($g[$k]??0);
          }
          $grand = array_sum($sum_all);
          $labels_summary = [
            'phi_dich_vu_cong'=>'Phí DVC','phi_tham_dinh'=>'Thẩm định','phi_dang_ky_bien_dong'=>'Đăng ký biến động',
            'phi_bo_sung_gcn'=>'Bổ sung GCN','phi_dang_ky_giao_dich_bao_dam'=>'Giao dịch bảo đảm',
            'phi_xoa_dang_ky_gdbd'=>'Xóa GDBĐ','phi_dang_ky_tdnd'=>'TĐND','phi_khai_thac'=>'Khai thác'
          ];
          foreach ($labels_summary as $k=>$lab): ?>
            <div class="row"><span class="label"><?= e2($lab) ?></span><span class="value" data-sum="<?= e2($k) ?>"><?= money0($sum_all[$k]) ?></span></div>
          <?php endforeach; ?>
        <div class="row" style="border-top:1px solid var(--border);margin-top:8px;padding-top:12px">
          <span class="label"><b>TỔNG CỘNG</b></span>
          <span class="value" id="grandTotalAside"><b><?= money0($grand) ?></b></span>
        </div>
      </div>
    </div>

  </div>
</div>

<!-- Modal: Sửa chi tiết hồ sơ (bản căn giữa, hiển thị mã đầy đủ) -->
<div class="modal" id="hosoModal">
  <div class="overlay" onclick="closeModal('hosoModal')"></div>
  <div class="panel">
    <h3>📝 Sửa chi tiết hồ sơ</h3>
    <form id="hosoForm" autocomplete="off">
      <input type="hidden" name="id" value="<?= (int)$ho_so_id ?>">
      <input type="hidden" name="ho_so_id" value="<?= (int)$ho_so_id ?>">

      <div class="grid-2">
        <div class="field">
          <label>Mã hồ sơ</label>
          <input type="text" name="ma_ho_so" readonly value="<?= e2($info['ma_ho_so']) ?>">
        </div>
        <div class="field">
          <label>Tên thủ tục</label>
          <input type="text" name="ten_thu_tuc" value="<?= e2($info['ten_thu_tuc']) ?>">
        </div>
      </div>

      <div class="grid-2">
        <div class="field">
          <label>Họ tên</label>
          <input type="text" name="ho_ten" value="<?= e2($info['ho_ten']) ?>">
        </div>
        <div class="field">
          <label>Địa chỉ</label>
          <input type="text" name="dia_chi" value="<?= e2($info['dia_chi']) ?>">
        </div>
      </div>

      <div class="grid-2">
        <div class="field">
          <label>Ngày tiếp nhận</label>
          <input type="date" name="ngay_nhan"
                 value="<?= !empty($info['ngay_nhan']) ? date('Y-m-d', strtotime((string)$info['ngay_nhan'])) : '' ?>">
        </div>
        <div class="field">
          <label>Ngày hẹn trả</label>
          <input type="date" name="ngay_hoan_thanh"
                 value="<?= !empty($info['ngay_hoan_thanh']) ? date('Y-m-d', strtotime((string)$info['ngay_hoan_thanh'])) : '' ?>">
        </div>
      </div>

      <div class="actions">
        <button type="button" class="btn ghost" onclick="closeModal('hosoModal')">✖ Hủy</button>
        <?php if($isAdmin): ?><button class="btn warn">💾 Lưu</button><?php endif; ?>
      </div>
    </form>
  </div>
</div>

<script>
const API = '<?= url_base('api/vanphong.php') ?>';
const RETURN_API = '<?= url_base('return_gcn_vp.php') ?>';
const HO_SO_ID = <?= (int)$ho_so_id ?>;
const CSRF = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
const IS_ADMIN = <?= $isAdmin ? 'true' : 'false' ?>;

/* Helpers */
function openModal(id){document.getElementById(id).classList.add('open')}
function closeModal(id){document.getElementById(id).classList.remove('open')}
function parseMoney(v){ v=(v||'').toString().replace(/\D/g,''); return v?parseInt(v,10):0; }
function fmtMoney(n){ return (n||0).toLocaleString('vi-VN'); }

/* Hồ sơ save — PATCH FIX: luôn gửi cả id & ho_so_id */
document.getElementById('hosoForm')?.addEventListener('submit', async (e)=>{
  e.preventDefault();
  const fd = new FormData(e.target);
  fd.set('id', String(HO_SO_ID));
  fd.set('ho_so_id', String(HO_SO_ID));
  fd.set('action','update_hoso');
  fd.set('csrf_token', CSRF);

  try{
    const res = await fetch(API,{method:'POST', body:fd});
    const j = await res.json();
    if(j?.ok){
      await Swal.fire('Thành công', j.message || 'Đã lưu', 'success');
      location.reload();
    }else{
      Swal.fire('Lỗi', j?.message || 'Không thể lưu hồ sơ', 'error');
    }
  }catch{
    Swal.fire('Lỗi', 'Không thể kết nối máy chủ', 'error');
  }
});

/* Action bar: chọn tất cả & trả lại VP */
const checkAll = document.getElementById('check-all-gcn');
const btnReturn = document.getElementById('btnReturnVp');
const selBadge = document.getElementById('selCount');

function selectionCount(){
  return [...document.querySelectorAll('.gcn-card[data-id] .sel:checked')].length;
}
function updateActionBar(){
  const n = selectionCount();
  if (selBadge) selBadge.textContent = String(n);
  if (btnReturn) btnReturn.disabled = false; // 0 mục -> hỏi trả TẤT CẢ (giữ hành vi cũ)
}

/* Gắn sự kiện cho từng card */
function wireCard(card){
  const toggleBtn = card.querySelector('.toggleBtn');
  const sel = card.querySelector('.sel');
  const inputsMoney = card.querySelectorAll('input.money');
  const inputsText  = card.querySelectorAll('input.text');
  const saveBtn = card.querySelector('.saveBtn');
  const delBtn  = card.querySelector('[data-del]');

  toggleBtn?.addEventListener('click', ()=>{
    const exp = card.classList.toggle('expanded');
    toggleBtn.textContent = exp ? '–' : '+';
    toggleBtn.title = exp ? 'Thu gọn phí' : 'Mở phí';
    toggleBtn.setAttribute('aria-expanded', exp ? 'true' : 'false');
  });

  sel?.addEventListener('change', ()=>{
    rowSelectToggle(card, sel.checked);
    updateActionBar();
  });

  function markDirty(dirty){
    if (saveBtn) saveBtn.disabled = !dirty;
    card.toggleAttribute('data-dirty', !!dirty);
  }

  function focusNextWithin(current){
    const all=[...card.querySelectorAll('input.money, input.text')];
    const i = all.indexOf(current);
    const nxt = all[i+1] || all[0];
    nxt?.focus(); nxt?.select?.();
  }

  inputsMoney.forEach(inp=>{
    inp.addEventListener('focus', e=>e.target.select());
    inp.addEventListener('input', e=>{
      const val=e.target.value.replace(/\D/g,'');
      e.target.value = val ? Number(val).toLocaleString('vi-VN') : '';
      recalcCard(card); recalcTotals(); markDirty(true);
    });
    inp.addEventListener('blur', e=>{
      const val=e.target.value.replace(/\D/g,'');
      e.target.value = val ? Number(val).toLocaleString('vi-VN') : '';
    });
    inp.addEventListener('keydown', e=>{
      if(e.key==='Enter'){ e.preventDefault(); focusNextWithin(e.target); }
    });
  });
  inputsText.forEach(inp=>{
    inp.addEventListener('input', ()=> markDirty(true));
    inp.addEventListener('keydown', e=>{
      if(e.key==='Enter'){ e.preventDefault(); focusNextWithin(e.target); }
    });
  });

  saveBtn?.addEventListener('click', ()=> saveRow(card, saveBtn));
  delBtn?.addEventListener('click', ()=> deleteRow(card));
}

function rowSelectToggle(card, on){
  card.classList.toggle('selected', on);
  card.querySelectorAll('input.money,input.text').forEach(i=> i.disabled = !on);
  const saveBtn = card.querySelector('.saveBtn'); if(saveBtn) saveBtn.disabled = !on;
  const delBtn  = card.querySelector('[data-del]'); if(delBtn) delBtn.style.display = on ? '' : 'none';
}

function cardFees(card){
  const m = {
    phi_dich_vu_cong:0,phi_tham_dinh:0,phi_dang_ky_bien_dong:0,
    phi_bo_sung_gcn:0,phi_dang_ky_giao_dich_bao_dam:0,
    phi_xoa_dang_ky_gdbd:0,phi_dang_ky_tdnd:0,phi_khai_thac:0
  };
  card.querySelectorAll('input.money[data-col]').forEach(i=>{
    const k=i.getAttribute('data-col'); m[k]=parseMoney(i.value);
  });
  return m;
}
function cardTexts(card){
  const t = {};
  card.querySelectorAll('input.text[data-col]').forEach(i=>{
    t[i.getAttribute('data-col')] = (i.value||'').trim();
  });
  return t;
}
function recalcCard(card){
  const m=cardFees(card);
  const sum=Object.values(m).reduce((a,b)=>a+b,0);
  const td=card.querySelector('.sum'); if(td) td.innerHTML='<b>'+fmtMoney(sum)+'</b>';
  return sum;
}
function recalcTotals(){
  const totals = {
    phi_dich_vu_cong:0,phi_tham_dinh:0,phi_dang_ky_bien_dong:0,
    phi_bo_sung_gcn:0,phi_dang_ky_giao_dich_bao_dam:0,
    phi_xoa_dang_ky_gdbd:0,phi_dang_ky_tdnd:0,phi_khai_thac:0
  };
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

/* Save / Delete (API cũ: save_gcn, delete_gcn) */
async function saveRow(card, btn){
  const id=card.dataset.id||'';
  const fee = cardFees(card);
  const text = cardTexts(card);

  const fd=new FormData();
  fd.append('csrf_token',CSRF);
  fd.append('action','save_gcn');
  fd.append('ho_so_id', HO_SO_ID);
  if(id) fd.append('gcn_id', id);
  Object.entries(text).forEach(([k,v])=> fd.append(k, v));
  Object.entries(fee).forEach(([k,v])=> fd.append(k, String(v)));

  btn.disabled=true;
  try{
    const res=await fetch(API,{method:'POST',body:fd});
    const j=await res.json().catch(()=>({ok:false,message:'Lỗi JSON'}));
    if(j.ok){
      await Swal.fire('✅', j.message||'Đã lưu GCN', 'success');
      location.reload();
    } else {
      Swal.fire('❌', j.message||'Không thể lưu', 'error');
    }
  }catch{ Swal.fire('❌','Không thể kết nối máy chủ','error'); }
  finally{ btn.disabled=false; }
}

async function deleteRow(card){
  const id=card.dataset.id;
  if(!id){ Swal.fire('⚠️','Không xác định GCN','warning'); return; }
  const r=await Swal.fire({icon:'warning',title:'Xóa GCN?',text:'Hành động này không thể hoàn tác.',showCancelButton:true,confirmButtonText:'Xóa',cancelButtonText:'Huỷ'});
  if(!r.isConfirmed) return;
  const fd=new FormData();
  fd.append('csrf_token',CSRF);
  fd.append('action','delete_gcn');
  fd.append('id',id);
  try{
    const res=await fetch(API,{method:'POST',body:fd});
    const j=await res.json().catch(()=>({ok:false,message:'Lỗi JSON'}));
    if(j.ok){
      card.remove(); recalcTotals(); updateActionBar();
      Swal.fire('🗑','Đã xóa GCN','success');
    } else {
      Swal.fire('❌', j.message||'Không thể xóa', 'error');
    }
  }catch{ Swal.fire('❌','Không thể kết nối máy chủ','error'); }
}

/* Thêm mới: card trống (inline), dùng save_gcn */
function addNewCard(){
  if(!IS_ADMIN){ return; }
  const list=document.getElementById('gcnList');
  const div=document.createElement('div');
  div.className='gcn-card expanded';
  const feeLabels={'phi_dich_vu_cong':'Phí DVC','phi_tham_dinh':'Thẩm định','phi_dang_ky_bien_dong':'Đăng ký biến động','phi_bo_sung_gcn':'Bổ sung GCN','phi_dang_ky_giao_dich_bao_dam':'Giao dịch bảo đảm','phi_xoa_dang_ky_gdbd':'Xóa GDBĐ','phi_dang_ky_tdnd':'TĐND','phi_khai_thac':'Khai thác'};
  div.innerHTML=`
    <div class="head">
      <div class="head-left">
        <button class="btn icon toggleBtn" aria-expanded="true" title="Thu gọn phí">–</button>
        <label class="chk"><input type="checkbox" class="sel" checked> Chọn</label>
        <div class="meta">
          <div class="kv">Số GCN: <b>(mới)</b></div>
          <div class="kv muted">Nhập thông tin bên dưới rồi Lưu</div>
          <div class="kv status s-kq">Đã có KQ</div>
        </div>
      </div>
      <div class="head-right">
        <div class="kv status s-kq" style="margin-right:8px">CÓ KQ</div>
        <button class="btn small saveBtn">💾 Lưu dòng</button>
        <button class="btn small danger" data-del style="display:none">🗑 Xóa</button>
      </div>
    </div>
    <div class="body">
      <table class="vtable">
        <tr>
          <td class="label">Số GCN</td>
          <td class="input"><input type="text" class="text" data-col="so_gcn" value="" style="width:200px;padding:6px 10px;border:1px solid var(--border);border-radius:8px"></td>
        </tr>
        <tr>
          <td class="label">Chủ sở hữu</td>
          <td class="input"><input type="text" class="text" data-col="chu_so_huu" value="" style="width:260px;padding:6px 10px;border:1px solid var(--border);border-radius:8px"></td>
        </tr>
        <tr>
          <td class="label">Địa chỉ thửa đất</td>
          <td class="input"><input type="text" class="text" data-col="dia_chi_thua" value="" style="width:360px;padding:6px 10px;border:1px solid var(--border);border-radius:8px"></td>
        </tr>
        <tr>
          <td class="label">Ngày bàn giao (đặt vào GCN)</td>
          <td class="input"><input type="date" class="text" data-col="ngay_ban_giao" value="" style="padding:6px 10px;border:1px solid var(--border);border-radius:8px"></td>
        </tr>
        ${Object.entries(feeLabels).map(([k,lab])=>`
          <tr>
            <td class="label">${lab}</td>
            <td class="input"><input class="money" data-col="${k}" value=""></td>
          </tr>
        `).join('')}
        <tr class="row-total"><td class="label"><b>Tổng GCN này</b></td><td class="input sum"><b>0</b></td></tr>
      </table>
      <div class="sumbar"><span></span><div><i>Đang tạo GCN mới</i></div></div>
    </div>
  `;
  list.prepend(div);
  wireCard(div);
  if (checkAll?.checked){
    const sel = div.querySelector('.sel');
    if (sel){ sel.checked = true; rowSelectToggle(div, true); }
  }
  recalcCard(div); recalcTotals(); updateActionBar();
}

/* Bulk: Trả lại VP (giữ API & hành vi) */
document.getElementById('btnReturnVp')?.addEventListener('click', async ()=>{
  const ids = [...document.querySelectorAll('.gcn-card[data-id] .sel:checked')].map(chk=>chk.closest('.gcn-card').dataset.id);
  const r = await Swal.fire({
    title: ids.length ? `Trả lại ${ids.length} GCN cho VP?` : 'Trả lại TẤT CẢ GCN cho VP?',
    html: `
      <div style="text-align:left">
        <label style="display:block;margin:6px 0 2px">Ngày trả lại</label>
        <input type="date" id="sw-ngay" class="swal2-input" style="width:100%;margin:0">
        <label style="display:block;margin:6px 0 2px">Lý do (tuỳ chọn)</label>
        <input type="text" id="sw-lydo" class="swal2-input" style="width:100%;margin:0" placeholder="Thiếu chữ ký, sai thông tin...">
        <small>Người thực hiện sẽ là tài khoản hiện tại.</small>
      </div>
    `,
    showCancelButton:true, confirmButtonText:'Ghi nhận',
    preConfirm: ()=>{
      const ngay  = document.getElementById('sw-ngay')?.value;
      const lydo  = document.getElementById('sw-lydo')?.value || '';
      if(!ngay){ Swal.showValidationMessage('Vui lòng chọn Ngày trả lại'); return false; }
      return {ngay, lydo};
    }
  });
  if(!r.isConfirmed || !r.value) return;

  const fd = new FormData();
  fd.append('csrf_token', CSRF);
  fd.append('ho_so_id', String(HO_SO_ID));
  fd.append('ngay_tra_lai', r.value.ngay);
  fd.append('ly_do', r.value.lydo || '');
  ids.forEach(id => fd.append('gcn_ids[]', id));

  const res = await fetch(RETURN_API, {method:'POST', body:fd}).catch(()=>null);
  const j = await (res?.json().catch(()=>null));
  if (j?.ok){
    const go = await Swal.fire({title:'Đã ghi nhận', html:j.message||'Trả lại VP thành công.', icon:'success', showCancelButton:true, confirmButtonText:'➡️ Xem DS trả lại', cancelButtonText:'Ở lại'});
    if (go.isConfirmed && j.redirect_url) location.href = j.redirect_url; else location.reload();
  } else {
    Swal.fire('Lỗi', j?.message || 'Không thể ghi nhận', 'error');
  }
});

/* Bootstrapping */
document.querySelectorAll('.gcn-card').forEach(wireCard);
document.getElementById('btnAddGcn')?.addEventListener('click', addNewCard);
document.getElementById('btnAddGcnEmpty')?.addEventListener('click', addNewCard);

document.querySelectorAll('.gcn-card .sel').forEach(c=>{
  c.addEventListener('change', ()=>{
    if(!c.checked && checkAll?.checked) checkAll.checked=false;
  });
});
checkAll?.addEventListener('change', ()=>{
  document.querySelectorAll('.gcn-card[data-id] .sel').forEach(c => c.checked = checkAll.checked);
  document.querySelectorAll('.gcn-card[data-id]').forEach(card=>{
    const sel = card.querySelector('.sel'); rowSelectToggle(card, !!sel?.checked);
  });
  updateActionBar();
});

recalcTotals(); updateActionBar();

/* Mở card đầu tiên cho thân thiện */
(function openFirst(){
  const first = document.querySelector('.gcn-card');
  if (first && !first.classList.contains('expanded')) {
    first.classList.add('expanded');
    const t = first.querySelector('.toggleBtn');
    if (t){ t.textContent = '–'; t.setAttribute('aria-expanded','true'); t.title='Thu gọn phí'; }
  }
})();
</script>
</body>
</html>
