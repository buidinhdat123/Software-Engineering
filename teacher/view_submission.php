<?php
// =============================================
// XEM / CHẤM MỘT BÀI NỘP (giáo viên): chấm lại tự động, chấm tay, ghi đè điểm
// + Khối "Các lần nộp": lịch sử mọi lần nộp của học sinh cho bài này, xem code từng lần
//   (?submission_id=5&attempt=2). Các lần cũ chỉ để XEM; chấm điểm / chấm lại chỉ áp dụng
//   cho lần nộp hiện tại.
// Yêu cầu CSDL: bảng submission_history, cột assignments.html_template (xem chamdiem.sql)
//
// PHÂN QUYỀN: chỉ mở được bài nộp thuộc phạm vi của mình = bài tập do mình tạo VÀ học sinh thuộc lớp mình
//   phụ trách (quản trị viên: tất cả). Kiểm tra ngay đầu trang nên bao trùm xem, chấm, chấm lại, bỏ điểm,
//   xem code các lần nộp (GET lẫn POST). Nút "Bài chưa chấm kế tiếp" cũng chỉ duyệt trong phạm vi đó.
//
// Xem trước bài HTML/CSS (includes/preview.php): khung cách ly, tắt JavaScript, không tải tài nguyên ngoài.
//   Bài CSS được áp lên trang HTML mẫu của bài tập. Áp dụng cho lần nộp hiện tại và các lần nộp cũ.
// Chấm liền tay (bài chấm tay): nút "Bài chưa chấm kế tiếp" và "Lưu & bài kế tiếp"
//   chuyển sang bài chưa có điểm kế tiếp của CÙNG bài tập (cũ nhất lên trước, hết thì quay lại từ đầu).
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');
require_once __DIR__ . '/../judge/judge.php';
require_once __DIR__ . '/../includes/preview.php';
$u = current_user();

const MANUAL_MAX_SCORE = 10;   // điểm tối đa khi chấm tay (bài HTML/CSS) - thang 10

/** Các bài nộp CHƯA có điểm chấm tay của một bài tập (trừ bài đang xem), cũ nhất lên trước. */
function bai_chua_cham_khac(PDO $pdo, $aid, $sid) {
    $q = $pdo->prepare(
        "SELECT s.id, s.submitted_at
         FROM submissions s
         JOIN users u ON u.id = s.student_id AND u.role = 'student'
         LEFT JOIN manual_grades mg ON mg.assignment_id = s.assignment_id AND mg.student_id = s.student_id
         WHERE s.assignment_id = ? AND mg.id IS NULL AND s.id <> ?
           AND " . loc_lop_sql('u.class_id') . "
         ORDER BY s.submitted_at ASC, s.id ASC"
    );
    $q->execute([$aid, $sid]);
    return $q->fetchAll();
}

/** Chọn bài kế tiếp: bài chưa chấm đứng sau bài hiện tại theo giờ nộp; hết thì quay lại bài cũ nhất. */
function chon_bai_ke_tiep(array $ds, $submitted_at, $sid) {
    foreach ($ds as $r) {
        if ($r['submitted_at'] > $submitted_at
            || ($r['submitted_at'] === $submitted_at && (int)$r['id'] > (int)$sid)) {
            return (int)$r['id'];
        }
    }
    return $ds ? (int)$ds[0]['id'] : null;
}

$sid = (int)($_GET['submission_id'] ?? 0);
require_quyen_bai_nop($sid);   // bài nộp không tồn tại hoặc ngoài phạm vi của mình -> 403, dừng ngay
$stmt = $pdo->prepare(
    "SELECT s.*, a.title, a.language, a.grading_mode, a.html_template, a.description, a.id AS aid,
            us.fullname, us.username, c.name AS ten_lop
     FROM submissions s
     JOIN assignments a ON a.id = s.assignment_id
     JOIN users us ON us.id = s.student_id
     LEFT JOIN classes c ON c.id = us.class_id
     WHERE s.id = ?"
);
$stmt->execute([$sid]);
$sub = $stmt->fetch();
if (!$sub) die('Bài nộp không tồn tại!');
$co_quyen_cham = duoc_sua_diem_bai_nop($sid);

