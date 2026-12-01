<?php
// =============================================
// QUẢN LÝ GIÁO VIÊN (chỉ quản trị viên)
// Đặt tại: teacher/teachers.php
//   - Danh sách giáo viên: vai trò, trạng thái, lớp phụ trách, số bài đã tạo
//   - Thêm tài khoản (mật khẩu mặc định, bắt đổi ở lần đăng nhập đầu, giống học sinh), phân công lớp ngay khi tạo
//   - Sửa họ tên, reset mật khẩu về mặc định
//   - Vô hiệu hóa / kích hoạt lại (KHÔNG có nút xóa: giáo viên đã tạo bài hoặc chấm điểm không xóa được,
//     vì bảng bài tập và điểm chấm tay tham chiếu tới tài khoản)
//   - Phân công lớp (chọn nhiều lớp), cấp / bỏ quyền quản trị
// Các chặn an toàn (kiểm tra ở máy chủ, không chỉ ẩn nút):
//   - Không tự vô hiệu hóa, không tự bỏ quyền quản trị, không tự reset mật khẩu qua trang này
//     (tài khoản của mình thì dùng trang Đổi mật khẩu)
//   - Luôn phải còn ít nhất một quản trị viên đang hoạt động
//   - Chỉ thao tác trên tài khoản có vai trò giáo viên (không đụng tới học sinh)
// Yêu cầu CSDL: users.is_admin, users.is_active, bảng teacher_classes (xem chamdiem.sql)
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_admin();

const DEFAULT_PASSWORD = '123456';
// Tài khoản gốc có sẵn trong chamdiem.sql; không được đổi username qua giao diện.
const ROOT_ADMIN_USERNAME = 'admin';

$me = (int)$_SESSION['user_id'];
// Không tin vào session để quyết định quyền cấp admin.
$st_root = $pdo->prepare(
    "SELECT COUNT(*) FROM users WHERE id=? AND username=? AND role='teacher' AND is_admin=1 AND is_active=1"
);
$st_root->execute([$me, ROOT_ADMIN_USERNAME]);
$la_admin_goc = (int)$st_root->fetchColumn() === 1;


function back_to_list() {
    header('Location: /chamdiem/teacher/teachers.php');
    exit;
}

/** Lấy một tài khoản giáo viên theo mã (null nếu không có hoặc không phải giáo viên). */
function tim_giao_vien(PDO $pdo, $id) {
    $st = $pdo->prepare("SELECT id, username, fullname, is_admin, is_active FROM users WHERE id = ? AND role = 'teacher'");
    $st->execute([(int)$id]);
    return $st->fetch() ?: null;
}

/** Số quản trị viên đang hoạt động. */
function dem_quan_tri_hoat_dong(PDO $pdo) {
    return (int)$pdo->query(
        "SELECT COUNT(*) FROM users WHERE role = 'teacher' AND is_admin = 1 AND is_active = 1"
    )->fetchColumn();
}

/** Lọc danh sách mã lớp: chỉ giữ mã số nguyên dương, không trùng. */
function lam_sach_ma_lop($raw) {
    return array_values(array_unique(array_filter(array_map('intval', (array)$raw), fn($v) => $v > 0)));
}

/** Tất cả mã trong $ids có là lớp tồn tại không? (mảng rỗng -> true) */
function cac_lop_ton_tai(PDO $pdo, array $ids) {
    if (!$ids) return true;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $pdo->prepare("SELECT COUNT(*) FROM classes WHERE id IN ($in)");
    $st->execute($ids);
    return (int)$st->fetchColumn() === count($ids);
}

/** Ghi lại danh sách lớp phụ trách (xóa cũ, ghi mới). Gọi bên trong transaction. */
function luu_phan_cong(PDO $pdo, $teacher_id, array $class_ids) {
    $pdo->prepare("DELETE FROM teacher_classes WHERE teacher_id = ?")->execute([$teacher_id]);
    $ins = $pdo->prepare("INSERT INTO teacher_classes (teacher_id, class_id) VALUES (?, ?)");
    foreach ($class_ids as $cid) $ins->execute([$teacher_id, $cid]);
}

