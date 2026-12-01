<?php
// =============================================
// KIỂM TRA ĐĂNG NHẬP & PHÂN QUYỀN
// Mỗi trang trong hệ thống phải include file này ở đầu tiên
//
// PHÂN QUYỀN GIÁO VIÊN (mọi trang chỉ gọi các hàm dưới đây, đổi luật thì chỉ sửa ở file này):
//   - Quản trị viên (users.is_admin = 1): thấy và quản lý mọi lớp, mọi bài, mọi học sinh; quản lý giáo viên.
//   - Giáo viên thường: chỉ thấy các LỚP được phân công (bảng teacher_classes), các BÀI TẬP do mình tạo
//     (assignments.created_by) và học sinh thuộc các lớp mình phụ trách.
//   - Tài khoản bị vô hiệu hóa (users.is_active = 0) bị đăng xuất ngay ở lượt truy cập kế tiếp.
//   - Quyền được đọc từ CSDL ở MỖI lượt truy cập (không lưu trong phiên đăng nhập), nên khóa tài khoản
//     hoặc rút quyền lớp có hiệu lực ngay.
//
// Hàm kiểm tra (trả về true/false):
//   is_admin($user_id = null)                      đang đăng nhập (hoặc $user_id) có phải quản trị viên
//   lop_cua_giao_vien($teacher_id = null)          mảng mã các lớp được xem (quản trị viên: tất cả lớp)
//   giao_vien_duoc_xem_lop($class_id)
//   giao_vien_duoc_xem_hoc_sinh($student_id)       học sinh có thuộc lớp mình phụ trách không
//   giao_vien_duoc_xem_bai_tap($assignment_id)     bài do mình tạo (quản trị viên: mọi bài)
//   giao_vien_duoc_xem_bai_nop($submission_id)     bài tập của mình VÀ học sinh thuộc lớp mình
// Hàm chặn truy cập (dừng trang với mã 403 nếu không có quyền): đặt ngay sau require_role('teacher')
//   require_admin()
//   require_quyen_lop($class_id) / require_quyen_hoc_sinh($student_id)
//   require_quyen_bai_tap($assignment_id) / require_quyen_bai_nop($submission_id)
// Hàm hỗ trợ lọc danh sách bằng SQL (trả về chuỗi điều kiện, nối bằng AND):
//   loc_lop_sql('c.id')            ->  "c.id IN (1,2)"   (quản trị viên: "1=1")
//   loc_lop_sql('u.class_id')      ->  dùng để lọc học sinh theo lớp
//   loc_bai_tap_sql('a.created_by')->  "a.created_by = 5" (quản trị viên: "1=1")
//   sql_in_ids([1,2,3])            ->  "(1,2,3)"  ("(NULL)" nếu rỗng, nên IN (NULL) không khớp dòng nào)
//   gan_lop_cho_giao_vien($class_id)  gán lớp vừa tạo cho giáo viên đang đăng nhập
//   xoa_cache_quyen()              xóa bộ nhớ tạm quyền (khi vừa đổi phân công trong cùng một lượt chạy)
// Lưu ý: tên cột truyền vào loc_*_sql() phải là hằng số do lập trình viên viết, KHÔNG lấy từ dữ liệu người dùng.
// =============================================
define('BASE_URL', '/chamdiem');

// Múi giờ chung của cả hệ thống (giờ Việt Nam). Phải đặt TRƯỚC khi mở session và kết nối CSDL.
// Quan trọng cho hạn nộp bài: time(), strtotime(), date() đều dùng múi giờ này, và
// config/database.php đặt múi giờ của MySQL theo đúng múi giờ này (để cột TIMESTAMP khớp).
define('APP_TIMEZONE', 'Asia/Ho_Chi_Minh');
date_default_timezone_set(APP_TIMEZONE);

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,     // JS không đọc được cookie session
        'samesite' => 'Lax',    // chặn phần lớn CSRF từ site khác
    ]);
    session_start();
}
require_once __DIR__ . '/../config/database.php';

