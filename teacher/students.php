<?php
// =============================================
// QUẢN LÝ HỌC SINH (giáo viên): thêm, sửa, reset mật khẩu, xóa
// Không cần thay đổi CSDL
// PHÂN QUYỀN: giáo viên thường chỉ thấy và thao tác trên học sinh thuộc các LỚP MÌNH PHỤ TRÁCH
//   (quản trị viên: tất cả). Thêm / sửa / reset / xóa đều kiểm tra ở máy chủ: học sinh phải thuộc lớp của mình,
//   và lớp đích khi thêm hoặc chuyển lớp cũng phải là lớp của mình.
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');

const DEFAULT_PASSWORD = '123456';

// Quyền thay đổi dữ liệu: admin gốc mọi lớp; admin ủy quyền/GV thường chỉ lớp được phân công.
// Không dùng lop_cua_giao_vien() cho admin vì hàm đó phục vụ quyền XEM (mọi lớp).
function lop_duoc_phep_chinh_sua(PDO $pdo, $class_id) {
    $class_id = (int)$class_id;
    if ($class_id <= 0) return false;
    if (la_quan_tri_goc()) {
        $st = $pdo->prepare("SELECT 1 FROM classes WHERE id=?");
        $st->execute([$class_id]);
        return (bool)$st->fetchColumn();
    }
    $st = $pdo->prepare("SELECT 1 FROM teacher_classes WHERE teacher_id=? AND class_id=?");
    $st->execute([(int)$_SESSION['user_id'], $class_id]);
    return (bool)$st->fetchColumn();
}


// Lọc theo lớp / tìm kiếm (giữ nguyên sau khi xử lý POST)
$class_filter = (int)($_GET['class_id'] ?? 0);
if ($class_filter > 0) require_quyen_lop($class_filter);   // chỉ lọc theo lớp mình phụ trách
$keyword      = trim($_GET['q'] ?? '');

// Về lại trang danh sách, giữ bộ lọc (Post/Redirect/Get: F5 không gửi lại form)
function back_to_list() {
    $qs = [];
    $cf = (int)($_POST['back_class'] ?? 0);
    $q  = trim($_POST['back_q'] ?? '');
    if ($cf > 0)    $qs['class_id'] = $cf;
    if ($q !== '')  $qs['q'] = $q;
    header('Location: /chamdiem/teacher/students.php' . ($qs ? '?' . http_build_query($qs) : ''));
    exit;
}

// Lớp có tồn tại VÀ thuộc phạm vi của giáo viên không? (quản trị viên: mọi lớp có thật)
function class_ok(PDO $pdo, $class_id) {
    return lop_duoc_phep_chinh_sua($pdo, $class_id);
}

