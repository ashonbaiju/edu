<?php
require_once __DIR__ . '/../includes/auth.php';
requireRole('teacher');
require_once __DIR__ . '/../config/db.php';
$uid = (int)$_SESSION['user_id'];
$since = (int)($_GET['since'] ?? 0);
$r = $conn->query("SELECT COUNT(*) as c FROM batch_enrollments be JOIN batches b ON be.batch_id=b.id WHERE b.batch_type='offline_batch' AND b.teacher_id=$uid AND be.status='pending' AND be.id > $since");
$c = $r ? (int)$r->fetch_assoc()['c'] : 0;
header('Content-Type: application/json');
echo json_encode(['count' => $c]);