// ---------------------------------------------
// Bộ nhớ tạm cho quyền (chỉ sống trong một lượt truy cập trang)
// ---------------------------------------------
function &quyen_cache() {
    static $c = [];
    return $c;
}
function xoa_cache_quyen() {
    $c =& quyen_cache();
    $c = [];
}

// Báo lỗi rõ ràng khi CSDL chưa chạy phần nâng cấp (thiếu cột / bảng), thay vì lỗi PDO khó hiểu
function xu_ly_loi_csdl_quyen(PDOException $e) {
    if (in_array((string)$e->getCode(), ['42S02', '42S22'], true)) {
        die('Cơ sở dữ liệu chưa được nâng cấp (thiếu cột users.is_admin / users.is_active hoặc bảng teacher_classes). '
          . 'Hãy chạy phần "Quản lý giáo viên + phân quyền" trong file chamdiem.sql rồi tải lại trang.');
    }
    throw $e;
}

/** Thông tin tài khoản đọc từ CSDL: ['id','role','class_id','is_admin','is_active'] hoặc null nếu không có. */
function tai_khoan($user_id = null) {
    global $pdo;
    $user_id = (int)($user_id ?? ($_SESSION['user_id'] ?? 0));
    if ($user_id <= 0) return null;

    $c =& quyen_cache();
    $key = 'tk' . $user_id;
    if (!array_key_exists($key, $c)) {
        try {
            $st = $pdo->prepare("SELECT id, role, class_id, is_admin, is_active, must_change_password, password FROM users WHERE id = ?");
            $st->execute([$user_id]);
            $c[$key] = $st->fetch() ?: null;
        } catch (PDOException $e) {
            xu_ly_loi_csdl_quyen($e);
        }
    }
    return $c[$key];
}

// Mỗi phiên gắn với phiên bản mật khẩu tại lúc đăng nhập.
// Reset hoặc đổi mật khẩu sẽ làm mọi phiên cũ hết hiệu lực ở yêu cầu tiếp theo.
function phien_hop_le_voi_mat_khau($tk) {
    return $tk && isset($_SESSION['password_fingerprint'])
        && is_string($_SESSION['password_fingerprint'])
        && hash_equals(hash('sha256', (string)$tk['password']), $_SESSION['password_fingerprint']);
}

function huy_phien_dang_nhap() {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
    }
    session_destroy();
}

// ---------------------------------------------
// Đăng nhập / vai trò
// ---------------------------------------------

// Bắt buộc phải đăng nhập, chưa đăng nhập thì về trang login
function require_login() {
    if (!isset($_SESSION['user_id'])) {
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    }

    // Tài khoản đã bị xóa hoặc vô hiệu hóa: đăng xuất ngay (kiểm tra từ CSDL mỗi lượt truy cập)
    $tk = tai_khoan();
    if (!$tk || !(int)$tk['is_active']) {
        huy_phien_dang_nhap();
        header('Location: ' . BASE_URL . '/login.php?khoa=1');
        exit;
    }
    if (!phien_hop_le_voi_mat_khau($tk)) {
        huy_phien_dang_nhap();
        header('Location: ' . BASE_URL . '/login.php?phien=1');
        exit;
    }
    $_SESSION['role'] = $tk['role'];   // đồng bộ vai trò theo CSDL
    // Đồng bộ trạng thái đổi mật khẩu kể cả khi quản trị viên reset trong phiên cũ.
    if ((int)$tk['must_change_password'] === 1) {
        $_SESSION['must_change_password'] = 1;
    } else {
        unset($_SESSION['must_change_password']);
    }

    // Chưa đổi mật khẩu thì chỉ được vào trang đổi mật khẩu
    if (!empty($_SESSION['must_change_password'])
        && basename($_SERVER['PHP_SELF']) !== 'change_password.php') {
        header('Location: ' . BASE_URL . '/change_password.php');
        exit;
    }
}

