<?php
require_once '../includes/auth.php';
require_once '../config/db.php';
requireRole('teacher');

$teacher = $conn->query("SELECT t.id FROM teachers t WHERE t.user_id={$_SESSION['user_id']}")->fetch_assoc();
$tid = (int)($teacher['id'] ?? 0);
$uid = (int)$_SESSION['user_id'];

/**
 * Ensures live_attendance attention columns and exam_attendance override table exist.
 */
function ensureAttendanceExtensions(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $laColChk = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_attendance' AND COLUMN_NAME = 'attention_score'");
    if ($laColChk && $laColChk->num_rows === 0) {
        $conn->query("ALTER TABLE live_attendance ADD COLUMN attention_score DECIMAL(5,2) NULL DEFAULT NULL AFTER percentage, ADD COLUMN attention_state VARCHAR(50) NULL DEFAULT NULL AFTER attention_score, ADD COLUMN drowsy_alerts INT NOT NULL DEFAULT 0 AFTER attention_state, ADD COLUMN absent_alerts INT NOT NULL DEFAULT 0 AFTER drowsy_alerts, ADD COLUMN attention_updated_at TIMESTAMP NULL DEFAULT NULL AFTER absent_alerts");
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS `exam_attendance` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `exam_id` INT NOT NULL,
            `student_id` INT NOT NULL,
            `status` ENUM('present','absent') NOT NULL DEFAULT 'present',
            `marked_by` INT NULL,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_exam_student` (`exam_id`, `student_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/**
 * Returns live class info (if owned by teacher) + all expected students and their live attendance & attention scores.
 */
function fetchLiveClassAttendanceSheet(mysqli $conn, int $classId, int $tid): ?array
{
    $lc = $conn->query("
        SELECT lc.*, b.name AS batch_name
        FROM live_classes lc
        LEFT JOIN batches b ON lc.batch_id = b.id
        WHERE lc.id = $classId AND lc.teacher_id = $tid
        LIMIT 1
    ")->fetch_assoc();
    if (!$lc) return null;

    $bid = (int)($lc['batch_id'] ?? 0);
    if ($bid > 0) {
        $sql = "
            SELECT DISTINCT s.id AS student_id, u.name AS student_name, s.roll_number,
                   la.join_time, la.leave_time, la.duration, la.percentage,
                   la.attention_score, la.attention_state, la.drowsy_alerts, la.absent_alerts
            FROM students s
            JOIN users u ON s.user_id = u.id
            LEFT JOIN batch_students bs ON bs.student_id = s.id AND bs.batch_id = $bid
            LEFT JOIN live_attendance la ON la.student_id = s.id AND la.class_id = $classId
            WHERE bs.batch_id = $bid OR la.class_id = $classId
            ORDER BY (la.join_time IS NOT NULL) DESC, u.name ASC
        ";
    } else {
        // Open/general class: compare against all students in this teacher's batches + anyone who joined
        $sql = "
            SELECT DISTINCT s.id AS student_id, u.name AS student_name, s.roll_number,
                   la.join_time, la.leave_time, la.duration, la.percentage,
                   la.attention_score, la.attention_state, la.drowsy_alerts, la.absent_alerts
            FROM students s
            JOIN users u ON s.user_id = u.id
            LEFT JOIN batch_students bs ON bs.student_id = s.id
            LEFT JOIN batches b ON bs.batch_id = b.id AND b.teacher_id = $tid
            LEFT JOIN live_attendance la ON la.student_id = s.id AND la.class_id = $classId
            WHERE b.id IS NOT NULL OR la.class_id = $classId
            ORDER BY (la.join_time IS NOT NULL) DESC, u.name ASC
        ";
    }

    $rows = [];
    $res = $conn->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $rows[] = $r;
        }
    }

    return ['class' => $lc, 'students' => $rows];
}

/**
 * Returns exam info (if owned/created by teacher) + all expected students with effective Attended/Absent status.
 */
function fetchExamAttendanceSheet(mysqli $conn, int $examId, int $tid, int $uid): ?array
{
    $ex = $conn->query("
        SELECT e.*, sub.name AS subject_name, b.name AS batch_name
        FROM exams e
        LEFT JOIN subjects sub ON e.subject_id = sub.id
        LEFT JOIN batches b ON e.batch_id = b.id
        WHERE e.id = $examId AND (b.teacher_id = $tid OR e.created_by = $uid)
        LIMIT 1
    ")->fetch_assoc();
    if (!$ex) return null;

    $bid = (int)($ex['batch_id'] ?? 0);
    if ($bid > 0) {
        $sql = "
            SELECT DISTINCT s.id AS student_id, u.name AS student_name, s.roll_number,
                   ta.score AS attempt_score, ta.total_questions, ta.submitted_at,
                   r.marks_obtained, r.grade_letter, r.created_at AS result_at,
                   ea.status AS manual_status
            FROM students s
            JOIN users u ON s.user_id = u.id
            LEFT JOIN batch_students bs ON bs.student_id = s.id AND bs.batch_id = $bid
            LEFT JOIN test_attempts ta ON ta.student_id = s.id AND ta.exam_id = $examId
            LEFT JOIN results r ON r.student_id = s.id AND r.exam_id = $examId
            LEFT JOIN exam_attendance ea ON ea.student_id = s.id AND ea.exam_id = $examId
            WHERE bs.batch_id = $bid OR ta.id IS NOT NULL OR r.id IS NOT NULL OR ea.id IS NOT NULL
            ORDER BY u.name ASC
        ";
    } else {
        $sql = "
            SELECT DISTINCT s.id AS student_id, u.name AS student_name, s.roll_number,
                   ta.score AS attempt_score, ta.total_questions, ta.submitted_at,
                   r.marks_obtained, r.grade_letter, r.created_at AS result_at,
                   ea.status AS manual_status
            FROM students s
            JOIN users u ON s.user_id = u.id
            LEFT JOIN batch_students bs ON bs.student_id = s.id
            LEFT JOIN batches b ON bs.batch_id = b.id AND b.teacher_id = $tid
            LEFT JOIN test_attempts ta ON ta.student_id = s.id AND ta.exam_id = $examId
            LEFT JOIN results r ON r.student_id = s.id AND r.exam_id = $examId
            LEFT JOIN exam_attendance ea ON ea.student_id = s.id AND ea.exam_id = $examId
            WHERE b.id IS NOT NULL OR ta.id IS NOT NULL OR r.id IS NOT NULL OR ea.id IS NOT NULL
            ORDER BY u.name ASC
        ";
    }

    $rows = [];
    $res = $conn->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            $autoAttended = ($r['submitted_at'] !== null || $r['marks_obtained'] !== null);
            $r['effective_status'] = $r['manual_status'] ?: ($autoAttended ? 'present' : 'absent');
            $r['auto_attended'] = $autoAttended;
            $rows[] = $r;
        }
    }

    return ['exam' => $ex, 'students' => $rows];
}

/**
 * Groups all teacher live classes & joined students day-by-day with attention scores.
 */
