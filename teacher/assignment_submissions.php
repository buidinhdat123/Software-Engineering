<?php
// =============================================
// BÀI NỘP CỦA MỘT BÀI TẬP (giáo viên)
// - Liệt kê học sinh của các lớp được giao + bài nộp + điểm
// - CHẤM LẠI HÀNG LOẠT: chạy lại engine chấm tự động cho tất cả bài nộp
//   (hoặc chỉ lớp đang lọc). Điểm chấm tay (ghi đè) của giáo viên được giữ nguyên.
// - Bài CHẤM TAY: bộ lọc "Chỉ hiện bài chưa chấm" (?chua_cham=1), huy hiệu số bài chưa chấm,
//   và nút "Bắt đầu chấm" mở bài chưa chấm cũ nhất (từ đó dùng "Lưu & bài kế tiếp" để chấm liền tay)
// - PHÂN QUYỀN: chỉ giáo viên tạo bài tập đó (hoặc quản trị viên) mới mở được trang; danh sách học sinh, bộ lọc lớp
//   và "chấm lại hàng loạt" chỉ gồm học sinh thuộc các LỚP MÌNH PHỤ TRÁCH (quản trị viên: tất cả).
// Không cần thay đổi CSDL thêm
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');
require_once __DIR__ . '/../judge/judge.php';

$aid = (int)($_GET['assignment_id'] ?? 0);
require_quyen_bai_tap($aid);   // bài không tồn tại hoặc không phải của mình -> 403, dừng ngay (cả GET lẫn POST)
$stmt = $pdo->prepare("SELECT * FROM assignments WHERE id=?");
$stmt->execute([$aid]);
$asg = $stmt->fetch();
if (!$asg) die('Bài tập không tồn tại!');

$max_attempts = max(1, (int)($asg['max_attempts'] ?? 1));

// Bộ lọc theo lớp: chỉ liệt kê các lớp được giao bài này
$class_filter = (int)($_GET['class_id'] ?? 0);
if ($class_filter > 0) require_quyen_lop($class_filter);   // chỉ lọc theo lớp mình phụ trách

// Bộ lọc "Chỉ hiện bài chưa chấm": chỉ có ý nghĩa với bài chấm tay
$chi_chua_cham = $asg['grading_mode'] === 'manual' && !empty($_GET['chua_cham']);

