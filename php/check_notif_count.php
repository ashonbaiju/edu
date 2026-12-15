<?php
require_once __DIR__ . '/../includes/auth.php';
requireLogin();
require_once __DIR__ . '/../config/db.php';
$uid = $_SESSION['user_id'];
$c = 0;
$r = $conn->query("SELECT COUNT(*) as c FROM communications WHERE channel_type='notification' AND target_id=$uid AND is_read=0");
if ($r) { $c = (int)$r->fetch_assoc()['c']; }
header('Content-Type: application/json');
echo json_encode(['count' => $c]);
