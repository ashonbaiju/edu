<?php
require_once '../includes/auth.php';
requireRole('teacher');
header('Location: ' . BASE_URL . 'teacher/profile.php');
exit;