// ---- XỬ LÝ POST ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('csrf_verify')) csrf_verify();   // chống CSRF
    $action   = $_POST['action'] ?? '';
    $sid      = (int)($_POST['id'] ?? 0);
    $class_id = (int)($_POST['class_id'] ?? 0);
    $fullname = trim($_POST['fullname'] ?? '');

    // Sửa / reset / xóa: học sinh phải thuộc lớp mình phụ trách (quản trị viên: mọi học sinh)
    if (in_array($action, ['edit', 'reset_pass', 'delete'], true)) {
        require_quyen_hoc_sinh($sid); // vẫn phải được phép xem
        $st_target = $pdo->prepare("SELECT class_id FROM users WHERE id=? AND role='student'");
        $st_target->execute([$sid]);
        $target_class = $st_target->fetchColumn();
        if ($target_class === false || !lop_duoc_phep_chinh_sua($pdo, $target_class)) {
            chan_truy_cap('Bạn không có quyền thay đổi học sinh ngoài lớp được phân công!');
        }
    }

    // ---- THÊM ----
    if ($action === 'add') {
        $username = trim($_POST['username'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            $_SESSION['flash'] = ['danger', 'Tên đăng nhập chỉ gồm chữ không dấu, số, . _ - (3–50 ký tự)!'];
        } elseif ($fullname === '' || mb_strlen($fullname) > 100) {
            $_SESSION['flash'] = ['danger', 'Họ tên không được để trống và tối đa 100 ký tự!'];
        } elseif (!class_ok($pdo, $class_id)) {
            $_SESSION['flash'] = ['danger', 'Vui lòng chọn lớp hợp lệ trong các lớp bạn phụ trách (hãy tạo lớp trước nếu chưa có)!'];
        } else {
            $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username=?");
            $chk->execute([$username]);
            if ($chk->fetchColumn() > 0) {
                $_SESSION['flash'] = ['danger', "Tên đăng nhập \"$username\" đã tồn tại!"];
            } else {
                $pdo->prepare(
                    "INSERT INTO users (username, password, fullname, role, class_id, must_change_password) VALUES (?,?,?,'student',?,1)"
                )->execute([$username, password_hash(DEFAULT_PASSWORD, PASSWORD_DEFAULT), $fullname, $class_id]);
                $_SESSION['flash'] = ['success', 'Đã thêm học sinh (mật khẩu mặc định: ' . DEFAULT_PASSWORD . ', em sẽ phải đổi mật khẩu khi đăng nhập lần đầu)!'];
            }
        }
        back_to_list();
    }

    // ---- SỬA ----
    if ($action === 'edit') {
        if ($fullname === '' || mb_strlen($fullname) > 100) {
            $_SESSION['flash'] = ['danger', 'Họ tên không được để trống và tối đa 100 ký tự!'];
        } elseif (!class_ok($pdo, $class_id)) {
            $_SESSION['flash'] = ['danger', 'Lớp không hợp lệ hoặc không thuộc các lớp bạn phụ trách!'];
        } else {
            $pdo->prepare("UPDATE users SET fullname=?, class_id=? WHERE id=? AND role='student'")
                ->execute([$fullname, $class_id, $sid]);
            $_SESSION['flash'] = ['success', 'Đã cập nhật học sinh!'];
        }
        back_to_list();
    }

    // ---- RESET MẬT KHẨU ----
    if ($action === 'reset_pass') {
        $pdo->prepare("UPDATE users SET password=?, must_change_password=1 WHERE id=? AND role='student'")
            ->execute([password_hash(DEFAULT_PASSWORD, PASSWORD_DEFAULT), $sid]);
        $_SESSION['flash'] = ['success', 'Đã reset mật khẩu về ' . DEFAULT_PASSWORD . '! Em sẽ phải đặt mật khẩu mới khi đăng nhập lại.'];
        back_to_list();
    }

    // ---- XÓA (kéo theo bài nộp và điểm của học sinh đó) ----
    if ($action === 'delete') {
        $pdo->prepare("DELETE FROM users WHERE id=? AND role='student'")->execute([$sid]);
        $_SESSION['flash'] = ['success', 'Đã xóa học sinh cùng toàn bộ bài nộp và điểm!'];
        back_to_list();
    }
}

// ---- DỮ LIỆU HIỂN THỊ ----
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Chỉ các lớp mình phụ trách (quản trị viên: tất cả)
$classes = $pdo->query(
    "SELECT * FROM classes WHERE " . loc_lop_sql('id') . " ORDER BY school_year DESC, name"
)->fetchAll();
$classes_mutable = array_values(array_filter($classes, fn($c) => lop_duoc_phep_chinh_sua($pdo, $c['id'])));

$sql = "SELECT u.*, c.name AS ten_lop,
               (SELECT COUNT(*) FROM submissions s WHERE s.student_id = u.id) AS so_bai
        FROM users u LEFT JOIN classes c ON u.class_id = c.id
        WHERE u.role='student' AND " . loc_lop_sql('u.class_id');   // chỉ học sinh thuộc lớp mình phụ trách
$params = [];
if ($class_filter > 0) { $sql .= " AND u.class_id=?"; $params[] = $class_filter; }
if ($keyword !== '') {
    $sql .= " AND (u.fullname LIKE ? OR u.username LIKE ?)";
    $like = '%' . addcslashes($keyword, '%_\\') . '%';
    array_push($params, $like, $like);
}
$sql .= " ORDER BY c.name, u.fullname";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$students = $stmt->fetchAll();

$page_title = 'Quản lý học sinh';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';

// Các trường ẩn để quay lại đúng bộ lọc sau khi xử lý
$back_fields = '<input type="hidden" name="back_class" value="' . $class_filter . '">'
             . '<input type="hidden" name="back_q" value="' . htmlspecialchars($keyword) . '">';
?>

<h3>Quản lý học sinh</h3>
<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash[0]) ?>"><?= htmlspecialchars($flash[1]) ?></div>
<?php endif; ?>

