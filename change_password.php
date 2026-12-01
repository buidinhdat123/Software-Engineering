<?php
// =============================================
// ĐỔI MẬT KHẨU (bắt buộc ở lần đăng nhập đầu / sau khi reset, hoặc tự nguyện)
// Đặt file này ở thư mục gốc: /chamdiem/change_password.php
// Không cần thay đổi CSDL
// =============================================
require_once __DIR__ . '/includes/auth.php';
require_login();

const MIN_PASS_LEN = 6;     // độ dài tối thiểu (ký tự)
const MAX_PASS_BYTES = 72;  // bcrypt chỉ xét 72 byte đầu

$bat_buoc = !empty($_SESSION['must_change_password']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $old     = (string)($_POST['old_password'] ?? '');
    $new     = (string)($_POST['new_password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    $de_doan = ['123456', '1234567', '12345678', '123456789', '111111', '000000', '654321', 'password', 'matkhau'];

    try {
        $stmt = $pdo->prepare("SELECT username, password FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $row = $stmt->fetch();

        if (!$row) {                                   // tài khoản đã bị xóa
            $_SESSION = [];
            session_destroy();
            header('Location: ' . BASE_URL . '/login.php');
            exit;
        }

        if (!password_verify($old, $row['password'])) {
            $error = 'Mật khẩu hiện tại không đúng!';
        } elseif (mb_strlen($new) < MIN_PASS_LEN) {
            $error = 'Mật khẩu mới phải có ít nhất ' . MIN_PASS_LEN . ' ký tự!';
        } elseif (strlen($new) > MAX_PASS_BYTES) {
            $error = 'Mật khẩu mới tối đa 72 byte (khoảng 72 ký tự nếu không dùng dấu)!';
        } elseif ($new === $old) {
            $error = 'Mật khẩu mới phải khác mật khẩu cũ!';
        } elseif (in_array(strtolower($new), $de_doan, true) || strtolower($new) === strtolower($row['username'])) {
            $error = 'Mật khẩu quá dễ đoán, hãy chọn mật khẩu khác!';
        } elseif ($new !== $confirm) {
            $error = 'Mật khẩu nhập lại không khớp!';
        } else {
            $newHash = password_hash($new, PASSWORD_DEFAULT);
            $pdo->prepare("UPDATE users SET password = ?, must_change_password = 0 WHERE id = ?")
                ->execute([$newHash, $_SESSION['user_id']]);
            // Giữ phiên hiện tại hợp lệ; mọi phiên khác dùng hash cũ sẽ bị thu hồi.
            $_SESSION['password_fingerprint'] = hash('sha256', $newHash);

            unset($_SESSION['must_change_password']);
            session_regenerate_id(true);
            $_SESSION['flash'] = ['success', 'Đã đổi mật khẩu thành công!'];

            header('Location: ' . BASE_URL . ($_SESSION['role'] === 'teacher'
                ? '/teacher/dashboard.php' : '/student/dashboard.php'));
            exit;
        }
    } catch (PDOException $e) {
        $error = 'Không thể đổi mật khẩu lúc này, vui lòng thử lại sau!';
    }
}
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Đổi mật khẩu - Hệ thống chấm điểm</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light">
<div class="container" style="max-width:420px; margin-top:80px;">
    <div class="card shadow">
        <div class="card-body p-4">
            <h4 class="text-center mb-3">Đổi mật khẩu</h4>

            <?php if ($bat_buoc): ?>
                <div class="alert alert-warning">
                    Đây là lần đăng nhập đầu tiên (hoặc mật khẩu vừa được reset).
                    Bạn cần đặt mật khẩu mới trước khi tiếp tục.
                </div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-danger"><?= htmlspecialchars($error) ?></div>
            <?php endif; ?>

            <form method="POST" autocomplete="off">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label class="form-label">Mật khẩu hiện tại</label>
                    <input type="password" name="old_password" class="form-control"
                           autocomplete="current-password" required autofocus>
                </div>
                <div class="mb-3">
                    <label class="form-label">Mật khẩu mới (tối thiểu <?= MIN_PASS_LEN ?> ký tự)</label>
                    <input type="password" name="new_password" class="form-control"
                           minlength="<?= MIN_PASS_LEN ?>" maxlength="72" autocomplete="new-password" required>
                </div>
                <div class="mb-3">
                    <label class="form-label">Nhập lại mật khẩu mới</label>
                    <input type="password" name="confirm_password" class="form-control"
                           minlength="<?= MIN_PASS_LEN ?>" maxlength="72" autocomplete="new-password" required>
                </div>
                <button type="submit" class="btn btn-primary w-100">Lưu mật khẩu mới</button>
            </form>

            <!-- Nút phụ: Quay lại (chỉ khi đổi tự nguyện) + Đăng xuất -->
            <hr class="my-4">
            <div class="d-flex gap-2">
                <?php if (!$bat_buoc): ?>
                    <a href="<?= BASE_URL ?>/index.php" class="btn btn-outline-secondary flex-fill">← Quay lại</a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/logout.php" class="btn btn-outline-danger flex-fill">Đăng xuất</a>
            </div>
        </div>
    </div>
</div>
</body>
</html>