// Tổng điểm các test case = điểm tối đa của bài tự động
$stmt = $pdo->prepare("SELECT COALESCE(SUM(points),0) FROM testcases WHERE assignment_id=?");
$stmt->execute([$sub['aid']]);
$diem_toi_da = (float)$stmt->fetchColumn();
$max_nhap = $sub['grading_mode'] === 'auto'
    ? ($diem_toi_da > 0 ? $diem_toi_da : 100)
    : MANUAL_MAX_SCORE;

// ---- XỬ LÝ POST (Post/Redirect/Get) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('csrf_verify')) csrf_verify();
    $action = $_POST['action'] ?? '';
    if (in_array($action, ['rejudge', 'grade', 'ungrade'], true)) {
        require_quyen_sua_diem($sid); // POST trực tiếp cũng bị chặn
    }
    $chuyen_den = null;   // nếu đặt thì chuyển tới đây thay vì ở lại trang này

    // ---- CHẤM LẠI (chạy lại engine chấm tự động) - chỉ áp dụng cho lần nộp hiện tại ----
    if ($action === 'rejudge') {
        if ($sub['grading_mode'] !== 'auto') {
            $_SESSION['flash'] = ['danger', 'Bài chấm tay không có chấm tự động!'];
        } else {
            try {
                judge_submission($pdo, $sid);
                $_SESSION['flash'] = ['success', 'Đã chấm lại bài này!'];
            } catch (Throwable $e) {
                $_SESSION['flash'] = ['danger', 'Chấm lại gặp lỗi, hãy kiểm tra Python/g++ trên máy chủ và thử lại!'];
            }
        }
    }

    // ---- LƯU ĐIỂM CHẤM TAY / OVERRIDE ----
    if ($action === 'grade') {
        $raw     = trim((string)($_POST['score'] ?? ''));
        $comment = trim($_POST['comment'] ?? '');
        if (!is_numeric($raw)) {
            $_SESSION['flash'] = ['danger', 'Điểm phải là số!'];
        } elseif ((float)$raw < 0 || (float)$raw > $max_nhap) {
            $_SESSION['flash'] = ['danger', 'Điểm phải từ 0 đến ' . rtrim(rtrim(number_format($max_nhap, 2), '0'), '.') . '!'];
        } elseif (mb_strlen($comment) > 2000) {
            $_SESSION['flash'] = ['danger', 'Nhận xét tối đa 2000 ký tự!'];
        } else {
            // UPSERT: chấm lại thì ghi đè
            $pdo->prepare(
                "INSERT INTO manual_grades (assignment_id, student_id, score, comment, graded_by)
                 VALUES (?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE score=VALUES(score), comment=VALUES(comment), graded_by=VALUES(graded_by)"
            )->execute([$sub['aid'], $sub['student_id'], round((float)$raw, 2), $comment, $u['id']]);
            $_SESSION['flash'] = ['success', $sub['grading_mode'] === 'auto'
                ? 'Đã lưu điểm chấm tay (ghi đè điểm tự động)!' : 'Đã lưu điểm và nhận xét!'];

            // "Lưu & bài kế tiếp" (chỉ bài chấm tay): sang bài chưa chấm kế tiếp, hết bài thì về danh sách
            if (!empty($_POST['next']) && $sub['grading_mode'] === 'manual') {
                $ke_tiep = chon_bai_ke_tiep(bai_chua_cham_khac($pdo, $sub['aid'], $sid), $sub['submitted_at'], $sid);
                if ($ke_tiep) {
                    $_SESSION['flash'] = ['success', 'Đã lưu điểm và nhận xét bài trước. Đây là bài chưa chấm kế tiếp.'];
                    $chuyen_den = '/chamdiem/teacher/view_submission.php?submission_id=' . $ke_tiep;
                } else {
                    $_SESSION['flash'] = ['success', 'Đã lưu điểm. Không còn bài nào chưa chấm trong bài tập này!'];
                    $chuyen_den = '/chamdiem/teacher/assignment_submissions.php?assignment_id=' . $sub['aid'];
                }
            }
        }
    }

    // ---- XÓA ĐIỂM CHẤM TAY (quay về điểm tự động) ----
    if ($action === 'ungrade') {
        $pdo->prepare("DELETE FROM manual_grades WHERE assignment_id=? AND student_id=?")
            ->execute([$sub['aid'], $sub['student_id']]);
        $_SESSION['flash'] = ['success', 'Đã bỏ điểm chấm tay!'];
    }

    header('Location: ' . ($chuyen_den ?? '/chamdiem/teacher/view_submission.php?submission_id=' . $sid));
    exit;
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Điểm hiện tại: ưu tiên chấm tay
$stmt = $pdo->prepare("SELECT * FROM manual_grades WHERE assignment_id=? AND student_id=?");
$stmt->execute([$sub['aid'], $sub['student_id']]);
$mg = $stmt->fetch();

// Kết quả chấm tự động (nếu có)
$stmt = $pdo->prepare(
    "SELECT r.*, t.label, t.points FROM submission_results r
     JOIN testcases t ON t.id = r.testcase_id WHERE r.submission_id=? ORDER BY t.id"
);
$stmt->execute([$sid]);
$results = $stmt->fetchAll();
$diem_tu_dong = $results ? array_sum(array_column($results, 'earned_points')) : null;

// Code nguồn để hiển thị (bài cũ có thể lưu bằng file)
$code = (string)($sub['source_code'] ?? '');
if ($code === '' && !empty($sub['file_path'])) {
    $code = (string)@file_get_contents(__DIR__ . '/../' . $sub['file_path']);
}

// ---- Các lần nộp (lịch sử) ----
$lan_moi = max(1, (int)($sub['attempts'] ?? 1));
$lich_su = [];
try {
    $stmt = $pdo->prepare("SELECT * FROM submission_history WHERE submission_id=? ORDER BY attempt_no DESC");
    $stmt->execute([$sid]);
    $lich_su = $stmt->fetchAll();
} catch (Throwable $e) {
    $lich_su = [];   // chưa tạo bảng submission_history -> không hiện khối lịch sử
}
if ($lich_su) {
    // Dữ liệu cũ có thể chưa có dòng cho lần mới nhất -> bổ sung từ bài nộp hiện tại
    $co_dong_moi = false;
    foreach ($lich_su as $h) {
        if ((int)$h['attempt_no'] === $lan_moi) { $co_dong_moi = true; break; }
    }
    if (!$co_dong_moi) {
        array_unshift($lich_su, [
            'attempt_no' => $lan_moi, 'submitted_at' => $sub['submitted_at'], 'source_code' => $code,
            'auto_score' => null, 'max_score' => null, 'summary' => null,
            'manual_score' => null, 'manual_comment' => null,
        ]);
    }
}

// ---- Xem code của một lần nộp (?attempt=N), chỉ xem ----
$xem_lan = (int)($_GET['attempt'] ?? 0);
$xem_code = null;
$xem_cu   = false;   // true nếu đang xem lần cũ (không phải lần hiện tại)
if ($xem_lan > 0) {
    foreach ($lich_su as $h) {
        if ((int)$h['attempt_no'] === $xem_lan) {
            $xem_cu   = $xem_lan !== $lan_moi;
            $xem_code = $xem_cu ? (string)$h['source_code'] : $code;
            break;
        }
    }
}

// Bài chấm tay: các bài khác chưa chấm + bài kế tiếp
$ds_chua_cham = [];
$ke_tiep_id   = null;
if ($sub['grading_mode'] === 'manual') {
    $ds_chua_cham = array_values(array_filter(
        bai_chua_cham_khac($pdo, $sub['aid'], $sid),
        fn($r) => duoc_sua_diem_bai_nop((int)$r['id'])
    ));
    $ke_tiep_id   = chon_bai_ke_tiep($ds_chua_cham, $sub['submitted_at'], $sid);
}

// Xem trước HTML/CSS: bài CSS dùng trang HTML mẫu của bài tập (chưa có thì dùng trang mẫu có sẵn)
$co_xem_truoc = preview_supported($sub['language']);
$tpl_css      = $sub['html_template'] ?? null;
$thieu_mau    = $sub['language'] === 'css' && trim((string)$tpl_css) === '';

$fmt   = fn($n) => rtrim(rtrim(number_format((float)$n, 2), '0'), '.');
$badge = ['AC'=>'success', 'WA'=>'danger', 'TLE'=>'warning', 'MLE'=>'warning text-dark', 'RE'=>'dark', 'CE'=>'secondary', 'OLE'=>'warning text-dark'];
$diem_chinh_thuc = $mg ? $mg['score'] : $diem_tu_dong;
// P1-04: Giáo viên ghi đè trên bài auto cũng dùng thang điểm test case.
$diem_quy_doi = $diem_chinh_thuc === null ? null
    : ($sub['grading_mode'] === 'manual' ? (float)$diem_chinh_thuc
        : ($diem_toi_da > 0 ? (float)$diem_chinh_thuc / $diem_toi_da * 10 : null));

// "AC 3 · WA 1" từ danh sách trạng thái (cho lần mới nhất lấy từ kết quả hiện tại)
$tom_tat = function (array $statuses) {
    $dem = array_count_values($statuses);
    $parts = [];
    foreach (['AC', 'WA', 'TLE', 'MLE', 'RE', 'CE', 'OLE'] as $k) {
        if (!empty($dem[$k])) $parts[] = "$k {$dem[$k]}";
    }
    return implode(' · ', $parts);
};

// Map ngôn ngữ của DB sang ngôn ngữ của highlight.js
$hl_lang = [
    'python' => 'python',
    'cpp'    => 'cpp',
    'html'   => 'html',
    'css'    => 'css'
][$sub['language']] ?? 'plaintext';

$page_title = 'Bài nộp - ' . $sub['title'];
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<!-- THƯ VIỆN BỔ SUNG: Highlight.js, Marked.js, KaTeX -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/styles/atom-one-dark.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.css">
<style>
    /* Chỉnh sửa giao diện Highlight.js và Markdown */
    .hljs { border-radius: 0.375rem; border: 1px solid #dee2e6; font-size: 15px; font-family: 'Consolas', 'Monaco', monospace; padding: 1.25rem !important; }
    
    .markdown-render img { max-width: 100%; height: auto; border-radius: 4px; }
    .markdown-render table { width: 100%; margin-bottom: 1rem; color: #212529; border-collapse: collapse; }
    .markdown-render th, .markdown-render td { padding: 0.5rem; vertical-align: top; border: 1px solid #dee2e6; }
    .markdown-render th { background-color: #f8f9fa; }
    .markdown-render pre { background: #f8f9fa; padding: 10px; border-radius: 4px; overflow-x: auto; }
    .markdown-render code { color: #d63384; word-wrap: break-word; font-family: monospace; }
    .markdown-render pre code { color: inherit; }
</style>
<script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.9.0/highlight.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/contrib/auto-render.min.js"></script>

<h3>Bài nộp — <?= htmlspecialchars($sub['title']) ?></h3>
<p>
    <strong><?= htmlspecialchars($sub['fullname']) ?></strong>
    (<?= htmlspecialchars($sub['username']) ?> — Lớp <?= htmlspecialchars($sub['ten_lop'] ?? '-') ?>)
    · Nộp lúc <?= date('d/m/Y H:i:s', strtotime($sub['submitted_at'])) ?>
    <?php if (isset($sub['attempts'])): ?>(lần <?= (int)$sub['attempts'] ?>)<?php endif; ?>
</p>

<?php if ($sub['grading_mode'] === 'manual'): ?>
<p>
    <span class="badge bg-<?= $ds_chua_cham ? 'danger' : 'success' ?>">
        <?= $ds_chua_cham ? 'Còn ' . count($ds_chua_cham) . ' bài khác chưa chấm' : 'Không còn bài nào khác chưa chấm' ?>
    </span>
    <?php if ($ke_tiep_id): ?>
        <a class="btn btn-sm btn-outline-primary ms-2"
           href="/chamdiem/teacher/view_submission.php?submission_id=<?= $ke_tiep_id ?>">Bài chưa chấm kế tiếp &rarr;</a>
    <?php endif; ?>
</p>
<?php endif; ?>

<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash[0]) ?>"><?= htmlspecialchars($flash[1]) ?></div>
<?php endif; ?>

<!-- ĐỀ BÀI (Hỗ trợ Markdown & KaTeX) - Giúp GV nhắc lại đề bài đang chấm -->
<div class="accordion mb-3" id="accordionDeBai">
    <div class="accordion-item">
        <h2 class="accordion-header" id="headingDeBai">
            <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-toggle="collapse" data-bs-target="#collapseDeBai" aria-expanded="false" aria-controls="collapseDeBai">
                Xem lại mô tả đề bài
            </button>
        </h2>
        <div id="collapseDeBai" class="accordion-collapse collapse" aria-labelledby="headingDeBai" data-bs-parent="#accordionDeBai">
            <div class="accordion-body">
                <div id="raw-description" style="display: none;"><?= htmlspecialchars($sub['description'] ?? '') ?></div>
                <div id="rendered-description" class="markdown-render"></div>
            </div>
        </div>
    </div>
</div>

<!-- THẺ ĐIỂM -->
<div class="row mb-3">
    <?php if ($sub['grading_mode'] === 'auto'): ?>
    <div class="col-md-4">
        <div class="card <?= $mg ? '' : 'border-success' ?>">
            <div class="card-body text-center">
                <h6 class="text-muted">Điểm tự động</h6>
                <h3><?= $diem_tu_dong !== null ? $fmt($diem_tu_dong) : '-' ?>
                    <?php if ($diem_toi_da > 0): ?><small class="text-muted fs-6">/ <?= $fmt($diem_toi_da) ?></small><?php endif; ?></h3>
            </div>
        </div>
    </div>
    <?php endif; ?>
    <div class="col-md-4">
        <div class="card <?= $mg ? 'border-warning' : '' ?>">
            <div class="card-body text-center">
                <h6 class="text-muted"><?= $sub['grading_mode'] === 'auto' ? 'Điểm chấm tay (override)' : 'Điểm chấm tay' ?></h6>
                <?php if ($mg): ?>
                    <h3 class="text-warning"><?= $fmt($mg['score']) ?>/<?= $fmt($sub['grading_mode'] === 'auto' ? $diem_toi_da : MANUAL_MAX_SCORE) ?></h3>
                <?php else: ?>
                    <h3 class="text-muted">—</h3>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card bg-dark text-white">
            <div class="card-body text-center">
                <h6>Điểm chính thức</h6>
                <h3><?= $diem_chinh_thuc !== null ? $fmt($diem_chinh_thuc) . '/' . $fmt($sub['grading_mode'] === 'auto' ? $diem_toi_da : MANUAL_MAX_SCORE) : '-' ?></h3>
                <?php if ($diem_chinh_thuc !== null): ?>
                    <div class="small">Thang 10: <?= $diem_quy_doi !== null ? $fmt($diem_quy_doi) . '/10' : 'Chưa xác định' ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- CODE CỦA HS (lần nộp hiện tại) với Highlight.js -->
<div class="card mb-3"><div class="card-body">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h5>Code học sinh <span class="badge bg-primary"><?= strtoupper($sub['language']) ?></span>
            <?php if ($lich_su && count($lich_su) > 1): ?>
                <span class="badge bg-secondary">Lần <?= $lan_moi ?> (hiện tại)</span>
            <?php endif; ?>
        </h5>
        <button class="btn btn-sm btn-outline-secondary" onclick="copyCode('code-block-hien-tai')">Copy</button>
    </div>
    
    <pre class="mb-0" style="max-height:500px; overflow:auto;"><code id="code-block-hien-tai" class="language-<?= $hl_lang ?>"><?= htmlspecialchars($code) ?></code></pre>
</div></div>

<!-- XEM TRƯỚC HTML / CSS (khung cách ly, tắt script, không tải tài nguyên ngoài) -->
<?php if ($co_xem_truoc && trim($code) !== ''): ?>
<div class="card mb-3"><div class="card-body">
    <h5>Xem trước trang <?= $sub['language'] === 'css' ? '(CSS áp lên trang HTML mẫu)' : 'HTML' ?></h5>
    <p class="text-muted small mb-2">
        Hiển thị trong khung cách ly: JavaScript và biểu mẫu bị tắt, ảnh/CSS từ internet không tải
        (chỉ ảnh nhúng dạng <code>data:</code> hiện). Cần xem kỹ thì đối chiếu với code ở trên.
    </p>
    <?php if ($thieu_mau): ?>
        <div class="alert alert-warning py-2 small">
            Bài tập này chưa có trang HTML mẫu nên đang dùng trang mẫu chung của hệ thống.
            Bạn có thể bổ sung ở <a href="/chamdiem/teacher/assignments.php?edit=<?= (int)$sub['aid'] ?>">Quản lý bài tập</a>.
        </div>
    <?php endif; ?>
    <?= preview_iframe($sub['language'], $code, $tpl_css) ?>
</div></div>
<?php endif; ?>

<!-- KẾT QUẢ CHẤM TỰ ĐỘNG -->
<?php if ($sub['grading_mode'] === 'auto'): ?>
<div class="card mb-3"><div class="card-body">
    <h5>Kết quả chấm tự động</h5>
    <?php if ($results): ?>
    <table class="table table-sm table-bordered">
        <thead class="table-dark">
            <tr><th>#</th><th>Nhãn</th><th>Trạng thái</th><th>Điểm</th><th>Output</th></tr>
        </thead>
        <tbody>
        <?php foreach ($results as $i => $r): ?>
            <tr>
                <td><?= $i + 1 ?></td>
                <td><span class="badge bg-info text-dark"><?= htmlspecialchars($r['label']) ?></span></td>
                <td><span class="badge bg-<?= $badge[$r['status']] ?? 'secondary' ?>"><?= htmlspecialchars($r['status']) ?></span></td>
                <td><?= $fmt($r['earned_points']) ?>/<?= $fmt($r['points']) ?></td>
                <td><pre class="bg-light p-1 mb-0" style="max-height:100px; overflow:auto;"><?= htmlspecialchars(mb_substr((string)$r['actual_output'], 0, 1000)) ?></pre></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?>
        <p class="text-muted">Chưa có kết quả chấm (bài chưa có test case hoặc chưa được chấm).</p>
    <?php endif; ?>
    <?php if ($co_quyen_cham): ?>
    <form method="POST" class="d-inline">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <input type="hidden" name="action" value="rejudge">
        <button class="btn btn-outline-primary btn-sm"
            onclick="return confirm('Chấm lại bài này? (Hữu ích khi GV sửa test case sau khi HS đã nộp)')">Chấm lại</button>
    </form>
    <?php endif; ?>
</div></div>
<?php endif; ?>

<!-- CÁC LẦN NỘP (chỉ hiện khi học sinh đã nộp từ 2 lần trở lên) -->
<?php if (count($lich_su) > 1): ?>
<div class="card mb-3" id="lichsu"><div class="card-body">
    <h5>Các lần nộp
        <span class="badge bg-dark"><?= count($lich_su) ?> lần</span>
    </h5>
    <table class="table table-sm table-bordered mb-0">
        <thead class="table-dark">
            <tr>
                <th>Lần</th><th>Giờ nộp</th>
                <?php if ($sub['grading_mode'] === 'auto'): ?><th>Điểm tự động</th><th>Tóm tắt các test</th><?php endif; ?>
                <th>Điểm GV chấm</th><th></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($lich_su as $h):
            $la_moi = (int)$h['attempt_no'] === $lan_moi;
            if ($la_moi) {   // lần hiện tại: lấy theo dữ liệu đang có
                $d_auto = $diem_tu_dong;
                $d_max  = $results ? array_sum(array_column($results, 'points')) : null;
                $tt     = $results ? $tom_tat(array_column($results, 'status')) : '';
                $d_tay  = $mg ? $mg['score'] : null;
                $nx     = $mg ? (string)$mg['comment'] : '';
            } else {         // lần cũ: dữ liệu đã lưu lúc bị thay thế
                $d_auto = $h['auto_score'];
                $d_max  = $h['max_score'];
                $tt     = (string)$h['summary'];
                $d_tay  = $h['manual_score'];
                $nx     = (string)$h['manual_comment'];
            }
            $dang_xem = $xem_code !== null && $xem_lan === (int)$h['attempt_no'];
        ?>
            <tr class="<?= $la_moi ? 'table-primary' : '' ?>">
                <td>
                    <?= (int)$h['attempt_no'] ?>
                    <?php if ($la_moi): ?><span class="badge bg-primary">Hiện tại</span><?php endif; ?>
                </td>
                <td><?= date('d/m/Y H:i:s', strtotime($h['submitted_at'])) ?></td>
                <?php if ($sub['grading_mode'] === 'auto'): ?>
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
                    <a class="btn btn-sm <?= $dang_xem ? 'btn-primary' : 'btn-outline-primary' ?>"
                       href="/chamdiem/teacher/view_submission.php?submission_id=<?= $sid ?>&attempt=<?= (int)$h['attempt_no'] ?>#code-lan-nop">Xem code</a>
                </td>
            </tr>
            <?php if (trim($nx) !== ''): ?>
            <tr>
                <td></td>
                <td colspan="<?= $sub['grading_mode'] === 'auto' ? 5 : 3 ?>" class="small text-muted">
                    <strong>Nhận xét GV (lần <?= (int)$h['attempt_no'] ?>):</strong>
                    <?= nl2br(htmlspecialchars($nx)) ?>
                </td>
            </tr>
            <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
    <p class="text-muted small mt-2 mb-0">
        Các lần cũ chỉ để xem: điểm là điểm tại thời điểm chúng bị thay thế. Chấm điểm và "Chấm lại"
        chỉ áp dụng cho lần nộp hiện tại (lần <?= $lan_moi ?>), cũng là lần được tính điểm chính thức.
    </p>

    <?php if ($xem_code !== null): ?>
        <div id="code-lan-nop" class="mt-3">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6>Code của lần nộp <?= $xem_lan ?>
                    <?php if ($xem_cu): ?>
                        <span class="badge bg-secondary">Lần cũ — chỉ xem</span>
                    <?php else: ?>
                        <span class="badge bg-primary">Hiện tại</span>
                    <?php endif; ?>
                </h6>
                <button class="btn btn-sm btn-outline-secondary" onclick="copyCode('code-block-lan-cu')">Copy</button>
            </div>
            
            <pre class="mb-0" style="max-height:400px; overflow:auto;"><code id="code-block-lan-cu" class="language-<?= $hl_lang ?>"><?= htmlspecialchars($xem_code) ?></code></pre>
            
            <?php if ($xem_cu && $co_xem_truoc && trim($xem_code) !== ''): ?>
                <p class="text-muted small mb-1 mt-3">Xem trước lần nộp <?= $xem_lan ?> (khung cách ly, tắt JavaScript và biểu mẫu):</p>
                <?= preview_iframe($sub['language'], $xem_code, $tpl_css, 'width:100%; height:360px; border:1px solid #dee2e6; background:#fff;') ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</div></div>
<?php endif; ?>

<!-- FORM CHẤM TAY / OVERRIDE (áp dụng cho lần nộp hiện tại) -->
<?php if ($co_quyen_cham): ?>
<div class="card mb-3"><div class="card-body">
    <h5><?= $sub['grading_mode'] === 'auto' ? 'Chấm tay / Ghi đè điểm' : 'Chấm điểm' ?></h5>
    <form method="POST" class="row g-2 align-items-end">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <input type="hidden" name="action" value="grade">
        <div class="col-md-2">
            <label class="form-label">Điểm (0–<?= $fmt($max_nhap) ?>)</label>
            <input type="number" name="score" class="form-control" step="0.25" min="0" max="<?= $max_nhap ?>"
                   value="<?= $mg ? $fmt($mg['score']) : ($diem_tu_dong !== null ? $fmt($diem_tu_dong) : '') ?>" required>
        </div>
        <div class="col-md-6">
            <label class="form-label">Nhận xét</label>
            <input type="text" name="comment" class="form-control" maxlength="2000"
                   value="<?= $mg ? htmlspecialchars((string)$mg['comment']) : '' ?>"
                   placeholder="VD: Thuật toán đúng nhưng chưa tối ưu...">
        </div>
        <div class="col-md-4 d-flex flex-wrap gap-1">
            <button class="btn btn-warning">Lưu điểm</button>
            <?php if ($sub['grading_mode'] === 'manual'): ?>
                <button class="btn btn-success" name="next" value="1">Lưu &amp; bài kế tiếp</button>
            <?php endif; ?>
            <?php if ($mg): ?>
            <button type="submit" form="form-ungrade" class="btn btn-outline-danger"
                onclick="return confirm('Bỏ điểm chấm tay<?= $sub['grading_mode'] === 'auto' ? ' và quay về điểm tự động' : '' ?>?')">
                <?= $sub['grading_mode'] === 'auto' ? 'Bỏ override' : 'Xóa điểm' ?></button>
            <?php endif; ?>
        </div>
    </form>
    <form id="form-ungrade" method="POST">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <input type="hidden" name="action" value="ungrade">
    </form>
</div></div>
<?php else: ?>
<div class="alert alert-info">Bạn được xem bài nộp này nhưng chỉ có quyền chấm và sửa điểm ở lớp được phân công.</div>
<?php endif; ?>

<a href="/chamdiem/teacher/assignment_submissions.php?assignment_id=<?= $sub['aid'] ?>"
   class="btn btn-outline-secondary">← Danh sách bài nộp</a>

<!-- KHỞI TẠO HIGHLIGHT.JS, MARKDOWN & COPY CODE -->
<script>
document.addEventListener("DOMContentLoaded", function() {
    // 1. Kích hoạt Highlight.js cho tất cả khối code
    hljs.highlightAll();

    // 2. Render Markdown & KaTeX cho Đề bài
    const rawDesc = document.getElementById('raw-description');
    const renderDiv = document.getElementById('rendered-description');
    if (rawDesc && renderDiv) {
        const text = rawDesc.textContent;
        if (text.trim() !== '') {
            renderDiv.innerHTML = marked.parse(text);
            renderMathInElement(renderDiv, {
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
});

// 3. Tính năng Copy Code nhanh cho giáo viên
function copyCode(elementId) {
    const el = document.getElementById(elementId);
    if (!el) return;
    
    // Copy nội dung (loại bỏ các thẻ HTML sinh ra bởi Highlight.js nếu có)
    const textToCopy = el.textContent || el.innerText;
    
    navigator.clipboard.writeText(textToCopy).then(() => {
        alert("Đã copy code vào bộ nhớ tạm!");
    }).catch(err => {
        alert("Lỗi khi copy: " + err);
    });
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>