// ---- XỬ LÝ POST: CHẤM LẠI HÀNG LOẠT (Post/Redirect/Get) ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('csrf_verify')) csrf_verify();

    if (($_POST['action'] ?? '') === 'rejudge_all') {
        $cf = (int)($_POST['class_id'] ?? 0);   // lớp đang lọc (0 = tất cả)
        // Không tin class_id trong POST: luôn lọc lại từng bài nộp theo quyền sửa điểm.
        if ($cf > 0) require_quyen_lop($cf);

        if ($asg['grading_mode'] !== 'auto') {
            $_SESSION['flash'] = ['danger', 'Bài chấm tay không có chấm tự động!'];
        } else {
            // Chấm lâu: không dừng giữa chừng nếu giáo viên đóng trình duyệt
            ignore_user_abort(true);

            $sql = "SELECT s.id FROM submissions s
                    JOIN users u ON u.id = s.student_id AND u.role = 'student'
                    WHERE s.assignment_id = ? AND " . loc_lop_sql('u.class_id');   // chỉ học sinh thuộc lớp mình phụ trách
            $params = [$aid];
            if ($cf > 0) { $sql .= " AND u.class_id = ?"; $params[] = $cf; }
            $sql .= " ORDER BY s.id";
            $q = $pdo->prepare($sql);
            $q->execute($params);
            $ids = array_values(array_filter($q->fetchAll(PDO::FETCH_COLUMN),
                fn($id) => duoc_sua_diem_bai_nop((int)$id)));
            // Đặc biệt với admin ủy quyền: không được chấm lại bài ngoài lớp phụ trách.

            $ok = 0;
            $loi = 0;
            foreach ($ids as $sub_id) {
                try {
                    judge_submission($pdo, (int)$sub_id);   // tự đặt lại thời gian tối đa cho mỗi bài
                    $ok++;
                } catch (Throwable $e) {
                    $loi++;
                }
            }

            if (!$ids) {
                $_SESSION['flash'] = ['warning', 'Không có bài nộp nào để chấm lại.'];
            } elseif ($loi === 0) {
                $_SESSION['flash'] = ['success', "Đã chấm lại $ok bài nộp!"];
            } else {
                $_SESSION['flash'] = ['warning', "Đã chấm lại $ok bài, $loi bài gặp lỗi. Hãy kiểm tra Python/g++ trên máy chủ rồi thử lại."];
            }
        }

        header('Location: /chamdiem/teacher/assignment_submissions.php?assignment_id=' . $aid
             . ($cf > 0 ? '&class_id=' . $cf : ''));
        exit;
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$stmt = $pdo->prepare(
    "SELECT c.id, c.name FROM classes c
     JOIN assignment_classes ac ON ac.class_id = c.id
     WHERE ac.assignment_id = ? AND " . loc_lop_sql('c.id') . " ORDER BY c.name"
);
$stmt->execute([$aid]);
$classes = $stmt->fetchAll();

// Học sinh của các lớp được giao (và cả học sinh đã nộp dù lớp đã bị bỏ khỏi bài này)
// + bài nộp (nếu có) + điểm: ưu tiên điểm chấm tay, không có thì lấy điểm tự động
$sql = "SELECT u.id AS student_id, u.fullname, u.username, c.name AS ten_lop,
        s.id AS submission_id, s.submitted_at, s.attempts,
        COALESCE(mg.score,
            (SELECT SUM(r.earned_points) FROM submission_results r WHERE r.submission_id = s.id)
        ) AS diem,
        mg.score AS diem_tay, mg.comment
        FROM users u
        LEFT JOIN classes c ON c.id = u.class_id
        LEFT JOIN submissions s ON s.student_id = u.id AND s.assignment_id = ?
        LEFT JOIN manual_grades mg ON mg.student_id = u.id AND mg.assignment_id = ?
        WHERE u.role = 'student'
          AND (u.class_id IN (SELECT ac.class_id FROM assignment_classes ac WHERE ac.assignment_id = ?)
               OR s.id IS NOT NULL)
          AND " . loc_lop_sql('u.class_id');   // chỉ học sinh thuộc lớp mình phụ trách (quản trị viên: tất cả)
$params = [$aid, $aid, $aid];
if ($class_filter > 0) {
    $sql .= " AND u.class_id = ?";
    $params[] = $class_filter;
}
$sql .= " ORDER BY (s.id IS NULL), c.name, u.fullname";   // đã nộp lên trước
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();
$so_bai_duoc_cham = count(array_filter($rows,
    fn($r) => $r['submission_id'] && duoc_sua_diem_bai_nop((int)$r['submission_id'])));

$tong   = count($rows);
$da_nop = count(array_filter($rows, fn($r) => $r['submission_id']));
$fmt    = fn($n) => rtrim(rtrim(number_format((float)$n, 2), '0'), '.');
// P1-04: Điểm lưu trong CSDL là điểm thô; báo cáo dùng điểm thang 10.
$diem_max = null;
if ($asg['grading_mode'] === 'auto') {
    $q_max = $pdo->prepare('SELECT SUM(points) FROM testcases WHERE assignment_id = ?');
    $q_max->execute([$aid]);
    $diem_max = (float)$q_max->fetchColumn();
}
$diem_quy_doi = static function ($raw) use ($asg, $diem_max) {
    if ($raw === null) return null;
    if ($asg['grading_mode'] === 'manual') return (float)$raw;
    return $diem_max > 0 ? (float)$raw / $diem_max * 10 : null;
};

// Bài chấm tay: các bài đã nộp nhưng CHƯA có điểm chấm tay (trong phạm vi lớp đang lọc)
$chua_cham = array_values(array_filter($rows, fn($r) => $r['submission_id'] && $r['diem_tay'] === null && duoc_sua_diem_bai_nop((int)$r['submission_id'])));
$cho_cham_n = count($chua_cham);
$bai_dau = null;   // bài chưa chấm cũ nhất, để nút "Bắt đầu chấm" mở
foreach ($chua_cham as $r) {
    if ($bai_dau === null || strcmp($r['submitted_at'], $bai_dau['submitted_at']) < 0) $bai_dau = $r;
}

// Danh sách hiển thị: lọc "chưa chấm" nếu bật (số liệu tổng ở trên vẫn tính trên toàn bộ danh sách)
$rows_hien = $chi_chua_cham ? $chua_cham : $rows;

$page_title = 'Bài nộp - ' . $asg['title'];
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<h3>Bài nộp — <?= htmlspecialchars($asg['title']) ?></h3>
<p>
    <span class="badge bg-<?= $asg['grading_mode'] === 'auto' ? 'success' : 'secondary' ?>">
        <?= $asg['grading_mode'] === 'auto' ? 'Chấm tự động' : 'Chấm tay' ?></span>
    <span class="badge bg-info text-dark">Tối đa <?= $max_attempts ?> lần nộp</span>
    <span class="badge bg-dark">Đã nộp <?= $da_nop ?>/<?= $tong ?></span>
    <?php if ($asg['grading_mode'] === 'manual'): ?>
        <span class="badge bg-<?= $cho_cham_n ? 'danger' : 'success' ?>">
            <?= $cho_cham_n ? $cho_cham_n . ' bài chưa chấm' : 'Đã chấm hết' ?></span>
    <?php endif; ?>
    <a href="/chamdiem/teacher/submissions.php" class="btn btn-sm btn-outline-secondary">← Tất cả bài tập</a>
</p>

<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash[0]) ?>"><?= htmlspecialchars($flash[1]) ?></div>
<?php endif; ?>

