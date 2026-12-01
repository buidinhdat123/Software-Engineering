<?php
// =============================================
// XUẤT BẢNG ĐIỂM RA EXCEL / CSV
// Cách dùng:
//   export_grades.php?type=excel           -> xuất file Excel (.xlsx)
//   export_grades.php?type=csv             -> xuất file CSV
//   export_grades.php?class_id=3&type=excel -> chỉ xuất 1 lớp
//   export_grades.php?dec=comma&type=csv   -> dấu phẩy thập phân cho CSV
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');

$type = strtolower($_GET['type'] ?? 'excel'); // mặc định là excel nếu không truyền
if (!in_array($type, ['excel', 'csv'], true)) {
    $type = 'excel';
}

// Chặn công thức CSV khi mở bằng Excel/LibreOffice.
function cell_safe($v) {
    $v = (string)$v;
    return preg_match('/^\s*[=+\-@]/u', $v) ? "'" . $v : $v;
}

// Định dạng điểm: 8.50 -> 8.5 (hoặc 8,5 khi chọn dec=comma trên CSV)
function fmt_score($n, $comma) {
    $s = rtrim(rtrim(number_format((float)$n, 2, '.', ''), '0'), '.');
    return $comma ? str_replace('.', ',', $s) : $s;
}

const EXPORT_KHONG_GIAO = 'Không giao';

$comma        = ($_GET['dec'] ?? '') === 'comma';
$class_filter = (int)($_GET['class_id'] ?? 0);
if ($class_filter > 0) require_quyen_lop($class_filter);

// ---- Dữ liệu bài tập ----
$tat_ca_bai = $pdo->query("SELECT id, title, grading_mode FROM assignments WHERE " . loc_bai_tap_sql('created_by') . " ORDER BY deadline")->fetchAll();

// Bài nào được giao cho lớp nào
$giao = [];
foreach ($pdo->query("SELECT assignment_id, class_id FROM assignment_classes") as $row) {
    $giao[$row['assignment_id']][$row['class_id']] = true;
}

// ---- Danh sách học sinh ----
$sql = "SELECT u.id, u.username, u.fullname, u.class_id, c.name AS ten_lop
        FROM users u LEFT JOIN classes c ON c.id = u.class_id
        WHERE u.role='student' AND " . loc_lop_sql('u.class_id');
$params = [];
if ($class_filter > 0) {
    $sql .= " AND u.class_id = ?";
    $params[] = $class_filter;
}
$sql .= " ORDER BY c.name, u.fullname";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

// Điểm xuất thống nhất với reports.php: luôn là thang 10.
// Bài auto: điểm thô / tổng điểm testcase * 10; chấm tay ghi đè
// trên bài auto vẫn dùng thang điểm testcase.
// Bài manual: điểm chấm tay đã ở thang 10.
$scores = [];
$nop = [];
$stmt = $pdo->query(
    "SELECT s.assignment_id, s.student_id, a.grading_mode,
            mg.score AS diem_tay,
            (SELECT SUM(r.earned_points) FROM submission_results r
             WHERE r.submission_id = s.id) AS diem_tu_dong,
            (SELECT SUM(t.points) FROM testcases t
             WHERE t.assignment_id = s.assignment_id) AS diem_max
     FROM submissions s
     JOIN assignments a ON a.id = s.assignment_id
     LEFT JOIN manual_grades mg
       ON mg.assignment_id = s.assignment_id AND mg.student_id = s.student_id
     WHERE " . loc_bai_tap_sql('a.created_by')
);
foreach ($stmt as $row) {
    $aid = (int)$row['assignment_id'];
    $sid = (int)$row['student_id'];
    $nop[$aid][$sid] = true;
    $raw = $row['diem_tay'] ?? $row['diem_tu_dong'];
    if ($raw === null) {
        $scores[$aid][$sid] = null;
    } elseif ($row['grading_mode'] === 'auto') {
        $max = (float)$row['diem_max'];
        $scores[$aid][$sid] = $max > 0 ? round((float)$raw / $max * 10, 2) : null;
    } else {
        $scores[$aid][$sid] = round((float)$raw, 2);
    }
}

// ---- Các bài tập sẽ xuất cột ----
if ($class_filter > 0) {
    $assignments = array_values(array_filter($tat_ca_bai, function ($a) use ($giao, $nop, $students, $class_filter) {
        if (isset($giao[$a['id']][$class_filter])) return true;
        foreach ($students as $s) {
            if (!empty($nop[$a['id']][$s['id']])) return true;
        }
        return false;
    }));
} else {
    $assignments = $tat_ca_bai;
}

// ---- Tên file ----
$suffix = '';
if ($class_filter > 0) {
    $q = $pdo->prepare("SELECT name FROM classes WHERE id=?");
    $q->execute([$class_filter]);
    $ten = preg_replace('/[^A-Za-z0-9_-]/', '', (string)$q->fetchColumn());
    $suffix = '_' . ($ten !== '' ? $ten : 'lop' . $class_filter);
}

// Chuẩn bị dữ liệu chung: CSV và XLSX nhận đúng cùng một bảng điểm.
$grid = [];
$headers = ['STT', 'Lớp', 'Tên đăng nhập', 'Họ tên', 'Số bài đã nộp'];
foreach ($assignments as $a) $headers[] = (string)$a['title'];
$grid[] = $headers;