<!-- THÊM HỌC SINH -->
<div class="card mb-3"><div class="card-body">
    <form method="POST" class="row g-2 align-items-end">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <?= $back_fields ?>
        <input type="hidden" name="action" value="add">
        <div class="col-md-3"><label class="form-label">Tên đăng nhập</label>
            <input type="text" name="username" class="form-control" maxlength="50"
                   pattern="[A-Za-z0-9._\-]{3,50}" title="Chữ không dấu, số, . _ - (3–50 ký tự)" required></div>
        <div class="col-md-4"><label class="form-label">Họ tên</label>
            <input type="text" name="fullname" class="form-control" maxlength="100" required></div>
        <div class="col-md-3"><label class="form-label">Lớp</label>
            <select name="class_id" class="form-select" required>
                <?php if (!$classes): ?><option value="">(Chưa có lớp)</option><?php endif; ?>
                <?php foreach ($classes_mutable as $c): ?>
                    <option value="<?= $c['id'] ?>" <?= $class_filter === (int)$c['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($c['name']) ?> (<?= htmlspecialchars($c['school_year']) ?>)</option>
                <?php endforeach; ?>
            </select></div>
        <div class="col-md-2"><button class="btn btn-primary" <?= $classes_mutable ? '' : 'disabled' ?>>Thêm</button></div>
    </form>
    <div class="form-text mt-2">Mật khẩu mặc định: <code><?= DEFAULT_PASSWORD ?></code></div>
</div></div>

<!-- LỌC / TÌM KIẾM -->
<div class="d-flex justify-content-between mb-2 flex-wrap gap-2">
    <form method="GET" class="d-flex gap-2">
        <select name="class_id" class="form-select" onchange="this.form.submit()">
            <option value="">-- Tất cả lớp --</option>
            <?php foreach ($classes as $c): ?>
                <option value="<?= $c['id'] ?>" <?= $class_filter === (int)$c['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($c['name']) ?> (<?= htmlspecialchars($c['school_year']) ?>)</option>
            <?php endforeach; ?>
        </select>
        <input type="text" name="q" value="<?= htmlspecialchars($keyword) ?>" class="form-control"
               placeholder="Tìm tên / tên đăng nhập">
        <button class="btn btn-outline-secondary">Tìm</button>
    </form>
    <a href="/chamdiem/teacher/import.php" class="btn btn-success">Import danh sách CSV</a>
</div>

<p class="text-muted small mb-2">Tổng: <strong><?= count($students) ?></strong> học sinh</p>

<table class="table table-bordered table-hover bg-white">
    <thead class="table-dark">
        <tr><th>Tên đăng nhập</th><th>Họ tên</th><th>Lớp</th><th>Số bài nộp</th><th width="310">Hành động</th></tr>
    </thead>
    <tbody>
    <?php foreach ($students as $s):
        $duoc_sua_hs = lop_duoc_phep_chinh_sua($pdo, $s['class_id']);
        if (!$duoc_sua_hs): ?>
        <tr><td><?= htmlspecialchars($s['username']) ?></td><td><?= htmlspecialchars($s['fullname']) ?></td><td><?= htmlspecialchars($s['ten_lop'] ?? '-') ?></td><td><?= (int)$s['so_bai'] ?></td><td class="text-muted">Chỉ xem (ngoài lớp phụ trách)</td></tr>
        <?php continue; endif; ?>
        <tr>
            <td><?= htmlspecialchars($s['username']) ?></td>
            <td><?= htmlspecialchars($s['fullname']) ?></td>
            <td><?= htmlspecialchars($s['ten_lop'] ?? '-') ?></td>
            <td><?= (int)$s['so_bai'] ?></td>
            <td>
                <details class="d-inline-block">
                    <summary class="btn btn-sm btn-warning">Sửa</summary>
                    <form method="POST" class="d-flex gap-1 mt-1">
                        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                        <?= $back_fields ?>
                        <input type="hidden" name="action" value="edit">
                        <input type="hidden" name="id" value="<?= $s['id'] ?>">
                        <input type="text" name="fullname" value="<?= htmlspecialchars($s['fullname']) ?>"
                               class="form-control form-control-sm" maxlength="100" required>
                        <select name="class_id" class="form-select form-select-sm">
                            <?php foreach ($classes_mutable as $c): ?>
                                <option value="<?= $c['id'] ?>" <?= (int)$s['class_id'] === (int)$c['id'] ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['name']) ?> (<?= htmlspecialchars($c['school_year']) ?>)</option>
                            <?php endforeach; ?>
                        </select>
                        <button class="btn btn-sm btn-success">Lưu</button>
                    </form>
                </details>
                <form method="POST" class="d-inline">
                    <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                    <?= $back_fields ?>
                    <input type="hidden" name="action" value="reset_pass">
                    <input type="hidden" name="id" value="<?= $s['id'] ?>">
                    <button class="btn btn-sm btn-secondary"
                            onclick="return confirm('Reset mật khẩu về <?= DEFAULT_PASSWORD ?>?')">Reset MK</button>
                </form>
                <form method="POST" class="d-inline">
                    <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                    <?= $back_fields ?>
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= $s['id'] ?>">
                    <button class="btn btn-sm btn-danger"
                            onclick="return confirm('Xóa học sinh <?= htmlspecialchars($s['fullname'], ENT_QUOTES) ?>? Toàn bộ bài nộp và điểm của em này cũng bị xóa!')">Xóa</button>
                </form>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$students): ?>
        <tr><td colspan="5" class="text-center text-muted">Không có học sinh nào.</td></tr>
    <?php endif; ?>
    </tbody>
</table>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>