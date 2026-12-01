<?php
// Trang gốc: tự động chuyển đến trang thích hợp
session_start();
if (isset($_SESSION['user_id'])) {
    if ($_SESSION['role'] === 'teacher') {
        header('Location: /chamdiem/teacher/dashboard.php');
    } else {
        header('Location: /chamdiem/student/dashboard.php');
    }
} else {
    header('Location: /chamdiem/login.php');
}
exit;