// Bắt buộc đúng vai trò: require_role('teacher') hoặc require_role('student')
function require_role($role) {
    require_login();
    if ($_SESSION['role'] !== $role) {
        http_response_code(403);
        die('Bạn không có quyền truy cập trang này! <a href="' . BASE_URL . '/index.php">Về trang chủ</a>');
    }
}

// Lấy thông tin user đang đăng nhập
function current_user() {
    $tk = tai_khoan();
    return [
        'id'       => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'fullname' => $_SESSION['fullname'],
        'role'     => $_SESSION['role'],
        'class_id' => $_SESSION['class_id'] ?? null,
        'is_admin' => !empty($tk['is_admin']) && ($tk['role'] ?? '') === 'teacher',
    ];
}

// ---- GIAO BÀI THEO LỚP (phía học sinh) ----
// Bài tập có được giao cho LỚP HIỆN TẠI của học sinh không?
// - Lớp lấy trực tiếp từ CSDL (KHÔNG dùng $_SESSION['class_id']) nên giáo viên chuyển lớp
//   cho em là có hiệu lực ngay, không cần đăng nhập lại.
// - Học sinh chưa có lớp, hoặc tài khoản không phải học sinh -> luôn false.
// Dùng ở: student/view_assignment.php, student/run_sample.php
// (muốn đổi quy tắc "được giao" thì chỉ cần sửa hàm này)
function hoc_sinh_duoc_giao_bai(PDO $pdo, $assignment_id, $student_id) {
    $stmt = $pdo->prepare(
        "SELECT 1 FROM assignment_classes ac
         JOIN users u ON u.class_id = ac.class_id AND u.role = 'student'
         WHERE ac.assignment_id = ? AND u.id = ? LIMIT 1"
    );
    $stmt->execute([(int)$assignment_id, (int)$student_id]);
    return (bool)$stmt->fetchColumn();
}

// ---------------------------------------------
// PHÂN QUYỀN GIÁO VIÊN
// ---------------------------------------------

/** Giáo viên (đang hoạt động) ứng với $teacher_id (mặc định: người đang đăng nhập), hoặc null. */
function giao_vien_hop_le($teacher_id = null) {
    $tk = tai_khoan($teacher_id);
    if (!$tk || $tk['role'] !== 'teacher' || !(int)$tk['is_active']) return null;
    return $tk;
}

/** Có phải quản trị viên không (chỉ giáo viên đang hoạt động mới có thể là quản trị viên). */
function is_admin($user_id = null) {
    $tk = giao_vien_hop_le($user_id);
    return $tk !== null && (int)$tk['is_admin'] === 1;
}

/** Chỉ cho quản trị viên: đặt ngay sau require_role('teacher'). */
function require_admin() {
    require_role('teacher');
    if (!is_admin()) {
        chan_truy_cap('Chỉ quản trị viên mới được dùng chức năng này!');
    }
}

/** Dừng trang với mã 403 và thông báo. */
function chan_truy_cap($thong_bao = 'Bạn không có quyền truy cập nội dung này!') {
    http_response_code(403);
    die(htmlspecialchars($thong_bao) . ' <a href="' . BASE_URL . '/teacher/dashboard.php">Về trang chủ</a>');
}

/** Mảng mã các lớp giáo viên được xem: quản trị viên = mọi lớp; giáo viên thường = lớp được phân công. */
function lop_cua_giao_vien($teacher_id = null) {
    global $pdo;
    $tk = giao_vien_hop_le($teacher_id);
    if (!$tk) return [];

    $c =& quyen_cache();
    $key = 'lop' . (int)$tk['id'];
    if (!isset($c[$key])) {
        try {
            if ((int)$tk['is_admin'] === 1) {
                $c[$key] = array_map('intval', $pdo->query("SELECT id FROM classes")->fetchAll(PDO::FETCH_COLUMN));
            } else {
                $st = $pdo->prepare("SELECT class_id FROM teacher_classes WHERE teacher_id = ?");
                $st->execute([(int)$tk['id']]);
                $c[$key] = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
            }
        } catch (PDOException $e) {
            xu_ly_loi_csdl_quyen($e);
        }
    }
    return $c[$key];
}