function fetchDayWiseLiveAttentionData(mysqli $conn, int $tid, int $filterClassId = 0): array
{
    $whereClass = $filterClassId > 0 ? "AND lc.id = $filterClassId" : "";
    $sql = "
        SELECT DATE(COALESCE(la.join_time, lc.scheduled_at, lc.created_at)) AS day_date,
               lc.id AS class_id, lc.title AS class_title, lc.scheduled_at, lc.batch_id, b.name AS batch_name,
               s.id AS student_id, u.name AS student_name, s.roll_number,
               la.join_time, la.leave_time, la.duration,
               la.attention_score, la.attention_state, la.drowsy_alerts, la.absent_alerts
        FROM live_classes lc
        LEFT JOIN batches b ON lc.batch_id = b.id
        LEFT JOIN live_attendance la ON la.class_id = lc.id AND la.join_time IS NOT NULL
        LEFT JOIN students s ON la.student_id = s.id
        LEFT JOIN users u ON s.user_id = u.id
        WHERE lc.teacher_id = $tid $whereClass
        ORDER BY day_date DESC, la.join_time DESC, u.name ASC
    ";

    $days = [];
    $res = $conn->query($sql);
    if (!$res) return [];

    while ($row = $res->fetch_assoc()) {
        $d = $row['day_date'] ?: date('Y-m-d');
        if (!isset($days[$d])) {
            $days[$d] = [
                'day_date'        => $d,
                'classes'         => [],
                'joined_students' => [],
                'attn_scores'     => [],
                'drowsy_alerts'   => 0,
            ];
        }
        $cid = (int)$row['class_id'];
        $days[$d]['classes'][$cid] = [
            'id'    => $cid,
            'title' => $row['class_title'],
            'batch' => $row['batch_name'] ?? 'All Teacher Batches',
        ];
        if (!empty($row['student_id']) && !empty($row['join_time'])) {
            $days[$d]['joined_students'][] = $row;
            if ($row['attention_score'] !== null) {
                $days[$d]['attn_scores'][] = (float)$row['attention_score'];
            }
            $days[$d]['drowsy_alerts'] += (int)$row['drowsy_alerts'];
        }
    }

    foreach ($days as &$dayInfo) {
        $scores = $dayInfo['attn_scores'];
        $dayInfo['avg_attention'] = count($scores) > 0 ? round(array_sum($scores) / count($scores), 1) : null;
        $dayInfo['joined_count'] = count($dayInfo['joined_students']);
    }
    unset($dayInfo);

    return $days;
}

/**
 * Outputs a UTF-8 BOM CSV file cleanly for Excel and exits.
 */
function streamCsvDownload(string $filename, array $metaRows, array $headers, array $dataRows): void
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    echo "\xEF\xBB\xBF";
    $out = fopen('php://output', 'w');
    foreach ($metaRows as $mr) {
        fputcsv($out, $mr);
    }
    if (!empty($metaRows)) {
        fputcsv($out, []);
    }
    fputcsv($out, $headers);
    foreach ($dataRows as $dr) {
        fputcsv($out, $dr);
    }
    fclose($out);
    exit;
}

ensureAttendanceExtensions($conn);

// ─────────────── EXCEL (CSV) DOWNLOAD HANDLERS (BEFORE HEADERS) ───────────────

// 1. Daily Batch Attendance Excel
if (isset($_GET['download']) && $_GET['download'] == 1 && isset($_GET['batch_id'])) {
    $selected_batch = (int)$_GET['batch_id'];
    $selected_date = $_GET['date'] ?? date('Y-m-d');
    $batch_check = $conn->query("SELECT id, name FROM batches WHERE id=$selected_batch AND teacher_id=$tid")->fetch_assoc();
    if ($batch_check) {
        $rows = [];
        $sq = $conn->query("SELECT s.id, u.name FROM batch_students bs JOIN students s ON bs.student_id=s.id JOIN users u ON s.user_id=u.id WHERE bs.batch_id=$selected_batch ORDER BY u.name");
        if ($sq) {
            $idx = 1;
            while ($r = $sq->fetch_assoc()) {
                $att = $conn->query("SELECT status, remarks FROM attendance WHERE student_id={$r['id']} AND batch_id=$selected_batch AND date='$selected_date'")->fetch_assoc();
                $st = $att['status'] ?? '';
                $label = $st === 'absent' ? 'Absent' : ($st === 'late' ? 'Late' : ($st === 'present' ? 'Present' : 'Not Marked (Defaults to Present)'));
                $rows[] = [$idx++, $r['name'], $label, $att['remarks'] ?? ''];
            }
        }
        streamCsvDownload(
            'daily_attendance_' . preg_replace('/[^a-zA-Z0-9]/', '_', $batch_check['name']) . '_' . $selected_date . '.csv',
            [["Daily Attendance Report"], ["Batch", $batch_check['name']], ["Date", date('d M Y', strtotime($selected_date))]],
            ["#", "Student Name", "Status", "Remarks"],
            $rows
        );
    }
}

// 2. Live Class Attendance Excel
if (isset($_GET['download_live']) && $_GET['download_live'] == 1 && isset($_GET['class_id'])) {
    $sheet = fetchLiveClassAttendanceSheet($conn, (int)$_GET['class_id'], $tid);
    if ($sheet) {
        $rows = [];
        foreach ($sheet['students'] as $i => $s) {
            $isPresent = !empty($s['join_time']);
            $dur = (int)$s['duration'] > 0 ? floor((int)$s['duration'] / 60) . 'm ' . ((int)$s['duration'] % 60) . 's' : ($isPresent ? 'In Room' : '—');
            $rows[] = [
                $i + 1,
                $s['student_name'],
                $s['roll_number'] ?? '',
                $isPresent ? 'Present' : 'Absent',
                $s['join_time'] ? date('d M Y h:i A', strtotime($s['join_time'])) : '—',
                $s['leave_time'] ? date('d M Y h:i A', strtotime($s['leave_time'])) : ($isPresent ? 'Still in' : '—'),
                $dur,
                $s['attention_score'] !== null ? round((float)$s['attention_score'], 1) . '%' : '—',
                $s['attention_state'] ?? ($isPresent ? 'Present' : 'Absent'),
            ];
        }
        streamCsvDownload(
            'live_attendance_' . preg_replace('/[^a-zA-Z0-9]/', '_', $sheet['class']['title']) . '.csv',
            [["Live Class Attendance & Attention Report"], ["Live Class", $sheet['class']['title']], ["Batch", $sheet['class']['batch_name'] ?? 'All Teacher Batches']],
            ["#", "Student Name", "Roll No", "Status", "Joined", "Left", "Duration", "Attention Score", "Focus State"],
            $rows
        );
    }
}

