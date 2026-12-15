<?php
/** Parent — Attendance Tracking */
require_once '../includes/header.php';
require_once '_parent_helper.php';

$month = $_GET['month'] ?? date('Y-m');

// Regular attendance
$att = $conn->query("SELECT *, att_date as date FROM attendance WHERE context_type='batch_daily' AND user_id=$sid AND DATE_FORMAT(att_date,'%Y-%m')='$month' ORDER BY att_date DESC");
$present = $conn->query("SELECT COUNT(*) as c FROM attendance WHERE context_type='batch_daily' AND user_id=$sid AND status='present'")->fetch_assoc()['c'];
$absent  = $conn->query("SELECT COUNT(*) as c FROM attendance WHERE context_type='batch_daily' AND user_id=$sid AND status='absent'")->fetch_assoc()['c'];
$late    = $conn->query("SELECT COUNT(*) as c FROM attendance WHERE context_type='batch_daily' AND user_id=$sid AND status='late'")->fetch_assoc()['c'];
$total   = $present + $absent + $late;
$pct     = $total > 0 ? round(($present / $total) * 100) : 0;

// Live class attendance
$live_att = $conn->query("
    SELECT la.*, lc.title, lc.duration_minutes, lc.scheduled_at
    FROM attendance la
    JOIN sessions lc ON la.context_id=lc.id AND lc.session_type='live_class'
    WHERE la.context_type='live_class' AND la.user_id=$sid
    ORDER BY la.join_time DESC LIMIT 15
");

// Exam attendance
$exam_att = $conn->query("
    SELECT DISTINCT e.id, e.title, e.exam_date, e.total_marks, sub.setting_value AS subject_name,
           r.created_at AS submitted_at, r.marks_obtained, exa.status AS manual_status
    FROM assessments e
    LEFT JOIN app_settings sub ON e.subject_id = sub.id AND sub.setting_group = 'subject'
    LEFT JOIN assessment_results r ON r.assessment_id = e.id AND r.student_id = $sid
    LEFT JOIN attendance exa ON exa.context_type = 'exam' AND exa.context_id = e.id AND exa.user_id = $sid
    WHERE e.assessment_type != 'aptitude'
      AND (e.batch_id IS NULL
       OR e.batch_id IN (SELECT batch_id FROM batch_enrollments WHERE student_id = $sid AND status = 'approved')
       OR r.id IS NOT NULL
       OR exa.id IS NOT NULL)
    ORDER BY COALESCE(e.exam_date, DATE(e.created_at)) DESC, e.id DESC
    LIMIT 15
");
?>
<div class="page-header"><div><h1>Attendance</h1><p>Track <?= htmlspecialchars($child_name) ?>'s attendance records</p></div></div>

<!-- Summary Cards -->
<div class="stats-grid">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-check-circle"></i></div></div>
        <div class="stat-value"><?= $present ?></div><div class="stat-label">Present</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon red"><i class="fa-solid fa-times-circle"></i></div></div>
        <div class="stat-value"><?= $absent ?></div><div class="stat-label">Absent</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon orange"><i class="fa-solid fa-clock"></i></div></div>
        <div class="stat-value"><?= $late ?></div><div class="stat-label">Late</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-chart-pie"></i></div></div>
        <div class="stat-value"><?= $pct ?>%</div><div class="stat-label">Overall %</div>
        <div class="progress-bar-wrap" style="margin-top:8px;"><div class="progress-bar <?= $pct >= 75 ? 'success' : 'primary' ?>" style="width:<?= $pct ?>%"></div></div>
    </div>
</div>

<!-- Month Filter -->
<div style="margin:20px 0;display:flex;gap:10px;align-items:center;">
    <label style="font-size:0.85rem;font-weight:600;">Month:</label>
    <input type="month" value="<?= $month ?>" class="form-control" style="width:auto;" onchange="location.href='?child=<?= $sid ?>&month='+this.value">
</div>

<!-- Daily Attendance -->
<div class="table-card">
    <div class="table-header"><h3>Daily Attendance — <?= date('F Y', strtotime($month.'-01')) ?></h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Date</th><th>Status</th><th>Remarks</th></tr></thead>
            <tbody>
            <?php if ($att->num_rows === 0): ?>
            <tr><td colspan="3" style="text-align:center;padding:30px;color:var(--text-secondary);">No attendance records for this month.</td></tr>
            <?php else: while ($a = $att->fetch_assoc()): ?>
            <tr>
                <td><?= date('D, M d', strtotime($a['date'])) ?></td>
                <td><span class="badge-pill <?= $a['status']==='present'?'badge-success':($a['status']==='late'?'badge-warning':'badge-danger') ?>"><?= ucfirst($a['status']) ?></span></td>
                <td style="font-size:0.82rem;color:var(--text-secondary);"><?= htmlspecialchars($a['remarks'] ?? '-') ?></td>
            </tr>
            <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Live Class Attendance -->
<div class="table-card" style="margin-top:20px;">
    <div class="table-header"><h3>Live Class Attendance &amp; Attention</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Class</th><th>Date</th><th>Status</th><th>Joined / Left</th><th>Duration</th><th>Attention %</th></tr></thead>
            <tbody>
            <?php if (!$live_att || $live_att->num_rows === 0): ?>
            <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-secondary);">No live class attendance yet.</td></tr>
            <?php else: while ($la = $live_att->fetch_assoc()):
                $dur = $la['duration'] > 0 ? round($la['duration']/60) . ' min' : '-';
                $attn = isset($la['attention_score']) && $la['attention_score'] !== null ? round((float)$la['attention_score'], 1) : null;
                $attn_cls = $attn === null ? 'badge-info' : ($attn >= 75 ? 'badge-success' : ($attn >= 50 ? 'badge-warning' : 'badge-danger'));
            ?>
            <tr>
                <td><strong><?= htmlspecialchars($la['title']) ?></strong></td>
                <td><?= $la['scheduled_at'] ? date('M d', strtotime($la['scheduled_at'])) : '-' ?></td>
                <td><span class="badge-pill badge-success">Present</span></td>
                <td><?= $la['join_time'] ? date('h:i A', strtotime($la['join_time'])) : '-' ?> → <?= $la['leave_time'] ? date('h:i A', strtotime($la['leave_time'])) : 'Still in' ?></td>
                <td><?= $dur ?></td>
                <td><?= $attn !== null ? '<span class="badge-pill ' . $attn_cls . '">' . $attn . '%</span>' : '—' ?></td>
            </tr>
            <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Exam Attendance -->
<div class="table-card" style="margin-top:20px;">
    <div class="table-header"><h3>Exam Attendance</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Exam</th><th>Subject</th><th>Date</th><th>Status</th><th>Marks</th></tr></thead>
            <tbody>
            <?php if (!$exam_att || $exam_att->num_rows === 0): ?>
            <tr><td colspan="5" style="text-align:center;padding:30px;color:var(--text-secondary);">No exams assigned yet.</td></tr>
            <?php else: while ($ea = $exam_att->fetch_assoc()):
                $attended = $ea['manual_status'] ? ($ea['manual_status'] === 'present') : ($ea['submitted_at'] !== null || $ea['marks_obtained'] !== null);
            ?>
            <tr>
                <td><strong><?= htmlspecialchars($ea['title']) ?></strong></td>
                <td><?= htmlspecialchars($ea['subject_name'] ?? 'General') ?></td>
                <td><?= $ea['exam_date'] ? date('M d, Y', strtotime($ea['exam_date'])) : '—' ?></td>
                <td><span class="badge-pill <?= $attended ? 'badge-success' : 'badge-danger' ?>"><?= $attended ? 'Attended' : 'Absent' ?></span></td>
                <td><?= $ea['marks_obtained'] !== null ? ($ea['marks_obtained'] . ' / ' . (int)$ea['total_marks']) : '—' ?></td>
            </tr>
            <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
