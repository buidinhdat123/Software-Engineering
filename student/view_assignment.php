<?php
// =============================================
// TRANG LÀM BÀI CỦA HỌC SINH: xem đề, nộp bài, xem kết quả, xem lịch sử các lần nộp
// Yêu cầu CSDL:
//   assignments.max_attempts, submissions.attempts, bảng submission_history
//   ALTER TABLE assignments ADD COLUMN max_attempts INT NOT NULL DEFAULT 3 AFTER time_limit;
//   ALTER TABLE submissions ADD COLUMN attempts INT NOT NULL DEFAULT 1 AFTER file_path;
//   CREATE TABLE IF NOT EXISTS submission_history (
//       id INT AUTO_INCREMENT PRIMARY KEY,
//       submission_id INT NOT NULL,
//       assignment_id INT NOT NULL,
//       student_id INT NOT NULL,
//       attempt_no INT NOT NULL,
//       source_code MEDIUMTEXT,
//       auto_score DECIMAL(6,2) NULL,
//       max_score DECIMAL(6,2) NULL,
//       summary VARCHAR(100) NULL,
//       manual_score DECIMAL(5,2) NULL,
//       manual_comment TEXT NULL,
//       submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
//       UNIQUE KEY uq_attempt (submission_id, attempt_no),
//       KEY idx_hist_student (assignment_id, student_id),
//       FOREIGN KEY (submission_id) REFERENCES submissions(id) ON DELETE CASCADE
//   );
//
// Xem trước bài HTML/CSS (includes/preview.php): thẻ "Xem trước" cập nhật ngay khi học sinh gõ (JavaScript,
//   không gọi máy chủ, không tốn lượt); xem trước bài đã nộp trong phần Kết quả và khi xem code một lần nộp cũ.
//   Bài CSS: CSS của học sinh được áp lên trang HTML mẫu của giáo viên (assignments.html_template),
//   trang mẫu được hiển thị trong phần Đề bài để học sinh biết các thẻ / class cần viết CSS.
//
// Chạy thử (không tốn lượt nộp): thẻ "Chạy thử" gọi student/run_sample.php bằng fetch, lấy code từ ô dán code.
//   Chỉ hiện khi bài đang mở, còn lượt nộp, là bài chấm tự động bằng Python/C++.
//
// Giao bài theo lớp: bài phải được giao cho lớp HIỆN TẠI của học sinh (bảng assignment_classes, lớp lấy từ CSDL).
//   - Không được giao và chưa từng nộp  -> chặn (403).
//   - Không được giao nhưng đã nộp (lớp bị bỏ khỏi bài, hoặc em chuyển lớp) -> vẫn xem được bài đã nộp,
//     kết quả, lịch sử; ẩn form nộp bài + thẻ Chạy thử; chặn mọi POST nộp bài.
//
// Cách lưu lịch sử:
//   - Mỗi lần nộp (kể cả lần đầu) tạo một dòng trong submission_history.
//   - Khi nộp lại, kết quả của lần cũ (điểm tự động, tóm tắt AC/WA..., điểm + nhận xét
//     của giáo viên) được chụp lại vào dòng lịch sử của lần đó trước khi bị thay thế.
//   - Lần nộp mới nhất luôn hiển thị theo dữ liệu hiện tại (submissions / submission_results).
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('student');
require_once __DIR__ . '/../judge/judge.php';
require_once __DIR__ . '/../includes/preview.php';
$u = current_user();

/** "AC 3 · WA 1 · TLE 1" từ danh sách trạng thái các test. */
function tom_tat_trang_thai(array $statuses) {
    $dem = array_count_values($statuses);
    $parts = [];
    foreach (['AC', 'WA', 'TLE', 'RE', 'CE', 'MLE', 'OLE'] as $k) {
        if (!empty($dem[$k])) $parts[] = "$k {$dem[$k]}";
    }
    return implode(' · ', $parts);
}

