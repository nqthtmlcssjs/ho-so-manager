<?php
// export_excel_vanphong.php — Xuất Excel danh sách VP theo bộ lọc hiện tại
declare(strict_types=1);

require_once __DIR__ . '/inc/bootstrap.php';
require_login();
require_perm('vanphong','export');

$pdo = db();

/* ====== Nhận bộ lọc (giống vanphong.php) ====== */
$q         = trim((string)($_GET['q'] ?? ''));
$so_gcn    = trim((string)($_GET['so_gcn'] ?? ''));
$from_date = trim((string)($_GET['from_date'] ?? ''));
$to_date   = trim((string)($_GET['to_date'] ?? ''));

/* Chuẩn hoá ngày */
$norm = function(?string $s): string {
  $s = trim((string)$s);
  if ($s === '') return '';
  $ts = strtotime($s);
  return $ts ? date('Y-m-d', $ts) : '';
};
$from_date = $norm($from_date);
$to_date   = $norm($to_date);
if ($from_date !== '' && $to_date !== '' && $from_date > $to_date) {
  [$from_date,$to_date] = [$to_date,$from_date];
}

/* ====== WHERE như trang list ====== */
$where  = [];
$params = [];

if ($q !== '') {
  $where[]  = "(h.ma_ho_so LIKE ? OR lv.ma_ho_so LIKE ?)";
  $kw = "%{$q}%";
  $params[] = $kw; $params[] = $kw;
}
if ($so_gcn !== '') {
  $where[]  = "EXISTS(SELECT 1 FROM vanphong_gcn gfind WHERE gfind.ho_so_id = v.id AND gfind.so_gcn LIKE ?)";
  $params[] = "%{$so_gcn}%";
}
if ($from_date !== '' && $to_date !== '') {
  $where[]  = "(bg.min_bg BETWEEN ? AND ?)";
  $params[] = $from_date; $params[] = $to_date;
} elseif ($from_date !== '') {
  $where[]  = "(bg.min_bg >= ?)";
  $params[] = $from_date;
} elseif ($to_date !== '') {
  $where[]  = "(bg.min_bg <= ?)";
  $params[] = $to_date;
}
$whereSql = $where ? ("WHERE " . implode(" AND ", $where)) : "";

/* ====== Lấy dữ liệu đầy đủ (không LIMIT) ====== */
$sql = "
  SELECT
    lv.ma_ho_so               AS ma_ho_so_ngan,
    lv.last_vp_id             AS last_vp_id,
    bg.min_bg                 AS ngay_ban_giao_dau_tien,
    h.id                      AS ho_so_id,
    h.ma_ho_so                AS ma_ho_so_day_du,
    h.ten_thu_tuc,
    h.ho_ten,
    h.dia_chi,
    COALESCE(g.so_gcn, 0)     AS so_gcn,
    COALESCE(g.tong_phi, 0)   AS tong_phi,
    COALESCE(gn.so_ghi_chu,0) AS so_ghi_chu,
    gn.last_note_at
  FROM (
    SELECT ma_ho_so, MAX(id) AS last_vp_id
    FROM vanphong_ho_so
    GROUP BY ma_ho_so
  ) lv
  LEFT JOIN vanphong_ho_so v ON v.id = lv.last_vp_id
  LEFT JOIN (
    SELECT ho_so_id, COUNT(*) AS so_gcn,
           COALESCE(SUM(
             phi_dich_vu_cong + phi_tham_dinh + phi_dang_ky_bien_dong
             + phi_bo_sung_gcn + phi_dang_ky_giao_dich_bao_dam + phi_xoa_dang_ky_gdbd
             + phi_dang_ky_tdnd + phi_khai_thac
           ),0) AS tong_phi
    FROM vanphong_gcn
    GROUP BY ho_so_id
  ) g ON g.ho_so_id = v.id
  LEFT JOIN (
    SELECT ho_so_id,
           COUNT(DISTINCT ngay_ban_giao) AS so_lan_bg,
           MIN(ngay_ban_giao)            AS min_bg
    FROM vanphong_bangiao
    GROUP BY ho_so_id
  ) bg ON bg.ho_so_id = v.id
  LEFT JOIN ho_so_tiep_nhan h ON h.ma_ho_so LIKE CONCAT('%', lv.ma_ho_so, '%')
  LEFT JOIN (
    SELECT ho_so_id, COUNT(*) AS so_ghi_chu, MAX(ngay_tao) AS last_note_at
    FROM ghi_chu_ho_so
    GROUP BY ho_so_id
  ) gn ON gn.ho_so_id = h.id
  $whereSql
  ORDER BY lv.last_vp_id DESC
