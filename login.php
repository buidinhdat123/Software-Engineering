<?php
// =============================================
// ĐĂNG NHẬP
// - Dùng chung auth.php để cookie phiên có cùng cấu hình bảo mật (httponly, samesite)
// - session_regenerate_id sau khi đăng nhập (chống session fixation)
// - CSRF cho form đăng nhập
// - Tạm khóa sau nhiều lần sai liên tiếp (theo phiên trình duyệt)
// - Tài khoản bị VÔ HIỆU HÓA (users.is_active = 0) không đăng nhập được. Chỉ báo "bị vô hiệu hóa"
//   khi đã nhập ĐÚNG mật khẩu (để người lạ không dò được tên đăng nhập nào tồn tại / bị khóa).
// - Quyền quản trị (users.is_admin) KHÔNG lưu vào phiên: auth.php đọc lại từ CSDL ở mỗi lượt truy cập
//   nên rút quyền hoặc khóa tài khoản có hiệu lực ngay, không phải chờ đăng nhập lại.
// - login.php?khoa=1 (do require_login() chuyển tới khi tài khoản vừa bị khóa / xóa): hiện thông báo
// Yêu cầu CSDL: cột users.is_active, users.is_admin (xem chamdiem.sql)
// =============================================
require_once __DIR__ . '/includes/auth.php';   // khởi động session + kết nối CSDL ($pdo)

const MAX_FAILS    = 5;     // số lần sai tối đa
const LOCK_SECONDS = 60;    // thời gian tạm khóa (giây)

// Đã đăng nhập thì về trang của vai trò
function ve_trang_chu($role) {
    if (!empty($_SESSION['must_change_password'])) {          // tài khoản mới / vừa reset: đổi mật khẩu trước
        header('Location: ' . BASE_URL . '/change_password.php');
        exit;
    }
    header('Location: ' . BASE_URL . ($role === 'teacher' ? '/teacher/dashboard.php' : '/student/dashboard.php'));
    exit;
}
if (isset($_SESSION['user_id'])) {
    // Không dùng thông tin phiên cũ để điều hướng khi tài khoản đã bị khóa/xóa/reset.
    require_login();
    ve_trang_chu($_SESSION['role']);
}

$error = '';
$notice = isset($_GET['khoa'])
    ? 'Tài khoản của bạn đã bị vô hiệu hóa hoặc không còn tồn tại. Vui lòng liên hệ quản trị viên.'
    : (isset($_GET['phien']) ? 'Phiên đăng nhập đã hết hiệu lực do thay đổi mật khẩu hoặc nâng cấp bảo mật. Vui lòng đăng nhập lại.' : '');
$con_khoa = max(0, (int)($_SESSION['login_lock_until'] ?? 0) - time());

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');

    if ($con_khoa > 0) {
        $error = "Bạn nhập sai quá nhiều lần. Vui lòng thử lại sau $con_khoa giây.";
    } elseif ($username === '' || $password === '') {
        $error = 'Vui lòng nhập đầy đủ thông tin!';
    } else {
        $stmt = $pdo->prepare(
            "SELECT id, username, password, fullname, role, class_id, must_change_password, is_active, is_admin
             FROM users WHERE username = ?"
        );
        $stmt->execute([$username]);
        $user = $stmt->fetch();

        // Luôn chạy password_verify (kể cả khi không có user) để thời gian phản hồi không lộ tên đăng nhập nào tồn tại
        $hash = $user['password'] ?? '$2y$10$btP8M1eaAfKDkhhJYCpPmesPIxCkjfrVZge96Q1wDyk.Uuzw32iq.';
        $ok   = password_verify($password, $hash) && $user;

        if ($ok && !(int)$user['is_active']) {
            // Đúng mật khẩu nhưng tài khoản đã bị vô hiệu hóa: từ chối, không tạo phiên, không tính là nhập sai
            $error = 'Tài khoản của bạn đã bị vô hiệu hóa. Vui lòng liên hệ quản trị viên.';
        } elseif ($ok) {
            session_regenerate_id(true);                 // đổi mã phiên sau khi đăng nhập
            unset($_SESSION['login_fail'], $_SESSION['login_lock_until']);

            // Tự nâng cấp hash nếu thuật toán mặc định của PHP đã đổi
            if (password_needs_rehash($user['password'], PASSWORD_DEFAULT)) {
                $newHash = password_hash($password, PASSWORD_DEFAULT);
                $pdo->prepare("UPDATE users SET password=? WHERE id=?")
                    ->execute([$newHash, $user['id']]);
                $user['password'] = $newHash;
            }

            $_SESSION['password_fingerprint'] = hash('sha256', (string)$user['password']);
            $_SESSION['user_id']  = $user['id'];
            $_SESSION['username'] = $user['username'];
            $_SESSION['fullname'] = $user['fullname'];
            $_SESSION['role']     = $user['role'];
            $_SESSION['class_id'] = $user['class_id'];
            if ($user['must_change_password']) {
                $_SESSION['must_change_password'] = 1;
            } else {
                unset($_SESSION['must_change_password']);
            }
            ve_trang_chu($user['role']);
        } else {
            // Sai: đếm số lần, đủ ngưỡng thì khóa tạm
            $_SESSION['login_fail'] = (int)($_SESSION['login_fail'] ?? 0) + 1;
            if ($_SESSION['login_fail'] >= MAX_FAILS) {
                $_SESSION['login_fail'] = 0;
                $_SESSION['login_lock_until'] = time() + LOCK_SECONDS;
                $error = 'Bạn nhập sai quá nhiều lần. Vui lòng thử lại sau ' . LOCK_SECONDS . ' giây.';
            } else {
                $error = 'Sai tên đăng nhập hoặc mật khẩu!';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đăng nhập | Chấm điểm Tin học</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans:wght@400;500;600&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="<?= BASE_URL ?>/assets/css/style.css" rel="stylesheet">
</head>
<body>
<div class="auth-shell">
    <div class="auth-card">
        <div class="d-flex align-items-center gap-2 mb-3">
            <span class="sidebar-mark">&lt;/&gt;</span>
            <span style="font-weight:600; font-size:16px;">Chấm điểm Tin học</span>
        </div>
        <p class="text-muted mb-4" style="font-size:13px;">Đăng nhập để nộp bài và xem kết quả chấm tự động</p>

        <?php if ($notice && !$error): ?>
            <div class="alert alert-warning"><?= htmlspecialchars($notice) ?></div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <form method="POST" autocomplete="on">
            <?= csrf_field() ?>
            <div class="mb-3">
                <label class="form-label">Tên đăng nhập</label>
                <input type="text" name="username" class="form-control" maxlength="50"
                       value="<?= htmlspecialchars($_POST['username'] ?? '') ?>"
                       autocomplete="username" required autofocus>
            </div>
            <div class="mb-4">
                <label class="form-label">Mật khẩu</label>
                <input type="password" name="password" class="form-control"
                       autocomplete="current-password" required>
            </div>
            <button type="submit" class="btn btn-primary w-100">Đăng nhập</button>
        </form>

        <div class="mt-4 pt-3 border-top text-muted font-monospace" style="font-size:12px;">
            Demo: giaovien / hs001 / admin (123456)
        </div>
    </div>
</div>
</body>
</html>