<div class="d-flex flex-wrap align-items-start gap-3 mb-3">
    <!-- LỌC THEO LỚP + (bài chấm tay) CHỈ HIỆN BÀI CHƯA CHẤM -->
    <form method="GET" class="d-flex flex-wrap align-items-center gap-3">
        <input type="hidden" name="assignment_id" value="<?= $aid ?>">
        <select name="class_id" class="form-select" style="min-width:220px; max-width:280px" onchange="this.form.submit()">
            <option value="">-- Tất cả lớp được giao --</option>
            <?php foreach ($classes as $c): ?>
                <option value="<?= $c['id'] ?>" <?= $class_filter === (int)$c['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($c['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($asg['grading_mode'] === 'manual'): ?>
            <div class="form-check form-switch mb-0">
                <input class="form-check-input" type="checkbox" role="switch" id="swChuaCham"
                       name="chua_cham" value="1" <?= $chi_chua_cham ? 'checked' : '' ?>
                       onchange="this.form.submit()">
                <label class="form-check-label" for="swChuaCham">
                    Chỉ hiện bài chưa chấm <span class="text-muted">(<?= $cho_cham_n ?>)</span>
                </label>
            </div>
        <?php endif; ?>
    </form>

    <!-- BẮT ĐẦU CHẤM (bài chấm tay): mở bài chưa chấm cũ nhất, rồi dùng "Lưu & bài kế tiếp" -->
    <?php if ($asg['grading_mode'] === 'manual' && $bai_dau): ?>
        <a class="btn btn-warning"
           href="/chamdiem/teacher/view_submission.php?submission_id=<?= (int)$bai_dau['submission_id'] ?>">
            Bắt đầu chấm (<?= $cho_cham_n ?> bài)</a>
    <?php endif; ?>

    <!-- CHẤM LẠI HÀNG LOẠT (chỉ bài chấm tự động và đã có bài nộp) -->
    <?php if ($asg['grading_mode'] === 'auto' && $so_bai_duoc_cham > 0): ?>
    <form method="POST" id="formRejudgeAll">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <input type="hidden" name="action" value="rejudge_all">
        <input type="hidden" name="class_id" value="<?= $class_filter ?>">
        <button class="btn btn-outline-primary" id="btnRejudgeAll">
            Chấm lại <?= $class_filter > 0 ? 'cả lớp này' : 'các lớp được phân công' ?> (<?= $so_bai_duoc_cham ?> bài)</button>
        <div class="form-text">Hữu ích sau khi sửa test case. Điểm chấm tay của giáo viên được giữ nguyên.</div>
    </form>
    <?php endif; ?>
</div>

<table class="table table-bordered table-hover bg-white">
    <thead class="table-dark">
        <tr><th>Học sinh</th><th>Lớp</th><th>Tên đăng nhập</th><th>Nộp lúc</th><th>Lần nộp</th><th>Điểm</th><th>Ghi chú GV</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($rows_hien as $r):
        $co_bai = (bool)$r['submission_id'];
    ?>
        <tr class="<?= $co_bai ? '' : 'table-secondary' ?>">
            <td><?= htmlspecialchars($r['fullname']) ?></td>
            <td><?= htmlspecialchars($r['ten_lop'] ?? '-') ?></td>
            <td><?= htmlspecialchars($r['username']) ?></td>
            <td><?= $co_bai ? date('d/m/Y H:i:s', strtotime($r['submitted_at'])) : '<em>Chưa nộp</em>' ?></td>
            <td>
                <?php if ($co_bai): ?>
                    <span class="<?= (int)$r['attempts'] >= $max_attempts ? 'text-danger fw-bold' : '' ?>">
                        <?= (int)$r['attempts'] ?>/<?= $max_attempts ?></span>
                <?php else: ?>-<?php endif; ?>
            </td>
            <td>
                <?php if (!$co_bai): ?>
                    -
                <?php elseif ($r['diem'] !== null): ?>
                    <?php $quy_doi = $diem_quy_doi($r['diem']); ?>
                    <?php if ($asg['grading_mode'] === 'auto'): ?>
                        <strong><?= $fmt($r['diem']) ?>/<?= $fmt($diem_max) ?></strong>
                        <div class="text-muted small">Quy đổi: <?= $quy_doi !== null ? $fmt($quy_doi) . '/10' : 'Chưa xác định' ?></div>
                    <?php else: ?>
                        <strong><?= $fmt($r['diem']) ?>/10</strong>
                    <?php endif; ?>
                    <?php if ($r['diem_tay'] !== null): ?>
                        <span class="badge bg-warning text-dark">GV chấm</span>
                    <?php endif; ?>
                <?php elseif ($asg['grading_mode'] === 'manual'): ?>
                    <span class="badge bg-danger">Chưa chấm</span>
                <?php else: ?>
                    <span class="text-muted">Chưa có kết quả</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if (!empty($r['comment'])): ?>
                    <span title="<?= htmlspecialchars($r['comment']) ?>">
                        <?= htmlspecialchars(mb_substr($r['comment'], 0, 60)) ?><?= mb_strlen($r['comment']) > 60 ? '…' : '' ?>
                    </span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($co_bai): ?>
                    <a class="btn btn-sm <?= ($asg['grading_mode'] === 'manual' && $r['diem_tay'] === null) ? 'btn-warning' : 'btn-info' ?>"
                       href="/chamdiem/teacher/view_submission.php?submission_id=<?= $r['submission_id'] ?>">
                        <?= !duoc_sua_diem_bai_nop((int)$r['submission_id']) ? 'Chỉ xem' : (($asg['grading_mode'] === 'manual' && $r['diem_tay'] === null) ? 'Chấm' : 'Xem / Chấm') ?></a>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows_hien): ?>
        <tr><td colspan="8" class="text-center text-muted">
            <?php if ($chi_chua_cham): ?>
                Không còn bài nào chưa chấm<?= $class_filter > 0 ? ' trong lớp này' : '' ?>! 🎉
            <?php else: ?>
                Chưa có học sinh nào thuộc các lớp được giao bài này.
            <?php endif; ?>
        </td></tr>
    <?php endif; ?>
    </tbody>
</table>

<script>
// Xác nhận trước khi chấm lại hàng loạt + khóa nút để không bấm nhiều lần
const formRejudgeAll = document.getElementById('formRejudgeAll');
if (formRejudgeAll) {
    formRejudgeAll.addEventListener('submit', function (e) {
        if (!confirm('Chấm lại <?= $so_bai_duoc_cham ?> bài nộp? Việc này có thể mất vài phút, vui lòng không đóng trang.')) {
            e.preventDefault();
            return;
        }
        const b = document.getElementById('btnRejudgeAll');
        b.disabled = true;
        b.textContent = 'Đang chấm lại, vui lòng chờ...';
    });
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>