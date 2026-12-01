<?php
// =============================================
// TRANG CHỦ HỌC SINH: tổng quan bài tập và kết quả
// Chỉ tính các bài được giao cho lớp của học sinh (bảng assignment_classes)
// Giao diện: thẻ trắng pastel hiện đại, link tiêu đề không gạch chân (chỉ gạch khi rê chuột),
//   huy hiệu "còn lại" đổi màu theo mức khẩn: còn <= 1 ngày = đỏ, <= 3 ngày = vàng, còn nhiều = xám nhạt
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('student');
$u = current_user();

// Các bài được giao cho lớp của học sinh + bài nộp + điểm (ưu tiên điểm chấm tay)
$stmt = $pdo->prepare(
    "SELECT a.id, a.title, a.language, a.grading_mode, a.deadline, a.is_locked,
            s.id AS submission_id, s.submitted_at,
            mg.score AS diem_tay,
            (SELECT SUM(r.earned_points) FROM submission_results r WHERE r.submission_id = s.id) AS diem_tu_dong,
            (SELECT SUM(t.points) FROM testcases t WHERE t.assignment_id = a.id) AS diem_toi_da
     FROM assignments a
     LEFT JOIN submissions s    ON s.assignment_id = a.id AND s.student_id = ?
     LEFT JOIN manual_grades mg ON mg.assignment_id = a.id AND mg.student_id = ?
     WHERE a.id IN (SELECT ac.assignment_id FROM assignment_classes ac
                    JOIN users u2 ON u2.class_id = ac.class_id WHERE u2.id = ?)
     ORDER BY a.deadline"
);
$stmt->execute([$u['id'], $u['id'], $u['id']]);
$rows = $stmt->fetchAll();

$now = time();
$tong = count($rows);
$da_nop = 0;
$can_nop = [];   // chưa nộp và còn hạn
$bo_lo   = [];   // chưa nộp nhưng đã khóa / hết hạn
$gan_day = [];   // đã nộp, sắp xếp theo giờ nộp mới nhất

foreach ($rows as $r) {
    if ($r['submission_id']) {
        $da_nop++;
        $gan_day[] = $r;
    } elseif (!$r['is_locked'] && strtotime($r['deadline']) > $now) {
        $can_nop[] = $r;   // đã sắp theo deadline tăng dần từ SQL
    } else {
        $bo_lo[] = $r;
    }
}
usort($gan_day, fn($a, $b) => strcmp($b['submitted_at'], $a['submitted_at']));
$gan_day = array_slice($gan_day, 0, 5);

$fmt = fn($n) => rtrim(rtrim(number_format((float)$n, 2), '0'), '.');

// Hiển thị thời gian còn lại
if (!function_exists('con_lai')) {
    function con_lai($deadline) {
        $s = strtotime($deadline) - time();
        if ($s > 86400) return floor($s / 86400) . ' ngày';
        return floor($s / 3600) . ' giờ ' . floor($s % 3600 / 60) . ' phút';
    }
}

// Màu huy hiệu "còn lại" theo mức khẩn: đỏ khi còn <= 1 ngày, vàng khi <= 3 ngày, còn lại xám nhạt
if (!function_exists('han_mau')) {
    function han_mau($deadline) {
        $s = strtotime($deadline) - time();
        if ($s <= 86400)       return 'bg-danger';
        if ($s <= 3 * 86400)   return 'bg-warning text-dark';
        return 'bg-secondary-subtle text-secondary-emphasis';
    }
}

// Link tiêu đề bài: đậm vừa, không gạch chân (gạch khi rê chuột)
$link_cls = 'fw-semibold link-underline link-underline-opacity-0 link-underline-opacity-75-hover';

