<?php
// =============================================
// QUẢN LÝ TEST CASE (giáo viên): thêm, sửa, xóa, tải file
// Không cần thay đổi CSDL
// - File test lưu ở uploads/testcases/. Trang này tự tạo uploads/.htaccess để
//   chặn truy cập trực tiếp từ trình duyệt (tránh lộ test ẩn); giáo viên xem
//   file qua nút tải trong trang này.
// - PHÂN QUYỀN: chỉ giáo viên tạo bài tập đó (hoặc quản trị viên) mới mở được trang này; người khác nhận
//   mã 403. Kiểm tra ngay đầu trang nên bao trùm cả tải file (GET) lẫn thêm / sửa / xóa test (POST).
//   Mọi thao tác trên test case đều lọc thêm theo assignment_id nên không đụng được test của bài khác.
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');

const TC_LABELS = [
    'sample'   => 'Sample Test',
    'normal'   => 'Normal Case',
    'corner'   => 'Corner Case',
    'boundary' => 'Boundary Case',
    'subtask1' => 'Subtask 1 (vét cạn)',
    'subtask2' => 'Subtask 2 (tối ưu vừa)',
    'subtask3' => 'Subtask 3 (tối ưu hoàn toàn)',
];
const TC_MAX_BYTES  = 1048576;   // mỗi file input/output tối đa 1MB
const TC_MAX_POINTS = 100;
const TC_ZIP_MAX_BYTES = 16777216;  // ZIP tải lên tối đa 16 MB (còn phụ thuộc php.ini)
const TC_ZIP_MAX_CASES = 100;       // tối đa 100 cặp trong một lần
const TC_ZIP_TOTAL_BYTES = 33554432; // tối đa 32 MB dữ liệu đã giải nén


$assignment_id = (int)($_GET['assignment_id'] ?? 0);
require_quyen_bai_tap($assignment_id);   // bài không tồn tại hoặc không phải của mình -> 403, dừng ngay
$stmt = $pdo->prepare("SELECT * FROM assignments WHERE id=?");
$stmt->execute([$assignment_id]);
$asg = $stmt->fetch();
if (!$asg) die('Bài tập không tồn tại!');

