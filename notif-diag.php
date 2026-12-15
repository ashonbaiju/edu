<?php
require_once __DIR__ . '/includes/auth.php';
requireLogin();
require_once __DIR__ . '/config/db.php';
$uid = $_SESSION['user_id'];

$result = [];
$result['session'] = ['uid' => $uid, 'name' => $_SESSION['name']];

// 1. Check if communications table exists
$table_exists = $conn->query("SHOW TABLES LIKE 'communications'")->num_rows > 0;
$result['table_exists'] = $table_exists;

// 2. Insert a test notification
if ($table_exists) {
    $conn->query("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', 'info', $uid, 'Test Notification', CONCAT('This is a test notification inserted at ', NOW()))");
    $result['insert_success'] = $conn->affected_rows > 0;

    // 3. Query count
    $r = $conn->query("SELECT COUNT(*) as c FROM communications WHERE channel_type='notification' AND target_id=$uid AND is_read=0");
    $result['unread_count'] = $r ? (int)$r->fetch_assoc()['c'] : -1;

    // 4. Show last 3 notifications
    $r = $conn->query("SELECT id, target_id AS user_id, title, body AS message, COALESCE(sub_type,'info') AS type, is_read, created_at FROM communications WHERE channel_type='notification' AND target_id=$uid ORDER BY created_at DESC LIMIT 3");
    $result['notifications'] = [];
    if ($r) { while ($row = $r->fetch_assoc()) $result['notifications'][] = $row; }
} else {
    $result['insert_success'] = false;
    $result['error'] = 'communications table missing';
}

header('Content-Type: application/json');
echo json_encode($result, JSON_PRETTY_PRINT);