";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

/* ====== Xuất XLSX nếu có PhpSpreadsheet, ngược lại CSV ====== */
$stamp  = date('Ymd_His');
$fnBase = 'vanphong_export_'.$stamp;

if (class_exists('\\PhpOffice\\PhpSpreadsheet\\Spreadsheet')) {
  $spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
  $sheet = $spreadsheet->getActiveSheet();
  $sheet->setTitle('Văn phòng');

  // Header
  $headers = [
    'A' => 'STT',
    'B' => 'Mã hồ sơ',
    'C' => 'Tên thủ tục',
    'D' => 'Họ và tên',
    'E' => 'Địa chỉ',
    'F' => 'Ngày bàn giao đầu tiên',
    'G' => 'Số GCN',
    'H' => 'Tổng phí (đ)',
    'I' => 'Số ghi chú',
    'J' => 'Cập nhật ghi chú'
  ];
  foreach ($headers as $col => $label) $sheet->setCellValue($col.'1', $label);

  // Data
  $r = 2; $i = 1;
  foreach ($rows as $row) {
    $sheet->setCellValue("A{$r}", $i++);
    $sheet->setCellValue("B{$r}", (string)($row['ma_ho_so_day_du'] ?: $row['ma_ho_so_ngan']));
    $sheet->setCellValue("C{$r}", (string)($row['ten_thu_tuc'] ?? ''));
    $sheet->setCellValue("D{$r}", (string)($row['ho_ten'] ?? ''));
    $sheet->setCellValue("E{$r}", (string)($row['dia_chi'] ?? ''));
    $sheet->setCellValue("F{$r}", !empty($row['ngay_ban_giao_dau_tien']) ? date('d/m/Y', strtotime((string)$row['ngay_ban_giao_dau_tien'])) : '');
    $sheet->setCellValue("G{$r}", (int)($row['so_gcn'] ?? 0));
    $sheet->setCellValueExplicit("H{$r}", (float)($row['tong_phi'] ?? 0), \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_NUMERIC);
    $sheet->setCellValue("I{$r}", (int)($row['so_ghi_chu'] ?? 0));
    $sheet->setCellValue("J{$r}", !empty($row['last_note_at']) ? date('d/m/Y H:i', strtotime((string)$row['last_note_at'])) : '');
    $r++;
  }

  $sheet->getStyle("H2:H{$r}")->getNumberFormat()->setFormatCode('#,##0');
  foreach (range('A','J') as $col) $sheet->getColumnDimension($col)->setAutoSize(true);
  $sheet->freezePane('A2');

  header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
  header('Content-Disposition: attachment; filename="'.$fnBase.'.xlsx"');
  header('Cache-Control: max-age=0');

  $writer = \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($spreadsheet, 'Xlsx');
  $writer->save('php://output');
  exit;
}

// CSV fallback
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="'.$fnBase.'.csv"');
header('Cache-Control: max-age=0');
echo "\xEF\xBB\xBF"; // BOM UTF-8

$fp = fopen('php://output', 'w');
fputcsv($fp, ['STT','Mã hồ sơ','Tên thủ tục','Họ và tên','Địa chỉ','Ngày bàn giao đầu tiên','Số GCN','Tổng phí (đ)','Số ghi chú','Cập nhật ghi chú']);
$i = 1;
foreach ($rows as $row) {
  fputcsv($fp, [
    $i++,
    (string)($row['ma_ho_so_day_du'] ?: $row['ma_ho_so_ngan']),
    (string)($row['ten_thu_tuc'] ?? ''),
    (string)($row['ho_ten'] ?? ''),
    (string)($row['dia_chi'] ?? ''),
    !empty($row['ngay_ban_giao_dau_tien']) ? date('d/m/Y', strtotime((string)$row['ngay_ban_giao_dau_tien'])) : '',
    (int)($row['so_gcn'] ?? 0),
    (float)($row['tong_phi'] ?? 0),
    (int)($row['so_ghi_chu'] ?? 0),
    !empty($row['last_note_at']) ? date('d/m/Y H:i', strtotime((string)$row['last_note_at'])) : '',
  ]);
}
fclose($fp);
exit;