// ---- XỬ LÝ POST ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    // Phương án A: chỉ admin gốc được thay đổi tài khoản / phân công lớp.
    // Chặn cả POST trực tiếp, tránh admin ủy quyền tự gán thêm lớp hoặc reset MK để mượn quyền.
    if (!$la_admin_goc) {
        chan_truy_cap('Chỉ quản trị viên gốc được thay đổi tài khoản và phân công giáo viên.');
    }
    $action = $_POST['action'] ?? '';
    $tid    = (int)($_POST['id'] ?? 0);

    // ---- THÊM TÀI KHOẢN GIÁO VIÊN ----
    if ($action === 'add') {
        $username  = trim($_POST['username'] ?? '');
        $fullname  = trim($_POST['fullname'] ?? '');
        $class_ids = lam_sach_ma_lop($_POST['class_ids'] ?? []);
        $la_admin  = !empty($_POST['is_admin']) ? 1 : 0;

        $chk = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
        $chk->execute([$username]);

        if ($la_admin && !$la_admin_goc) {
            $_SESSION['flash'] = ['danger', 'Chỉ quản trị viên gốc mới được cấp quyền quản trị!'];
        } elseif (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
            $_SESSION['flash'] = ['danger', 'Tên đăng nhập chỉ gồm chữ không dấu, số, . _ - (3–50 ký tự)!'];
        } elseif ($fullname === '' || mb_strlen($fullname) > 100) {
            $_SESSION['flash'] = ['danger', 'Họ tên không được để trống và tối đa 100 ký tự!'];
        } elseif ($chk->fetchColumn() > 0) {
            $_SESSION['flash'] = ['danger', "Tên đăng nhập \"$username\" đã tồn tại!"];
        } elseif (!cac_lop_ton_tai($pdo, $class_ids)) {
            $_SESSION['flash'] = ['danger', 'Có lớp được chọn không tồn tại!'];
        } else {
            try {
                $pdo->beginTransaction();
                $pdo->prepare(
                    "INSERT INTO users (username, password, fullname, role, must_change_password, is_admin, is_active)
                     VALUES (?, ?, ?, 'teacher', 1, ?, 1)"
                )->execute([$username, password_hash(DEFAULT_PASSWORD, PASSWORD_DEFAULT), $fullname, $la_admin]);
                luu_phan_cong($pdo, (int)$pdo->lastInsertId(), $class_ids);
                $pdo->commit();
                $_SESSION['flash'] = ['success', 'Đã thêm giáo viên (mật khẩu mặc định: ' . DEFAULT_PASSWORD
                    . ', thầy/cô sẽ phải đổi mật khẩu khi đăng nhập lần đầu)!'];
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $_SESSION['flash'] = ['danger', 'Không thêm được giáo viên, vui lòng thử lại!'];
            }
        }
        back_to_list();
    }

    // Các thao tác còn lại: tài khoản đích phải là giáo viên
    $t = tim_giao_vien($pdo, $tid);

    // Quản trị viên được ủy quyền không được thao tác lên các quản trị viên khác.
    // Bảo vệ tài khoản gốc khỏi mọi thao tác quản lý từ trang này, kể cả POST trực tiếp.
    if ($t && $tid !== $me && (
        $t['username'] === ROOT_ADMIN_USERNAME ||
        (!$la_admin_goc && (int)$t['is_admin'] === 1)
    )) {
        $_SESSION['flash'] = ['danger', 'Bạn không được thay đổi tài khoản quản trị viên này.'];
        back_to_list();
    }
    // Không cho admin thường tự cấp/bỏ quyền bằng cách gửi POST trực tiếp.
    if ($action === 'set_admin' && !$la_admin_goc) {
        $_SESSION['flash'] = ['danger', 'Chỉ quản trị viên gốc mới được cấp hoặc thu hồi quyền quản trị.'];
        back_to_list();
    }


    // ---- SỬA HỌ TÊN ----
    if ($action === 'edit') {
        $fullname = trim($_POST['fullname'] ?? '');
        if (!$t) {
            $_SESSION['flash'] = ['danger', 'Giáo viên không tồn tại!'];
        } elseif ($fullname === '' || mb_strlen($fullname) > 100) {
            $_SESSION['flash'] = ['danger', 'Họ tên không được để trống và tối đa 100 ký tự!'];
        } else {
            $pdo->prepare("UPDATE users SET fullname = ? WHERE id = ? AND role = 'teacher'")->execute([$fullname, $tid]);
            $_SESSION['flash'] = ['success', 'Đã cập nhật họ tên!'];
        }
        back_to_list();
    }

    // ---- RESET MẬT KHẨU ----
    if ($action === 'reset_pass') {
        if (!$t) {
            $_SESSION['flash'] = ['danger', 'Giáo viên không tồn tại!'];
        } elseif ($tid === $me) {
            $_SESSION['flash'] = ['danger', 'Tài khoản của chính bạn: hãy dùng trang "Đổi mật khẩu" ở menu bên trái.'];
        } else {
            $pdo->prepare("UPDATE users SET password = ?, must_change_password = 1 WHERE id = ? AND role = 'teacher'")
                ->execute([password_hash(DEFAULT_PASSWORD, PASSWORD_DEFAULT), $tid]);
            $_SESSION['flash'] = ['success', 'Đã reset mật khẩu của ' . $t['fullname'] . ' về ' . DEFAULT_PASSWORD
                . '! Thầy/cô sẽ phải đặt mật khẩu mới khi đăng nhập lại.'];
        }
        back_to_list();
    }

    // ---- VÔ HIỆU HÓA / KÍCH HOẠT LẠI ----
    if ($action === 'toggle_active') {
        if (!$t) {
            $_SESSION['flash'] = ['danger', 'Giáo viên không tồn tại!'];
        } elseif ($tid === $me) {
            $_SESSION['flash'] = ['danger', 'Bạn không thể tự vô hiệu hóa tài khoản của chính mình!'];
        } elseif ((int)$t['is_active'] === 1 && (int)$t['is_admin'] === 1 && dem_quan_tri_hoat_dong($pdo) <= 1) {
            $_SESSION['flash'] = ['danger', 'Không thể vô hiệu hóa quản trị viên đang hoạt động cuối cùng!'];
        } else {
            $moi = (int)$t['is_active'] === 1 ? 0 : 1;
            $pdo->prepare("UPDATE users SET is_active = ? WHERE id = ? AND role = 'teacher'")->execute([$moi, $tid]);
            $_SESSION['flash'] = ['success', $moi
                ? 'Đã kích hoạt lại tài khoản ' . $t['fullname'] . '.'
                : 'Đã vô hiệu hóa tài khoản ' . $t['fullname'] . ' (thầy/cô sẽ bị đăng xuất ở lần truy cập kế tiếp).'];
        }
        back_to_list();
    }

    // ---- CẤP / BỎ QUYỀN QUẢN TRỊ ----
    if ($action === 'set_admin') {
        $muon = (int)($_POST['value'] ?? 0) === 1 ? 1 : 0;
        if (!$t) {
            $_SESSION['flash'] = ['danger', 'Giáo viên không tồn tại!'];
        } elseif ($muon === 0 && $tid === $me) {
            $_SESSION['flash'] = ['danger', 'Bạn không thể tự bỏ quyền quản trị của chính mình!'];
        } elseif ($muon === 0 && (int)$t['is_admin'] === 1 && (int)$t['is_active'] === 1 && dem_quan_tri_hoat_dong($pdo) <= 1) {
            $_SESSION['flash'] = ['danger', 'Phải còn ít nhất một quản trị viên đang hoạt động!'];
        } elseif ($muon === 1 && (int)$t['is_active'] !== 1) {
            $_SESSION['flash'] = ['danger', 'Hãy kích hoạt tài khoản trước khi cấp quyền quản trị.'];
        } else {
            $pdo->prepare("UPDATE users SET is_admin = ? WHERE id = ? AND role = 'teacher'")->execute([$muon, $tid]);
            $_SESSION['flash'] = ['success', $muon
                ? 'Đã cấp quyền quản trị cho ' . $t['fullname'] . '.'
                : 'Đã bỏ quyền quản trị của ' . $t['fullname'] . '.'];
        }
        back_to_list();
    }

    // ---- PHÂN CÔNG LỚP ----
    if ($action === 'assign_classes') {
        $class_ids = lam_sach_ma_lop($_POST['class_ids'] ?? []);
        if (!$t) {
            $_SESSION['flash'] = ['danger', 'Giáo viên không tồn tại!'];
        } elseif (!cac_lop_ton_tai($pdo, $class_ids)) {
            $_SESSION['flash'] = ['danger', 'Có lớp được chọn không tồn tại!'];
        } else {
            try {
                $pdo->beginTransaction();
                luu_phan_cong($pdo, $tid, $class_ids);
                $pdo->commit();
                $_SESSION['flash'] = ['success', 'Đã cập nhật lớp phụ trách của ' . $t['fullname'] . ' ('
                    . count($class_ids) . ' lớp).'];
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $_SESSION['flash'] = ['danger', 'Không lưu được phân công, vui lòng thử lại!'];
            }
        }
        back_to_list();
    }
}

