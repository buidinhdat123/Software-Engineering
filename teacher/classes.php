<?php
// =============================================
// QUẢN LÝ LỚP HỌC (giáo viên): thêm, sửa, xóa, giao bài đang mở cho lớp
// - Cột "Số bài được giao": số bài tập đang được giao cho lớp (bảng assignment_classes)
// - Nút "Giao bài đang mở": giao cho lớp tất cả bài ĐANG MỞ (chưa khóa, chưa hết hạn)
//   mà lớp chưa có. Lớp tạo sau không tự nhận bài cũ, giáo viên chủ động giao.
//   Bài đã đóng không bị đụng tới; muốn giao riêng từng bài thì dùng trang Quản lý bài tập.
// Yêu cầu CSDL: bảng assignment_classes, teacher_classes (đã có trong chamdiem.sql)
//
// PHÂN QUYỀN: giáo viên thường chỉ thấy các lớp được phân công; sửa / xóa / "Giao bài đang mở" chỉ với lớp của mình
//   (kiểm tra ở máy chủ). Lớp mới tạo tự động được phân công cho người tạo. "Giao bài đang mở" chỉ giao các bài
//   do chính giáo viên đó tạo (không giao hộ bài của giáo viên khác). Quản trị viên thấy và quản lý tất cả.
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');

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


// Về lại trang danh sách (Post/Redirect/Get: F5 không thêm trùng lớp)
function back_to_list() {
    header('Location: /chamdiem/teacher/classes.php');
    exit;
}

// Kiểm tra tên lớp + năm học. Trả về thông báo lỗi, hoặc null nếu hợp lệ
function validate_class($name, $year) {
    if ($name === '')                 return 'Vui lòng nhập tên lớp!';
    if (mb_strlen($name) > 100)       return 'Tên lớp tối đa 100 ký tự!';
    if (!preg_match('/^(\d{4})-(\d{4})$/', $year, $m) || (int)$m[2] !== (int)$m[1] + 1) {
        return 'Năm học phải có dạng 2026-2027 (hai năm liên tiếp)!';
    }
    return null;
}

// Lớp (cùng tên + cùng năm học) đã tồn tại chưa? $except_id: bỏ qua chính lớp đang sửa
function class_exists_already(PDO $pdo, $name, $year, $except_id = 0) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM classes WHERE name=? AND school_year=? AND id<>?");
    $stmt->execute([$name, $year, $except_id]);
    return $stmt->fetchColumn() > 0;
}

// ---- XỬ LÝ POST ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('csrf_verify')) csrf_verify();   // tự bật khi auth.php có CSRF
    $action = $_POST['action'] ?? '';
    $cid    = (int)($_POST['id'] ?? 0);
    if (in_array($action, ['edit', 'delete', 'assign_open'], true)) {
        require_quyen_lop($cid); // quyền xem
        if (!lop_duoc_phep_chinh_sua($pdo, $cid)) {
            chan_truy_cap('Bạn chỉ được thay đổi lớp đã được phân công!');
        }
    }
    if ($action === 'add' && is_admin() && !la_quan_tri_goc()) {
        chan_truy_cap('Quản trị viên được ủy quyền không được tự tạo lớp. Hãy nhờ admin gốc phân công lớp!');
    }
    $name   = trim($_POST['name'] ?? '');
    $year   = trim($_POST['school_year'] ?? '');

    if ($action === 'add' || $action === 'edit') {
        $err = validate_class($name, $year);
        if (!$err && class_exists_already($pdo, $name, $year, $action === 'edit' ? $cid : 0)) {
            $err = "Lớp $name năm học $year đã tồn tại! Nếu bạn dạy lớp này, hãy nhờ quản trị viên phân công lớp cho bạn.";
        }

        if ($err) {
            $_SESSION['flash'] = ['danger', $err];
        } elseif ($action === 'add') {
            $pdo->prepare("INSERT INTO classes (name, school_year) VALUES (?, ?)")->execute([$name, $year]);
            gan_lop_cho_giao_vien((int)$pdo->lastInsertId());   // lớp mới thuộc về người tạo (quản trị viên thấy tất cả nên bỏ qua)
            $_SESSION['flash'] = ['success', 'Đã thêm lớp mới và phân công cho bạn! Lớp mới chưa có bài tập nào, hãy bấm "Giao bài đang mở" nếu muốn giao các bài đang mở của bạn.'];
        } else {
            $pdo->prepare("UPDATE classes SET name=?, school_year=? WHERE id=?")->execute([$name, $year, $cid]);
            $_SESSION['flash'] = ['success', 'Đã cập nhật lớp!'];
        }
        back_to_list();
    }

    // ---- GIAO TẤT CẢ BÀI ĐANG MỞ CHO LỚP ----
    if ($action === 'assign_open') {
        $q = $pdo->prepare("SELECT name FROM classes WHERE id=?");
        $q->execute([$cid]);
        $ten_lop = $q->fetchColumn();

        if ($ten_lop === false) {
            $_SESSION['flash'] = ['danger', 'Lớp không tồn tại!'];
        } else {
            // "Đang mở" = chưa khóa và chưa hết hạn (giống điều kiện học sinh được nộp bài).
            // INSERT IGNORE: bài lớp đã có thì bỏ qua, nên bấm nhiều lần cũng không sao.
            $st = $pdo->prepare(
                "INSERT IGNORE INTO assignment_classes (assignment_id, class_id)
                 SELECT a.id, ? FROM assignments a
                 WHERE a.is_locked = 0 AND a.deadline > ? AND " . loc_bai_tap_sql('a.created_by')
            );
            $st->execute([$cid, date('Y-m-d H:i:s')]);
            $n = $st->rowCount();   // số bài vừa được giao thêm (bài đã giao từ trước không tính)

            $_SESSION['flash'] = $n > 0
                ? ['success', "Đã giao thêm $n bài đang mở cho lớp $ten_lop!"]
                : ['info', "Lớp $ten_lop đã có tất cả bài đang mở, không có bài nào cần giao thêm."];
        }
        back_to_list();
    }

    if ($action === 'delete') {
        // Không cho xóa lớp còn học sinh (bảo toàn dữ liệu)
        $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE class_id=?");
        $chk->execute([$cid]);
        if ($chk->fetchColumn() > 0) {
            $_SESSION['flash'] = ['danger', 'Không thể xóa: lớp này vẫn còn học sinh! Hãy chuyển hoặc xóa học sinh trước.'];
        } else {
            $pdo->prepare("DELETE FROM classes WHERE id=?")->execute([$cid]);
            $_SESSION['flash'] = ['success', 'Đã xóa lớp!'];
        }
        back_to_list();
    }
}

