<?php
require_once '../includes/header.php';
requireRole('student');
$uid     = (int)$_SESSION['user_id'];
$student = $conn->query("SELECT id FROM users WHERE id=$uid AND role='student'")->fetch_assoc();

if (!$student) {
    echo "<div class='alert alert-danger'>Student profile not found.</div>";
    require_once '../includes/footer.php';
    exit;
}

$sid = (int)$student['id'];
$msg = '';
$tab = $_GET['tab'] ?? 'schedule';

if (!empty($studentFeeStatus['is_restricted'])) {
    renderStudentFeeLockedPageAndExit($studentFeeStatus, 'My Class Schedule');
}

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'requested') $msg = '<div class="alert alert-success">Enrollment request submitted! The teacher will review it.</div>';
    elseif ($_GET['msg'] === 'enrolled') $msg = '<div class="alert alert-warning">You are already enrolled in this batch.</div>';
    elseif ($_GET['msg'] === 'pending') $msg = '<div class="alert alert-warning">Enrollment request already pending for this batch.</div>';
}

// Handle Browse Batches enrollment request right from Schedule -> Browse Batches
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_enrollment') {
    $bid = (int)($_POST['batch_id'] ?? 0);
    if ($bid > 0) {
        $enrolled  = $conn->query("SELECT id FROM batch_enrollments WHERE batch_id=$bid AND student_id=$sid AND status='approved'")->num_rows;
        $requested = $conn->query("SELECT id FROM batch_enrollments WHERE batch_id=$bid AND student_id=$sid AND status='pending'")->num_rows;
        if ($enrolled) {
            header("Location: schedule.php?tab=browse&msg=enrolled");
            exit;
        } elseif ($requested) {
            header("Location: schedule.php?tab=browse&msg=pending");
            exit;
        } else {
            $stmt = $conn->prepare("INSERT INTO batch_enrollments (student_id, batch_id, status) VALUES (?,?,'pending')");
            if ($stmt) {
                $stmt->bind_param('ii', $sid, $bid);
                if ($stmt->execute()) {
                    require_once __DIR__ . '/../includes/notification_helper.php';
                    notifyBatchRequestCreated($conn, $bid, (string)($_SESSION['name'] ?? 'Student'));
                }
                header("Location: schedule.php?tab=browse&msg=requested");
                exit;
            }
        }
    }
}