// ---- DỮ LIỆU HIỂN THỊ ----
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$classes = $pdo->query("SELECT id, name, school_year FROM classes ORDER BY school_year DESC, name")->fetchAll();

$teachers = $pdo->query(
    "SELECT u.id, u.username, u.fullname, u.is_admin, u.is_active, u.must_change_password,
            (SELECT COUNT(*) FROM assignments a WHERE a.created_by = u.id) AS so_bai
     FROM users u
     WHERE u.role = 'teacher'
     ORDER BY u.is_admin DESC, u.is_active DESC, u.fullname"
)->fetchAll();

// Lớp phụ trách của từng giáo viên: [mã giáo viên] => [mã lớp => true]
$phan_cong = [];
foreach ($pdo->query("SELECT teacher_id, class_id FROM teacher_classes") as $r) {
    $phan_cong[(int)$r['teacher_id']][(int)$r['class_id']] = true;
}
$ten_lop = [];   // [mã lớp] => "10A1 (2026-2027)"
foreach ($classes as $c) $ten_lop[(int)$c['id']] = $c['name'] . ' (' . $c['school_year'] . ')';

$page_title = 'Quản lý giáo viên';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';

// Ô chọn nhiều lớp (checkbox), dùng cho form thêm và form phân công
function o_chon_lop(array $classes, array $da_chon, $prefix) {
    if (!$classes) return '<span class="text-muted small">Chưa có lớp nào.</span>';
    $h = '<div class="d-flex flex-wrap gap-3">';
    foreach ($classes as $c) {
        $id = $prefix . '_' . (int)$c['id'];
        $h .= '<div class="form-check">'
            . '<input class="form-check-input" type="checkbox" name="class_ids[]" value="' . (int)$c['id'] . '" id="' . $id . '"'
            . (isset($da_chon[(int)$c['id']]) ? ' checked' : '') . '>'
            . '<label class="form-check-label" for="' . $id . '">' . htmlspecialchars($c['name'])
            . ' <small class="text-muted">(' . htmlspecialchars($c['school_year']) . ')</small></label></div>';
    }
    return $h . '</div>';
}
?>

