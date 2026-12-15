<?php
/**
 * Teacher — Export Live Class Attendance to Excel (CSV)
 * Accessible only to teachers.
 */
require_once '../includes/auth.php';
require_once '../config/db.php';
requireRole('teacher');

$tid = (int)$_SESSION['user_id'];

$class_id = (int)($_GET['class_id'] ?? 0);
if (!$class_id) {
    die("Invalid class ID.");
}

// Fetch class info
$lc_res = $conn->query("
    SELECT lc.*, b.name as batch_name 
    FROM sessions lc
    LEFT JOIN batches b ON lc.batch_id=b.id
    WHERE lc.id=$class_id AND lc.session_type='live_class' AND lc.teacher_id=$tid
");
$lc = $lc_res->fetch_assoc();
if (!$lc) {
    die("Class not found or unauthorized.");
}

$batch_id = (int)$lc['batch_id'];
$students = [];

if ($batch_id > 0) {
    // Fetch expected students with optional attendance
    $res = $conn->query("
        SELECT 
            u.id as student_id,
            u.name as student_name,
            la.join_time,
            la.leave_time,
            la.duration,
            la.percentage
        FROM batch_enrollments bs
        JOIN users u ON bs.student_id = u.id
        LEFT JOIN attendance la ON la.user_id = u.id AND la.context_type = 'live_class' AND la.context_id = $class_id
        WHERE bs.batch_id = $batch_id AND bs.status = 'approved'
        ORDER BY u.name ASC
    ");
    while ($row = $res->fetch_assoc()) {
        $row['status'] = $row['join_time'] ? 'Present' : 'Absent';
        $students[] = $row;
    }
} else {
    // General class: only show present students
    $res = $conn->query("
        SELECT 
            u.id as student_id,
            u.name as student_name,
            la.join_time,
            la.leave_time,
            la.duration,
            la.percentage
        FROM attendance la
        JOIN users u ON la.user_id = u.id
        WHERE la.context_type = 'live_class' AND la.context_id = $class_id
        ORDER BY u.name ASC
    ");
    while ($row = $res->fetch_assoc()) {
        $row['status'] = 'Present';
        $students[] = $row;
    }
}

// Set CSV headers for Excel compatibility
header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="attendance_class_' . $class_id . '_' . date('Y-m-d') . '.csv"');

// Output UTF-8 BOM for correct character encoding in Excel
echo "\xEF\xBB\xBF";

$output = fopen('php://output', 'w');

// Write class information metadata header
fputcsv($output, ["Live Class Attendance Report"]);
fputcsv($output, ["Class Title", $lc['title']]);
fputcsv($output, ["Batch", $lc['batch_name'] ?: 'General']);
fputcsv($output, ["Scheduled Time", $lc['scheduled_at']]);
fputcsv($output, ["Generated At", date('Y-m-d H:i:s')]);
fputcsv($output, []); // Empty row

// Write table columns
fputcsv($output, ["Student Name", "Status", "Join Time", "Leave Time", "Total Time Watched", "Attendance Coverage %"]);

foreach ($students as $s) {
    $dur = (int)$s['duration'];
    if ($dur > 0) {
        $m = floor($dur / 60);
        $sec = $dur % 60;
        $dur_str = "{$m}m {$sec}s";
    } else {
        $dur_str = $s['status'] === 'Present' ? '0s' : '—';
    }
    
    fputcsv($output, [
        $s['student_name'],
        $s['status'],
        $s['join_time'] ? date('h:i A', strtotime($s['join_time'])) : '—',
        $s['leave_time'] ? date('h:i A', strtotime($s['leave_time'])) : ($s['status'] === 'Present' ? 'Still in' : '—'),
        $dur_str,
        $s['percentage'] !== null ? $s['percentage'] . '%' : '0.00%'
    ]);
}

fclose($output);
exit;
