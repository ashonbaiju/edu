<?php
require_once __DIR__ . '/includes/auth.php';
requireLogin();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/notification_helper.php';
$uid = (int)$_SESSION['user_id'];
ensureNotificationsTable($conn);
$nid = (int)($_POST['notif_id'] ?? $_GET['notif_id'] ?? 0);
if ($nid > 0) {
    $stmt = $conn->prepare("UPDATE communications SET is_read=1 WHERE id=? AND channel_type='notification' AND target_id=?");
    if ($stmt) {
        $stmt->bind_param('ii', $nid, $uid);
        $stmt->execute();
        $stmt->close();
    }
} else {
    $conn->query("UPDATE communications SET is_read=1 WHERE channel_type='notification' AND target_id=$uid");
}
$r = $conn->query("SELECT COUNT(*) as c FROM communications WHERE channel_type='notification' AND target_id=$uid AND is_read=0");
$sidebarCounts = getSidebarMenuCounts($conn, (string)($_SESSION['role'] ?? ''), $uid, (int)($_SESSION['active_child'] ?? 0));
header('Content-Type: application/json');
echo json_encode([
    'success' => true,
    'count' => $r ? (int)$r->fetch_assoc()['c'] : 0,
    'sidebar_counts' => $sidebarCounts,
]);