// Phương án A: admin ủy quyền được XEM test của mọi bài, nhưng chỉ được
// sửa bộ test khi TOÀN BỘ lớp được giao và học sinh đã nộp thuộc phạm vi phụ trách.
// Chặn cả sửa gián tiếp trọng số điểm, thay output và xóa test.
function duoc_sua_bo_test(PDO $pdo, int $aid): bool {
    $tk = giao_vien_hop_le();
    if (!$tk) return false;
    if (la_quan_tri_goc()) return true;
    if (!is_admin()) return giao_vien_duoc_xem_bai_tap($aid);

    $q = $pdo->prepare("SELECT COUNT(*) FROM assignment_classes ac
                        LEFT JOIN teacher_classes tc
                          ON tc.class_id=ac.class_id AND tc.teacher_id=?
                        WHERE ac.assignment_id=? AND tc.class_id IS NULL");
    $q->execute([(int)$tk['id'], $aid]);
    if ((int)$q->fetchColumn() > 0) return false;

    $q = $pdo->prepare("SELECT COUNT(*) FROM submissions s
                        JOIN users u ON u.id=s.student_id
                        LEFT JOIN teacher_classes tc
                          ON tc.class_id=u.class_id AND tc.teacher_id=?
                        WHERE s.assignment_id=? AND tc.class_id IS NULL");
    $q->execute([(int)$tk['id'], $aid]);
    if ((int)$q->fetchColumn() > 0) return false;

    // Bài chưa giao lớp nào: chỉ chủ bài hoặc admin gốc được thay đổi.
    $q = $pdo->prepare("SELECT COUNT(*) FROM assignment_classes WHERE assignment_id=?");
    $q->execute([$aid]);
    if ((int)$q->fetchColumn() === 0) {
        $owner = $pdo->prepare("SELECT created_by FROM assignments WHERE id=?");
        $owner->execute([$aid]);
        return (int)$owner->fetchColumn() === (int)$tk['id'];
    }
    return true;
}
$co_quyen_sua_test = duoc_sua_bo_test($pdo, $assignment_id);

$ROOT       = realpath(__DIR__ . '/..');
$UPLOAD_DIR = $ROOT . '/uploads/testcases/';
if (!is_dir($UPLOAD_DIR)) mkdir($UPLOAD_DIR, 0777, true);

// Chặn truy cập trực tiếp vào thư mục uploads (Apache 2.4 / XAMPP). Chương trình chấm
// và trang này đọc file bằng đường dẫn trên đĩa nên không bị ảnh hưởng.
$ht = $ROOT . '/uploads/.htaccess';
if (!file_exists($ht)) {
    @file_put_contents($ht, "Require all denied\n");
}

function back_to_list($aid) {
    header('Location: /chamdiem/teacher/testcases.php?assignment_id=' . (int)$aid);
    exit;
}

// Xóa file test trên đĩa, chỉ khi nằm trong uploads/testcases/
function xoa_file_test($root, $rel) {
    $path = realpath($root . '/' . $rel);
    $dir  = realpath($root . '/uploads/testcases');
    if ($path && $dir && strpos($path, $dir . DIRECTORY_SEPARATOR) === 0 && is_file($path)) @unlink($path);
}

// ---- TẢI / XEM FILE TEST (GET) ----
if (isset($_GET['download'])) {
    $stmt = $pdo->prepare("SELECT input_file, output_file FROM testcases WHERE id=? AND assignment_id=?");
    $stmt->execute([(int)$_GET['download'], $assignment_id]);
    $tc = $stmt->fetch();
    $rel = $tc ? (($_GET['type'] ?? '') === 'output' ? $tc['output_file'] : $tc['input_file']) : '';
    $path = $rel !== '' ? realpath($ROOT . '/' . $rel) : false;
    $dir  = realpath($UPLOAD_DIR);
    if (!$path || strpos($path, $dir . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) {
        http_response_code(404);
        die('Không tìm thấy file!');
    }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: inline; filename="' . basename($path) . '"');
    readfile($path);
    exit;
}

// ---- XỬ LÝ POST ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('csrf_verify')) csrf_verify();
    if (!$co_quyen_sua_test) chan_truy_cap('Bạn chỉ được sửa bộ test của bài thuộc các lớp được phân công!');
    $action = $_POST['action'] ?? '';

    if ($asg['grading_mode'] !== 'auto') {
        $_SESSION['flash'] = ['danger', 'Bài chấm tay không dùng test case!'];
        back_to_list($assignment_id);
    }

    $label  = $_POST['label'] ?? '';
    $points = (float)($_POST['points'] ?? 0);
    $visible = isset($_POST['is_visible']) ? 1 : 0;

    // ---- THÊM TEST CASE: upload 2 file input/output ----
    if ($action === 'add') {
        $inFile  = $_FILES['input_file']  ?? null;
        $outFile = $_FILES['output_file'] ?? null;
        $err = null;

        if (!isset(TC_LABELS[$label]))                          $err = 'Nhãn test case không hợp lệ!';
        elseif ($points < 0 || $points > TC_MAX_POINTS)         $err = 'Điểm phải từ 0 đến ' . TC_MAX_POINTS . '!';
        elseif (!$inFile || !$outFile
                || $inFile['error'] !== UPLOAD_ERR_OK
                || $outFile['error'] !== UPLOAD_ERR_OK)        $err = 'Lỗi upload file, vui lòng thử lại!';
        elseif (!in_array(strtolower(pathinfo($inFile['name'], PATHINFO_EXTENSION)), ['inp', 'txt'], true)
             || !in_array(strtolower(pathinfo($outFile['name'], PATHINFO_EXTENSION)), ['out', 'txt'], true))
                                                                $err = 'Chỉ chấp nhận input .inp/.txt và output .out/.txt!';
        elseif ($inFile['size'] > TC_MAX_BYTES || $outFile['size'] > TC_MAX_BYTES)
                                                                $err = 'File quá lớn (tối đa 1MB mỗi file)!';
        elseif (!is_uploaded_file($inFile['tmp_name']) || !is_uploaded_file($outFile['tmp_name']))
                                                                $err = 'File upload không hợp lệ!';

        if (!$err) {
            // Tên file do server tự đặt, không dùng tên người dùng gửi lên
            $rand    = bin2hex(random_bytes(4));
            $inName  = "asg{$assignment_id}_{$label}_{$rand}.inp";
            $outName = "asg{$assignment_id}_{$label}_{$rand}.out";

            if (!move_uploaded_file($inFile['tmp_name'], $UPLOAD_DIR . $inName)) {
                $err = 'Không lưu được file input (kiểm tra quyền ghi thư mục uploads)!';
            } elseif (!move_uploaded_file($outFile['tmp_name'], $UPLOAD_DIR . $outName)) {
                @unlink($UPLOAD_DIR . $inName);
                $err = 'Không lưu được file output (kiểm tra quyền ghi thư mục uploads)!';
            } else {
                try {
                    $pdo->prepare(
                        "INSERT INTO testcases (assignment_id, input_file, output_file, label, points, is_visible)
                         VALUES (?,?,?,?,?,?)"
                    )->execute([$assignment_id, "uploads/testcases/$inName", "uploads/testcases/$outName", $label, $points, $visible]);
                } catch (Throwable $e) {
                    @unlink($UPLOAD_DIR . $inName);     // không để lại file mồ côi
                    @unlink($UPLOAD_DIR . $outName);
                    $err = 'Không lưu được test case, vui lòng thử lại!';
                }
            }
        }
        $_SESSION['flash'] = $err ? ['danger', $err]
            : ['success', 'Đã thêm test case! Bài đã nộp trước đó cần được chấm lại để tính test mới.'];
        back_to_list($assignment_id);
    }

    // ---- NHẬP NHIỀU TEST CASE BẰNG ZIP ----
    if ($action === 'import_zip') {
        $file = $_FILES['zip_file'] ?? null;
        $err = null;
        $createdPaths = [];
        $zip = null;
        $pairs = [];

        // Điểm/nhãn/hiển thị mặc định áp dụng cho toàn bộ test trong ZIP.
        // Từng test vẫn có thể sửa riêng sau khi nhập.
        $pointRaw = trim((string)($_POST['points'] ?? ''));
        if (!isset(TC_LABELS[$label])) {
            $err = 'Nhãn test case không hợp lệ!';
        } elseif ($pointRaw === '' || !is_numeric($pointRaw)
                  || !is_finite((float)$pointRaw) || $points < 0 || $points > TC_MAX_POINTS) {
            $err = 'Điểm mỗi test phải từ 0 đến ' . TC_MAX_POINTS . '!';
        } elseif (!$file || !isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK
                  || !isset($file['tmp_name'], $file['size'], $file['name'])) {
            $err = 'Không nhận được tệp ZIP. Kiểm tra giới hạn upload_max_filesize/post_max_size của PHP.';
        } elseif ((int)$file['size'] <= 0 || (int)$file['size'] > TC_ZIP_MAX_BYTES) {
            $err = 'Dung lượng ZIP phải lớn hơn 0 và không quá 16 MB.';
        } elseif (strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION)) !== 'zip'
                  || !is_uploaded_file($file['tmp_name'])) {
            $err = 'Chỉ chấp nhận tệp ZIP được tải lên trực tiếp.';
        } elseif (!class_exists('ZipArchive')) {
            $err = 'PHP chưa bật extension zip (ZipArchive). Hãy bật extension=zip trong php.ini của XAMPP.';
        }

        if (!$err) {
            $zip = new ZipArchive();
            if ($zip->open($file['tmp_name'], ZipArchive::CHECKCONS) !== true) {
                $err = 'Tệp ZIP không hợp lệ hoặc bị hỏng.';
            }
        }

        if (!$err) {
            $members = [];
            $totalBytes = 0;
            $numFiles = $zip->numFiles;
            if ($numFiles < 2 || $numFiles > TC_ZIP_MAX_CASES * 2) {
                $err = 'ZIP phải chứa từ 1 đến 100 cặp .inp/.out (không có tệp khác).';
            }
            for ($i = 0; !$err && $i < $numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'] ?? '';
                // Không giải nén trực tiếp ra đĩa: chặn path traversal, thư mục con,
                // link, file thừa và tên trùng không phân biệt hoa/thường.
                if (!$stat || !preg_match('/\A([A-Za-z0-9_-]{1,70})\.(inp|out)\z/iD', $name, $m)) {
                    $err = 'ZIP chỉ được chứa các tệp tên ASCII dạng test01.inp/test01.out ở thư mục gốc.';
                    break;
                }
                $size = (int)($stat['size'] ?? -1);
                $compressed = (int)($stat['comp_size'] ?? -1);
                $totalBytes += $size;
                if ($size < 0 || $size > TC_MAX_BYTES || $compressed < 0
                    || $totalBytes > TC_ZIP_TOTAL_BYTES
                    || ($size > 65536 && $compressed > 0 && $size / $compressed > 500)
                    || ($size > 65536 && $compressed === 0)) {
                    $err = 'ZIP chứa file quá lớn hoặc dữ liệu nén bất thường.';
                    break;
                }
                $base = strtolower($m[1]);
                $ext = strtolower($m[2]);
                if (isset($members[$base][$ext])) {
                    $err = 'Tên file trùng lặp trong ZIP: ' . $name;
                    break;
                }
                $members[$base][$ext] = $i;
            }
            if (!$err) {
                if (count($members) > TC_ZIP_MAX_CASES) {
                    $err = 'Tối đa 100 test case trong một ZIP.';
                } else {
                    foreach ($members as $base => $entry) {
                        if (!isset($entry['inp'], $entry['out'])) {
                            $err = 'Thiếu file input/output cùng tên cho test: ' . $base;
                            break;
                        }
                        $pairs[$base] = $entry;
                    }
                    ksort($pairs, SORT_NATURAL);
                }
            }
        }

        if (!$err) {
            try {
                // Một lần nhập là một giao dịch CSDL; nếu lỗi, xóa mọi file mới tạo.
                $pdo->beginTransaction();
                $insert = $pdo->prepare(
                    'INSERT INTO testcases (assignment_id, input_file, output_file, label, points, is_visible) VALUES (?,?,?,?,?,?)'
                );
                foreach ($pairs as $pair) {
                    $dataIn = $zip->getFromIndex($pair['inp']);
                    $dataOut = $zip->getFromIndex($pair['out']);
                    if ($dataIn === false || $dataOut === false
                        || strlen($dataIn) > TC_MAX_BYTES || strlen($dataOut) > TC_MAX_BYTES) {
                        throw new RuntimeException('Không đọc được tệp trong ZIP.');
                    }
                    $token = bin2hex(random_bytes(12));
                    $inName = "asg{$assignment_id}_{$token}.inp";
                    $outName = "asg{$assignment_id}_{$token}.out";
                    $inPath = $UPLOAD_DIR . $inName;
                    $outPath = $UPLOAD_DIR . $outName;
                    // File chỉ được server tự sinh tên, tuyệt đối không dùng tên ZIP làm đường dẫn.
                    foreach ([[$inPath, $dataIn], [$outPath, $dataOut]] as $item) {
                        $fp = @fopen($item[0], 'x+b');
                        if ($fp === false) throw new RuntimeException('Không tạo được file test.');
                        $createdPaths[] = $item[0];
                        $len = strlen($item[1]);
                        $written = 0;
                        while ($written < $len) {
                            $n = fwrite($fp, substr($item[1], $written));
                            if ($n === false || $n === 0) break;
                            $written += $n;
                        }
                        fclose($fp);
                        if ($written !== $len) throw new RuntimeException('Không ghi đủ nội dung file test.');
                    }
                    $insert->execute([
                        $assignment_id, "uploads/testcases/$inName", "uploads/testcases/$outName",
                        $label, $points, $visible
                    ]);
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                foreach ($createdPaths as $path) @unlink($path);
                $err = 'Nhập ZIP thất bại; không có test mới nào được lưu. Kiểm tra cấu trúc ZIP hoặc quyền ghi thư mục.';
                error_log('Testcase ZIP import failed: ' . $e->getMessage());
            }
        }
        if ($zip instanceof ZipArchive) $zip->close();
        $_SESSION['flash'] = $err
            ? ['danger', $err]
            : ['success', 'Đã nhập thành công ' . count($pairs) . ' test case. Các bài đã nộp cần được Chấm lại để tính điểm mới.'];
        back_to_list($assignment_id);
    }

    // ---- SỬA: nhãn, điểm, hiển thị ----
    if ($action === 'edit') {
        if (!isset(TC_LABELS[$label]) || $points < 0 || $points > TC_MAX_POINTS) {
            $_SESSION['flash'] = ['danger', 'Nhãn hoặc điểm không hợp lệ (điểm 0–' . TC_MAX_POINTS . ')!'];
        } else {
            $pdo->prepare("UPDATE testcases SET label=?, points=?, is_visible=? WHERE id=? AND assignment_id=?")
                ->execute([$label, $points, $visible, (int)($_POST['id'] ?? 0), $assignment_id]);
            $_SESSION['flash'] = ['success', 'Đã cập nhật test case! Đổi điểm chỉ có hiệu lực với bài được chấm lại.'];
        }
        back_to_list($assignment_id);
    }

    // ---- XÓA: xóa record + file trên đĩa ----
    if ($action === 'delete') {
        $tid = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare("SELECT input_file, output_file FROM testcases WHERE id=? AND assignment_id=?");
        $stmt->execute([$tid, $assignment_id]);
        $tc = $stmt->fetch();
        if ($tc) {
            $pdo->prepare("DELETE FROM testcases WHERE id=? AND assignment_id=?")->execute([$tid, $assignment_id]);
            xoa_file_test($ROOT, $tc['input_file']);
            xoa_file_test($ROOT, $tc['output_file']);
            $_SESSION['flash'] = ['success', 'Đã xóa test case!'];
        } else {
            $_SESSION['flash'] = ['danger', 'Test case không tồn tại!'];
        }
        back_to_list($assignment_id);
    }
}

// ---- DỮ LIỆU HIỂN THỊ ----
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$tcs = $pdo->prepare("SELECT * FROM testcases WHERE assignment_id=? ORDER BY label, id");
$tcs->execute([$assignment_id]);
$tcs = $tcs->fetchAll();
$tong_diem = array_sum(array_column($tcs, 'points'));
$co_sample = (bool)array_filter($tcs, fn($t) => $t['is_visible']);

$stmt = $pdo->prepare("SELECT COUNT(*) FROM submissions WHERE assignment_id=?");
$stmt->execute([$assignment_id]);
$so_nop = (int)$stmt->fetchColumn();

$fmt = fn($n) => rtrim(rtrim(number_format((float)$n, 2), '0'), '.');

$page_title = 'Test case';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<h3>Test case — <?= htmlspecialchars($asg['title']) ?></h3>
<p>
    <span class="badge bg-primary"><?= strtoupper($asg['language']) ?></span>
    <span class="badge bg-<?= $asg['grading_mode'] === 'auto' ? 'success' : 'secondary' ?>">
        <?= $asg['grading_mode'] === 'auto' ? 'Chấm tự động' : 'Chấm tay' ?></span>
    Hạn nộp: <strong><?= date('d/m/Y H:i', strtotime($asg['deadline'])) ?></strong> |
    Giới hạn chạy: <strong><?= (int)$asg['time_limit'] ?>s</strong>/test |
    Bộ nhớ: <strong><?= (int)($asg['memory_limit'] ?? 256) ?>MB</strong>/test |
    Đã có <strong><?= $so_nop ?></strong> bài nộp
</p>

<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash[0]) ?>"><?= htmlspecialchars($flash[1]) ?></div>
<?php endif; ?>

