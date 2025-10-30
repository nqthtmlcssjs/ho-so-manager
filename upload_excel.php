<?php
// upload_excel.php — Import Excel vào ho_so_tiep_nhan (tối ưu check trùng: 1 query IN, UI hiện đại)
// Đọc từ hàng 4, cột B→I; nếu có trùng (trong file hoặc CSDL) → rollback + show danh sách trùng để sửa rồi up lại
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_role('admin');

/* ===== PhpSpreadsheet ===== */
$vendor = __DIR__ . '/vendor/autoload.php';
if (!file_exists($vendor)) {
  http_response_code(500);
  exit('Thiếu PhpSpreadsheet. Chạy: composer require phpoffice/phpspreadsheet');
}
require_once $vendor;

use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Shared\Date as XlsDate;

/* ===== Helper: đổi ô Excel -> 'Y-m-d' an toàn ===== */
function xls_to_ymd($val): string {
  if ($val === null) return '';
  // Trường hợp dữ liệu numeric (serial) — PhpSpreadsheet toArray vẫn giữ số seri
  if (is_numeric($val)) {
    $ts = XlsDate::excelToTimestamp((float)$val);
    return date('Y-m-d', $ts);
  }
  $s = trim((string)$val);
  if ($s === '') return '';
  // 1) dd/mm/YYYY
  if (preg_match('~^(\d{1,2})/(\d{1,2})/(\d{4})$~', $s, $m)) {
    [, $d, $mth, $y] = $m;
    if (checkdate((int)$mth,(int)$d,(int)$y)) return sprintf('%04d-%02d-%02d',(int)$y,(int)$mth,(int)$d);
  }
  // 2) YYYY-mm-dd
  if (preg_match('~^\d{4}-\d{2}-\d{2}$~', $s)) return $s;
  // 3) fallback strtotime
  $t = strtotime($s);
  return $t ? date('Y-m-d', $t) : '';
}

/* ===== State ===== */
$err = '';
$dupList = []; // danh sách mã trùng để render UI