// 3. Dedicated Student Attention Scores Excel (by particular day, class, or all days)
if (isset($_GET['download_attention']) && $_GET['download_attention'] == 1) {
    $filterDay = preg_replace('/[^0-9\-]/', '', (string)($_GET['day'] ?? ''));
    $filterCid = (int)($_GET['class_id'] ?? 0);
    $daysData = fetchDayWiseLiveAttentionData($conn, $tid, $filterCid);
    $rows = [];
    $idx = 1;
    foreach ($daysData as $dKey => $dInfo) {
        if ($filterDay !== '' && $dKey !== $filterDay) continue;
        foreach ($dInfo['joined_students'] as $s) {
            $dur = (int)$s['duration'] > 0 ? floor((int)$s['duration'] / 60) . 'm ' . ((int)$s['duration'] % 60) . 's' : 'In Room';
            $rows[] = [
                $idx++,
                date('d M Y', strtotime($dKey)),
                $s['class_title'],
                $s['batch_name'] ?? 'All Teacher Batches',
                $s['student_name'],
                $s['roll_number'] ?? '',
                'Present',
                $s['join_time'] ? date('h:i A', strtotime($s['join_time'])) : '—',
                $s['leave_time'] ? date('h:i A', strtotime($s['leave_time'])) : 'Still in',
                $dur,
                $s['attention_score'] !== null ? round((float)$s['attention_score'], 1) . '%' : '—',
                $s['attention_state'] ?: 'Present',
                (int)$s['drowsy_alerts'],
                (int)$s['absent_alerts'],
            ];
        }
    }
    $suffix = $filterDay !== '' ? $filterDay : date('Y-m-d');
    $titleRow = $filterDay !== '' ? ("Day Report: " . date('d M Y', strtotime($filterDay))) : "All Days Report";
    streamCsvDownload(
        'live_attention_' . $suffix . '.csv',
        [["Live Class Attendance & Attention Scores"], [$titleRow], ["Generated", date('d M Y h:i A')]],
        ["#", "Date", "Live Class", "Batch", "Student Name", "Roll No", "Status", "Joined", "Left", "Duration", "Attention Score", "Focus State", "Sleep Alerts", "Eyes Not Visible Alerts"],
        $rows
    );
}

// 4. Exam Attendance Excel
if (isset($_GET['download_exam']) && $_GET['download_exam'] == 1 && isset($_GET['exam_id'])) {
    $sheet = fetchExamAttendanceSheet($conn, (int)$_GET['exam_id'], $tid, $uid);
    if ($sheet) {
        $rows = [];
        foreach ($sheet['students'] as $i => $s) {
            $attended = $s['effective_status'] === 'present';
            $marksStr = $s['marks_obtained'] !== null
                ? ($s['marks_obtained'] . ' / ' . (int)$sheet['exam']['total_marks'])
                : ($s['attempt_score'] !== null ? ($s['attempt_score'] . ' / ' . (int)$s['total_questions'] . ' Qs') : '—');
            $rows[] = [
                $i + 1,
                $s['student_name'],
                $s['roll_number'] ?? '',
                $attended ? 'Attended' : 'Absent',
                $marksStr,
                $s['grade_letter'] ?? '—',
                $s['submitted_at'] ? date('d M Y h:i A', strtotime($s['submitted_at'])) : ($s['result_at'] ? date('d M Y h:i A', strtotime($s['result_at'])) : '—'),
            ];
        }
        streamCsvDownload(
            'exam_attendance_' . preg_replace('/[^a-zA-Z0-9]/', '_', $sheet['exam']['title']) . '.csv',
            [["Exam Attendance Report"], ["Exam", $sheet['exam']['title']], ["Batch", $sheet['exam']['batch_name'] ?? 'All Teacher Batches']],
            ["#", "Student Name", "Roll No", "Status", "Marks / Score", "Grade", "Recorded At"],
            $rows
        );
    }
}

require_once '../includes/header.php';

$msg = '';
$tab = $_GET['tab'] ?? 'daily';
if (!in_array($tab, ['daily', 'live', 'attention', 'exam'], true)) {
    $tab = 'daily';
}

// ─────────────── POST HANDLERS (EDIT ATTENDANCE IN ALL 3 VIEWS) ───────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'mark') {
        $date = $_POST['date'];
        $batch_id = (int)$_POST['batch_id'];
        $student_ids = $_POST['student_ids'] ?? [];
        $statuses = $_POST['status'] ?? [];
        foreach ($student_ids as $idx => $sid) {
            $st = $statuses[$idx] ?? 'absent';
            if (!in_array($st, ['present', 'absent', 'late'], true)) $st = 'absent';
            $sid = (int)$sid;
            $check = $conn->query("SELECT id FROM attendance WHERE student_id=$sid AND batch_id=$batch_id AND date='$date'");
            if ($check && $check->num_rows > 0) {
                $stmtUpd = $conn->prepare("UPDATE attendance SET status=? WHERE student_id=? AND batch_id=? AND date=?");
                if ($stmtUpd) { $stmtUpd->bind_param('siis', $st, $sid, $batch_id, $date); $stmtUpd->execute(); $stmtUpd->close(); }
            } else {
                $stmt = $conn->prepare("INSERT INTO attendance (student_id, batch_id, date, status, marked_by) VALUES (?,?,?,?,?)");
                if ($stmt) { $stmt->bind_param('iissi', $sid, $batch_id, $date, $st, $uid); $stmt->execute(); $stmt->close(); }
            }
        }
        $msg = '<div class="alert alert-success">Daily batch attendance saved successfully!</div>';
        $tab = 'daily';

    } elseif ($action === 'save_live_attendance') {
        $cid = (int)($_POST['class_id'] ?? 0);
        $lcOwn = $conn->query("SELECT id, batch_id, title FROM live_classes WHERE id=$cid AND teacher_id=$tid LIMIT 1")->fetch_assoc();
        if ($lcOwn) {
            $student_ids = $_POST['student_ids'] ?? [];
            $statuses = $_POST['live_status'] ?? [];
            foreach ($student_ids as $sid) {
                $sid = (int)$sid;
                $st = $statuses[$sid] ?? 'absent';
                if ($st === 'present') {
                    $chk = $conn->query("SELECT id, join_time FROM live_attendance WHERE class_id=$cid AND student_id=$sid LIMIT 1")->fetch_assoc();
                    if (!$chk) {
                        $conn->query("INSERT INTO live_attendance (class_id, student_id, join_time, percentage, attention_state) VALUES ($cid, $sid, NOW(), 100, 'Present (Marked by Teacher)')");
                    } elseif (!$chk['join_time']) {
                        $conn->query("UPDATE live_attendance SET join_time=NOW(), percentage=100, attention_state=COALESCE(attention_state, 'Present (Marked by Teacher)') WHERE class_id=$cid AND student_id=$sid");
                    }
                } else {
                    $conn->query("DELETE FROM live_attendance WHERE class_id=$cid AND student_id=$sid");
                }
            }
            $_GET['class_id'] = $cid;
            $msg = '<div class="alert alert-success">Live class attendance updated!</div>';
        }
        $tab = 'live';

    } elseif ($action === 'save_exam_attendance') {
        $eid = (int)($_POST['exam_id'] ?? 0);
        $exOwn = $conn->query("SELECT e.id FROM exams e LEFT JOIN batches b ON e.batch_id=b.id WHERE e.id=$eid AND (b.teacher_id=$tid OR e.created_by=$uid) LIMIT 1")->fetch_assoc();
        if ($exOwn) {
            $student_ids = $_POST['student_ids'] ?? [];
            $statuses = $_POST['exam_status'] ?? [];
            $stmtEx = $conn->prepare("INSERT INTO exam_attendance (exam_id, student_id, status, marked_by) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status), marked_by=VALUES(marked_by)");
            foreach ($student_ids as $sid) {
                $sid = (int)$sid;
                $st = ($statuses[$sid] ?? 'absent') === 'present' ? 'present' : 'absent';
                if ($stmtEx) {
                    $stmtEx->bind_param('iisi', $eid, $sid, $st, $uid);
                    $stmtEx->execute();
                }
            }
            if ($stmtEx) $stmtEx->close();
            $_GET['exam_id'] = $eid;
            $msg = '<div class="alert alert-success">Exam attendance saved!</div>';
        }
        $tab = 'exam';
    }
}