<?php if ($asg['grading_mode'] !== 'auto'): ?>
    <div class="alert alert-secondary">Bài chấm tay không dùng test case.</div>
<?php else: ?>

<?php if (!$co_quyen_sua_test): ?>
<div class="alert alert-info">Bạn được xem bộ test này nhưng không có quyền sửa vì bài tập liên quan đến lớp ngoài phạm vi phụ trách.</div>
<?php endif; ?>

<?php if ($tcs && !$co_sample): ?>
    <div class="alert alert-warning py-2">Chưa có Sample Test nào cho học sinh xem (tick "HS được xem" ở ít nhất một test).</div>
<?php endif; ?>

<?php if ($co_quyen_sua_test): ?>
<!-- FORM THÊM TEST CASE -->
<div class="card mb-4"><div class="card-body">
    <h5>Thêm test case</h5>
    <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <input type="hidden" name="action" value="add">
        <div class="col-md-3">
            <label class="form-label">File input (.inp)</label>
            <input type="file" name="input_file" class="form-control" accept=".inp,.txt" required>
        </div>
        <div class="col-md-3">
            <label class="form-label">File output (.out)</label>
            <input type="file" name="output_file" class="form-control" accept=".out,.txt" required>
        </div>
        <div class="col-md-2">
            <label class="form-label">Nhãn</label>
            <select name="label" class="form-select">
                <?php foreach (TC_LABELS as $k => $text): ?>
                    <option value="<?= $k ?>"><?= $text ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-1">
            <label class="form-label">Điểm</label>
            <input type="number" name="points" class="form-control" value="1" step="0.25" min="0" max="<?= TC_MAX_POINTS ?>" required>
        </div>
        <div class="col-md-2 form-check ms-2">
            <input type="checkbox" name="is_visible" class="form-check-input" id="vis">
            <label class="form-check-label" for="vis">HS được xem<br><small>(Sample Test)</small></label>
        </div>
        <div class="col-md-1">
            <button class="btn btn-primary">Thêm</button>
        </div>
    </form>
    <div class="form-text mt-2">Mỗi file tối đa 1MB. Sau khi sửa/thêm/xóa test, hãy "Chấm lại" các bài đã nộp để điểm cập nhật.</div>