/* ===== Handle POST ===== */
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
  csrf_verify();

  if (!isset($_FILES['excel']) || ($_FILES['excel']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
    $err = 'Lỗi upload file (không có file hoặc upload thất bại).';
  } else {
    $file = $_FILES['excel'];

    // Giới hạn kích thước
    if (($file['size'] ?? 0) > 10 * 1024 * 1024) {
      $err = 'File quá lớn (tối đa 10MB).';
    } else {
      // Kiểm tra định dạng
      $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
      $okExt = ($ext === 'xlsx');
      $mimeOk = true;
      if (function_exists('finfo_open')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime  = $finfo->file($file['tmp_name']);
        $allow = [
          'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
          'application/octet-stream',
          'application/zip',
        ];
        $mimeOk = in_array($mime, $allow, true);
      }
      if (!$okExt || !$mimeOk) {
        $err = 'Sai định dạng. Chỉ chấp nhận file .xlsx';
      } else {
        try {
          // Đọc Excel
          $reader = new Xlsx();
          $reader->setReadDataOnly(true);
          $spreadsheet = $reader->load($file['tmp_name']);
          $sheet = $spreadsheet->getActiveSheet();
          $rows  = $sheet->toArray(null, true, true, true);

          if (!$rows || count($rows) < 4) {
            $err = 'File không có dữ liệu (hoặc không đúng mẫu).';
          } else {
            // 1) Gom dữ liệu từ hàng 4 → mảng $data và đồng thời check trùng trong file
            $data = [];              // mảng bản ghi hợp lệ để chèn
            $codes = [];             // tất cả mã trong file (để check trùng với DB)
            $seenInFile = [];        // phát hiện trùng trong file
            $dupInFile = [];         // danh sách trùng nội bộ file (ghi chú dòng)

            foreach ($rows as $i => $row) {
              if ($i < 4) continue; // bỏ header (1..3)

              $ma_ho_so        = trim((string)($row['B'] ?? ''));
              $ten_thu_tuc     = trim((string)($row['C'] ?? ''));
              $ho_ten          = trim((string)($row['D'] ?? ''));
              $dia_chi         = trim((string)($row['E'] ?? ''));
              $don_vi_xu_ly    = trim((string)($row['F'] ?? ''));
              $hinh_thuc       = trim((string)($row['G'] ?? ''));
              $ngay_nhan       = xls_to_ymd($row['H'] ?? '');
              $ngay_hoan_thanh = xls_to_ymd($row['I'] ?? '');

              // bỏ dòng trống hoàn toàn
              if ($ma_ho_so === '' && $ten_thu_tuc === '' && $ho_ten === '') continue;

              // bắt buộc
              if ($ma_ho_so === '' || $ten_thu_tuc === '' || $ho_ten === '') {
                $err = "Thiếu dữ liệu bắt buộc tại dòng {$i} (cần Mã hồ sơ, Tên thủ tục, Họ tên).";
                break;
              }

              // trùng trong file
              if (isset($seenInFile[$ma_ho_so])) {
                $dupInFile[] = $ma_ho_so . " (trùng trong file: dòng {$seenInFile[$ma_ho_so]} & {$i})";
                continue;
              }
              $seenInFile[$ma_ho_so] = $i;

              // gom
              $data[] = [
                'ma_ho_so'        => $ma_ho_so,
                'ten_thu_tuc'     => $ten_thu_tuc,
                'ho_ten'          => $ho_ten,
                'dia_chi'         => $dia_chi,
                'don_vi_xu_ly'    => $don_vi_xu_ly,
                'hinh_thuc'       => $hinh_thuc,
                'ngay_nhan'       => $ngay_nhan ?: null,
                'ngay_hoan_thanh' => $ngay_hoan_thanh ?: null,
              ];
              $codes[] = $ma_ho_so;
            }

            if ($err) {
              // lỗi cấu trúc dữ liệu
            } elseif (!empty($dupInFile)) {
              // 2) Nếu đã trùng ngay trong file → show luôn, không query DB
              $dupList = array_values(array_unique($dupInFile));
              audit('upload_excel_duplicates_in_file', ['count'=>count($dupList),'list'=>$dupList]);
            } elseif (!empty($data)) {
              $pdo = db();

              // 3) Check trùng với DB DÙNG 1 QUERY IN (...), thay vì COUNT(*) từng mã
              //    (giảm N roundtrips, chạy nhanh hơn)
              $codesUnique = array_values(array_unique($codes));
              // cắt thành batch nếu quá dài (tránh IN quá nhiều phần tử)
              $existing = [];
              $batchSize = 800;
              for ($k = 0; $k < count($codesUnique); $k += $batchSize) {
                $chunk = array_slice($codesUnique, $k, $batchSize);
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $stmt = $pdo->prepare("SELECT ma_ho_so FROM ho_so_tiep_nhan WHERE ma_ho_so IN ($ph)");
                $stmt->execute($chunk);
                $existing = array_merge($existing, array_column($stmt->fetchAll(), 'ma_ho_so'));
              }

              if (!empty($existing)) {
                // có trùng trong DB → show
                // hiển thị đơn giản: chỉ list mã (nếu muốn, có thể kèm dòng đầu tiên tìm thấy trong file)
                $dupList = array_values(array_unique($existing));
                audit('upload_excel_duplicates_in_db', ['count'=>count($dupList),'list'=>$dupList]);
              } else {
                // 4) Không trùng → insert
                try {
                  $pdo->beginTransaction();
                  $ins = $pdo->prepare("
                    INSERT INTO ho_so_tiep_nhan
                      (ma_ho_so, ten_thu_tuc, ho_ten, dia_chi, don_vi_xu_ly, hinh_thuc, ngay_nhan, ngay_hoan_thanh)
                    VALUES
                      (?, ?, ?, ?, ?, ?, ?, ?)
                  ");
                  $inserted = 0;
                  foreach ($data as $r) {
                    $ins->execute([
                      $r['ma_ho_so'], $r['ten_thu_tuc'], $r['ho_ten'], $r['dia_chi'],
                      $r['don_vi_xu_ly'], $r['hinh_thuc'], $r['ngay_nhan'], $r['ngay_hoan_thanh']
                    ]);
                    $inserted++;
                  }
                  $pdo->commit();

                  audit('upload_excel_insert_ok', ['inserted'=>$inserted]);
                  flash_set('msg', "Đã nhập thành công {$inserted} hồ sơ mới.");
                  header('Location: ' . url_base('dashboard.php'));
                  exit;
                } catch (Throwable $e) {
                  if ($pdo->inTransaction()) $pdo->rollBack();
                  if (defined('DEBUG') && DEBUG) error_log($e->getMessage());
                  // Nếu DB có UNIQUE (ma_ho_so), lỗi 23000 có thể bật ra ở đây → gợi ý thêm unique index (phía dưới)
                  $err = 'Lỗi khi ghi dữ liệu. Kiểm tra ràng buộc và định dạng.';
                }
              }
            } else {
              $err = 'File không có bản ghi hợp lệ để nhập.';
            }
          }
        } catch (Throwable $e) {
          if (defined('DEBUG') && DEBUG) error_log($e->getMessage());
          $err = 'Lỗi xử lý file. Kiểm tra định dạng .xlsx và cấu trúc cột (B→I).';
        }
      }
    }
  }
}
?>
<!doctype html>
<html lang="vi">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Upload Excel hồ sơ tiếp nhận</title>
  <link rel="stylesheet" href="<?= url_base('assets/dashboard.css') ?>">
  <style>
    :root{
      --bg:#0b1020; --card:#0f172a; --card2:#0a1226;
      --text:#e5e7eb; --muted:#9ca3af; --brand:#6ee7ff; --brand2:#38bdf8; --danger:#ef4444;
      --ring: rgba(110,231,255,.35);
    }
    body{background:linear-gradient(135deg,#0b1020 0%,#0a1226 100%);}
    .panel-wrap{display:grid;grid-template-columns:360px 1fr;gap:18px;margin:18px}
    @media (max-width: 1024px){ .panel-wrap{grid-template-columns:1fr} }

    .glass{
      background: linear-gradient(180deg,rgba(255,255,255,.06),rgba(255,255,255,.03));
      border: 1px solid rgba(255,255,255,.08);
      box-shadow: 0 10px 35px rgba(0,0,0,.45), inset 0 1px 0 rgba(255,255,255,.06);
      backdrop-filter: blur(10px);
      border-radius: 16px;
    }
    .card{padding:16px}
    .title{display:flex;align-items:center;gap:10px;color:var(--text);font-weight:700}
    .title .dot{width:10px;height:10px;border-radius:50%;background:linear-gradient(135deg,var(--brand),var(--brand2));box-shadow:0 0 18px var(--ring);}

    .alert-modern{
      border-left: 4px solid var(--danger);
      color: var(--text);
      padding: 14px;
      position: relative;
    }
    .alert-modern .head{
      display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:10px
    }
    .alert-modern .head .left{
      display:flex;align-items:center;gap:10px
    }
    .badge{
      display:inline-flex;align-items:center;gap:6px;
      padding:4px 10px;border-radius:999px;font-size:12px;
      background:rgba(239,68,68,.12);color:#fecaca;border:1px solid rgba(239,68,68,.35)
    }
    .actions{display:flex;gap:8px;margin:6px 0}
    .btn{
      padding:8px 12px;border-radius:10px;border:1px solid rgba(255,255,255,.08);
      background: rgba(255,255,255,.05); color:var(--text); cursor:pointer;
      transition:.2s; font-weight:600;
    }
    .btn:hover{transform:translateY(-1px); border-color:var(--brand2); box-shadow:0 6px 20px rgba(56,189,248,.12)}
    .btn.primary{background:linear-gradient(135deg,var(--brand),var(--brand2)); color:#05121f; border:0}
    .btn.ghost{background:transparent}
    .btn.icon{display:inline-flex;align-items:center;gap:8px}

    .dup-list{max-height:260px;overflow:auto;margin:8px 0 0;padding-right:6px}
    .dup-item{
      display:flex;align-items:center;gap:10px;padding:8px 10px;margin:6px 0;
      border-radius:12px;background:rgba(255,255,255,.04);
      border:1px dashed rgba(255,255,255,.08); color:#f1f5f9; font-family:ui-monospace, Menlo, Consolas, monospace;
    }
    .dup-item .bullet{width:8px;height:8px;border-radius:50%;
      background:radial-gradient(circle at 30% 30%,#fca5a5 0,#ef4444 70%);}
    .muted{color:var(--muted)}
    .hint{font-size:12px;color:var(--muted);margin-top:8px}
    .shadow-ring{box-shadow: 0 0 0 6px var(--ring);}
    .note{white-space:pre-wrap;background:rgba(255,255,255,.04);border:1px dashed rgba(255,255,255,.08);padding:10px;border-radius:12px;color:var(--muted);margin-top:8px}
    input[type=file]{width:100%;padding:10px;border-radius:12px;border:1px solid rgba(255,255,255,.12);background:#0b1325;color:var(--text)}
  </style>
</head>
<body>
<?php include __DIR__ . '/navbar.php'; ?>

<div class="panel-wrap">
  <!-- Sidebar / Upload card -->
  <aside class="glass card">
    <div class="title"><span class="dot"></span><span>Upload Excel (.xlsx) – hồ sơ tiếp nhận</span></div>

    <div class="note">
A: STT (bỏ)
B: Mã hồ sơ
C: Tên thủ tục
D: Họ tên
E: Địa chỉ
F: Đơn vị xử lý
G: Hình thức nhận
H: Ngày tiếp nhận
I: Ngày hẹn trả
    </div>

    <form method="post" action="<?= url_base('upload_excel.php') ?>" enctype="multipart/form-data" class="filter-form" style="margin-top:14px">
      <?= csrf_field() ?>
      <input type="file" name="excel" accept=".xlsx" required>
      <div style="display:flex;gap:10px;margin-top:12px">
        <button class="btn primary" type="submit">Tải lên</button>
        <a class="btn" href="<?= url_base('dashboard.php') ?>">Về danh sách</a>
      </div>
    </form>
  </aside>

  <!-- Main / Alert card -->
  <section>
    <?php if (!empty($dupList)): ?>
      <div class="glass card alert-modern shadow-ring" id="dupAlert">
        <div class="head">
          <div class="left">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none">
              <path d="M12 9v5m0 3v.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z" stroke="#ef4444" stroke-width="1.5"/>
            </svg>
            <div>
              <div style="font-weight:700;font-size:15px">Phát hiện trùng mã hồ sơ</div>
              <div class="muted">Vui lòng sửa trong file Excel rồi upload lại.</div>
            </div>
          </div>
          <span class="badge">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none"><path d="M12 6v12M6 12h12" stroke="#fecaca" stroke-width="2"/></svg>
            <?= count($dupList) ?> mục
          </span>
        </div>

        <div class="actions">
          <button class="btn icon" id="btnToggle">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none"><path d="M6 9l6 6 6-6" stroke="currentColor" stroke-width="2"/></svg>
            Ẩn/Hiện danh sách
          </button>
          <button class="btn icon" id="btnCopy">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none"><path d="M9 9h10v10H9zM5 5h10v10H5z" stroke="currentColor" stroke-width="2"/></svg>
            Sao chép
          </button>
          <button class="btn primary icon" id="btnCsv">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none"><path d="M12 3v12m0 0l-4-4m4 4l4-4M4 19h16" stroke="#05121f" stroke-width="2"/></svg>
            Tải CSV
          </button>
        </div>

        <div class="dup-list" id="dupList">
          <?php foreach ($dupList as $code): ?>
            <div class="dup-item"><span class="bullet"></span><span><?= e($code) ?></span></div>
          <?php endforeach; ?>
        </div>
        <div class="hint">Mẹo: dùng Find & Replace trong Excel để chuẩn hoá định dạng mã trước khi nhập lại.</div>
      </div>
    <?php elseif ($err): ?>
      <div class="glass card alert-modern">
        <div class="title"><span class="dot"></span><span>Lỗi tải file</span></div>
        <div style="margin-top:8px;color:var(--text)"><?= e($err) ?></div>
      </div>
    <?php else: ?>
      <div class="glass card">
        <div class="title"><span class="dot"></span><span>Sẵn sàng nhập dữ liệu</span></div>
        <div class="muted" style="margin-top:8px">Chọn file Excel và bấm <b>Tải lên</b>. Dữ liệu hợp lệ sẽ được thêm mới vào hệ thống.</div>
      </div>
    <?php endif; ?>
  </section>
</div>

<script>
(function(){
  const listEl   = document.getElementById('dupList');
  const btnToggle= document.getElementById('btnToggle');
  const btnCopy  = document.getElementById('btnCopy');
  const btnCsv   = document.getElementById('btnCsv');

  if (!listEl) return;

  btnToggle?.addEventListener('click', ()=> {
    listEl.style.display = (listEl.style.display === 'none') ? '' : 'none';
  });

  btnCopy?.addEventListener('click', async ()=> {
    const items = [...listEl.querySelectorAll('.dup-item span:last-child')].map(el=>el.textContent.trim());
    try {
      await navigator.clipboard.writeText(items.join('\n'));
      btnCopy.textContent = 'Đã sao chép ✓';
      setTimeout(()=>btnCopy.textContent='Sao chép', 1200);
    } catch (e) { alert('Không thể sao chép tự động.'); }
  });

  btnCsv?.addEventListener('click', ()=> {
    const items = [...listEl.querySelectorAll('.dup-item span:last-child')].map(el=>el.textContent.trim());
    const csv = 'MaHoSo\n' + items.join('\n');
    const blob = new Blob([csv], {type:'text/csv;charset=utf-8;'});
    const url  = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url; a.download = 'ma_ho_so_trung.csv';
    document.body.appendChild(a); a.click(); a.remove();
    URL.revokeObjectURL(url);
  });
})();
</script>
</body>
</html>