$batches = $conn->query("SELECT b.*, sub.name as subject_name FROM batches b LEFT JOIN subjects sub ON b.subject_id=sub.id WHERE b.teacher_id=$tid AND b.status='active'");
$selected_batch = isset($_GET['batch_id']) ? (int)$_GET['batch_id'] : 0;
$selected_date = $_GET['date'] ?? date('Y-m-d');
$students_in_batch = [];

if ($tab === 'daily' && $selected_batch) {
    $sq = $conn->query("SELECT s.id, u.name FROM batch_students bs JOIN students s ON bs.student_id=s.id JOIN users u ON s.user_id=u.id WHERE bs.batch_id=$selected_batch ORDER BY u.name");
    if ($sq) {
        while ($row = $sq->fetch_assoc()) {
            $att = $conn->query("SELECT status, remarks FROM attendance WHERE student_id={$row['id']} AND batch_id=$selected_batch AND date='$selected_date'")->fetch_assoc();
            $row['marked_status'] = $att['status'] ?? '';
            $row['remarks'] = $att['remarks'] ?? '';
            $students_in_batch[] = $row;
        }
    }
}
?>
<div class="page-header">
    <div>
        <h1>Attendance &amp; Attention</h1>
        <p>Edit attendance across Daily Batch, Live Class &amp; Exams, export Excel sheets, and review student attention scores</p>
    </div>
</div>
<?= $msg ?>

<div style="display:flex;gap:10px;margin-bottom:20px;flex-wrap:wrap;">
    <a href="?tab=daily<?= $selected_batch ? '&batch_id=' . $selected_batch . '&date=' . urlencode($selected_date) : '' ?>" class="btn <?= $tab === 'daily' ? 'btn-primary' : 'btn-outline' ?> btn-sm">
        <i class="fa-solid fa-calendar-check"></i> Daily Batch Attendance
    </a>
    <a href="?tab=live" class="btn <?= $tab === 'live' ? 'btn-primary' : 'btn-outline' ?> btn-sm">
        <i class="fa-solid fa-video"></i> Live Class Attendance
    </a>
    <a href="?tab=attention" class="btn <?= $tab === 'attention' ? 'btn-primary' : 'btn-outline' ?> btn-sm">
        <i class="fa-solid fa-eye"></i> Student Attention Scores
    </a>
    <a href="?tab=exam" class="btn <?= $tab === 'exam' ? 'btn-primary' : 'btn-outline' ?> btn-sm">
        <i class="fa-solid fa-file-signature"></i> Exam Attendance
    </a>
</div>

<?php if ($tab === 'daily'): ?>
<div class="form-card">
    <form method="GET" style="display:flex;gap:15px;flex-wrap:wrap;align-items:flex-end;">
        <input type="hidden" name="tab" value="daily">
        <div class="form-group" style="flex:1;min-width:200px;"><label>Select Batch</label>
            <select name="batch_id" class="form-control" onchange="this.form.submit()">
                <option value="">-- Select Batch --</option>
                <?php if ($batches && $batches->num_rows > 0): ?>
                    <?php $batches->data_seek(0); while ($b = $batches->fetch_assoc()): ?>
                    <option value="<?= $b['id'] ?>" <?= $selected_batch==$b['id']?'selected':'' ?>><?= htmlspecialchars($b['name']) ?> - <?= htmlspecialchars($b['subject_name'] ?? 'General') ?></option>
                    <?php endwhile; ?>
                <?php endif; ?>
            </select>
        </div>
        <div class="form-group"><label>Date</label><input type="date" name="date" value="<?= htmlspecialchars($selected_date) ?>" class="form-control" onchange="this.form.submit()"></div>
    </form>
</div>

<?php if ($selected_batch && count($students_in_batch) > 0): ?>
<form method="POST">
    <input type="hidden" name="action" value="mark">
    <input type="hidden" name="batch_id" value="<?= $selected_batch ?>">
    <input type="hidden" name="date" value="<?= htmlspecialchars($selected_date) ?>">
    <div class="table-card">
        <div class="table-header">
            <h3>Marking Attendance – <?= date('d M Y', strtotime($selected_date)) ?></h3>
            <div style="display:flex;gap:10px;flex-wrap:wrap;">
                <button type="button" class="btn btn-outline btn-sm" onclick="setAll('present')">All Present</button>
                <button type="button" class="btn btn-outline btn-sm" onclick="setAll('absent')">All Absent</button>
                <a href="?batch_id=<?= $selected_batch ?>&date=<?= urlencode($selected_date) ?>&download=1" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;"><i class="fa-solid fa-file-excel"></i> Download Excel</a>
            </div>
        </div>
        <div class="table-responsive">
            <table>
                <thead><tr><th>#</th><th>Student Name</th><th>Present</th><th>Absent</th><th>Late</th><th>Notes</th></tr></thead>
                <tbody>
                    <?php foreach ($students_in_batch as $i => $s): ?>
                    <tr>
                        <td><?= $i+1 ?></td>
                        <td><strong><?= htmlspecialchars($s['name']) ?></strong></td>
                        <input type="hidden" name="student_ids[]" value="<?= $s['id'] ?>">
                        <td><label style="cursor:pointer;"><input type="radio" name="status[<?= $i ?>]" value="present" <?= $s['marked_status']==='present'||$s['marked_status']===''?'checked':'' ?>> Present</label></td>
                        <td><label style="cursor:pointer;"><input type="radio" name="status[<?= $i ?>]" value="absent" <?= $s['marked_status']==='absent'?'checked':'' ?>> Absent</label></td>
                        <td><label style="cursor:pointer;"><input type="radio" name="status[<?= $i ?>]" value="late" <?= $s['marked_status']==='late'?'checked':'' ?>> Late</label></td>
                        <td style="font-size:0.78rem;color:var(--text-secondary);"><?= htmlspecialchars($s['remarks'] ?: '—') ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div style="padding:16px 24px;"><button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Attendance</button></div>
    </div>
</form>
<script>
function setAll(val) {
    document.querySelectorAll(`input[type=radio][value="${val}"]`).forEach(r => r.checked = true);
}
</script>
<?php elseif ($selected_batch): ?>
<div class="chart-card"><p class="empty-msg">No students enrolled in this batch yet. <a href="<?= BASE_URL ?>teacher/batches.php">Manage batches</a></p></div>
<?php else: ?>
<div class="chart-card"><p class="empty-msg">Please select a batch and date to mark attendance.</p></div>
<?php endif; ?>

