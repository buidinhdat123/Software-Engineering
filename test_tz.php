<?php
require __DIR__ . '/includes/auth.php';
echo date('Y-m-d H:i:s T'), ' | ', $pdo->query('SELECT NOW()')->fetchColumn();