<?php
if (!function_exists('require_login')) {
    require_once __DIR__ . '/auth.php';
}
require_login();
$u = current_user();

$page_title = $page_title ?? 'Hệ thống chấm điểm tự động';
$base = defined('BASE_URL') ? BASE_URL : '/chamdiem';
$css_ver = @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1;
?>
<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($page_title) ?> | Chấm điểm Tin học</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500&family=IBM+Plex+Sans:wght@400;500;600&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link href="<?= $base ?>/assets/css/style.css?v=<?= $css_ver ?>" rel="stylesheet">
</head>
<body>
<div class="d-flex" id="wrapper">