<?php elseif ($tab === 'live'):
    $liveClasses = [];
    $lcRes = $conn->query("
        SELECT lc.*, b.name AS batch_name
        FROM live_classes lc
        LEFT JOIN batches b ON lc.batch_id = b.id
        WHERE lc.teacher_id = $tid
        ORDER BY COALESCE(lc.scheduled_at, lc.created_at) DESC, lc.id DESC
        LIMIT 30
    ");
    $totalPresentJoins = 0;
    $totalBatchExpected = 0;
    $attnSums = [];
    if ($lcRes) {
        while ($row = $lcRes->fetch_assoc()) {
            $sheet = fetchLiveClassAttendanceSheet($conn, (int)$row['id'], $tid);
            $studentsList = $sheet ? $sheet['students'] : [];
            $exp = count($studentsList);
            $pres = 0;
            $classAttn = [];
            foreach ($studentsList as $st) {
                if (!empty($st['join_time'])) $pres++;
                if ($st['attention_score'] !== null) $classAttn[] = (float)$st['attention_score'];
            }
            $row['expected_count'] = $exp;
            $row['present_count'] = $pres;
            $row['avg_attention'] = count($classAttn) > 0 ? round(array_sum($classAttn) / count($classAttn), 1) : null;
            $totalPresentJoins += $pres;
            $totalBatchExpected += $exp;
            if ($row['avg_attention'] !== null) $attnSums[] = $row['avg_attention'];
            $liveClasses[] = $row;
        }
    }

    $selectedClassId = (int)($_GET['class_id'] ?? ($liveClasses[0]['id'] ?? 0));
    $selectedSheet = $selectedClassId ? fetchLiveClassAttendanceSheet($conn, $selectedClassId, $tid) : null;
    $overallAvgAttn = count($attnSums) > 0 ? round(array_sum($attnSums) / count($attnSums), 1) : null;
?>
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(190px,1fr));margin-bottom:20px;">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-video"></i></div></div>
        <div class="stat-value"><?= count($liveClasses) ?></div>
        <div class="stat-label">Live Classes</div>
        <div class="stat-sub">Auto-attendance on join + editable</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-user-check"></i></div></div>
        <div class="stat-value"><?= $totalPresentJoins ?> / <?= $totalBatchExpected ?></div>
        <div class="stat-label">Joined vs Batch Students</div>
        <div class="stat-sub"><?= $totalBatchExpected > 0 ? round(($totalPresentJoins / $totalBatchExpected) * 100) : 0 ?>% overall join rate</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-eye"></i></div></div>
        <div class="stat-value"><?= $overallAvgAttn !== null ? $overallAvgAttn . '%' : '—' ?></div>
        <div class="stat-label">Avg Face Attention</div>
        <div class="stat-sub"><a href="?tab=attention">View all student attention scores →</a></div>
    </div>
</div>

<div class="table-card" style="margin-bottom:20px;">
    <div class="table-header">
        <h3>Live Classes Attendance Overview</h3>
        <a href="?tab=attention" class="btn btn-outline btn-sm"><i class="fa-solid fa-eye"></i> Open Attention Scores View</a>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Live Class</th>
                    <th>Batch &amp; Date</th>
                    <th>Joined / Batch Students</th>
                    <th>Avg Attention</th>
                    <th>Actions (Edit / Attention / Excel)</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($liveClasses)): ?>
                <tr><td colspan="5" style="text-align:center;padding:30px;color:var(--text-secondary);">No live classes created yet.</td></tr>
                <?php else: foreach ($liveClasses as $lc):
                    $exp = (int)$lc['expected_count'];
                    $pres = (int)$lc['present_count'];
                    $attPctClass = $exp > 0 ? round(($pres / $exp) * 100) : 0;
                    $avgA = $lc['avg_attention'];
                ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars($lc['title']) ?></strong><br>
                        <span class="badge-pill <?= $lc['status']==='live' ? 'badge-danger' : ($lc['status']==='ended' ? 'badge-info' : 'badge-warning') ?>" style="font-size:0.7rem;"><?= strtoupper($lc['status']) ?></span>
                    </td>
                    <td>
                        <?= htmlspecialchars($lc['batch_name'] ?? 'All Teacher Batches') ?><br>
                        <small style="color:var(--text-secondary);"><?= $lc['scheduled_at'] ? date('M d, Y h:i A', strtotime($lc['scheduled_at'])) : '—' ?></small>
                    </td>
                    <td>
                        <strong><?= $pres ?> / <?= $exp ?></strong> Present
                        <small style="display:block;color:var(--text-secondary);"><?= $attPctClass ?>% joined</small>
                    </td>
                    <td>
                        <?php if ($avgA !== null): ?>
                        <span class="badge-pill <?= $avgA >= 75 ? 'badge-success' : ($avgA >= 50 ? 'badge-warning' : 'badge-danger') ?>"><?= $avgA ?>%</span>
                        <?php else: ?>
                        <span style="color:var(--text-secondary);">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <a href="?tab=live&class_id=<?= (int)$lc['id'] ?>#live-sheet" class="btn <?= (int)$lc['id'] === $selectedClassId ? 'btn-primary' : 'btn-outline' ?> btn-sm">
                                <i class="fa-solid fa-pen"></i> Edit Sheet
                            </a>
                            <a href="?tab=attention&class_id=<?= (int)$lc['id'] ?>" class="btn btn-outline btn-sm">
                                <i class="fa-solid fa-eye"></i> Attention
                            </a>
                            <a href="?tab=live&download_live=1&class_id=<?= (int)$lc['id'] ?>" class="btn btn-outline btn-sm" style="color:var(--success);border-color:var(--success);">
                                <i class="fa-solid fa-file-excel"></i> Excel
                            </a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($selectedSheet):
    $selLc = $selectedSheet['class'];
    $liveDetailRows = $selectedSheet['students'];
