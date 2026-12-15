<?php
/** Parent — PTM Request */
require_once '../includes/header.php';
require_once '_parent_helper.php';

$pid = $_SESSION['user_id'];
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['request_ptm'])) {
    $teacher_id = (int)$_POST['teacher_id'];
    $date = trim((string)($_POST['requested_date'] ?? ''));
    $time = trim((string)($_POST['requested_time'] ?? ''));
    $timeVal = $time !== '' ? $time : null;
    $reason = trim((string)($_POST['reason'] ?? ''));
    if ($teacher_id && $date !== '') {
        $sched = $date . ' ' . ($timeVal ?: '10:00:00');
        $stmt = $conn->prepare("INSERT INTO sessions (session_type, parent_id, teacher_id, student_id, title, scheduled_at, status, meeting_status, reason) VALUES ('ptm', ?, ?, ?, 'Parent-Teacher Meeting', ?, 'pending', 'not_started', ?)");
        if ($stmt && $stmt->bind_param('iiiss', $pid, $teacher_id, $sid, $sched, $reason) && $stmt->execute()) {
            require_once __DIR__ . '/../includes/notification_helper.php';
            notifyPtmRequestCreated($conn, $teacher_id, (string)($_SESSION['name'] ?? 'Parent'), (int)$sid, $date);
            $msg = '<div class="alert alert-success"><i class="fa-solid fa-check-circle"></i> PTM request submitted! The teacher has been notified.</div>';
        } else {
            $msg = '<div class="alert alert-danger">Could not submit PTM request.</div>';
        }
        if ($stmt) $stmt->close();
    }
}

// Mark parent's PTM notifications as read when viewing PTM page
$conn->query("UPDATE communications SET is_read = 1 WHERE channel_type = 'notification' AND target_id = $pid AND sub_type = 'ptm' AND is_read = 0");

// Child's teachers
$teachers = $conn->query("
    SELECT DISTINCT u.id, u.name, sub.setting_value as subject_name
    FROM batch_enrollments bs
    JOIN batches b ON bs.batch_id=b.id
    JOIN users u ON b.teacher_id=u.id
    LEFT JOIN app_settings sub ON b.subject_id=sub.id AND sub.setting_group='subject'
    WHERE bs.student_id=$sid AND bs.status='approved'
");

// Existing requests
$requests = $conn->query("
    SELECT ptm.*, DATE(ptm.scheduled_at) as requested_date, TIME(ptm.scheduled_at) as requested_time,
           ptm.remarks as teacher_remarks, u.name as teacher_name
    FROM sessions ptm
    JOIN users u ON ptm.teacher_id=u.id
    WHERE ptm.session_type='ptm' AND ptm.parent_id=$pid AND ptm.student_id=$sid
    ORDER BY ptm.created_at DESC LIMIT 15
");
?>
<div class="page-header"><div><h1>Parent-Teacher Meeting</h1><p>Request a meeting with your child's teachers</p></div></div>

<?= $msg ?>

<div class="charts-grid">
    <!-- Request Form -->
    <div class="chart-card">
        <div class="chart-title">New PTM Request</div>
        <form method="POST">
            <input type="hidden" name="request_ptm" value="1">
            <div class="form-group">
                <label>Teacher *</label>
                <select name="teacher_id" class="form-control" required>
                    <option value="">Select teacher...</option>
                    <?php if ($teachers) { $teachers->data_seek(0); while ($t = $teachers->fetch_assoc()): ?>
                    <option value="<?= $t['id'] ?>"><?= htmlspecialchars($t['name']) ?> (<?= $t['subject_name'] ?? 'General' ?>)</option>
                    <?php endwhile; } ?>
                </select>
            </div>
            <div class="form-grid">
                <div class="form-group"><label>Preferred Date *</label><input type="date" name="requested_date" class="form-control" required></div>
                <div class="form-group"><label>Preferred Time</label><input type="time" name="requested_time" class="form-control"></div>
            </div>
            <div class="form-group"><label>Reason</label><textarea name="reason" class="form-control" rows="3" placeholder="Describe the reason for the meeting..."></textarea></div>
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-handshake"></i> Submit Request</button>
        </form>
    </div>

    <!-- Previous Requests -->
    <div class="chart-card">
        <div class="chart-title">My PTM Requests</div>
        <?php if ($requests->num_rows === 0): ?>
        <p class="empty-msg">No PTM requests yet.</p>
        <?php else: while ($r = $requests->fetch_assoc()): ?>
        <div style="padding:12px 0;border-bottom:1px solid var(--shadow-dark);">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;">
                <div>
                    <p style="font-weight:600;font-size:0.88rem;"><?= htmlspecialchars($r['teacher_name']) ?></p>
                    <small style="color:var(--text-secondary);"><?= date('M d, Y', strtotime($r['requested_date'])) ?> <?= $r['requested_time'] ? '@ ' . date('h:i A', strtotime($r['requested_time'])) : '' ?></small>
                </div>
                <span class="badge-pill <?= $r['status']==='approved'?'badge-success':($r['status']==='rejected'?'badge-danger':($r['status']==='completed'?'badge-gray':'badge-warning')) ?>">
                    <?= ucfirst($r['status']) ?>
                </span>
            </div>
            <?php if ($r['reason']): ?><p style="font-size:0.82rem;color:var(--text-secondary);margin-top:4px;"><?= htmlspecialchars($r['reason']) ?></p><?php endif; ?>
            <?php if ($r['teacher_remarks']): ?><p style="font-size:0.82rem;color:var(--secondary);margin-top:4px;"><i class="fa-solid fa-reply"></i> <?= htmlspecialchars($r['teacher_remarks']) ?></p><?php endif; ?>
            <?php if ($r['status'] === 'approved'):
                $isLiveCall = ($r['meeting_status'] ?? 'not_started') === 'live';
            ?>
            <div style="margin-top:10px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <a href="<?= BASE_URL ?>session_room.php?ptm_id=<?= (int)$r['id'] ?>" target="_blank" class="btn <?= $isLiveCall ? 'btn-primary' : 'btn-secondary' ?> btn-sm">
                    <i class="fa-solid fa-video"></i> <?= $isLiveCall ? 'Join LIVE Video Call Now' : 'Join PTM Video Call' ?>
                </a>
                <?php if ($isLiveCall): ?>
                <span class="badge-pill badge-danger" style="font-size:0.72rem;"><i class="fa-solid fa-circle"></i> Teacher is waiting in call</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php endwhile; endif; ?>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