<h3>Quản lý giáo viên</h3>
<p class="text-muted small">
    Giáo viên thường chỉ thấy <strong>các lớp được phân công</strong>, <strong>bài tập do mình tạo</strong> và học sinh
    thuộc các lớp đó. <strong>Quản trị viên</strong> thấy tất cả và quản lý tài khoản giáo viên.
    Chỉ tài khoản gốc <strong>admin</strong> được cấp/thu hồi quyền quản trị.
    Quản trị viên được ủy quyền chỉ xem danh sách giáo viên; chỉ admin gốc được phân công lớp, reset mật khẩu, quản lý tài khoản.
    Tài khoản không xóa được, chỉ vô hiệu hóa (để giữ bài tập và điểm đã chấm).
</p>

<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash[0]) ?>"><?= htmlspecialchars($flash[1]) ?></div>
<?php endif; ?>

<!-- THÊM GIÁO VIÊN -->
<?php if ($la_admin_goc): ?>
<div class="card mb-4"><div class="card-body">
    <h5 class="card-title">Thêm giáo viên</h5>
    <form method="POST" class="row g-3">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="add">
        <div class="col-md-4">
            <label class="form-label">Tên đăng nhập</label>
            <input type="text" name="username" class="form-control" maxlength="50"
                   pattern="[A-Za-z0-9._\-]{3,50}" title="Chữ không dấu, số, . _ - (3–50 ký tự)" required>
        </div>
        <div class="col-md-5">
            <label class="form-label">Họ tên</label>
            <input type="text" name="fullname" class="form-control" maxlength="100" required>
        </div>
        <div class="col-md-3 d-flex align-items-end">
            <div class="form-check" <?= $la_admin_goc ? '' : 'style="display:none"' ?>>
                <input class="form-check-input" type="checkbox" name="is_admin" value="1" id="addAdmin">
                <label class="form-check-label" for="addAdmin">Cấp quyền quản trị</label>
            </div>
        </div>
        <div class="col-12">
            <label class="form-label">Lớp phụ trách <span class="text-muted small">(có thể phân công sau)</span></label>
            <?= o_chon_lop($classes, [], 'add') ?>
        </div>
        <div class="col-12">
            <button class="btn btn-primary">Thêm giáo viên</button>
            <span class="form-text ms-2">Mật khẩu mặc định: <code><?= DEFAULT_PASSWORD ?></code>, thầy/cô phải đổi khi đăng nhập lần đầu.</span>
        </div>
    </form>