// ---- DỮ LIỆU HIỂN THỊ ----
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Danh sách lớp kèm:
//   so_hs             : số học sinh
//   so_bai            : số bài tập đang được giao cho lớp
//   so_mo_chua_giao   : số bài ĐANG MỞ mà lớp chưa được giao (để hiện/ẩn nút "Giao bài đang mở")
// (năm học mới nhất lên trước)
$stmt = $pdo->prepare(
    "SELECT c.*,
            (SELECT COUNT(*) FROM users u WHERE u.class_id = c.id AND u.role = 'student') AS so_hs,
            (SELECT COUNT(*) FROM assignment_classes ac JOIN assignments a0 ON a0.id = ac.assignment_id
              WHERE ac.class_id = c.id AND " . loc_bai_tap_sql('a0.created_by') . ") AS so_bai,
            (SELECT COUNT(*) FROM assignments a
              WHERE a.is_locked = 0 AND a.deadline > ? AND " . loc_bai_tap_sql('a.created_by') . "
                AND NOT EXISTS (SELECT 1 FROM assignment_classes ac2
                                 WHERE ac2.assignment_id = a.id AND ac2.class_id = c.id)) AS so_mo_chua_giao
     FROM classes c
     WHERE " . loc_lop_sql('c.id') . "
     ORDER BY c.school_year DESC, c.name"
);
$stmt->execute([date('Y-m-d H:i:s')]);
$classes = $stmt->fetchAll();

// Gợi ý năm học hiện tại cho ô nhập (từ tháng 8 là năm học mới)
$nam = (int)date('Y');
if ((int)date('n') < 8) $nam--;
$nam_hoc_goi_y = $nam . '-' . ($nam + 1);

$page_title = 'Quản lý lớp';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<h3>Quản lý lớp học</h3>

<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash[0]) ?>"><?= htmlspecialchars($flash[1]) ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <form method="POST" class="row g-2 align-items-end">
            <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
            <input type="hidden" name="action" value="add">
            <div class="col-md-4">
                <label class="form-label">Tên lớp</label>
                <input type="text" name="name" class="form-control" maxlength="100" placeholder="10A1" required>
            </div>
            <div class="col-md-4">
                <label class="form-label">Năm học</label>
                <input type="text" name="school_year" class="form-control" maxlength="9"
                       value="<?= $nam_hoc_goi_y ?>" placeholder="2026-2027" required>
            </div>
            <div class="col-md-4">
                <button class="btn btn-primary" <?= is_admin() && !la_quan_tri_goc() ? 'disabled title="Chỉ admin gốc được tạo lớp mới"' : '' ?>>Thêm lớp</button>
            </div>
        </form>
    </div>
</div>

