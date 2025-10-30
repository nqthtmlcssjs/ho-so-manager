<?php
// export_excel.php — xuất Excel theo y nguyên bộ lọc Dashboard
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_perm('dashboard','view');

$vendor = __DIR__ . '/vendor/autoload.php';
if (!file_exists($vendor)) {
  http_response_code(500);
  exit('Thiếu PhpSpreadsheet. Chạy: composer require phpoffice/phpspreadsheet');
}
require_once $vendor;

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

$pdo = db();

/* ====== LẤY BỘ LỌC TỪ GET (giống dashboard) ====== */
$where  = [];
$params = [];

$ma_ho_so     = trim((string)($_GET['ma_ho_so']     ?? ''));
$don_vi_xu_ly = trim((string)($_GET['don_vi_xu_ly'] ?? ''));
$hinh_thuc    = trim((string)($_GET['hinh_thuc']    ?? ''));
$from_date    = trim((string)($_GET['from_date']    ?? ''));
$to_date      = trim((string)($_GET['to_date']      ?? ''));
$q_note       = trim((string)($_GET['q_note']       ?? ''));
$has_note     = (int)($_GET['has_note'] ?? 0);

$joinNotes = "
LEFT JOIN (
  SELECT ho_so_id,
         COUNT(*) AS so_ghi_chu,
         MAX(ngay_tao) AS last_note_at,
         GROUP_CONCAT(ghi_chu SEPARATOR ' || ') AS all_notes
  FROM ghi_chu_ho_so
  GROUP BY ho_so_id
) gn ON gn.ho_so_id = h.id
";

if ($ma_ho_so !== '') { $where[]="h.ma_ho_so LIKE ?"; $params[]="%{$ma_ho_so}%"; }
if ($don_vi_xu_ly !== '') { $where[]="h.don_vi_xu_ly LIKE ?"; $params[]="%{$don_vi_xu_ly}%"; }
if ($hinh_thuc !== '') { $where[]="h.hinh_thuc = ?"; $params[]=$hinh_thuc; }
if ($from_date !== '' && $to_date !== '') { $where[]="DATE(h.ngay_nhan) BETWEEN ? AND ?"; $params[]=$from_date; $params[]=$to_date; }
elseif ($from_date !== '') { $where[]="DATE(h.ngay_nhan) >= ?"; $params[]=$from_date; }
elseif ($to_date !== '') { $where[]="DATE(h.ngay_nhan) <= ?"; $params[]=$to_date; }

if ($has_note === 1) { $where[] = "gn.so_ghi_chu > 0"; }
if ($q_note !== '') { $where[] = "gn.all_notes LIKE ?"; $params[]="%{$q_note}%"; }

$whereSql = $where ? (" WHERE " . implode(" AND ", $where)) : "";

/* ====== TRUY VẤN ====== */
$sql = "
  SELECT h.*, COALESCE(gn.so_ghi_chu,0) AS so_ghi_chu, gn.last_note_at
  FROM ho_so_tiep_nhan h
  $joinNotes
  $whereSql
  ORDER BY h.id DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

/* ====== EXCEL ====== */
$spreadsheet = new Spreadsheet();
$sheet = $spreadsheet->getActiveSheet();

$sheet->setCellValue('A1', 'ID');
$sheet->setCellValue('B1', 'Mã hồ sơ');
$sheet->setCellValue('C1', 'Tên thủ tục');
$sheet->setCellValue('D1', 'Họ tên');
$sheet->setCellValue('E1', 'Địa chỉ');
$sheet->setCellValue('F1', 'Đơn vị xử lý');
$sheet->setCellValue('G1', 'Hình thức');
$sheet->setCellValue('H1', 'Ngày nhận');
$sheet->setCellValue('I1', 'Ngày hoàn thành');
$sheet->setCellValue('J1', 'Số ghi chú');
$sheet->setCellValue('K1', 'Ghi chú gần nhất');

$r = 2;
foreach ($rows as $row) {
  $sheet->setCellValue("A{$r}", (int)$row['id']);
  $sheet->setCellValue("B{$r}", (string)$row['ma_ho_so']);
  $sheet->setCellValue("C{$r}", (string)$row['ten_thu_tuc']);
  $sheet->setCellValue("D{$r}", (string)$row['ho_ten']);
  $sheet->setCellValue("E{$r}", (string)$row['dia_chi']);
  $sheet->setCellValue("F{$r}", (string)$row['don_vi_xu_ly']);
  $sheet->setCellValue("G{$r}", (string)$row['hinh_thuc']);
  $sheet->setCellValue("H{$r}", !empty($row['ngay_nhan']) ? date('Y-m-d', strtotime((string)$row['ngay_nhan'])) : '');
  $sheet->setCellValue("I{$r}", !empty($row['ngay_hoan_thanh']) ? date('Y-m-d', strtotime((string)$row['ngay_hoan_thanh'])) : '');
  $sheet->setCellValue("J{$r}", (int)$row['so_ghi_chu']);
  $sheet->setCellValue("K{$r}", !empty($row['last_note_at']) ? date('Y-m-d H:i', strtotime((string)$row['last_note_at'])) : '');
  $r++;
}

$filename = 'ho_so_tiep_nhan_' . date('Ymd_His') . '.xlsx';
header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: max-age=0');

$writer = new Xlsx($spreadsheet);
$writer->save('php://output');
audit('export_ho_so_filtered', ['count'=>count($rows)]);
exit;