</div></div>

<?php endif; ?>

<?php if ($co_quyen_sua_test): ?>
<!-- FORM NHẬP NHIỀU TEST CASE -->
<div class="card mb-4"><div class="card-body">
    <h5>Nhập nhiều test case từ ZIP</h5>
    <p class="text-muted mb-2">Đặt các cặp file <code>test01.inp</code> + <code>test01.out</code>,
        <code>test02.inp</code> + <code>test02.out</code>... ở thư mục gốc của ZIP.
        Mỗi cặp được thêm thành một test case; không xóa test case cũ.</p>
    <form method="POST" enctype="multipart/form-data" class="row g-2 align-items-end">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <input type="hidden" name="action" value="import_zip">
        <div class="col-md-4">
            <label class="form-label" for="zip_file">Tệp .zip</label>
            <input type="file" id="zip_file" name="zip_file" class="form-control" accept=".zip" required>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="zip_label">Nhãn áp dụng cho các test</label>
            <select id="zip_label" name="label" class="form-select">
                <?php foreach (TC_LABELS as $k => $text): ?>
                    <option value="<?= htmlspecialchars($k) ?>" <?= $k === 'normal' ? 'selected' : '' ?>><?= htmlspecialchars($text) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="zip_points">Điểm / test</label>
            <input type="number" id="zip_points" name="points" class="form-control"
                   value="1" step="0.25" min="0" max="<?= TC_MAX_POINTS ?>" required>
        </div>
        <div class="col-md-2 form-check ms-2">
            <input type="checkbox" name="is_visible" class="form-check-input" id="zip_visible">
            <label class="form-check-label" for="zip_visible">HS được xem (sample)</label>
        </div>
        <div class="col-md-12">
            <button type="submit" class="btn btn-success"
                    onclick="return confirm('Nhập tất cả test case từ ZIP vào bài tập này?')">Nhập ZIP hàng loạt</button>
        </div>
    </form>
    <div class="form-text mt-2">Tối đa 100 cặp; mỗi file .inp/.out không quá 1 MB;
        ZIP tối đa 16 MB; tổng dữ liệu giải nén tối đa 32 MB. Không có thư mục con.
        Giới hạn tải lên thực tế còn phụ thuộc cấu hình PHP/XAMPP.
        Tệp sai cấu trúc hoặc lỗi lưu sẽ không nhập dở dang.
        Sau khi nhập, hãy dùng chức năng Chấm lại với các bài nộp trước đó.</div>