?>
<form method="POST" id="live-sheet">
    <input type="hidden" name="action" value="save_live_attendance">
    <input type="hidden" name="class_id" value="<?= (int)$selLc['id'] ?>">
    <div class="table-card">
        <div class="table-header" style="flex-wrap:wrap;gap:12px;">
            <h3>Edit Live Attendance — <?= htmlspecialchars($selLc['title']) ?></h3>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <select class="form-control" style="min-width:200px;" onchange="location.href='?tab=live&class_id='+this.value+'#live-sheet'">
                    <?php foreach ($liveClasses as $lc): ?>
                    <option value="<?= (int)$lc['id'] ?>" <?= (int)$lc['id'] === (int)$selLc['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($lc['title']) ?> (<?= (int)$lc['present_count'] ?>/<?= (int)$lc['expected_count'] ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-outline btn-sm" onclick="setLiveAll('present')">All Present</button>
                <button type="button" class="btn btn-outline btn-sm" onclick="setLiveAll('absent')">All Absent</button>
                <a href="?tab=live&download_live=1&class_id=<?= (int)$selLc['id'] ?>" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;">
                    <i class="fa-solid fa-file-excel"></i> Download Excel
                </a>
            </div>
        </div>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Student</th>
                        <th>Present</th>
                        <th>Absent</th>
                        <th>Joined / Left</th>
                        <th>Duration</th>
                        <th>Attention Score</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($liveDetailRows)): ?>
                    <tr><td colspan="7" style="text-align:center;padding:30px;color:var(--text-secondary);">No batch students found for this live class.</td></tr>
                    <?php else: foreach ($liveDetailRows as $idx => $dr):
                        $sid = (int)$dr['student_id'];
                        $isPresent = !empty($dr['join_time']);
                        $attnScore = $dr['attention_score'] !== null ? round((float)$dr['attention_score'], 1) : null;
                        $durMin = (int)$dr['duration'] > 0 ? floor((int)$dr['duration'] / 60) . 'm ' . ((int)$dr['duration'] % 60) . 's' : ($isPresent ? 'In / Marked' : '—');
                    ?>
                    <tr>
                        <td><?= $idx + 1 ?></td>
                        <td>
                            <strong><?= htmlspecialchars($dr['student_name']) ?></strong><br>
                            <small style="color:var(--text-secondary);"><?= htmlspecialchars($dr['roll_number'] ?? '') ?></small>
                            <input type="hidden" name="student_ids[]" value="<?= $sid ?>">
                        </td>
                        <td><label style="cursor:pointer;"><input type="radio" class="live-status-radio" name="live_status[<?= $sid ?>]" value="present" <?= $isPresent ? 'checked' : '' ?>> Present</label></td>
                        <td><label style="cursor:pointer;"><input type="radio" class="live-status-radio" name="live_status[<?= $sid ?>]" value="absent" <?= !$isPresent ? 'checked' : '' ?>> Absent</label></td>
                        <td style="font-size:0.82rem;">
                            <?= $dr['join_time'] ? date('h:i A', strtotime($dr['join_time'])) : '—' ?>
                            <?php if ($isPresent): ?> → <?= $dr['leave_time'] ? date('h:i A', strtotime($dr['leave_time'])) : '<span class="badge-pill badge-info" style="font-size:0.68rem;">In Room</span>' ?><?php endif; ?>
                        </td>
                        <td><?= $durMin ?></td>
                        <td>
                            <?php if ($attnScore !== null): ?>
                            <span class="badge-pill <?= $attnScore >= 75 ? 'badge-success' : ($attnScore >= 50 ? 'badge-warning' : 'badge-danger') ?>"><?= $attnScore ?>%</span>
                            <?php else: ?>
                            <span style="color:var(--text-secondary);font-size:0.8rem;">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <div style="padding:16px 24px;"><button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Live Attendance</button></div>
    </div>
</form>
<script>
function setLiveAll(val) {
    document.querySelectorAll(`.live-status-radio[value="${val}"]`).forEach(r => r.checked = true);
}
</script>
<?php endif; ?>

<?php elseif ($tab === 'attention'):
    $filterClassId = (int)($_GET['class_id'] ?? 0);
    $allTeacherClasses = [];
    $lcListRes = $conn->query("SELECT id, title, scheduled_at FROM live_classes WHERE teacher_id=$tid ORDER BY COALESCE(scheduled_at, created_at) DESC, id DESC");
    if ($lcListRes) {
        while ($row = $lcListRes->fetch_assoc()) $allTeacherClasses[] = $row;
    }

    $daysData = fetchDayWiseLiveAttentionData($conn, $tid, $filterClassId);
    $dayKeys = array_keys($daysData);

    // Pick selected day (explicit ?day=, or latest day with joins, or latest day)
    $selectedDay = preg_replace('/[^0-9\-]/', '', (string)($_GET['day'] ?? ''));
    if ($selectedDay === '' || !isset($daysData[$selectedDay])) {
        $selectedDay = '';
        foreach ($daysData as $dk => $dv) {
            if ($dv['joined_count'] > 0) { $selectedDay = $dk; break; }
        }
        if ($selectedDay === '' && !empty($dayKeys)) {
            $selectedDay = $dayKeys[0];
        }
    }

    $totalJoinedAllDays = 0;
    $allDayScores = [];
    $totalSleepAlerts = 0;
    foreach ($daysData as $dv) {
        $totalJoinedAllDays += $dv['joined_count'];
        foreach ($dv['attn_scores'] as $scVal) $allDayScores[] = $scVal;
        $totalSleepAlerts += $dv['drowsy_alerts'];
    }
    $avgScoreAll = count($allDayScores) > 0 ? round(array_sum($allDayScores) / count($allDayScores), 1) : null;
    $selectedDayInfo = $selectedDay !== '' && isset($daysData[$selectedDay]) ? $daysData[$selectedDay] : null;
?>
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(190px,1fr));margin-bottom:20px;">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-calendar-days"></i></div></div>
        <div class="stat-value"><?= count($daysData) ?></div>
        <div class="stat-label">Live Class Days</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-user-check"></i></div></div>
        <div class="stat-value"><?= $totalJoinedAllDays ?></div>
        <div class="stat-label">Total Students Joined</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-eye"></i></div></div>
        <div class="stat-value"><?= $avgScoreAll !== null ? $avgScoreAll . '%' : '—' ?></div>
        <div class="stat-label">Average Attention Score</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon red"><i class="fa-solid fa-bell"></i></div></div>
        <div class="stat-value"><?= $totalSleepAlerts ?></div>
        <div class="stat-label">Sleeping Alerts Triggered</div>
    </div>
</div>

<div class="form-card" style="margin-bottom:20px;">
    <form method="GET" style="display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;">
        <input type="hidden" name="tab" value="attention">
        <div class="form-group" style="flex:1;min-width:240px;margin:0;">
            <label>Filter by Live Class (Optional)</label>
            <select name="class_id" class="form-control" onchange="this.form.submit()">
                <option value="0">All Live Classes</option>
                <?php foreach ($allTeacherClasses as $tc): ?>
                <option value="<?= (int)$tc['id'] ?>" <?= $filterClassId === (int)$tc['id'] ? 'selected' : '' ?>>
                    <?= htmlspecialchars($tc['title']) ?> (<?= $tc['scheduled_at'] ? date('M d, Y', strtotime($tc['scheduled_at'])) : 'Live' ?>)
                </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <?php if ($filterClassId > 0): ?>
            <a href="?tab=attention" class="btn btn-outline btn-sm">Show All Classes</a>
            <?php endif; ?>
            <a href="?tab=attention&download_attention=1<?= $filterClassId > 0 ? '&class_id=' . $filterClassId : '' ?>" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;">
                <i class="fa-solid fa-file-excel"></i> Download All Days Excel
            </a>
        </div>
    </form>
</div>

