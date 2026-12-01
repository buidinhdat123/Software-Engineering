<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');
$u = current_user();

// Mỗi bài đã nộp: điểm tự động, điểm chấm tay (nếu có), nhận xét, điểm tối đa
$stmt = $pdo->prepare(
    "SELECT a.id, a.title, a.grading_mode, s.submitted_at,
            mg.score   AS diem_tay,
            mg.comment AS nhan_xet,
            (SELECT SUM(r.earned_points) FROM submission_results r WHERE r.submission_id = s.id) AS diem_tu_dong,
            (SELECT SUM(t.points) FROM testcases t WHERE t.assignment_id = a.id) AS diem_toi_da
     FROM submissions s
     JOIN assignments a ON a.id = s.assignment_id
     LEFT JOIN manual_grades mg ON mg.assignment_id = a.id AND mg.student_id = s.student_id
     WHERE s.student_id = ?
     ORDER BY s.submitted_at DESC"
);
$stmt->execute([$u['id']]);
$rows = $stmt->fetchAll();

// Định dạng số: 8.50 -> 8.5, 10.00 -> 10
function fmt($n) { return rtrim(rtrim(number_format($n, 2), '0'), '.'); }

$page_title = 'Kết quả của tôi';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<h3>Kết quả của tôi</h3>

<table class="table table-bordered table-hover bg-white">
    <thead class="table-dark">
        <tr><th>Bài tập</th><th>Nộp lúc</th><th>Điểm</th><th>Nhận xét của GV</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r):
        $diem = $r['diem_tay'] ?? $r['diem_tu_dong'];   // ưu tiên điểm chấm tay
        $auto = $r['grading_mode'] === 'auto';
        $max = $auto ? (float)$r['diem_toi_da'] : 10.0;
        $diem10 = $diem === null ? null : ($auto
            ? ($max > 0 ? (float)$diem / $max * 10 : null)
            : (float)$diem);
    ?>
        <tr>
            <td><?= htmlspecialchars($r['title']) ?></td>
            <td><?= date('d/m/Y H:i', strtotime($r['submitted_at'])) ?></td>
            <td>
                <?php if ($diem !== null): ?>
                    <strong><?= fmt($diem) ?></strong>
                    <span class="text-muted">/ <?= fmt($max) ?></span>
                    <div class="text-muted small">Quy đổi: <?= $diem10 !== null ? fmt($diem10) . '/10' : 'Chưa xác định' ?></div>
                    <?php if ($r['diem_tay'] !== null): ?>
                        <span class="badge bg-warning text-dark">GV chấm</span>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="text-muted">
                        <?= $r['grading_mode'] === 'manual' ? 'Chờ GV chấm' : 'Chưa có kết quả' ?>
                    </span>
                <?php endif; ?>
            </td>
            <td><?= $r['nhan_xet'] ? nl2br(htmlspecialchars($r['nhan_xet'])) : '<span class="text-muted">-</span>' ?></td>
            <td><a class="btn btn-sm btn-primary"
                   href="/chamdiem/student/view_assignment.php?id=<?= $r['id'] ?>">Chi tiết</a></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
        <tr><td colspan="5" class="text-center text-muted">Bạn chưa nộp bài nào.</td></tr>
    <?php endif; ?>
    </tbody>
</table>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>