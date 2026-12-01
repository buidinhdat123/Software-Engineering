<?php
// Đăng xuất: xóa dữ liệu phiên, xóa cookie phiên, rồi về trang login
session_start();

$_SESSION = [];   // xóa toàn bộ dữ liệu phiên

if (ini_get('session.use_cookies')) {
    $p = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
}

session_destroy();
header('Location: /chamdiem/login.php');
exit;