<div class="table-card" style="margin-bottom:20px;">
    <div class="table-header">
        <h3>Day-by-Day Live Class Attendance &amp; Attention Overview</h3>
        <span style="font-size:0.78rem;color:var(--text-secondary);">Click <strong>More</strong> on any day to see all joined students &amp; scores</span>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Live Classes Held</th>
                    <th>Students Joined</th>
                    <th>Avg Attention Score</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($daysData)): ?>
                <tr><td colspan="5" style="text-align:center;padding:30px;color:var(--text-secondary);">No live class records found yet.</td></tr>
                <?php else: foreach ($daysData as $dKey => $dInfo):
                    $isSelectedDay = ($dKey === $selectedDay);
                    $dayAvg = $dInfo['avg_attention'];
                ?>
                <tr style="<?= $isSelectedDay ? 'background:rgba(108,99,255,0.06);' : '' ?>">
                    <td>
                        <strong><?= date('D, M d Y', strtotime($dKey)) ?></strong>
                    </td>
                    <td>
                        <div style="display:flex;flex-wrap:wrap;gap:6px;">
                            <?php foreach ($dInfo['classes'] as $cl): ?>
                            <span class="badge-pill badge-info" style="font-size:0.74rem;"><?= htmlspecialchars($cl['title']) ?></span>
                            <?php endforeach; ?>
                        </div>
                    </td>
                    <td><strong><?= $dInfo['joined_count'] ?></strong> Joined (Present)</td>
                    <td>
                        <?php if ($dayAvg !== null): ?>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <div class="progress-bar-wrap" style="width:75px;height:6px;"><div class="progress-bar <?= $dayAvg >= 75 ? 'success' : 'primary' ?>" style="width:<?= min(100, $dayAvg) ?>%"></div></div>
                            <strong><?= $dayAvg ?>%</strong>
                        </div>
                        <?php else: ?>
                        <span style="color:var(--text-secondary);">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <a href="?tab=attention&day=<?= urlencode($dKey) ?><?= $filterClassId > 0 ? '&class_id=' . $filterClassId : '' ?>#day-detail" class="btn <?= $isSelectedDay ? 'btn-primary' : 'btn-outline' ?> btn-sm">
                                <i class="fa-solid fa-chevron-down"></i> More
                            </a>
                            <a href="?tab=attention&download_attention=1&day=<?= urlencode($dKey) ?><?= $filterClassId > 0 ? '&class_id=' . $filterClassId : '' ?>" class="btn btn-outline btn-sm" style="color:var(--success);border-color:var(--success);">
                                <i class="fa-solid fa-file-excel"></i> Excel
                            </a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($selectedDayInfo): ?>
<div class="table-card" id="day-detail">
    <div class="table-header" style="flex-wrap:wrap;gap:12px;">
        <h3>Joined Students &amp; Attention — <?= date('D, M d Y', strtotime($selectedDay)) ?> (<?= $selectedDayInfo['joined_count'] ?> Joined)</h3>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <select class="form-control" style="min-width:190px;" onchange="location.href='?tab=attention&day='+this.value+'<?= $filterClassId > 0 ? '&class_id=' . $filterClassId : '' ?>#day-detail'">
                <?php foreach ($daysData as $dk => $dv): ?>
                <option value="<?= htmlspecialchars($dk) ?>" <?= $dk === $selectedDay ? 'selected' : '' ?>>
                    <?= date('M d, Y', strtotime($dk)) ?> (<?= $dv['joined_count'] ?> joined)
                </option>
                <?php endforeach; ?>
            </select>
            <a href="?tab=attention&download_attention=1&day=<?= urlencode($selectedDay) ?><?= $filterClassId > 0 ? '&class_id=' . $filterClassId : '' ?>" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;">
                <i class="fa-solid fa-file-excel"></i> Download Day Excel
            </a>
        </div>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Student Name</th>
                    <th>Live Class &amp; Batch</th>
                    <th>Status</th>
                    <th>Joined / Left</th>
                    <th>Duration</th>
                    <th>Attention Score</th>
                    <th>Focus State &amp; Alerts</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($selectedDayInfo['joined_students'])): ?>
                <tr><td colspan="8" style="text-align:center;padding:30px;color:var(--text-secondary);">No students joined live classes on <?= date('M d, Y', strtotime($selectedDay)) ?>.</td></tr>
                <?php else: foreach ($selectedDayInfo['joined_students'] as $i => $ar):
                    $sc = $ar['attention_score'] !== null ? round((float)$ar['attention_score'], 1) : null;
                    $durStr = (int)$ar['duration'] > 0 ? floor((int)$ar['duration'] / 60) . 'm ' . ((int)$ar['duration'] % 60) . 's' : 'In / Auto';
                ?>
                <tr>
                    <td><?= $i + 1 ?></td>
                    <td>
                        <strong><?= htmlspecialchars($ar['student_name']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= htmlspecialchars($ar['roll_number'] ?? '') ?></small>
                    </td>
                    <td>
                        <strong><?= htmlspecialchars($ar['class_title']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= htmlspecialchars($ar['batch_name'] ?? 'All Teacher Batches') ?></small>
                    </td>
                    <td><span class="badge-pill badge-success">Present</span></td>
                    <td style="font-size:0.82rem;">
                        <?= $ar['join_time'] ? date('h:i A', strtotime($ar['join_time'])) : '—' ?>
                        → <?= $ar['leave_time'] ? date('h:i A', strtotime($ar['leave_time'])) : '<span class="badge-pill badge-info" style="font-size:0.68rem;">In Room</span>' ?>
                    </td>
                    <td><?= $durStr ?></td>
                    <td>
                        <?php if ($sc !== null): ?>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <div class="progress-bar-wrap" style="width:85px;height:7px;"><div class="progress-bar <?= $sc >= 75 ? 'success' : 'primary' ?>" style="width:<?= min(100, $sc) ?>%"></div></div>
                            <strong><?= $sc ?>%</strong>
                        </div>
                        <?php else: ?>
                        <span style="color:var(--text-secondary);font-size:0.82rem;">No Cam / Pending</span>
                        <?php endif; ?>
                    </td>
                    <td style="font-size:0.8rem;">
                        <span><?= htmlspecialchars($ar['attention_state'] ?: 'Present') ?></span>
                        <?php if ((int)$ar['drowsy_alerts'] > 0 || (int)$ar['absent_alerts'] > 0): ?>
                        <small style="display:block;color:var(--danger);">
                            Sleep: <?= (int)$ar['drowsy_alerts'] ?> | Not visible: <?= (int)$ar['absent_alerts'] ?>
                        </small>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php elseif ($tab === 'exam'):
    $teacherExams = [];
    $exRes = $conn->query("
        SELECT e.*, sub.name AS subject_name, b.name AS batch_name
        FROM exams e
        LEFT JOIN subjects sub ON e.subject_id = sub.id
        LEFT JOIN batches b ON e.batch_id = b.id
        WHERE b.teacher_id = $tid OR e.created_by = $uid
        ORDER BY COALESCE(e.exam_date, DATE(e.created_at)) DESC, e.id DESC
    ");

    $totalExpectedSlots = 0;
    $totalAttendedSlots = 0;
    if ($exRes) {
        while ($ex = $exRes->fetch_assoc()) {
            $sheet = fetchExamAttendanceSheet($conn, (int)$ex['id'], $tid, $uid);
            $studentsList = $sheet ? $sheet['students'] : [];
            $expected = count($studentsList);
            $attended = 0;
            foreach ($studentsList as $st) {
                if ($st['effective_status'] === 'present') $attended++;
            }
            $ex['expected_count'] = $expected;
            $ex['attended_count'] = $attended;
            $ex['attendance_pct'] = $expected > 0 ? round(($attended / $expected) * 100, 1) : 0;
            $totalExpectedSlots += $expected;
            $totalAttendedSlots += $attended;
            $teacherExams[] = $ex;
        }
    }

    $selectedExamId = (int)($_GET['exam_id'] ?? ($teacherExams[0]['id'] ?? 0));
    $selectedExamSheet = $selectedExamId ? fetchExamAttendanceSheet($conn, $selectedExamId, $tid, $uid) : null;
    $overallExamPct = $totalExpectedSlots > 0 ? round(($totalAttendedSlots / $totalExpectedSlots) * 100, 1) : 0;
?>
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(190px,1fr));margin-bottom:20px;">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-file-signature"></i></div></div>
        <div class="stat-value"><?= count($teacherExams) ?></div>
        <div class="stat-label">Total Exams</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-user-check"></i></div></div>
        <div class="stat-value"><?= $totalAttendedSlots ?> / <?= $totalExpectedSlots ?></div>
        <div class="stat-label">Attended / Batch Students</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-chart-pie"></i></div></div>
        <div class="stat-value"><?= $overallExamPct ?>%</div>
        <div class="stat-label">Overall Exam Attendance</div>
    </div>
</div>

<div class="table-card" style="margin-bottom:20px;">
    <div class="table-header"><h3>Exam Attendance Summary</h3></div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Exam Title</th>
                    <th>Subject / Batch</th>
                    <th>Date &amp; Type</th>
                    <th>Attended / Batch Students</th>
                    <th>Attendance %</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($teacherExams)): ?>
                <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-secondary);">No exams created yet.</td></tr>
                <?php else: foreach ($teacherExams as $ex):
                    $ep = $ex['attendance_pct'];
                ?>
                <tr>
                    <td><strong><?= htmlspecialchars($ex['title']) ?></strong></td>
                    <td>
                        <?= htmlspecialchars($ex['subject_name'] ?? 'General') ?><br>
                        <small style="color:var(--text-secondary);"><?= htmlspecialchars($ex['batch_name'] ?? 'All Teacher Batches') ?></small>
                    </td>
                    <td>
                        <?= $ex['exam_date'] ? date('M d, Y', strtotime($ex['exam_date'])) : 'No Date' ?><br>
                        <small style="color:var(--text-secondary);"><?= ucwords(str_replace('_', ' ', (string)$ex['exam_type'])) ?></small>
                    </td>
                    <td><strong><?= $ex['attended_count'] ?> / <?= $ex['expected_count'] ?></strong> Attended</td>
                    <td>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <div class="progress-bar-wrap" style="width:80px;height:6px;"><div class="progress-bar <?= $ep >= 75 ? 'success' : 'primary' ?>" style="width:<?= min(100, $ep) ?>%"></div></div>
                            <strong><?= $ep ?>%</strong>
                        </div>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <a href="?tab=exam&exam_id=<?= (int)$ex['id'] ?>#exam-sheet" class="btn <?= (int)$ex['id'] === $selectedExamId ? 'btn-primary' : 'btn-outline' ?> btn-sm">
                                <i class="fa-solid fa-pen"></i> Edit Sheet
                            </a>
                            <a href="?tab=exam&download_exam=1&exam_id=<?= (int)$ex['id'] ?>" class="btn btn-outline btn-sm" style="color:var(--success);border-color:var(--success);">
                                <i class="fa-solid fa-file-excel"></i> Excel
                            </a>
                        </div>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($selectedExamSheet):
    $selExam = $selectedExamSheet['exam'];
    $examStudents = $selectedExamSheet['students'];