foreach ($students as $i => $student) {
    $sid = (int)$student['id'];
    $cid = (int)($student['class_id'] ?? 0);
    $numSubmitted = 0;
    $gradeCells = [];
    foreach ($assignments as $a) {
        $aid = (int)$a['id'];
        if (!empty($nop[$aid][$sid])) {
            $numSubmitted++;
            $score = $scores[$aid][$sid] ?? null;
            $gradeCells[] = $score !== null ? $score : 'Chưa chấm';
        } elseif (isset($giao[$aid][$cid])) {
            $gradeCells[] = '';
        } else {
            $gradeCells[] = EXPORT_KHONG_GIAO;
        }
    }
    $grid[] = array_merge([
        $i + 1,
        (string)($student['ten_lop'] ?? ''),
        (string)$student['username'],
        (string)$student['fullname'],
        $numSubmitted
    ], $gradeCells);
}

// Tên file chỉ gồm ký tự an toàn, không dùng dữ liệu người dùng trong header.
$baseName = 'bang_diem' . $suffix . '_' . date('Ymd_His');

/** A, B, ..., Z, AA... dùng cho địa chỉ ô trong định dạng XLSX. */
function excel_column(int $index): string {
    $name = '';
    do {
        $name = chr(65 + $index % 26) . $name;
        $index = intdiv($index, 26) - 1;
    } while ($index >= 0);
    return $name;
}

/** XML escape và lọc ký tự không hợp lệ trong tài liệu OOXML. */
function excel_xml($value): string {
    $text = (string)$value;
    $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $text);
    return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}

if ($type === 'excel') {
    // Tạo XLSX chuẩn, không dùng HTML đổi đuôi thành .xls.
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        exit('Máy chủ chưa bật PHP extension zip (ZipArchive). Hãy bật extension=zip trong php.ini của XAMPP rồi khởi động lại Apache.');
    }

    $tmp = tempnam(sys_get_temp_dir(), 'cbtd_export_');
    if ($tmp === false) {
        http_response_code(500);
        exit('Không thể tạo tệp Excel tạm thời.');
    }
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
        @unlink($tmp);
        http_response_code(500);
        exit('Không thể tạo tệp Excel.');
    }

    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
      . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
      . '<Default Extension="xml" ContentType="application/xml"/>'
      . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
      . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
      . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
      . '</Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
      . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
      . '</Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
      . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
      . '<sheets><sheet name="Bang diem" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
      . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
      . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
      . '</Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
      . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font>'
      . '<font><b/><color rgb="FFFFFFFF"/><sz val="11"/><name val="Calibri"/></font></fonts>'
      . '<fills count="2"><fill><patternFill patternType="none"/></fill>'
      . '<fill><patternFill patternType="solid"><fgColor rgb="FF1769AA"/><bgColor indexed="64"/></patternFill></fill></fills>'
      . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
      . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
      . '<cellXfs count="3">'
      . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
      . '<xf numFmtId="0" fontId="1" fillId="1" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
      . '<xf numFmtId="2" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1"/>'
      . '</cellXfs></styleSheet>');

    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
      . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
      . '<sheetFormatPr defaultRowHeight="17"/>'
      . '<cols><col min="1" max="1" width="8" customWidth="1"/>'
      . '<col min="2" max="3" width="19" customWidth="1"/>'
      . '<col min="4" max="4" width="30" customWidth="1"/>'
      . '<col min="5" max="5" width="18" customWidth="1"/>';
    if (count($headers) > 5) {
        $sheet .= '<col min="6" max="' . count($headers) . '" width="19" customWidth="1"/>';
    }
    $sheet .= '</cols><sheetData>';
    foreach ($grid as $rowIndex => $cells) {
        $rowNumber = $rowIndex + 1;
        $sheet .= '<row r="' . $rowNumber . '">';
        foreach ($cells as $columnIndex => $value) {
            if ($value === '' || $value === null) continue;
            $ref = excel_column($columnIndex) . $rowNumber;
            if ($rowIndex === 0) {
                $sheet .= '<c r="' . $ref . '" s="1" t="inlineStr"><is><t>' . excel_xml($value) . '</t></is></c>';
            } elseif (is_int($value) || is_float($value)) {
                $sheet .= '<c r="' . $ref . '" s="2"><v>' . (string)$value . '</v></c>';
            } else {
                // inlineStr luôn là văn bản, không thể bị thực thi thành công thức.
                $sheet .= '<c r="' . $ref . '" t="inlineStr"><is><t xml:space="preserve">' . excel_xml($value) . '</t></is></c>';
            }
        }
        $sheet .= '</row>';
    }
    $lastCol = excel_column(count($headers) - 1);
    $lastRow = max(1, count($grid));
    $sheet .= '</sheetData><autoFilter ref="A1:' . $lastCol . $lastRow . '"/></worksheet>';
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    if (!$zip->close()) {
        @unlink($tmp);
        http_response_code(500);
        exit('Không thể hoàn tất tệp Excel.');
    }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $baseName . '.xlsx"');
    header('Content-Length: ' . filesize($tmp));
    header('Cache-Control: no-store');
    readfile($tmp);
    @unlink($tmp);
    exit;
}

// CSV UTF-8 BOM để Excel trên Windows đọc tiếng Việt đúng.
while (ob_get_level()) ob_end_clean();
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $baseName . '.csv"');
header('Cache-Control: no-store');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
foreach ($grid as $rIndex => $row) {
    $cells = [];
    foreach ($row as $colIndex => $value) {
        if (is_float($value) || is_int($value)) {
            $cells[] = $rIndex > 0 && $colIndex >= 5
                ? fmt_score($value, $comma) : (string)$value;
        } else {
            $cells[] = cell_safe($value);
        }
    }
    fputcsv($out, $cells, ',', '"', '');
}
fclose($out);
exit;