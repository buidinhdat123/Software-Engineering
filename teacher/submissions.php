<?php
// =============================================
// XEM BÀI NỘP (giáo viên): danh sách bài tập kèm số bài nộp, điểm TB, số bài cần chấm
// Điểm TB quy về thang 10 (giống reports.php):
//   - Bài tự động: điểm / tổng điểm test case x 10
//   - Bài chấm tay: lấy nguyên điểm giáo viên nhập (coi như thang 10)
// Cột "Đã nộp x/y HS": y = số học sinh của CÁC LỚP ĐƯỢC GIAO bài đó
//   (cộng thêm học sinh đã nộp nhưng lớp đã bị bỏ khỏi bài, để x không bao giờ lớn hơn y)
// Yêu cầu CSDL: bảng assignment_classes (đã có trong chamdiem.sql)
// PHÂN QUYỀN: giáo viên thường chỉ thấy BÀI TẬP DO MÌNH TẠO, và mọi con số (số lớp, số học sinh, đã nộp, cần chấm,
//   điểm TB) chỉ tính trên học sinh thuộc các LỚP MÌNH PHỤ TRÁCH. Quản trị viên: tất cả.
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');

$fmt = fn($n) => $n === null ? '-' : rtrim(rtrim(number_format((float)$n, 2), '0'), '.');

// ---- Danh sách bài tập ----
$rows = $pdo->query(
    "SELECT * FROM assignments WHERE " . loc_bai_tap_sql('created_by') . " ORDER BY deadline DESC"
)->fetchAll();

// ---- Mẫu số của từng bài: số học sinh được giao bài ----
$so_lop = [];   // [mã bài] => số lớp được giao
$so_hs  = [];   // [mã bài] => số học sinh (các lớp được giao + học sinh đã nộp ngoài các lớp đó)

foreach ($pdo->query(
    "SELECT assignment_id, COUNT(*) AS n FROM assignment_classes
     WHERE " . loc_lop_sql('class_id') . " GROUP BY assignment_id"
) as $r) {
    $so_lop[$r['assignment_id']] = (int)$r['n'];
}

// Học sinh thuộc các lớp được giao bài
foreach ($pdo->query(
    "SELECT ac.assignment_id, COUNT(*) AS n
     FROM assignment_classes ac
     JOIN users u ON u.class_id = ac.class_id AND u.role = 'student'
     WHERE " . loc_lop_sql('ac.class_id') . "
     GROUP BY ac.assignment_id"
) as $r) {
    $so_hs[$r['assignment_id']] = (int)$r['n'];
}

// Học sinh đã nộp bài nhưng lớp của em không (còn) được giao bài này
foreach ($pdo->query(
    "SELECT s.assignment_id, COUNT(*) AS n
     FROM submissions s
     JOIN users u ON u.id = s.student_id AND u.role = 'student'
     WHERE NOT EXISTS (SELECT 1 FROM assignment_classes ac
                       WHERE ac.assignment_id = s.assignment_id AND ac.class_id = u.class_id)
       AND " . loc_lop_sql('u.class_id') . "
     GROUP BY s.assignment_id"
) as $r) {
    $so_hs[$r['assignment_id']] = ($so_hs[$r['assignment_id']] ?? 0) + (int)$r['n'];
}

