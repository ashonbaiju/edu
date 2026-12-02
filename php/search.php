<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/search_helper.php';
requireLogin();

header('Content-Type: application/json; charset=UTF-8');

$query = (string)($_POST['q'] ?? $_GET['q'] ?? '');
$role  = (string)($_SESSION['role'] ?? '');
$uid   = (int)($_SESSION['user_id'] ?? 0);

echo json_encode(performGlobalSearch($conn, $query, $role, $uid));