$page_title = 'Trang chủ';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<!-- CDN Bootstrap Icons & CSS Modern Dashboard UI -->
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
<!-- <style>
    .stat-card {
        background: #ffffff;
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 18px 22px;
        box-shadow: 0 1px 3px rgba(0, 0, 0, 0.05);
        transition: transform 0.2s ease, box-shadow 0.2s ease;
    }
    .stat-card:hover {
        transform: translateY(-2px);
        box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.08);
    }
    .stat-number {
        font-size: 1.85rem;
        font-weight: 700;
        color: #0f172a;
        line-height: 1.2;
    }
    .stat-label {
        font-size: 0.875rem;
        color: #64748b;
        font-weight: 500;
        margin-top: 4px;
    }
    .stat-icon {
        width: 46px;
        height: 46px;
        border-radius: 10px;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.35rem;
    }
    /* Bảng màu pastel nhẹ mắt đồng bộ với Dashboard Giáo viên */
    .icon-blue   { background-color: #eff6ff; color: #2563eb; }
    .icon-green  { background-color: #f0fdf4; color: #16a34a; }
    .icon-amber  { background-color: #fffbeb; color: #d97706; }
    .icon-rose   { background-color: #fff1f2; color: #e11d48; }
</style> -->

<h3>Trang chủ</h3>
<p class="text-muted">Tổng quan bài tập và kết quả của bạn</p>

<!-- THẺ SỐ LIỆU TỔNG QUAN HIỆN ĐẠI -->
<div class="row g-3 mt-1 mb-4">
    <!-- Tổng số bài tập -->
    <div class="col-md-3">
        <div class="stat-card d-flex align-items-center justify-content-between">
            <div>
                <div class="stat-number"><?= $tong ?></div>
                <div class="stat-label">Tổng số bài tập</div>
            </div>
            <div class="stat-icon icon-blue">
                <i class="bi bi-journal-code"></i>
            </div>
        </div>
    </div>

    <!-- Đã nộp -->
    <div class="col-md-3">
        <div class="stat-card d-flex align-items-center justify-content-between">
            <div>
                <div class="stat-number"><?= $da_nop ?></div>
                <div class="stat-label">Đã nộp</div>
            </div>
            <div class="stat-icon icon-green">
                <i class="bi bi-check-circle"></i>
            </div>
        </div>
    </div>

    <!-- Cần nộp -->
    <div class="col-md-3">
        <div class="stat-card d-flex align-items-center justify-content-between">
            <div>
                <div class="stat-number"><?= count($can_nop) ?></div>
                <div class="stat-label">Cần nộp</div>
            </div>
            <div class="stat-icon icon-amber">
                <i class="bi bi-clock-history"></i>
            </div>
        </div>
    </div>

    <!-- Quá hạn -->
    <div class="col-md-3">
        <div class="stat-card d-flex align-items-center justify-content-between">
            <div>
                <div class="stat-number"><?= count($bo_lo) ?></div>
                <div class="stat-label">Quá hạn</div>
            </div>
            <div class="stat-icon icon-rose">
                <i class="bi bi-exclamation-octagon"></i>
            </div>
        </div>
    </div>
</div>

<div class="row">
    <!-- BÀI CẦN NỘP -->
    <div class="col-lg-6 mb-4">
        <div class="card h-100"><div class="card-body">
            <h5 class="card-title">Bài cần nộp</h5>
            <?php if ($can_nop): ?>
                <ul class="list-group list-group-flush">
                <?php foreach ($can_nop as $r): ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        <div>
                            <a class="<?= $link_cls ?>" href="/chamdiem/student/view_assignment.php?id=<?= $r['id'] ?>">
                                <?= htmlspecialchars($r['title']) ?></a>
                            <div class="small text-muted mt-1">
                                <span class="badge bg-primary-subtle text-primary-emphasis"><?= strtoupper($r['language']) ?></span>
                                Hạn: <?= date('d/m/Y H:i', strtotime($r['deadline'])) ?>
                            </div>
                        </div>
                        <span class="badge <?= han_mau($r['deadline']) ?>"><?= con_lai($r['deadline']) ?></span>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="text-muted mb-0">Bạn không còn bài nào cần nộp. 🎉</p>
            <?php endif; ?>
        </div></div>
    </div>

    <!-- KẾT QUẢ GẦN ĐÂY -->
    <div class="col-lg-6 mb-4">
        <div class="card h-100"><div class="card-body">
            <h5 class="card-title">Kết quả gần đây</h5>
            <?php if ($gan_day): ?>
                <ul class="list-group list-group-flush">
                <?php foreach ($gan_day as $r):
                    $diem = $r['diem_tay'] ?? $r['diem_tu_dong'];
                ?>
                    <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                        <div>
                            <a class="<?= $link_cls ?>" href="/chamdiem/student/view_assignment.php?id=<?= $r['id'] ?>">
                                <?= htmlspecialchars($r['title']) ?></a>
                            <div class="small text-muted mt-1">
                                Nộp lúc <?= date('d/m/Y H:i', strtotime($r['submitted_at'])) ?>
                            </div>
                        </div>
                        <?php if ($diem !== null): ?>
                            <span class="text-nowrap">
                                <span class="badge bg-success fs-6"><?= $fmt($diem) ?></span>
                                <?php if ($r['diem_tay'] !== null): ?>
                                    <span class="badge bg-warning text-dark">GV chấm</span>
                                <?php elseif ($r['diem_toi_da'] > 0): ?>
                                    <span class="text-muted small">/ <?= $fmt($r['diem_toi_da']) ?></span>
                                <?php endif; ?>
                            </span>
                        <?php elseif ($r['grading_mode'] === 'manual'): ?>
                            <span class="badge bg-secondary">Chờ GV chấm</span>
                        <?php else: ?>
                            <span class="badge bg-secondary">Chưa có kết quả</span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="text-muted mb-0">Bạn chưa nộp bài nào.</p>
            <?php endif; ?>
        </div></div>
    </div>
</div>

<!-- BÀI QUÁ HẠN CHƯA NỘP -->
<?php if ($bo_lo): ?>
<div class="alert alert-secondary">
    <strong>Bài đã đóng mà bạn chưa nộp:</strong>
    <?php foreach ($bo_lo as $i => $r): ?>
        <?= $i ? ', ' : '' ?><?= htmlspecialchars($r['title']) ?>
    <?php endforeach; ?>
    — hãy liên hệ giáo viên nếu cần nộp bù.
</div>
<?php endif; ?>

<a href="/chamdiem/student/assignments.php" class="btn btn-primary">Xem tất cả bài tập</a>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>