// ---- Bài tập ----
$id = (int)($_GET['id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM assignments WHERE id=?");
$stmt->execute([$id]);
$asg = $stmt->fetch();
if (!$asg) die('Bài tập không tồn tại!');

// ---- Cấu hình nộp bài ----
// Đuôi file được phép theo ngôn ngữ của bài
$ALLOWED = [
    'python' => ['py', 'txt'],
    'cpp'    => ['cpp', 'c', 'txt'],
    'html'   => ['html', 'htm', 'txt'],
    'css'    => ['css', 'txt'],
][$asg['language']] ?? ['txt'];
$MAX_BYTES = 200 * 1024;   // tối đa 200KB cho cả ô dán code lẫn file upload

$max_attempts = max(1, (int)($asg['max_attempts'] ?? 1));
$het_han      = $asg['is_locked'] || time() > strtotime($asg['deadline']);

// ---- Bài nộp hiện có + số lượt còn lại ----
$stmt = $pdo->prepare("SELECT * FROM submissions WHERE assignment_id=? AND student_id=?");
$stmt->execute([$id, $u['id']]);
$sub = $stmt->fetch();

// ---- Bài này có được giao cho lớp hiện tại của học sinh không? (lớp lấy từ CSDL, không dùng phiên) ----
$duoc_giao = hoc_sinh_duoc_giao_bai($pdo, $id, $u['id']);   // hàm dùng chung trong includes/auth.php
if (!$duoc_giao && !$sub) {   // không được giao và chưa từng nộp: không có gì để xem
    http_response_code(403);
    die('Bài tập này không được giao cho lớp của bạn! <a href="/chamdiem/student/assignments.php">Về danh sách bài tập</a>');
}

$da_nop_lan = $sub ? (int)$sub['attempts'] : 0;
$con_luot   = max(0, $max_attempts - $da_nop_lan);
$het_luot   = $con_luot <= 0;

// ---- XỬ LÝ NỘP BÀI (Post/Redirect/Get) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('csrf_verify')) csrf_verify();   // tự bật khi auth.php có CSRF

    $err = null;
    $source_code = '';
    $submission_id = 0;

    if (!$duoc_giao) {
        $err = 'Bài tập này không còn được giao cho lớp của bạn, không thể nộp thêm!';
    } elseif ($het_han) {
        $err = 'Bài tập đã đóng, không thể nộp thêm!';
    } elseif ($het_luot) {
        $err = "Bạn đã dùng hết $max_attempts lần nộp của bài này!";
    } else {
        $source_code = $_POST['source_code'] ?? '';
        $f = $_FILES['source_file'] ?? null;

        // Có chọn file thì ưu tiên nội dung file
        if ($f && $f['error'] !== UPLOAD_ERR_NO_FILE) {
            $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
            if ($f['error'] !== UPLOAD_ERR_OK) {
                $err = 'Lỗi upload file, vui lòng thử lại!';
            } elseif (!in_array($ext, $ALLOWED, true)) {
                $err = 'Bài này chỉ nhận file: .' . implode(' / .', $ALLOWED);
            } elseif ($f['size'] > $MAX_BYTES) {
                $err = 'File quá lớn (tối đa 200KB)!';
            } else {
                $source_code = (string)file_get_contents($f['tmp_name']);
            }
        }

        if (!$err) {
            $source_code = mb_convert_encoding($source_code, 'UTF-8', 'UTF-8');   // loại byte lỗi mã hóa
            if (trim($source_code) === '')             $err = 'Bạn chưa nhập code hoặc chọn file!';
            elseif (strlen($source_code) > $MAX_BYTES) $err = 'Bài nộp quá lớn (tối đa 200KB)!';
        }
    }

    // Lưu bài nộp + lịch sử trong transaction
    if (!$err) {
        $pdo->beginTransaction();
        try {
            if ($sub) {
                // ---- NỘP LẠI ----
                $lan_cu = (int)$sub['attempts'];

                // Kiểm tra lượt ngay trong câu lệnh để chống nộp song song
                $up = $pdo->prepare(
                    "UPDATE submissions
                     SET source_code=?, file_path=NULL, attempts = attempts + 1
                     WHERE id=? AND attempts = ? AND attempts < ?"
                );
                $up->execute([$source_code, $sub['id'], $lan_cu, $max_attempts]);
                if ($up->rowCount() === 0) {
                    throw new RuntimeException('Không thể nộp lúc này (có thể bạn vừa nộp ở một tab khác). Hãy tải lại trang và kiểm tra số lượt!');
                }
                $submission_id = (int)$sub['id'];

                // (1) Chụp lại kết quả của lần cũ: điểm tự động + tóm tắt trạng thái từng test
                $q = $pdo->prepare(
                    "SELECT r.status, r.earned_points, t.points
                     FROM submission_results r JOIN testcases t ON t.id = r.testcase_id
                     WHERE r.submission_id=?"
                );
                $q->execute([$sub['id']]);
                $kq_cu = $q->fetchAll();
                $auto_cu = $kq_cu ? array_sum(array_column($kq_cu, 'earned_points')) : null;
                $max_cu  = $kq_cu ? array_sum(array_column($kq_cu, 'points')) : null;
                $tt_cu   = $kq_cu ? tom_tat_trang_thai(array_column($kq_cu, 'status')) : null;

                // (2) Điểm chấm tay + nhận xét của lần cũ (sắp bị xóa)
                $q = $pdo->prepare("SELECT score, comment FROM manual_grades WHERE assignment_id=? AND student_id=?");
                $q->execute([$id, $u['id']]);
                $mg_cu = $q->fetch();

                // (3) Code của lần cũ (bài rất cũ có thể lưu bằng file)
                $code_cu = (string)($sub['source_code'] ?? '');
                if ($code_cu === '' && !empty($sub['file_path'])) {
                    $code_cu = (string)@file_get_contents(__DIR__ . '/../' . $sub['file_path']);
                }

                // (4) Ghi/ cập nhật dòng lịch sử của lần cũ (thiếu thì tạo)
                $pdo->prepare(
                    "INSERT INTO submission_history
                        (submission_id, assignment_id, student_id, attempt_no, source_code,
                         auto_score, max_score, summary, manual_score, manual_comment, submitted_at)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?)
                     ON DUPLICATE KEY UPDATE
                         auto_score=VALUES(auto_score), max_score=VALUES(max_score), summary=VALUES(summary),
                         manual_score=VALUES(manual_score), manual_comment=VALUES(manual_comment)"
                )->execute([
                    $sub['id'], $id, $u['id'], $lan_cu, $code_cu,
                    $auto_cu, $max_cu, $tt_cu,
                    $mg_cu['score'] ?? null, $mg_cu['comment'] ?? null,
                    $sub['submitted_at'],
                ]);

                // (5) Dòng lịch sử của lần nộp mới
                $pdo->prepare(
                    "INSERT INTO submission_history (submission_id, assignment_id, student_id, attempt_no, source_code)
                     VALUES (?,?,?,?,?)"
                )->execute([$sub['id'], $id, $u['id'], $lan_cu + 1, $source_code]);

                // Xóa điểm chấm tay + nhận xét của bài cũ, không áp sang bài mới
                // (bản sao đã nằm trong lịch sử ở bước 4)
                $pdo->prepare("DELETE FROM manual_grades WHERE assignment_id=? AND student_id=?")
                    ->execute([$id, $u['id']]);
            } else {
                // ---- NỘP LẦN ĐẦU ----
                $pdo->prepare(
                    "INSERT INTO submissions (assignment_id, student_id, source_code, file_path, attempts)
                     VALUES (?,?,?,NULL,1)"
                )->execute([$id, $u['id'], $source_code]);
                $submission_id = (int)$pdo->lastInsertId();

                $pdo->prepare(
                    "INSERT INTO submission_history (submission_id, assignment_id, student_id, attempt_no, source_code)
                     VALUES (?,?,?,1,?)"
                )->execute([$submission_id, $id, $u['id'], $source_code]);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $err = $e instanceof RuntimeException ? $e->getMessage() : 'Không thể lưu bài nộp, vui lòng thử lại!';
        }
    }

    // Chấm tự động (sau khi đã commit để không giữ khóa DB lâu)
    if (!$err && $asg['grading_mode'] === 'auto') {
        try {
            judge_submission($pdo, $submission_id);
            $_SESSION['flash'] = ['success', 'Đã nộp bài và chấm tự động xong! Xem kết quả bên dưới.'];
        } catch (Throwable $e) {
            $_SESSION['flash'] = ['warning', 'Đã lưu bài nộp nhưng chấm tự động gặp lỗi. Hãy báo giáo viên để chấm lại.'];
        }
    } elseif (!$err) {
        $_SESSION['flash'] = ['success', 'Đã nộp bài! Giáo viên sẽ chấm và phản hồi sau.'];
    } else {
        $_SESSION['flash'] = ['danger', $err];
    }

    // Về trang bài tập "sạch" (bỏ tham số ?attempt=...), tránh nộp lại khi F5
    header('Location: /chamdiem/student/view_assignment.php?id=' . $id);
    exit;
}

// ---- Thông báo một lần (flash) ----
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// ---- Code đang nộp (điền sẵn vào ô nhập). Bài cũ lưu file thì đọc từ file ----
$code_hien_tai = '';
if ($sub) {
    $code_hien_tai = (string)($sub['source_code'] ?? '');
    if ($code_hien_tai === '' && !empty($sub['file_path'])) {
        $code_hien_tai = (string)@file_get_contents(__DIR__ . '/../' . $sub['file_path']);
    }
}

// ---- Điểm chấm tay + nhận xét của giáo viên (nếu có) ----
$stmt = $pdo->prepare("SELECT * FROM manual_grades WHERE assignment_id=? AND student_id=?");
$stmt->execute([$id, $u['id']]);
$mg = $stmt->fetch();

// ---- Kết quả chấm tự động ----
$results = [];
$tong_diem = null;
$loi_bien_dich = null;
if ($sub && $asg['grading_mode'] === 'auto') {
    $stmt = $pdo->prepare(
        "SELECT r.*, t.label, t.points, t.is_visible FROM submission_results r
         JOIN testcases t ON t.id = r.testcase_id WHERE r.submission_id=? ORDER BY t.id"
    );
    $stmt->execute([$sub['id']]);
    $results = $stmt->fetchAll();
    $tong_diem = $results ? array_sum(array_column($results, 'earned_points')) : null;

    foreach ($results as $r) {       // lỗi biên dịch giống nhau ở mọi test, chỉ hiện một lần
        if ($r['status'] === 'CE') { $loi_bien_dich = $r['actual_output']; break; }
    }
}
$diem_chinh_thuc = $mg ? $mg['score'] : $tong_diem;   // ưu tiên điểm giáo viên chấm
// P1-04: Quy đổi theo tổng điểm của toàn bộ test case, kể cả khi chưa có kết quả.
$diem_toi_da = null;
if ($asg['grading_mode'] === 'auto') {
    $q_max = $pdo->prepare('SELECT SUM(points) FROM testcases WHERE assignment_id = ?');
    $q_max->execute([$id]);
    $diem_toi_da = (float)$q_max->fetchColumn();
}
$diem_quy_doi = $diem_chinh_thuc === null ? null
    : ($asg['grading_mode'] === 'manual' ? (float)$diem_chinh_thuc
        : ($diem_toi_da > 0 ? (float)$diem_chinh_thuc / $diem_toi_da * 10 : null));

// ---- Lịch sử các lần nộp ----
$lich_su = [];
$lan_moi = $sub ? (int)$sub['attempts'] : 0;
if ($sub) {
    $stmt = $pdo->prepare(
        "SELECT * FROM submission_history WHERE assignment_id=? AND student_id=? ORDER BY attempt_no DESC"
    );
    $stmt->execute([$id, $u['id']]);
    $lich_su = $stmt->fetchAll();

    // Dữ liệu cũ (nộp trước khi có bảng lịch sử) có thể chưa có dòng cho lần mới nhất
    $co_dong_moi = false;
    foreach ($lich_su as $h) {
        if ((int)$h['attempt_no'] === $lan_moi) { $co_dong_moi = true; break; }
    }
    if (!$co_dong_moi) {
        array_unshift($lich_su, [
            'attempt_no' => $lan_moi, 'submitted_at' => $sub['submitted_at'], 'source_code' => $code_hien_tai,
            'auto_score' => null, 'max_score' => null, 'summary' => null,
            'manual_score' => null, 'manual_comment' => null,
        ]);
    }
}

// ---- Xem code của một lần nộp (?attempt=N) - chỉ xem được bài của chính mình ----
$xem_lan  = (int)($_GET['attempt'] ?? 0);
$xem_code = null;
if ($sub && $xem_lan > 0) {
    foreach ($lich_su as $h) {
        if ((int)$h['attempt_no'] === $xem_lan) {
            $xem_code = ($xem_lan === $lan_moi) ? $code_hien_tai : (string)$h['source_code'];
            break;
        }
    }
}

// ---- Sample test được phép xem ----
$samples = $pdo->prepare("SELECT * FROM testcases WHERE assignment_id=? AND is_visible=1 ORDER BY id");
$samples->execute([$id]);
$samples = $samples->fetchAll();

// ---- Hàm hỗ trợ hiển thị ----
$fmt   = fn($n) => rtrim(rtrim(number_format((float)$n, 2), '0'), '.');   // 8.50 -> 8.5
$badge = ['AC'=>'success', 'WA'=>'danger', 'TLE'=>'warning', 'MLE'=>'warning text-dark', 'RE'=>'dark', 'CE'=>'secondary', 'OLE'=>'warning text-dark'];
$doc   = fn($path) => (string)@file_get_contents(__DIR__ . '/../' . $path);

// Thẻ "Chạy thử": cần ô dán code (chỉ có khi còn nộp được) và bài chấm tự động Python/C++
$co_chay_thu = $duoc_giao && !$het_han && !$het_luot
    && $asg['grading_mode'] === 'auto'
    && in_array($asg['language'], ['python', 'cpp'], true);

// Xem trước bài HTML/CSS. Bài CSS: trang HTML mẫu của giáo viên (chưa có thì dùng trang mẫu có sẵn)
$co_xem_truoc = preview_supported($asg['language']);
$tpl_css      = $asg['html_template'] ?? null;
$tpl_hien_thi = trim((string)$tpl_css) !== '' ? (string)$tpl_css : preview_default_template();

$page_title = $asg['title'];
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<!-- CÁC THƯ VIỆN BỔ SUNG: CodeMirror, Marked.js, KaTeX -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/dracula.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.css">
<style>
    /* Chỉnh sửa giao diện CodeMirror và Markdown */
    .CodeMirror { border-radius: 0.375rem; border: 1px solid #dee2e6; font-size: 15px; font-family: 'Consolas', 'Monaco', monospace; }
    .markdown-render img { max-width: 100%; height: auto; border-radius: 4px; }
    .markdown-render table { width: 100%; margin-bottom: 1rem; color: #212529; border-collapse: collapse; }
    .markdown-render th, .markdown-render td { padding: 0.5rem; vertical-align: top; border: 1px solid #dee2e6; }
    .markdown-render th { background-color: #f8f9fa; }
    .markdown-render pre { background: #f8f9fa; padding: 10px; border-radius: 4px; overflow-x: auto; }
    .markdown-render code { color: #d63384; word-wrap: break-word; font-family: monospace; }
    .markdown-render pre code { color: inherit; }
</style>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/python/python.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/clike/clike.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/xml/xml.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/css/css.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/javascript/javascript.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/htmlmixed/htmlmixed.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/closebrackets.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/matchbrackets.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
<!-- Làm sạch HTML sinh bởi Markdown; nếu thư viện không tải được thì chỉ hiện văn bản thuần. -->
<script src="https://cdn.jsdelivr.net/npm/dompurify@3.2.6/dist/purify.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/contrib/auto-render.min.js"></script>

<h3><?= htmlspecialchars($asg['title']) ?></h3>
<p>
    <span class="badge bg-primary"><?= strtoupper($asg['language']) ?></span>
    <span class="badge bg-<?= $asg['grading_mode'] === 'auto' ? 'success' : 'secondary' ?>">
        <?= $asg['grading_mode'] === 'auto' ? 'Chấm tự động' : 'Chấm tay' ?></span>
    Hạn nộp: <strong><?= date('d/m/Y H:i', strtotime($asg['deadline'])) ?></strong>
    · Thời gian: <strong><?= (int)$asg['time_limit'] ?>s</strong>
    · Bộ nhớ: <strong><?= (int)($asg['memory_limit'] ?? 256) ?>MB</strong>
    · Tối đa <strong><?= $max_attempts ?></strong> lần nộp
    <?php if ($het_han): ?><span class="badge bg-danger">Đã đóng</span><?php endif; ?>
    <?php if (!$duoc_giao): ?><span class="badge bg-warning text-dark">Không còn giao cho lớp bạn</span><?php endif; ?>
</p>

<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash[0]) ?>"><?= htmlspecialchars($flash[1]) ?></div>
<?php endif; ?>

<!-- ĐỀ BÀI (Hỗ trợ Markdown & KaTeX) -->
<div class="card mb-3"><div class="card-body">
    <h5>Đề bài</h5>
    <div id="raw-description" style="display: none;"><?= htmlspecialchars($asg['description'] ?? '') ?></div>
    <div id="rendered-description" class="markdown-render"></div>
</div></div>

<?php if ($asg['language'] === 'css'): ?>
<!-- TRANG HTML MẪU (bài CSS): học sinh viết CSS để áp lên trang này -->
<div class="card mb-3"><div class="card-body">
    <h5>Trang HTML để áp CSS</h5>
    <p class="text-muted small mb-2">
        Bạn chỉ nộp file CSS. CSS của bạn sẽ được áp lên trang HTML dưới đây.
        <?php if (trim((string)$tpl_css) === ''): ?>(Giáo viên chưa nhập trang riêng cho bài này nên đang dùng trang mẫu chung.)<?php endif; ?>
    </p>
    <pre class="bg-light p-3 mb-0" style="max-height:320px; overflow:auto;"><code><?= htmlspecialchars($tpl_hien_thi) ?></code></pre>
</div></div>
<?php endif; ?>

<!-- SAMPLE TEST (học sinh chỉ thấy test được phép) -->
<?php if ($samples): ?>
<div class="card mb-3"><div class="card-body">
    <h5>Sample Test</h5>
    <?php foreach ($samples as $s): ?>
        <div class="row">
            <div class="col-md-6">
                <strong>Input:</strong>
                <pre class="bg-light p-2"><?= htmlspecialchars($doc($s['input_file'])) ?></pre>
            </div>
            <div class="col-md-6">
                <strong>Output mong đợi:</strong>
                <pre class="bg-light p-2"><?= htmlspecialchars($doc($s['output_file'])) ?></pre>
            </div>
        </div>
    <?php endforeach; ?>
</div></div>
<?php endif; ?>

<!-- FORM NỘP BÀI -->
<?php if (!$duoc_giao): ?>
    <div class="alert alert-secondary">
        Bài này không còn được giao cho lớp của bạn nên không thể nộp thêm.
        Bạn vẫn xem được bài đã nộp, kết quả và lịch sử nộp bên dưới.
    </div>
<?php elseif ($het_han): ?>
    <div class="alert alert-secondary">Bài tập đã đóng, không thể nộp thêm.</div>
<?php elseif ($het_luot): ?>
    <div class="alert alert-warning">
        Bạn đã dùng hết <strong><?= $max_attempts ?></strong> lần nộp của bài này.
    </div>
<?php else: ?>
<div class="card mb-3"><div class="card-body">
    <h5>Nộp bài
        <span class="badge bg-info text-dark">Còn <?= $con_luot ?>/<?= $max_attempts ?> lần</span>
    </h5>
    <?php if ($sub): ?>
        <p class="text-muted small mb-2">
            Nộp lại sẽ <strong>thay bài hiện tại</strong> (bài cũ vẫn xem được trong "Lịch sử các lần nộp").
            Điểm và nhận xét của giáo viên cho bài cũ <strong>không áp sang bài mới</strong>.
        </p>
    <?php endif; ?>
    <form method="POST" enctype="multipart/form-data" id="formNop" data-resubmit="<?= $sub ? '1' : '0' ?>">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <div class="mb-2">
            <label class="form-label">Dán code trực tiếp (<?= strtoupper($asg['language']) ?>):</label>
            <textarea id="source_code" name="source_code" class="form-control" rows="10"><?= htmlspecialchars($code_hien_tai) ?></textarea>
        </div>
        <div class="mb-3 mt-3">
            <label class="form-label">Hoặc upload file (.<?= implode(' / .', $ALLOWED) ?>):</label>
            <input type="file" name="source_file" class="form-control"
                   accept="<?= '.' . implode(',.', $ALLOWED) ?>">
        </div>
        <button class="btn btn-primary">Nộp bài</button>
    </form>
</div></div>
<script>
// Xác nhận khi nộp lại + khóa nút để không bấm nhiều lần
document.getElementById('formNop').addEventListener('submit', function (e) {
    if (typeof editor !== 'undefined' && editor !== null) {
        editor.save(); // Đồng bộ nội dung từ CodeMirror xuống textarea trước khi submit
    }
    
    if (this.dataset.resubmit === '1' &&
        !confirm('Nộp lại sẽ thay bài hiện tại, điểm/nhận xét của giáo viên cho bài cũ không áp sang bài mới, và tốn 1 lượt nộp. Tiếp tục?')) {
        e.preventDefault();
        return;
    }
    const b = this.querySelector('button');
    b.disabled = true;
    b.textContent = 'Đang nộp và chấm...';
});
</script>

<?php if ($co_xem_truoc): ?>
<!-- XEM TRƯỚC TRỰC TIẾP (bài HTML/CSS) -->
<div class="card mb-3" id="cardXemTruoc"><div class="card-body">
    <h5>Xem trước <span class="badge bg-secondary">Không tốn lượt nộp</span></h5>
    <p class="text-muted small mb-2">
        Hiển thị code trong trình soạn thảo ở trên<?= $asg['language'] === 'css' ? ', áp lên trang HTML ở phần đề bài' : '' ?>.
        Khung xem trước tắt JavaScript và biểu mẫu, không tải ảnh hoặc CSS từ internet
        (ảnh nhúng dạng <code>data:</code> vẫn hiện). Xem trước chưa đọc file upload.
    </p>
    <?= preview_iframe($asg['language'], $code_hien_tai, $tpl_css, 'width:100%; height:420px; border:1px solid #dee2e6; background:#fff;', 'khungXemTruoc') ?>
</div></div>
<?php endif; ?>

<?php if ($co_chay_thu): ?>
<!-- CHẠY THỬ (không tốn lượt nộp, không lưu kết quả, không tính điểm) -->
<div class="card mb-3" id="cardChayThu"><div class="card-body">
    <h5>Chạy thử <span class="badge bg-secondary">Không tốn lượt nộp</span></h5>
    <p class="text-muted small mb-3">
        Chạy code trong trình soạn thảo ở trên với một sample hoặc input do bạn tự nhập.
        Kết quả không được lưu và không tính điểm. Chạy đúng sample chưa chắc đúng ở mọi test chấm.
        Tối đa <?= RUN_LIMIT_PER_WINDOW ?> lần chạy thử trong <?= RUN_LIMIT_WINDOW_SECS ?> giây.
    </p>

    <div class="mb-2" style="max-width:360px">
        <label class="form-label" for="runSrc">Chạy với</label>
        <select id="runSrc" class="form-select">
            <?php foreach ($samples as $i => $s): ?>
                <option value="<?= (int)$s['id'] ?>">Sample <?= $i + 1 ?></option>
            <?php endforeach; ?>
            <option value="custom"<?= $samples ? '' : ' selected' ?>>Input tự nhập</option>
        </select>
    </div>

    <div class="mb-2" id="runInputWrap" style="display:none">
        <label class="form-label" for="runInput">Input (tối đa <?= RUN_MAX_INPUT_BYTES ?> byte)</label>
        <textarea id="runInput" class="form-control font-monospace" rows="4"
                  maxlength="<?= RUN_MAX_INPUT_BYTES ?>" placeholder="Nhập input như khi chạy trên máy của bạn..."></textarea>
    </div>

    <button type="button" id="btnRun" class="btn btn-outline-primary">Chạy thử</button>
    <span id="runInfo" class="text-muted small ms-2"></span>

    <div id="runResult" class="mt-3" aria-live="polite"></div>
</div></div>

<script>
// ---- Chạy thử: gọi run_sample.php bằng fetch, lấy code từ CodeMirror ----
(function () {
    const URL_RUN   = '/chamdiem/student/run_sample.php';
    const ASG_ID    = <?= (int)$id ?>;
    const TIME_LIM  = <?= (int)$asg['time_limit'] ?>;
    const MEM_LIM   = <?= (int)($asg['memory_limit'] ?? 256) ?>;
    const WINDOW_S  = <?= (int)RUN_LIMIT_WINDOW_SECS ?>;

    const form   = document.getElementById('formNop');
    const src    = document.getElementById('runSrc');
    const wrap   = document.getElementById('runInputWrap');
    const inp    = document.getElementById('runInput');
    const btn    = document.getElementById('btnRun');
    const info   = document.getElementById('runInfo');
    const result = document.getElementById('runResult');
    let coolTimer = null;

    function toggleInput() { wrap.style.display = src.value === 'custom' ? '' : 'none'; }
    if (src) { src.addEventListener('change', toggleInput); toggleInput(); }

    function el(tag, cls, text) {
        const e = document.createElement(tag);
        if (cls) e.className = cls;
        if (text !== undefined) e.textContent = text;
        return e;
    }
    function showMsg(kind, text) {
        result.replaceChildren(el('div', 'alert alert-' + kind + ' py-2 mb-0', text));
    }
    function box(title, text, emptyNote) {
        const col = el('div', 'col-md-6 mb-2');
        col.appendChild(el('strong', '', title));
        const pre = el('pre', 'bg-light p-2 mb-0', text !== '' ? text : emptyNote);
        pre.style.maxHeight = '260px';
        pre.style.overflow = 'auto';
        if (text === '') pre.classList.add('text-muted');
        col.appendChild(pre);
        return col;
    }

    const STATUS = {
        OK:  ['success',   'Chạy xong'],
        CE:  ['secondary', 'Lỗi biên dịch / cú pháp'],
        RE:  ['dark',      'Lỗi khi chạy'],
        TLE: ['warning',   'Quá thời gian (giới hạn ' + TIME_LIM + ' giây)'],
        MLE: ['warning',   'Tràn bộ nhớ (giới hạn ' + MEM_LIM + ' MB)'],
        OLE: ['warning', 'Vượt giới hạn output'],
        SYS: ['danger',    'Lỗi hệ thống']
    };

    function render(d) {
        const [color, label] = STATUS[d.status] || ['secondary', d.status];
        const head = el('p', 'mb-2');
        head.appendChild(el('span', 'badge bg-' + color + ' me-2', label));
        if (d.status !== 'CE' && d.status !== 'SYS') head.appendChild(el('span', 'text-muted small me-2', d.ms + ' ms'));
        if (d.verdict === 'AC') head.appendChild(el('span', 'badge bg-success', 'Khớp output mẫu'));
        if (d.verdict === 'WA') head.appendChild(el('span', 'badge bg-danger', 'Khác output mẫu'));
        const out = [head];

        if (d.status === 'CE' || d.status === 'SYS') {
            const pre = el('pre', 'bg-light p-2 mb-0', d.error || '(không có thông báo)');
            pre.style.maxHeight = '260px'; pre.style.overflow = 'auto';
            out.push(pre);
        } else {
            const row = el('div', 'row');
            row.appendChild(box('Output của bạn:', d.output, '(chương trình không in gì)'));
            if (typeof d.expected === 'string') row.appendChild(box('Output mong đợi:', d.expected, '(trống)'));
            out.push(row);
            if (d.truncated) out.push(el('p', 'text-muted small mb-1', 'Output quá dài nên chỉ hiển thị phần đầu.'));
            if (d.error) {
                out.push(el('strong', '', 'Thông báo lỗi / stderr:'));
                const pre = el('pre', 'bg-light p-2 mb-0', d.error);
                pre.style.maxHeight = '200px'; pre.style.overflow = 'auto';
                out.push(pre);
            }
        }
        result.replaceChildren(...out);
        info.textContent = 'Còn ' + d.remaining + ' lần chạy thử (trong ' + WINDOW_S + ' giây tới)';
    }

    function cooldown(secs) {
        clearInterval(coolTimer);
        let s = Math.max(1, parseInt(secs, 10) || 1);
        btn.disabled = true;
        info.textContent = 'Thử lại sau ' + s + ' giây';
        coolTimer = setInterval(function () {
            s--;
            if (s <= 0) {
                clearInterval(coolTimer);
                coolTimer = null;
                btn.disabled = false;
                info.textContent = '';
            } else {
                info.textContent = 'Thử lại sau ' + s + ' giây';
            }
        }, 1000);
    }

    if (btn) {
        btn.addEventListener('click', async function () {
            const code = (typeof editor !== 'undefined' && editor !== null) ? editor.getValue() : form.querySelector('textarea[name="source_code"]').value;
            
            if (code.trim() === '') {
                showMsg('warning', 'Hãy viết code vào trình soạn thảo ở trên rồi bấm Chạy thử.');
                return;
            }

            const fd = new FormData();
            const csrf = form.querySelector('input[name="csrf"]');
            fd.append('csrf', csrf ? csrf.value : '');
            fd.append('assignment_id', ASG_ID);
            fd.append('source_code', code);
            if (src.value === 'custom') {
                fd.append('mode', 'custom');
                fd.append('input', inp.value);
            } else {
                fd.append('mode', 'sample');
                fd.append('testcase_id', src.value);
            }

            btn.disabled = true;
            btn.textContent = 'Đang chạy...';
            showMsg('info', 'Đang chạy thử, vui lòng chờ...');

            const ctrl  = new AbortController();
            const timer = setTimeout(function () { ctrl.abort(); }, 100000);
            try {
                const resp = await fetch(URL_RUN, { method: 'POST', body: fd, credentials: 'same-origin', signal: ctrl.signal });
                let d = null;
                try { d = await resp.json(); } catch (e) { }

                if (!d) {
                    showMsg('danger', 'Máy chủ trả về dữ liệu không hợp lệ (mã ' + resp.status + ').');
                } else if (!d.ok) {
                    showMsg(resp.status === 429 ? 'warning' : 'danger', d.message || 'Có lỗi xảy ra.');
                    if (d.retry_after) cooldown(d.retry_after);
                } else {
                    render(d);
                }
            } catch (e) {
                showMsg('danger', e.name === 'AbortError'
                    ? 'Chạy thử mất quá lâu nên đã dừng chờ. Hãy kiểm tra code (có thể bị vòng lặp vô hạn).'
                    : 'Không kết nối được máy chủ, hãy thử lại.');
            } finally {
                clearTimeout(timer);
                btn.textContent = 'Chạy thử';
                if (!coolTimer) btn.disabled = false;
            }
        });
    }
})();
</script>
<?php endif; ?>
<?php endif; ?>

<!-- KẾT QUẢ -->
<?php if ($sub): ?>
<div class="card mb-3"><div class="card-body">
    <h5>Kết quả</h5>
    <p>
        Nộp lúc: <strong><?= date('d/m/Y H:i:s', strtotime($sub['submitted_at'])) ?></strong>
        (lần <?= (int)$sub['attempts'] ?>/<?= $max_attempts ?>)
        <?php if ($diem_chinh_thuc !== null): ?>
            — Điểm: <span class="badge bg-success fs-6"><?= $fmt($diem_chinh_thuc) ?>/<?= $fmt($asg['grading_mode'] === 'auto' ? $diem_toi_da : 10) ?></span>
            <span class="text-muted">(Thang 10: <?= $diem_quy_doi !== null ? $fmt($diem_quy_doi) . '/10' : 'Chưa xác định' ?>)</span>
            <?php if ($mg): ?><span class="badge bg-warning text-dark">GV chấm</span><?php endif; ?>
        <?php elseif ($asg['grading_mode'] === 'manual'): ?>
            — <span class="text-muted">Chờ giáo viên chấm</span>
        <?php endif; ?>
    </p>

    <?php if ($mg && trim((string)$mg['comment']) !== ''): ?>
        <div class="alert alert-warning">
            <strong>Nhận xét của giáo viên:</strong><br>
            <?= nl2br(htmlspecialchars($mg['comment'])) ?>
        </div>
    <?php endif; ?>

    <?php if ($loi_bien_dich !== null): ?>
        <div class="alert alert-secondary">
            <strong>Lỗi biên dịch (CE):</strong>
            <pre class="mb-0 mt-2" style="max-height:220px; overflow:auto; white-space:pre-wrap;"><?= htmlspecialchars(mb_substr($loi_bien_dich, 0, 3000)) ?></pre>
        </div>
    <?php endif; ?>

    <?php if ($results): ?>
    <table class="table table-sm table-bordered">
        <thead class="table-dark">
            <tr><th>#</th><th>Nhãn</th><th>Trạng thái</th><th>Điểm</th><th>Output của bạn</th></tr>
        </thead>
        <tbody>
        <?php foreach ($results as $i => $r): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><span class="badge bg-info text-dark"><?= $r['is_visible'] ? htmlspecialchars($r['label']) : 'Test ẩn' ?></span></td>
                <td><span class="badge bg-<?= $badge[$r['status']] ?? 'secondary' ?>"><?= $r['status'] ?></span></td>
                <td><?= $fmt($r['earned_points']) ?>/<?= $fmt($r['points']) ?></td>
                <td>
                <?php if ($r['status'] === 'CE'): ?>
                    <span class="text-muted small">Xem lỗi biên dịch ở trên</span>
                <?php elseif ($r['is_visible'] || $r['status'] === 'RE'): ?>
                    <pre class="bg-light p-1 mb-0" style="max-height:120px; overflow:auto;"><?= htmlspecialchars(mb_substr($r['actual_output'], 0, 500)) ?></pre>
                <?php else: ?>
                    <span class="text-muted small">Ẩn (test chấm)</span>
                <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="text-muted small">AC = Accepted (đúng) | WA = Wrong Answer (sai) | TLE = Time Limit Exceeded (quá giờ) | MLE = Memory Limit Exceeded (tràn bộ nhớ) | RE = Runtime Error | CE = Compile Error (biên dịch) | OLE = Output Limit Exceeded (vượt giới hạn đầu ra)</p>
    <?php elseif ($asg['grading_mode'] === 'auto'): ?>
        <p class="text-muted">Bài này chưa có test case nên chưa có kết quả chấm.</p>
    <?php endif; ?>

    <?php if ($co_xem_truoc && trim($code_hien_tai) !== ''): ?>
        <h6 class="mt-3">Trang của bạn (lần nộp hiện tại)</h6>
        <?= preview_iframe($asg['language'], $code_hien_tai, $tpl_css, 'width:100%; height:360px; border:1px solid #dee2e6; background:#fff;') ?>
    <?php endif; ?>
</div></div>
<?php endif; ?>

<!-- LỊCH SỬ CÁC LẦN NỘP (chỉ hiện khi đã nộp từ 2 lần trở lên) -->
<?php if ($sub && count($lich_su) > 1): ?>
<div class="card mb-3" id="lichsu"><div class="card-body">
    <h5>Lịch sử các lần nộp</h5>
    <table class="table table-sm table-bordered mb-0">
        <thead class="table-dark">
            <tr>
                <th>Lần</th><th>Nộp lúc</th>
                <?php if ($asg['grading_mode'] === 'auto'): ?><th>Điểm tự động</th><th>Kết quả các test</th><?php endif; ?>
                <th>Điểm GV chấm</th><th></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($lich_su as $h):
            $la_moi = (int)$h['attempt_no'] === $lan_moi;
            if ($la_moi) {   // lần mới nhất: lấy theo dữ liệu hiện tại
                $d_auto = $tong_diem;
                $d_max  = $results ? array_sum(array_column($results, 'points')) : null;
                $tt     = $results ? tom_tat_trang_thai(array_column($results, 'status')) : '';
                $d_tay  = $mg ? $mg['score'] : null;
            } else {         // lần cũ: dữ liệu đã chụp lại lúc nộp lại
                $d_auto = $h['auto_score'];
                $d_max  = $h['max_score'];
                $tt     = (string)$h['summary'];
                $d_tay  = $h['manual_score'];
            }
        ?>
            <tr class="<?= $la_moi ? 'table-primary' : '' ?>">
                <td>
                    <?= (int)$h['attempt_no'] ?>
                    <?php if ($la_moi): ?><span class="badge bg-primary">Hiện tại</span><?php endif; ?>
                </td>
                <td><?= date('d/m/Y H:i:s', strtotime($h['submitted_at'])) ?></td>
                <?php if ($asg['grading_mode'] === 'auto'): ?>
                    <td>
                        <?php if ($d_auto !== null): ?>
                            <strong><?= $fmt($d_auto) ?></strong>
                            <?php if ($d_max !== null && (float)$d_max > 0): ?>
                                <span class="text-muted">/ <?= $fmt($d_max) ?></span>
                            <?php endif; ?>
                        <?php else: ?>-<?php endif; ?>
                    </td>
                    <td><?= $tt !== '' ? htmlspecialchars($tt) : '<span class="text-muted">-</span>' ?></td>
                <?php endif; ?>
                <td>
                    <?php if ($d_tay !== null): ?>
                        <strong><?= $fmt($d_tay) ?></strong>
                    <?php else: ?>-<?php endif; ?>
                </td>
                <td>
                    <a class="btn btn-sm btn-outline-primary"
                       href="/chamdiem/student/view_assignment.php?id=<?= $id ?>&attempt=<?= (int)$h['attempt_no'] ?>#code-lan-nop">Xem code</a>
                </td>
            </tr>
            <?php if (!$la_moi && trim((string)$h['manual_comment']) !== ''): ?>
            <tr>
                <td></td>
                <td colspan="<?= $asg['grading_mode'] === 'auto' ? 5 : 3 ?>" class="small text-muted">
                    <strong>Nhận xét của giáo viên (lần <?= (int)$h['attempt_no'] ?>):</strong>
                    <?= nl2br(htmlspecialchars($h['manual_comment'])) ?>
                </td>
            </tr>
            <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="text-muted small mt-2 mb-0">
        Điểm chính thức của bài này là điểm của lần nộp <strong>hiện tại</strong>.
        Điểm của các lần cũ là điểm tại thời điểm chúng bị thay thế.
    </p>

    <?php if ($xem_code !== null): ?>
        <div id="code-lan-nop" class="mt-3">
            <h6>Code của lần nộp <?= $xem_lan ?>
                <?php if ($xem_lan === $lan_moi): ?><span class="badge bg-primary">Hiện tại</span><?php endif; ?>
            </h6>
            <pre class="bg-light p-3" style="max-height:400px; overflow:auto;"><code><?= htmlspecialchars($xem_code) ?></code></pre>
            <?php if ($co_xem_truoc && trim($xem_code) !== ''): ?>
                <p class="text-muted small mb-1">Xem trước lần nộp <?= $xem_lan ?> (khung cách ly, tắt JavaScript và biểu mẫu):</p>
                <?= preview_iframe($asg['language'], $xem_code, $tpl_css, 'width:100%; height:360px; border:1px solid #dee2e6; background:#fff;') ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div></div>
<?php endif; ?>

<a href="/chamdiem/student/assignments.php" class="btn btn-outline-secondary">← Danh sách bài tập</a>

<!-- KHỞI TẠO MARKDOWN VÀ CODEMIRROR -->
<script>
let editor = null;

// Hàm thiết lập tính năng Xem trước Trực tiếp (Live Preview) cho HTML/CSS
window.setupLivePreview = function () {
    const P = <?= json_encode(preview_parts($asg['language'], $tpl_css), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;
    const frame = document.getElementById('khungXemTruoc');
    if (!frame) return;
    
    let timer = null;

    function dung(code) {
        if (P.strip_doctype) code = code.replace(/^\s*<!DOCTYPE[^>]*>/i, '');
        if (P.escape_style)  code = code.replace(/<\/style/gi, '<\\/style');
        return P.head + code + P.tail;
    }
    
    if (editor) {
        function capNhat() { frame.srcdoc = dung(editor.getValue()); }
        editor.on('change', function () {
            clearTimeout(timer);
            timer = setTimeout(capNhat, 300);
        });
        capNhat();
    } else {
        const staticCode = <?= json_encode($code_hien_tai) ?>;
        frame.srcdoc = dung(staticCode);
    }
};

document.addEventListener("DOMContentLoaded", function() {
    // 1. Render Markdown & KaTeX cho Đề bài
    const rawDesc = document.getElementById('raw-description');
    const renderDiv = document.getElementById('rendered-description');
    if (rawDesc && renderDiv) {
        const text = rawDesc.textContent;
        if (text.trim() !== '') {
            if (typeof marked !== 'undefined' && typeof DOMPurify !== 'undefined') {
                // Markdown có thể chứa HTML do giáo viên nhập: không chèn trực tiếp vào DOM.
                renderDiv.innerHTML = DOMPurify.sanitize(marked.parse(text));
            } else {
                // Fail closed nếu CDN bị chặn hoặc mất mạng.
                renderDiv.textContent = text;
            }
            if (typeof renderMathInElement === 'function') renderMathInElement(renderDiv, {
                delimiters: [
                    {left: '$$', right: '$$', display: true},
                    {left: '\\[', right: '\\]', display: true},
                    {left: '$', right: '$', display: false},
                    {left: '\\(', right: '\\)', display: false}
                ],
                throwOnError: false
            });
        }
    }

    // 2. Khởi tạo CodeMirror thay thế cho Textarea
    const ta = document.getElementById('source_code');
    if (ta) {
        const lang = '<?= $asg['language'] ?>';
        const modeMap = {'python': 'python', 'cpp': 'text/x-c++src', 'html': 'htmlmixed', 'css': 'css'};
        editor = CodeMirror.fromTextArea(ta, {
            mode: modeMap[lang] || 'text/plain',
            theme: 'dracula',
            lineNumbers: true,
            autoCloseBrackets: true,
            matchBrackets: true,
            indentUnit: 4,
            tabSize: 4,
            lineWrapping: true
        });
        editor.setSize(null, '400px');
    }

    // 3. Kích hoạt Live Preview nếu bài là HTML/CSS
    if (typeof setupLivePreview === 'function') setupLivePreview();
});
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>