// ---- Toàn bộ bài nộp (1 truy vấn), gom số liệu trong PHP ----
$stmt = $pdo->query(
    "SELECT s.assignment_id, a.grading_mode,
            mg.score AS diem_tay,
            (SELECT SUM(r.earned_points) FROM submission_results r WHERE r.submission_id = s.id) AS diem_tu_dong,
            (SELECT SUM(t.points) FROM testcases t WHERE t.assignment_id = s.assignment_id) AS diem_max
     FROM submissions s
     JOIN assignments a ON a.id = s.assignment_id
     JOIN users u       ON u.id = s.student_id AND u.role = 'student'
     LEFT JOIN manual_grades mg ON mg.assignment_id = s.assignment_id AND mg.student_id = s.student_id
     WHERE " . loc_bai_tap_sql('a.created_by') . " AND " . loc_lop_sql('u.class_id')
);
$stat = [];   // [mã bài] => ['nop' => n, 'cho' => n, 'diem' => [..]]
foreach ($stmt as $r) {
    $a = $r['assignment_id'];
    $stat[$a]['nop'] = ($stat[$a]['nop'] ?? 0) + 1;

    $raw = $r['diem_tay'] ?? $r['diem_tu_dong'];
    if ($r['grading_mode'] === 'manual' && $r['diem_tay'] === null) {
        $stat[$a]['cho'] = ($stat[$a]['cho'] ?? 0) + 1;       // bài chấm tay chưa có điểm
    }
    if ($raw === null) continue;
    if ($r['grading_mode'] === 'auto') {
        if ((float)$r['diem_max'] <= 0) continue;              // chưa có test case -> không tính
        $stat[$a]['diem'][] = (float)$raw / (float)$r['diem_max'] * 10;
    } else {
        $stat[$a]['diem'][] = (float)$raw;
    }
}

$now = time();

$page_title = 'Xem bài nộp';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<h3>Xem bài nộp</h3>
<p class="text-muted">
    Chọn một bài tập để xem chi tiết từng bài nộp của học sinh.
    Điểm TB tính theo thang 10. "Đã nộp" tính trên số học sinh của các lớp được giao bài đó.
</p>

<table class="table table-bordered table-hover bg-white">
    <thead class="table-dark">
        <tr><th>Tiêu đề</th><th>Chế độ</th><th>Hạn nộp</th><th>Trạng thái</th><th>Đã nộp</th><th>Cần chấm</th><th>Điểm TB</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach ($rows as $r):
        $s     = $stat[$r['id']] ?? [];
        $nop   = $s['nop'] ?? 0;
        $cho   = $s['cho'] ?? 0;
        $diems = $s['diem'] ?? [];
        $tb    = $diems ? array_sum($diems) / count($diems) : null;
        $deadline = strtotime($r['deadline']);
        $mau   = $so_hs[$r['id']] ?? 0;          // số học sinh được giao bài này
        $lop   = $so_lop[$r['id']] ?? 0;         // số lớp được giao bài này
    ?>
        <tr class="<?= $r['is_locked'] ? 'table-secondary' : '' ?>">
            <td><?= htmlspecialchars($r['title']) ?></td>
            <td><?= $r['grading_mode'] === 'auto' ? 'Tự động' : 'Chấm tay' ?></td>
            <td><?= date('d/m/Y H:i', $deadline) ?></td>
            <td>
                <?php if ($r['is_locked']): ?>
                    <span class="badge bg-danger">Đã khóa</span>
                <?php elseif ($now > $deadline): ?>
                    <span class="badge bg-secondary">Hết hạn</span>
                <?php else: ?>
                    <span class="badge bg-success">Đang mở</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($lop === 0 && $mau === 0): ?>
                    <span class="text-danger">Chưa giao lớp nào</span>
                <?php else: ?>
                    <?= $nop ?>/<?= $mau ?> HS
                    <span class="text-muted small">(<?= $lop ?> lớp)</span>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($r['grading_mode'] !== 'manual'): ?>
                    -
                <?php elseif ($cho > 0): ?>
                    <span class="badge bg-danger"><?= $cho ?> bài</span>
                <?php else: ?>
                    <span class="badge bg-success">Đã chấm hết</span>
                <?php endif; ?>
            </td>
            <td><?= $fmt($tb) ?></td>
            <td><a class="btn btn-sm btn-primary"
                   href="/chamdiem/teacher/assignment_submissions.php?assignment_id=<?= $r['id'] ?>">Chi tiết</a></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$rows): ?>
        <tr><td colspan="8" class="text-center text-muted">Chưa có bài tập nào.</td></tr>
    <?php endif; ?>
    </tbody>
</table>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>