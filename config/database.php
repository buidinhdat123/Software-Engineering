<?php
// =============================================
// KẾT NỐI CƠ SỞ DỮ LIỆU - dùng chung toàn hệ thống
// Sửa thông tin này nếu cài đặt XAMPP khác mặc định
//
// Múi giờ: mỗi lần kết nối, MySQL được đặt cùng múi giờ với PHP (xem APP_TIMEZONE trong
// includes/auth.php). Nhờ vậy NOW(), CURRENT_TIMESTAMP và các cột TIMESTAMP
// (submitted_at, created_at...) khớp với giờ PHP dùng khi so sánh hạn nộp bài.
// File này được nạp từ includes/auth.php, sau khi đã đặt múi giờ PHP.
// =============================================
define('DB_HOST', 'localhost');
define('DB_NAME', 'chamdiem');
define('DB_USER', 'chamdiem_user'); 
define('DB_PASS', '110405');

// Độ lệch múi giờ hiện tại của PHP so với UTC, dạng "+07:00" (dùng độ lệch thay vì tên múi giờ
// để không phụ thuộc bảng múi giờ của MySQL, vốn thường chưa được nạp trên XAMPP)
$tz_offset = (new DateTime('now'))->format('P');

try {
    $pdo = new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
        DB_USER, DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '" . $tz_offset . "'",
        ]
    );
} catch (PDOException $e) {
    die("Lỗi kết nối CSDL: " . $e->getMessage());
}