<?php
$current = basename($_SERVER['PHP_SELF']);
$base    = defined('BASE_URL') ? BASE_URL : '/chamdiem';

if (!function_exists('nav_active')) {
    function nav_active($pages) {
        global $current;
        return in_array($current, (array)$pages, true) ? 'active' : '';
    }
}

$la_quan_tri = !empty($u['is_admin']);

// Mỗi mục: [nhãn, icon, đường dẫn, các file thuộc mục này]
if ($u['role'] === 'teacher') {
    $menu = [
        ['Tổng quan',         'bi-grid',           'teacher/dashboard.php',   ['dashboard.php']],
        ['Lớp học',           'bi-people',         'teacher/classes.php',     ['classes.php', 'students.php', 'import.php']],
        ['Bài tập',           'bi-journal-code',   'teacher/assignments.php', ['assignments.php', 'testcases.php']],
        ['Bài nộp',           'bi-inbox',          'teacher/submissions.php', ['submissions.php', 'assignment_submissions.php', 'view_submission.php']],
        ['Báo cáo',           'bi-bar-chart',      'teacher/reports.php',     ['reports.php', 'export_grades.php']],
    ];
    if ($la_quan_tri) {
        $menu[] = ['Giáo viên', 'bi-shield-check', 'teacher/teachers.php', ['teachers.php']];
    }
    $nhan_vai_tro = $la_quan_tri ? 'Quản trị viên' : 'Giáo viên';
} else {
    $menu = [
        ['Tổng quan',         'bi-grid',           'student/dashboard.php',   ['dashboard.php']],
        ['Bài tập',           'bi-journal-code',   'student/assignments.php', ['assignments.php', 'view_assignment.php']],
        ['Kết quả',           'bi-check2-square',  'student/results.php',     ['results.php']],
    ];
    $nhan_vai_tro = 'Học sinh';
}
?>
    <!-- SIDEBAR -->
    <aside id="sidebar">
        <a class="sidebar-brand" href="<?= $base ?>/index.php">
            <span class="sidebar-mark">&lt;/&gt;</span>
            <span>Chấm điểm Tin học</span>
        </a>

        <div class="sidebar-section">Điều hướng</div>
        <ul class="nav flex-column">
        <?php foreach ($menu as [$label, $icon, $path, $pages]): ?>
            <li class="nav-item">
                <a class="nav-link <?= nav_active($pages) ?>" href="<?= $base ?>/<?= $path ?>">
                    <i class="bi <?= $icon ?>"></i>
                    <span><?= $label ?></span>
                </a>
            </li>
        <?php endforeach; ?>
        </ul>

        <div class="sidebar-footer">
            <ul class="nav flex-column">
                <li class="nav-item">
                    <a class="nav-link <?= nav_active(['change_password.php']) ?>" href="<?= $base ?>/change_password.php">
                        <i class="bi bi-key"></i>
                        <span>Đổi mật khẩu</span>
                    </a>
                </li>
                <li class="nav-item">
                    <a class="nav-link nav-logout" href="<?= $base ?>/logout.php">
                        <i class="bi bi-box-arrow-right"></i>
                        <span>Đăng xuất</span>
                    </a>
                </li>
            </ul>
        </div>
    </aside>

    <!-- NỘI DUNG CHÍNH -->
    <div class="app-main">
        <header class="app-topbar">
            <div class="topbar-context">
                <?= $u['role'] === 'teacher' ? 'Không gian giáo viên' : 'Không gian học sinh' ?>
            </div>
            <div class="topbar-user">
                <span><?= htmlspecialchars($u['fullname']) ?></span>
                <span class="topbar-role"><?= htmlspecialchars($nhan_vai_tro) ?></span>
            </div>
        </header>
        <main class="app-content">