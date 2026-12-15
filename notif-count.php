<?php
require_once __DIR__ . '/includes/auth.php';
requireLogin();
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/notification_helper.php';
$uid = (int)$_SESSION['user_id'];
ensureNotificationsTable($conn);
$c = 0;
$r = $conn->query("SELECT COUNT(*) as c FROM communications WHERE channel_type='notification' AND target_id=$uid AND is_read=0");
if ($r) { $c = (int)$r->fetch_assoc()['c']; }
$sidebarCounts = getSidebarMenuCounts($conn, (string)($_SESSION['role'] ?? ''), $uid, (int)($_SESSION['active_child'] ?? 0));
header('Content-Type: application/json');
echo json_encode(['count' => $c, 'sidebar_counts' => $sidebarCounts]);