// Get schedule from teacher schedules for enrolled batches
$schedule = $conn->query("
    SELECT sch.*, COALESCE(sch.slot_start, TIME(sch.start_time)) as start_time, COALESCE(sch.slot_end, TIME(sch.end_time)) as end_time,
           sch.remarks as notes, b.name as batch_name, sub.setting_value as subject_name, u.name as teacher_name
    FROM sessions sch
    JOIN batches b ON sch.batch_id=b.id
    JOIN batch_enrollments bs ON bs.batch_id=b.id AND bs.status='approved'
    LEFT JOIN app_settings sub ON b.subject_id=sub.id AND sub.setting_group='subject'
    LEFT JOIN users u ON b.teacher_id=u.id
    WHERE sch.session_type='weekly_schedule' AND bs.student_id=$sid
    ORDER BY FIELD(sch.day_of_week,'Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'), start_time
");

$days = ['Monday','Tuesday','Wednesday','Thursday','Friday','Saturday','Sunday'];
$by_day = [];
if ($schedule) {
    while ($r = $schedule->fetch_assoc()) $by_day[$r['day_of_week']][] = $r;
}

// Also get upcoming live classes
$live = $conn->query("
    SELECT lc.*, b.name as batch_name, u.name as teacher_name
    FROM sessions lc
    JOIN batches b ON lc.batch_id=b.id
    JOIN batch_enrollments bs ON bs.batch_id=b.id AND bs.status='approved'
    LEFT JOIN users u ON lc.teacher_id=u.id
    WHERE lc.session_type='live_class' AND bs.student_id=$sid AND lc.status IN ('scheduled','live')
    ORDER BY lc.scheduled_at ASC
    LIMIT 10
");

// Browse Batches query
$all_batches = $conn->query("
    SELECT b.*, sub.setting_value as subject_name, u.name as teacher_name,
           (SELECT COUNT(*) FROM batch_enrollments bs WHERE bs.batch_id=b.id AND bs.status='approved') as enrolled,
           (SELECT id FROM batch_enrollments WHERE batch_id=b.id AND student_id=$sid AND status='approved' LIMIT 1) as is_enrolled,
           (SELECT id FROM batch_enrollments WHERE batch_id=b.id AND student_id=$sid AND status='pending' LIMIT 1) as has_request
    FROM batches b
    LEFT JOIN app_settings sub ON b.subject_id=sub.id AND sub.setting_group='subject'
    LEFT JOIN users u ON b.teacher_id=u.id
    WHERE b.batch_type='online_batch' AND b.status='active'
    ORDER BY b.id DESC
");
?>
<div class="page-header">
    <div><h1>My Schedule</h1><p>View your weekly class timetable, upcoming sessions, and browse available batches</p></div>
    <div class="page-actions">
        <a href="<?= BASE_URL ?>student/classes.php" class="btn btn-primary btn-sm"><i class="fa-solid fa-layer-group"></i> Browse Batches</a>
    </div>
</div>
<?= $msg ?>
<?php if (!empty($studentFeeStatus)) echo renderStudentFeeAccessBanner($studentFeeStatus, false); ?>

<!-- Tabs -->
<div style="display:flex;gap:10px;margin-bottom:20px;">
    <a href="?tab=schedule" class="btn <?= $tab === 'schedule' ? 'btn-primary' : 'btn-outline' ?> btn-sm"><i class="fa-solid fa-calendar-alt"></i> My Schedule</a>
    <a href="?tab=browse" class="btn <?= $tab === 'browse' ? 'btn-primary' : 'btn-outline' ?> btn-sm"><i class="fa-solid fa-compass"></i> Browse Batches</a>
</div>

<?php if ($tab === 'browse'): ?>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(280px,1fr));gap:16px;">
    <?php if (!$all_batches || $all_batches->num_rows === 0): ?>
    <div style="grid-column:1/-1;"><p class="empty-msg">No active batches available right now.</p></div>
    <?php else: while ($b = $all_batches->fetch_assoc()):
        $fill = $b['max_students'] > 0 ? round(($b['enrolled']/$b['max_students'])*100) : 0;
        $full = $b['enrolled'] >= $b['max_students'];
    ?>
    <div style="background:var(--background);border-radius:18px;box-shadow:var(--neu-md);padding:22px;display:flex;flex-direction:column;">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
            <div style="width:44px;height:44px;border-radius:14px;background:rgba(108,99,255,0.1);display:flex;align-items:center;justify-content:center;color:var(--secondary);"><i class="fa-solid fa-layer-group"></i></div>
            <?php if ($b['is_enrolled']): ?><span class="badge-pill badge-success" style="font-size:0.72rem;">Enrolled</span>
            <?php elseif ($b['has_request']): ?><span class="badge-pill badge-warning" style="font-size:0.72rem;">Pending</span>
            <?php elseif ($full): ?><span class="badge-pill badge-danger" style="font-size:0.72rem;">Full</span><?php endif; ?>
        </div>
        <h4 style="margin:14px 0 6px;"><?= htmlspecialchars($b['name']) ?></h4>
        <p style="font-size:0.82rem;color:var(--text-secondary);margin:0 0 4px;"><i class="fa-solid fa-book" style="width:14px;"></i> <?= htmlspecialchars($b['subject_name'] ?? 'General') ?><?= !empty($b['grade']) ? ' · Grade ' . htmlspecialchars($b['grade']) : '' ?></p>
        <p style="font-size:0.82rem;color:var(--text-secondary);margin:0 0 4px;"><i class="fa-solid fa-chalkboard-user" style="width:14px;"></i> <?= htmlspecialchars($b['teacher_name'] ?? 'TBD') ?></p>
        <p style="font-size:0.82rem;color:var(--text-secondary);margin:0 0 12px;"><i class="fa-solid fa-calendar" style="width:14px;"></i> <?= htmlspecialchars($b['schedule'] ?? '-') ?></p>
        <div style="margin-bottom:12px;">
            <div style="display:flex;justify-content:space-between;font-size:0.8rem;margin-bottom:4px;"><span style="color:var(--text-secondary);">Seats</span><span><?= $b['enrolled'] ?>/<?= $b['max_students'] ?></span></div>
            <div class="progress-bar-wrap"><div class="progress-bar <?= $fill >= 90 ? 'primary' : 'success' ?>" style="width:<?= $fill ?>%"></div></div>
        </div>
        <?php if (!$b['is_enrolled'] && !$b['has_request'] && !$full): ?>
        <form method="POST" style="margin-top:auto;">
            <input type="hidden" name="action" value="request_enrollment">
            <input type="hidden" name="batch_id" value="<?= $b['id'] ?>">
            <button type="submit" class="btn btn-primary btn-sm" style="width:100%;"><i class="fa-solid fa-plus"></i> Request to Join</button>
        </form>
        <?php endif; ?>
    </div>
    <?php endwhile; endif; ?>
</div>

<?php else: ?>
<!-- Upcoming Live Classes Alert -->
<?php if ($live): while ($lc = $live->fetch_assoc()): ?>
<div style="background:<?= $lc['status']==='live'?'rgba(255,95,95,0.1)':'rgba(33,150,243,0.08)' ?>;border-radius:14px;padding:14px 18px;margin-bottom:12px;display:flex;align-items:center;gap:14px;">
    <div style="width:40px;height:40px;border-radius:12px;background:<?= $lc['status']==='live'?'rgba(255,95,95,0.2)':'rgba(33,150,243,0.2)' ?>;display:flex;align-items:center;justify-content:center;color:<?= $lc['status']==='live'?'var(--primary)':'var(--info)' ?>;flex-shrink:0;"><i class="fa-solid fa-video"></i></div>
    <div style="flex:1;">
        <strong style="font-size:0.9rem;"><?= htmlspecialchars($lc['title']) ?></strong>
        <p style="font-size:0.8rem;color:var(--text-secondary);margin:2px 0;"><?= htmlspecialchars($lc['batch_name']) ?> · <?= htmlspecialchars($lc['teacher_name']) ?></p>
        <p style="font-size:0.78rem;color:var(--text-secondary);margin:0;"><?= $lc['scheduled_at'] ? date('D, M d · h:i A', strtotime($lc['scheduled_at'])) : 'TBD' ?></p>
    </div>
    <?php if ($lc['status'] === 'live'): ?>
    <a href="<?= BASE_URL ?>live_class_room.php?class_id=<?= $lc['id'] ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-play"></i> Join Live</a>
    <?php else: ?>
    <span class="badge-pill badge-info">Scheduled</span>
    <?php endif; ?>
</div>
<?php endwhile; endif; ?>

<!-- Weekly Timetable -->
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:14px;margin-top:10px;">
    <?php foreach ($days as $day): ?>
    <div style="background:var(--background);border-radius:16px;box-shadow:var(--neu-sm);overflow:hidden;">
        <div style="background:<?= in_array($day,['Saturday','Sunday'])?'rgba(255,95,95,0.12)':'rgba(108,99,255,0.1)' ?>;padding:10px 14px;font-weight:700;font-size:0.85rem;color:<?= in_array($day,['Saturday','Sunday'])?'var(--primary)':'var(--secondary)' ?>;"><?= $day ?></div>
        <div style="padding:10px 14px;">
            <?php if (empty($by_day[$day])): ?>
            <p style="color:var(--text-secondary);font-size:0.8rem;margin:4px 0;">Free day</p>
            <?php else: ?>
            <?php foreach ($by_day[$day] as $s): ?>
            <div style="margin-bottom:10px;padding:10px;background:rgba(108,99,255,0.06);border-radius:10px;border-left:3px solid var(--secondary);">
                <strong style="font-size:0.82rem;"><?= htmlspecialchars($s['batch_name'] ?? $s['title']) ?></strong>
                <p style="font-size:0.76rem;color:var(--text-secondary);margin:2px 0;"><?= $s['subject_name'] ?? '' ?></p>
                <p style="font-size:0.76rem;color:var(--text-secondary);margin:2px 0;"><i class="fa-solid fa-clock"></i> <?= $s['start_time'] ?> – <?= $s['end_time'] ?></p>
                <p style="font-size:0.74rem;color:var(--text-secondary);margin:0;"><i class="fa-solid fa-map-marker-alt"></i> <?= htmlspecialchars($s['location'] ?? 'Online') ?></p>
                <p style="font-size:0.74rem;color:var(--text-secondary);margin:2px 0;"><i class="fa-solid fa-chalkboard-user"></i> <?= htmlspecialchars($s['teacher_name'] ?? 'TBD') ?></p>
            </div>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<?php if (array_sum(array_map('count', $by_day)) === 0): ?>
<div class="chart-card" style="text-align:center;margin-top:20px;">
    <i class="fa-solid fa-calendar-xmark" style="font-size:2.5rem;opacity:0.2;margin-bottom:12px;"></i>
    <p class="empty-msg">No schedule available yet. Your teachers will add class schedules soon.</p>
    <a href="?tab=browse" class="btn btn-primary btn-sm">Browse Batches</a>
</div>
<?php endif; ?>
<?php endif; ?>
<?php require_once '../includes/footer.php'; ?>