<table class="table table-bordered table-hover bg-white">
    <thead class="table-dark">
        <tr><th>Tên lớp</th><th>Năm học</th><th>Số học sinh</th><th>Số bài được giao</th><th width="460">Hành động</th></tr>
    </thead>
    <tbody>
    <?php foreach ($classes as $c):
        $duoc_sua_lop = lop_duoc_phep_chinh_sua($pdo, $c['id']); ?>
        <tr>
            <td><?= htmlspecialchars($c['name']) ?></td>
            <td><?= htmlspecialchars($c['school_year']) ?></td>
            <td><?= (int)$c['so_hs'] ?></td>
            <td>
                <?= (int)$c['so_bai'] ?>
                <?php if ((int)$c['so_mo_chua_giao'] > 0): ?>
                    <div class="small text-warning-emphasis">
                        còn <?= (int)$c['so_mo_chua_giao'] ?> bài đang mở chưa giao
                    </div>
                <?php endif; ?>
            </td>
            <td>
                <?php if (!$duoc_sua_lop): ?>
                    <a class="btn btn-sm btn-primary" href="/chamdiem/teacher/students.php?class_id=<?= (int)$c['id'] ?>">Xem học sinh</a>
                    <span class="text-muted small">Chỉ xem (ngoài lớp phụ trách)</span>
                <?php else: ?>
                <div class="d-flex flex-wrap gap-1 align-items-start">
                    <a class="btn btn-sm btn-primary"
                       href="/chamdiem/teacher/students.php?class_id=<?= $c['id'] ?>">Xem học sinh</a>

                    <!-- Giao tất cả bài đang mở cho lớp (chỉ bật khi còn bài chưa giao) -->
                    <form method="POST" class="d-inline"
                          onsubmit="return confirm('Giao <?= (int)$c['so_mo_chua_giao'] ?> bài đang mở cho lớp <?= htmlspecialchars($c['name'], ENT_QUOTES) ?>?');">
                        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                        <input type="hidden" name="action" value="assign_open">
                        <input type="hidden" name="id" value="<?= $c['id'] ?>">
                        <?php if ((int)$c['so_mo_chua_giao'] > 0): ?>
                            <button class="btn btn-sm btn-success">Giao bài đang mở (<?= (int)$c['so_mo_chua_giao'] ?>)</button>
                        <?php else: ?>
                            <button class="btn btn-sm btn-outline-secondary" type="button" disabled
                                    title="Lớp đã có tất cả bài đang mở, hoặc hiện không có bài nào đang mở">Giao bài đang mở</button>
                        <?php endif; ?>
                    </form>

                    <details>
                        <summary class="btn btn-sm btn-warning d-inline-block">Sửa</summary>
                        <form method="POST" class="d-flex gap-1 mt-1">
                            <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                            <input type="hidden" name="action" value="edit">
                            <input type="hidden" name="id" value="<?= $c['id'] ?>">
                            <input type="text" name="name" value="<?= htmlspecialchars($c['name']) ?>"
                                   class="form-control form-control-sm" maxlength="100" required>
                            <input type="text" name="school_year" value="<?= htmlspecialchars($c['school_year']) ?>"
                                   class="form-control form-control-sm" maxlength="9" required>
                            <button class="btn btn-sm btn-success">Lưu</button>
                        </form>
                    </details>
                    <form method="POST" class="d-inline"
                          onsubmit="return confirm('Xóa lớp <?= htmlspecialchars($c['name'], ENT_QUOTES) ?>?');">
                        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= $c['id'] ?>">
                        <button class="btn btn-sm btn-danger">Xóa</button>
                    </form>
                </div>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$classes): ?>
        <tr><td colspan="5" class="text-center text-muted"><?= is_admin() ? 'Chưa có lớp nào. Hãy thêm lớp ở phía trên.' : 'Bạn chưa phụ trách lớp nào. Hãy thêm lớp ở phía trên (lớp mới sẽ thuộc về bạn) hoặc nhờ quản trị viên phân công.' ?></td></tr>
    <?php endif; ?>
    </tbody>
</table>

<div class="alert alert-light border small mb-3">
    <strong>Giao bài đang mở</strong> chỉ giao các bài chưa khóa và chưa hết hạn
    <?= is_admin() ? '' : 'và do chính bạn tạo (cột "Số bài được giao" cũng chỉ tính bài của bạn)' ?>. Bài đã đóng không bị thay đổi.
    Muốn giao hoặc bỏ giao từng bài, hãy vào
    <a href="/chamdiem/teacher/assignments.php" class="fw-semibold text-decoration-none">Quản lý bài tập &rarr;</a>
</div>

<div class="d-flex flex-wrap gap-2 mb-4">
    <a href="/chamdiem/teacher/students.php" class="btn btn-outline-primary">Quản lý học sinh</a>
    <a href="/chamdiem/teacher/import.php" class="btn btn-outline-success">Import danh sách CSV</a>
</div>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>