/** Quản trị viên gốc: định danh từ DB, không tin session. Dùng username gốc hiện có của dự án. */
function la_quan_tri_goc($teacher_id = null) {
    global $pdo;
    $tk = giao_vien_hop_le($teacher_id);
    if (!$tk || (int)$tk['is_admin'] !== 1) return false;
    $st = $pdo->prepare("SELECT 1 FROM users WHERE id=? AND username='admin' AND role='teacher' AND is_admin=1 AND is_active=1");
    $st->execute([(int)$tk['id']]);
    return (bool)$st->fetchColumn();
}

/** Quyền SỬA ĐIỂM tách riêng quyền XEM: admin gốc toàn hệ thống;
 * admin ủy quyền chỉ lớp trong teacher_classes; GV thường cần lớp phụ trách VÀ bài do mình tạo.
 */
function duoc_sua_diem_bai_nop($submission_id, $teacher_id = null) {
    global $pdo;
    $tk = giao_vien_hop_le($teacher_id);
    if (!$tk) return false;
    $st = $pdo->prepare("SELECT s.assignment_id, u.class_id, a.created_by
                         FROM submissions s
                         JOIN users u ON u.id=s.student_id AND u.role='student'
                         JOIN assignments a ON a.id=s.assignment_id
                         WHERE s.id=?");
    $st->execute([(int)$submission_id]);
    $row = $st->fetch();
    if (!$row) return false;
    if (la_quan_tri_goc($tk['id'])) return true;
    if ($row['class_id'] === null) return false;
    $q = $pdo->prepare("SELECT 1 FROM teacher_classes WHERE teacher_id=? AND class_id=?");
    $q->execute([(int)$tk['id'], (int)$row['class_id']]);
    if (!$q->fetchColumn()) return false;
    return (int)$tk['is_admin'] === 1 || (int)$row['created_by'] === (int)$tk['id'];
}

function require_quyen_sua_diem($submission_id) {
    if (!duoc_sua_diem_bai_nop($submission_id)) {
        chan_truy_cap('Bạn chỉ được chấm hoặc sửa điểm trong phạm vi lớp được phân công!');
    }
}

/** Giáo viên có được xem / quản lý lớp này không? */
function giao_vien_duoc_xem_lop($class_id, $teacher_id = null) {
    $class_id = (int)$class_id;
    return $class_id > 0 && in_array($class_id, lop_cua_giao_vien($teacher_id), true);
}

/** Giáo viên có được xem / quản lý học sinh này không? (học sinh phải thuộc lớp mình phụ trách) */
function giao_vien_duoc_xem_hoc_sinh($student_id, $teacher_id = null) {
    $hs = tai_khoan($student_id);
    if (!$hs || $hs['role'] !== 'student') return false;
    if (is_admin($teacher_id)) return true;          // quản trị viên: mọi học sinh
    return giao_vien_duoc_xem_lop($hs['class_id'], $teacher_id);
}

/** Giáo viên có được xem / sửa bài tập này không? (bài do mình tạo; quản trị viên: mọi bài có thật) */
function giao_vien_duoc_xem_bai_tap($assignment_id, $teacher_id = null) {
    global $pdo;
    $tk = giao_vien_hop_le($teacher_id);
    if (!$tk) return false;

    $c =& quyen_cache();
    $key = 'bt' . (int)$assignment_id;
    if (!array_key_exists($key, $c)) {
        $st = $pdo->prepare("SELECT created_by FROM assignments WHERE id = ?");
        $st->execute([(int)$assignment_id]);
        $v = $st->fetchColumn();
        $c[$key] = $v === false ? null : (int)$v;      // null = bài không tồn tại
    }
    if ($c[$key] === null) return false;
    return (int)$tk['is_admin'] === 1 || $c[$key] === (int)$tk['id'];
}

/** Giáo viên có được xem / chấm bài nộp này không? (bài tập của mình VÀ học sinh thuộc lớp mình) */
function giao_vien_duoc_xem_bai_nop($submission_id, $teacher_id = null) {
    global $pdo;
    $st = $pdo->prepare("SELECT assignment_id, student_id FROM submissions WHERE id = ?");
    $st->execute([(int)$submission_id]);
    $s = $st->fetch();
    if (!$s) return false;
    return giao_vien_duoc_xem_bai_tap($s['assignment_id'], $teacher_id)
        && giao_vien_duoc_xem_hoc_sinh($s['student_id'], $teacher_id);
}

// ---- Các hàm chặn truy cập: gọi ngay sau require_role('teacher') ----
// (không tiết lộ bài / lớp / học sinh có tồn tại hay không: cùng một thông báo cho "không có" và "không có quyền")
function require_quyen_lop($class_id) {
    if (!giao_vien_duoc_xem_lop($class_id)) chan_truy_cap('Lớp không tồn tại hoặc bạn không phụ trách lớp này!');
}
function require_quyen_hoc_sinh($student_id) {
    if (!giao_vien_duoc_xem_hoc_sinh($student_id)) chan_truy_cap('Học sinh không tồn tại hoặc không thuộc lớp bạn phụ trách!');
}
function require_quyen_bai_tap($assignment_id) {
    if (!giao_vien_duoc_xem_bai_tap($assignment_id)) chan_truy_cap('Bài tập không tồn tại hoặc không phải bài của bạn!');
}
function require_quyen_bai_nop($submission_id) {
    if (!giao_vien_duoc_xem_bai_nop($submission_id)) chan_truy_cap('Bài nộp không tồn tại hoặc bạn không có quyền xem!');
}

// ---- Hỗ trợ lọc danh sách bằng SQL ----

/** "(1,2,3)" từ mảng số nguyên; mảng rỗng -> "(NULL)" (IN (NULL) không khớp dòng nào, nên danh sách rỗng chứ không lỗi cú pháp). */
function sql_in_ids(array $ids) {
    $ids = array_map('intval', $ids);
    return $ids ? '(' . implode(',', $ids) . ')' : '(NULL)';
}

/** Điều kiện SQL giới hạn theo LỚP của giáo viên. $cot: cột chứa mã lớp, ví dụ 'c.id' hoặc 'u.class_id'. */
function loc_lop_sql($cot = 'c.id') {
    if (is_admin()) return '1=1';
    return $cot . ' IN ' . sql_in_ids(lop_cua_giao_vien());
}

/** Điều kiện SQL giới hạn theo BÀI TẬP của giáo viên. $cot: cột người tạo bài, ví dụ 'a.created_by'. */
function loc_bai_tap_sql($cot = 'a.created_by') {
    if (is_admin()) return '1=1';
    $tk = giao_vien_hop_le();
    return $cot . ' = ' . ($tk ? (int)$tk['id'] : 0);
}

/** Gán lớp cho giáo viên đang đăng nhập (dùng khi vừa tạo lớp mới). Quản trị viên thấy mọi lớp nên không cần gán. */
function gan_lop_cho_giao_vien($class_id, $teacher_id = null) {
    global $pdo;
    $tk = giao_vien_hop_le($teacher_id);
    if (!$tk || (int)$tk['is_admin'] === 1) return;
    $pdo->prepare("INSERT IGNORE INTO teacher_classes (teacher_id, class_id) VALUES (?, ?)")
        ->execute([(int)$tk['id'], (int)$class_id]);
    xoa_cache_quyen();
}

// ---- CSRF ----
// Dùng trong form: <?= csrf_field()>
function csrf_field() {
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">';
}

// Gọi đầu mỗi trang xử lý POST: nếu token sai thì dừng
function csrf_verify() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $ok = isset($_POST['csrf'], $_SESSION['csrf'])
              && hash_equals($_SESSION['csrf'], $_POST['csrf']);
        if (!$ok) {
            http_response_code(419);
            die('Phiên làm việc không hợp lệ, vui lòng tải lại trang và thử lại.');
        }
    }
}