?>
<form method="POST" id="exam-sheet">
    <input type="hidden" name="action" value="save_exam_attendance">
    <input type="hidden" name="exam_id" value="<?= (int)$selExam['id'] ?>">
    <div class="table-card">
        <div class="table-header" style="flex-wrap:wrap;gap:12px;">
            <h3>Edit Exam Attendance — <?= htmlspecialchars($selExam['title']) ?></h3>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <select class="form-control" style="min-width:200px;" onchange="location.href='?tab=exam&exam_id='+this.value+'#exam-sheet'">
                    <?php foreach ($teacherExams as $ex): ?>
                    <option value="<?= (int)$ex['id'] ?>" <?= (int)$ex['id'] === (int)$selExam['id'] ? 'selected' : '' ?>>
                        <?= htmlspecialchars($ex['title']) ?> (<?= $ex['attended_count'] ?>/<?= $ex['expected_count'] ?>)
                    </option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="btn btn-outline btn-sm" onclick="setExamAll('present')">All Attended</button>
                <button type="button" class="btn btn-outline btn-sm" onclick="setExamAll('absent')">All Absent</button>
                <a href="?tab=exam&download_exam=1&exam_id=<?= (int)$selExam['id'] ?>" class="btn btn-primary btn-sm" style="display:inline-flex;align-items:center;gap:6px;text-decoration:none;">
                    <i class="fa-solid fa-file-excel"></i> Download Excel
                </a>
            </div>
        </div>
        <div class="table-responsive">
            <table>
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Student</th>
                        <th>Attended</th>
                        <th>Absent</th>
                        <th>Marks / Score</th>
                        <th>Recorded At</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($examStudents)): ?>
                    <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-secondary);">No expected students found for this exam.</td></tr>
                    <?php else: foreach ($examStudents as $idx => $es):
                        $sid = (int)$es['student_id'];
                        $attended = $es['effective_status'] === 'present';
                    ?>
                    <tr>
                        <td><?= $idx + 1 ?></td>
                        <td>
                            <strong><?= htmlspecialchars($es['student_name']) ?></strong><br>
                            <small style="color:var(--text-secondary);"><?= htmlspecialchars($es['roll_number'] ?? '') ?></small>
                            <input type="hidden" name="student_ids[]" value="<?= $sid ?>">
                        </td>
                        <td><label style="cursor:pointer;"><input type="radio" class="exam-status-radio" name="exam_status[<?= $sid ?>]" value="present" <?= $attended ? 'checked' : '' ?>> Attended</label></td>
                        <td><label style="cursor:pointer;"><input type="radio" class="exam-status-radio" name="exam_status[<?= $sid ?>]" value="absent" <?= !$attended ? 'checked' : '' ?>> Absent</label></td>
                        <td>
                            <?php if ($es['marks_obtained'] !== null): ?>
                            <strong><?= $es['marks_obtained'] ?> / <?= (int)$selExam['total_marks'] ?></strong>
                            <?= $es['grade_letter'] ? '<span class="badge-pill badge-info" style="margin-left:6px;">' . htmlspecialchars($es['grade_letter']) . '</span>' : '' ?>
                            <?php elseif ($es['attempt_score'] !== null): ?>
                            <strong><?= $es['attempt_score'] ?> / <?= (int)$es['total_questions'] ?> Qs</strong>
                            <?php else: ?>
                            <span style="color:var(--text-secondary);">—</span>
                            <?php endif; ?>
                        </td>
                        <td style="font-size:0.82rem;color:var(--text-secondary);">
                            <?= $es['submitted_at'] ? date('M d, Y h:i A', strtotime($es['submitted_at'])) : ($es['result_at'] ? date('M d, Y h:i A', strtotime($es['result_at'])) : ($es['manual_status'] ? 'Marked by Teacher' : 'Not attempted')) ?>
                        </td>
                    </tr>
                    <?php endforeach; endif; ?>
                </tbody>
            </table>
        </div>
        <div style="padding:16px 24px;"><button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Exam Attendance</button></div>
    </div>
</form>
<script>
function setExamAll(val) {
    document.querySelectorAll(`.exam-status-radio[value="${val}"]`).forEach(r => r.checked = true);
}
</script>
<?php endif; ?>
<?php endif; ?>

<?php require_once '../includes/footer.php'; ?>
