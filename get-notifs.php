<?php
require_once __DIR__ . '/includes/auth.php';
requireLogin();
require_once __DIR__ . '/config/db.php';
$uid = (int)$_SESSION['user_id'];
$data = [];
$result = $conn->query("SELECT id, target_id AS user_id, title, body AS message, COALESCE(sub_type, 'info') AS type, is_read, created_at FROM communications WHERE channel_type='notification' AND target_id=$uid AND is_read=0 ORDER BY id DESC LIMIT 20");
if ($result) { while ($row = $result->fetch_assoc()) { $data[] = $row; } }
header('Content-Type: application/json');
echo json_encode($data);