</div></div>
<?php endif; ?>

<!-- BẢNG TEST CASE -->
<h5>Danh sách test case <span class="badge bg-dark">Tổng: <?= $fmt($tong_diem) ?> điểm</span></h5>
<table class="table table-bordered table-hover bg-white">
    <thead class="table-dark">
        <tr><th>#</th><th>Nhãn</th><th>Input</th><th>Output</th><th>Điểm</th><th>Hiển thị cho HS</th><th width="200">Hành động</th></tr>
    </thead>
    <tbody>
    <?php foreach ($tcs as $i => $tc):
        $base = '/chamdiem/teacher/testcases.php?assignment_id=' . $assignment_id . '&download=' . $tc['id'];
    ?>
        <tr>
            <td><?= $i + 1 ?></td>
            <td><span class="badge bg-info text-dark"><?= htmlspecialchars(TC_LABELS[$tc['label']] ?? $tc['label']) ?></span></td>
            <td><a href="<?= $base ?>&type=input" target="_blank"><?= htmlspecialchars(basename($tc['input_file'])) ?></a></td>
            <td><a href="<?= $base ?>&type=output" target="_blank"><?= htmlspecialchars(basename($tc['output_file'])) ?></a></td>
            <td><?= $fmt($tc['points']) ?></td>
            <td><?= $tc['is_visible'] ? '✅' : '❌' ?></td>
            <td>
                <?php if ($co_quyen_sua_test): ?>
                <details class="d-inline-block">
                    <summary class="btn btn-sm btn-warning">Sửa</summary>
                    <form method="POST" class="d-flex gap-1 mt-1">
                        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="id" value="<?= $tc['id'] ?>">
                        <select name="label" class="form-select form-select-sm">
                            <?php foreach (TC_LABELS as $k => $text): ?>
                                <option value="<?= $k ?>" <?= $tc['label'] === $k ? 'selected' : '' ?>><?= $text ?></option>
                            <?php endforeach; ?>
                        </select>
                        <input type="number" name="points" value="<?= $fmt($tc['points']) ?>" step="0.25" min="0"
                               max="<?= TC_MAX_POINTS ?>" class="form-control form-control-sm" style="width:80px">
                        <div class="form-check form-switch d-flex align-items-center">
                            <input type="checkbox" name="is_visible" class="form-check-input" <?= $tc['is_visible'] ? 'checked' : '' ?>>
                        </div>
                        <button class="btn btn-sm btn-success">Lưu</button>
                    </form>
                </details>
                <form method="POST" class="d-inline">
                    <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= $tc['id'] ?>">
                    <button class="btn btn-sm btn-danger"
                            onclick="return confirm('Xóa test case này? Kết quả chấm của học sinh ở test này cũng bị xóa.')">Xóa</button>
                </form>
                <?php else: ?>—<?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$tcs): ?>
        <tr><td colspan="7" class="text-center text-muted">Chưa có test case nào. Hãy thêm ở phía trên.</td></tr>
    <?php endif; ?>
    </tbody>
</table>

<?php endif; ?>

<a href="/chamdiem/teacher/assignments.php" class="btn btn-outline-secondary">← Quay lại danh sách bài tập</a>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>