</div></div>

<?php endif; ?>
<!-- DANH SÁCH GIÁO VIÊN -->
<table class="table table-bordered table-hover bg-white align-middle">
    <thead class="table-dark">
        <tr>
            <th>Tên đăng nhập</th><th>Họ tên</th><th>Vai trò</th><th>Trạng thái</th>
            <th>Lớp phụ trách</th><th>Bài đã tạo</th><th width="360">Hành động</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($teachers as $t):
        $tid_row   = (int)$t['id'];
        $la_toi    = $tid_row === $me;
        $la_admin  = (int)$t['is_admin'] === 1;
        $hoat_dong = (int)$t['is_active'] === 1;
        $lop_cua   = $phan_cong[$tid_row] ?? [];
    ?>
        <tr class="<?= $hoat_dong ? '' : 'table-secondary' ?>">
            <td>
                <?= htmlspecialchars($t['username']) ?>
                <?php if ($la_toi): ?><span class="badge bg-info text-dark">Bạn</span><?php endif; ?>
            </td>
            <td><?= htmlspecialchars($t['fullname']) ?></td>
            <td>
                <?php if ($t['username'] === ROOT_ADMIN_USERNAME): ?><span class="badge bg-danger">Quản trị gốc</span>
                <?php elseif ($la_admin): ?><span class="badge bg-danger">Quản trị viên</span>
                <?php else: ?><span class="badge bg-secondary">Giáo viên</span><?php endif; ?>
            </td>
            <td>
                <?php if ($hoat_dong): ?><span class="badge bg-success">Hoạt động</span>
                <?php else: ?><span class="badge bg-dark">Đã vô hiệu hóa</span><?php endif; ?>
                <?php if ($hoat_dong && (int)$t['must_change_password'] === 1): ?>
                    <div class="small text-muted">chưa đổi mật khẩu</div>
                <?php endif; ?>
            </td>
            <td>
                <?php if ($la_admin): ?>
                    <span class="badge bg-primary">Tất cả lớp</span>
                <?php elseif ($lop_cua): ?>
                    <?= htmlspecialchars(implode(', ', array_map(fn($cid) => $ten_lop[$cid] ?? ('#' . $cid), array_keys($lop_cua)))) ?>
                <?php else: ?>
                    <span class="text-danger">Chưa phân công</span>
                <?php endif; ?>
            </td>
            <td><?= (int)$t['so_bai'] ?></td>
            <td>
                <?php if ($la_admin_goc): ?>
                <div class="d-flex flex-wrap gap-1 align-items-start">
                    <?php if ($t['username'] !== ROOT_ADMIN_USERNAME && ($la_admin_goc || !$la_admin)): ?>
                    <details>
                        <summary class="btn btn-sm btn-warning d-inline-block">Sửa tên</summary>
                        <form method="POST" class="d-flex gap-1 mt-1">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="edit">
                            <input type="hidden" name="id" value="<?= $tid_row ?>">
                            <input type="text" name="fullname" value="<?= htmlspecialchars($t['fullname']) ?>"
                                   class="form-control form-control-sm" maxlength="100" required>
                            <button class="btn btn-sm btn-success">Lưu</button>
                        </form>
                    </details>

                    <details>
                        <summary class="btn btn-sm btn-primary d-inline-block">Phân công lớp</summary>
                        <form method="POST" class="mt-1 p-2 border rounded bg-light" style="min-width:260px">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="assign_classes">
                            <input type="hidden" name="id" value="<?= $tid_row ?>">
                            <?= o_chon_lop($classes, $lop_cua, 't' . $tid_row) ?>
                            <?php if ($la_admin): ?>
                                <div class="form-text">Quản trị viên vẫn thấy tất cả lớp; phân công chỉ có tác dụng khi bỏ quyền quản trị.</div>
                            <?php endif; ?>
                            <button class="btn btn-sm btn-success mt-2">Lưu phân công</button>
                        </form>
                    </details>

                    <?php endif; ?>
                    <?php if (!$la_toi && $t['username'] !== ROOT_ADMIN_USERNAME && ($la_admin_goc || !$la_admin)): ?>
                        <form method="POST" class="d-inline"
                              onsubmit="return confirm('Reset mật khẩu của <?= htmlspecialchars($t['fullname'], ENT_QUOTES) ?> về <?= DEFAULT_PASSWORD ?>?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="reset_pass">
                            <input type="hidden" name="id" value="<?= $tid_row ?>">
                            <button class="btn btn-sm btn-secondary">Reset MK</button>
                        </form>

                        <?php if ($hoat_dong && $la_admin_goc && $t['username'] !== ROOT_ADMIN_USERNAME): ?>
                            <form method="POST" class="d-inline"
                                  onsubmit="return confirm('<?= $la_admin ? 'Bỏ quyền quản trị của ' : 'Cấp quyền quản trị cho ' ?><?= htmlspecialchars($t['fullname'], ENT_QUOTES) ?>?');">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="set_admin">
                                <input type="hidden" name="id" value="<?= $tid_row ?>">
                                <input type="hidden" name="value" value="<?= $la_admin ? 0 : 1 ?>">
                                <button class="btn btn-sm btn-outline-danger"><?= $la_admin ? 'Bỏ quyền QT' : 'Cấp quyền QT' ?></button>
                            </form>
                        <?php endif; ?>

                        <form method="POST" class="d-inline"
                              onsubmit="return confirm('<?= $hoat_dong ? 'Vô hiệu hóa tài khoản ' : 'Kích hoạt lại tài khoản ' ?><?= htmlspecialchars($t['fullname'], ENT_QUOTES) ?>?');">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="toggle_active">
                            <input type="hidden" name="id" value="<?= $tid_row ?>">
                            <button class="btn btn-sm <?= $hoat_dong ? 'btn-outline-dark' : 'btn-success' ?>">
                                <?= $hoat_dong ? 'Vô hiệu hóa' : 'Kích hoạt' ?></button>
                        </form>
                    <?php else: ?>
                        <span class="text-muted small align-self-center">Tài khoản của bạn: đổi mật khẩu ở menu bên trái.</span>
                    <?php endif; ?>
                </div>
                <?php else: ?>
                    <span class="text-muted small">Chỉ xem</span>
                <?php endif; ?>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$teachers): ?>
        <tr><td colspan="7" class="text-center text-muted">Chưa có giáo viên nào.</td></tr>
    <?php endif; ?>
    </tbody>
</table>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>