<?php
require_once __DIR__ . '/../includes/auth.php';
require_role('student');
$u = current_user();

// Danh sách bài tập ĐƯỢC GIAO CHO LỚP của học sinh này + trạng thái nộp + điểm (ưu tiên điểm chấm tay)
// Lớp lấy trực tiếp từ CSDL (không dùng session) để chuyển lớp có hiệu lực ngay
$sql = "SELECT a.*,
        (SELECT COUNT(*) FROM testcases t WHERE t.assignment_id=a.id AND t.is_visible=1) AS so_sample,
        (SELECT COALESCE(SUM(t.points),0) FROM testcases t WHERE t.assignment_id=a.id) AS diem_toi_da,
        s.id AS submission_id, s.submitted_at,
        mg.score AS diem_tay,
        (SELECT SUM(r.earned_points) FROM submission_results r WHERE r.submission_id = s.id) AS diem_tu_dong
        FROM assignments a
        LEFT JOIN submissions s  ON s.assignment_id = a.id AND s.student_id = ?
        LEFT JOIN manual_grades mg ON mg.assignment_id = a.id AND mg.student_id = ?
        WHERE a.id IN (SELECT ac.assignment_id FROM assignment_classes ac
                       JOIN users u2 ON u2.class_id = ac.class_id WHERE u2.id = ?)
        ORDER BY a.deadline DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute([$u['id'], $u['id'], $u['id']]);
$rows = $stmt->fetchAll();

$now = time();
$fmt = fn($n) => rtrim(rtrim(number_format($n, 2), '0'), '.');   // 8.50 -> 8.5

$page_title = 'Bài tập của tôi';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<h3>Bài tập của tôi</h3>

<table class="table table-bordered table-hover bg-white">
    <thead class="table-dark">
        <tr><th>Tiêu đề</th><th>Ngôn ngữ</th><th>Hạn nộp</th><th>Còn lại</th><th>Sample</th><th>Trạng thái</th><th>Điểm</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r):
        $deadline = strtotime($r['deadline']);
        $hethan   = $r['is_locked'] || $now > $deadline;
        $conlai   = $deadline - $now;
        if ($r['is_locked'])      $tg = 'Đã khóa';
        elseif ($conlai > 86400)  $tg = floor($conlai / 86400) . ' ngày';
        elseif ($conlai > 0)      $tg = floor($conlai / 3600) . ' giờ ' . floor($conlai % 3600 / 60) . ' phút';
        else                      $tg = 'Hết hạn';

        $diem = $r['diem_tay'] ?? $r['diem_tu_dong'];   // ưu tiên điểm GV chấm
    ?>
        <tr class="<?= $hethan ? 'table-secondary' : '' ?>">
            <td><?= htmlspecialchars($r['title']) ?></td>
            <td><?= strtoupper($r['language']) ?></td>
            <td><?= date('d/m/Y H:i', $deadline) ?></td>
            <td><?= $tg ?></td>
            <td><?= $r['so_sample'] ?></td>
            <td>
                <?php if ($r['submission_id']): ?>
                    <span class="badge bg-success">Đã nộp</span>
                <?php elseif ($hethan): ?>
                    <span class="badge bg-danger"><?= $r['is_locked'] ? 'Đã khóa' : 'Hết hạn' ?></span>
                <?php else: ?>
                    <span class="badge bg-warning text-dark">Chưa nộp</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if (!$r['submission_id']): ?>
                    -
                <?php elseif ($diem !== null): ?>
                    <strong><?= $fmt($diem) ?></strong>
                    <?php if ($r['diem_tay'] !== null): ?>
                        <span class="badge bg-warning text-dark">GV chấm</span>
                    <?php elseif ($r['diem_toi_da'] > 0): ?>
                        <span class="text-muted">/ <?= $fmt($r['diem_toi_da']) ?></span>
                    <?php endif; ?>
                <?php else: ?>
                    <span class="text-muted">Chờ GV chấm</span>
                <?php endif; ?>
            </td>
            <td><a class="btn btn-sm btn-primary"
                   href="/chamdiem/student/view_assignment.php?id=<?= $r['id'] ?>">
                   <?= $r['submission_id'] ? 'Xem bài' : 'Vào bài' ?></a></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
        <tr><td colspan="8" class="text-center text-muted">Lớp của bạn chưa được giao bài tập nào.</td></tr>
    <?php endif; ?>
    </tbody>
</table>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>