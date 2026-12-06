<?php
require_once '../includes/header.php';
requireRole('student');

$student = $conn->query("SELECT s.id FROM students s WHERE s.user_id=" . (int)$_SESSION['user_id'] . " LIMIT 1")->fetch_assoc();
$sid = (int)($student['id'] ?? 0);

// Ensure attention_score columns exist on live_attendance safely
try {
    $laCol = $conn->query("SHOW COLUMNS FROM `live_attendance` LIKE 'attention_score'");
    if ($laCol && $laCol->num_rows === 0) {
        $conn->query("ALTER TABLE `live_attendance` ADD COLUMN `attention_score` DECIMAL(5,2) NULL DEFAULT NULL, ADD COLUMN `attention_state` VARCHAR(50) NULL DEFAULT NULL, ADD COLUMN `drowsy_alerts` INT NOT NULL DEFAULT 0, ADD COLUMN `absent_alerts` INT NOT NULL DEFAULT 0, ADD COLUMN `attention_updated_at` TIMESTAMP NULL DEFAULT NULL");
    }
} catch (Throwable $e) {
}

// Ensure exam_attendance table exists safely
try {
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
} catch (Throwable $e) {
}

$activeBatchParam = (int)($_GET['batch_id'] ?? 0);

// Fetch all batches this student is enrolled in
$enrolledBatches = [];
$bRes = $conn->query("
    SELECT b.id, b.name, b.grade, b.schedule, b.status AS batch_status,
           sub.name AS subject_name, tu.name AS teacher_name
    FROM batch_students bs
    JOIN batches b ON bs.batch_id = b.id
    LEFT JOIN subjects sub ON b.subject_id = sub.id
    LEFT JOIN teachers t ON b.teacher_id = t.id
    LEFT JOIN users tu ON t.user_id = tu.id
    WHERE bs.student_id = $sid
    ORDER BY (b.status = 'active') DESC, b.name ASC
");
if ($bRes) {
    while ($b = $bRes->fetch_assoc()) {
        $enrolledBatches[(int)$b['id']] = $b;
    }
}

// Also include any batch_id where student already has attendance or live_attendance records (edge safety)
$extraBatchRes = $conn->query("
    SELECT DISTINCT b.id, b.name, b.grade, b.schedule, b.status AS batch_status,
           sub.name AS subject_name, tu.name AS teacher_name
    FROM batches b
    LEFT JOIN subjects sub ON b.subject_id = sub.id
    LEFT JOIN teachers t ON b.teacher_id = t.id
    LEFT JOIN users tu ON t.user_id = tu.id
    WHERE b.id IN (
        SELECT batch_id FROM attendance WHERE student_id = $sid AND batch_id IS NOT NULL
        UNION
        SELECT lc.batch_id FROM live_attendance la JOIN live_classes lc ON la.class_id = lc.id WHERE la.student_id = $sid AND lc.batch_id IS NOT NULL
    )
");
if ($extraBatchRes) {
    while ($b = $extraBatchRes->fetch_assoc()) {
        $bid = (int)$b['id'];
        if (!isset($enrolledBatches[$bid])) {
            $enrolledBatches[$bid] = $b;
        }
    }
}

// Preload daily attendance grouped by batch
$dailyByBatch = [];
$monthlyByBatch = [];
$attSummaryByBatch = [];
$attRes = $conn->query("SELECT * FROM attendance WHERE student_id = $sid ORDER BY date DESC, id DESC");
if ($attRes) {
    while ($ar = $attRes->fetch_assoc()) {
        $bid = !empty($ar['batch_id']) ? (int)$ar['batch_id'] : 0;
        $dailyByBatch[$bid][] = $ar;

        if (!isset($attSummaryByBatch[$bid])) {
            $attSummaryByBatch[$bid] = ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0];
        }
        $attSummaryByBatch[$bid]['total']++;
        if ($ar['status'] === 'present') $attSummaryByBatch[$bid]['present']++;
        elseif ($ar['status'] === 'late') $attSummaryByBatch[$bid]['late']++;
        else $attSummaryByBatch[$bid]['absent']++;

        $ym = substr((string)$ar['date'], 0, 7);
        if ($ym !== '') {
            if (!isset($monthlyByBatch[$bid][$ym])) {
                $monthlyByBatch[$bid][$ym] = ['total' => 0, 'present' => 0];
            }
            $monthlyByBatch[$bid][$ym]['total']++;
            if ($ar['status'] === 'present') $monthlyByBatch[$bid][$ym]['present']++;
        }
    }
}

// Preload live classes & student's live_attendance per batch
$liveByBatch = [];
$liveSummaryByBatch = [];
$batchIdsList = array_keys($enrolledBatches);
$batchInClause = !empty($batchIdsList) ? implode(',', array_map('intval', $batchIdsList)) : '0';

$lcRes = $conn->query("
    SELECT lc.id AS class_id, lc.title, lc.batch_id, lc.scheduled_at, lc.start_time, lc.end_time, lc.status AS class_status, lc.created_at,
           la.id AS att_id, la.join_time, la.leave_time, la.duration, la.percentage, la.attention_score, la.attention_state, la.drowsy_alerts, la.absent_alerts
    FROM live_classes lc
    LEFT JOIN live_attendance la ON la.class_id = lc.id AND la.student_id = $sid
    WHERE lc.batch_id IN ($batchInClause)
       OR la.id IS NOT NULL
    ORDER BY COALESCE(la.join_time, lc.start_time, lc.scheduled_at, lc.created_at) DESC, lc.id DESC
");
if ($lcRes) {
    while ($lc = $lcRes->fetch_assoc()) {
        $bid = !empty($lc['batch_id']) ? (int)$lc['batch_id'] : 0;
        $liveByBatch[$bid][] = $lc;

        if (!isset($liveSummaryByBatch[$bid])) {
            $liveSummaryByBatch[$bid] = ['held' => 0, 'joined' => 0, 'attn_sum' => 0.0, 'attn_cnt' => 0];
        }
        $isHeld = in_array($lc['class_status'], ['live', 'ended'], true) || !empty($lc['att_id']);
        if ($isHeld) {
            $liveSummaryByBatch[$bid]['held']++;
        }
        if (!empty($lc['att_id'])) {
            $liveSummaryByBatch[$bid]['joined']++;
            if ($lc['attention_score'] !== null) {
                $liveSummaryByBatch[$bid]['attn_sum'] += (float)$lc['attention_score'];
                $liveSummaryByBatch[$bid]['attn_cnt']++;
            }
        }
    }
}

// Preload exams per batch
$examsByBatch = [];
$examRes = $conn->query("
    SELECT DISTINCT e.id, e.title, e.exam_date, e.total_marks, e.batch_id, sub.name AS subject_name,
           ta.submitted_at, r.marks_obtained, r.grade_letter, exa.status AS manual_status, e.created_at
    FROM exams e
    LEFT JOIN subjects sub ON e.subject_id = sub.id
    LEFT JOIN test_attempts ta ON ta.exam_id = e.id AND ta.student_id = $sid
    LEFT JOIN results r ON r.exam_id = e.id AND r.student_id = $sid
    LEFT JOIN exam_attendance exa ON exa.exam_id = e.id AND exa.student_id = $sid
    WHERE e.batch_id IN ($batchInClause)
       OR e.batch_id IS NULL
       OR ta.id IS NOT NULL
       OR r.id IS NOT NULL
       OR exa.id IS NOT NULL
    ORDER BY COALESCE(e.exam_date, DATE(e.created_at)) DESC, e.id DESC
");
if ($examRes) {
    while ($ex = $examRes->fetch_assoc()) {
        $bid = !empty($ex['batch_id']) ? (int)$ex['batch_id'] : 0;
        $examsByBatch[$bid][] = $ex;
    }
}

// Overall stats across all batches
$overallTotal = 0; $overallPresent = 0;
$overallLiveHeld = 0; $overallLiveJoined = 0;
$overallAttnSum = 0.0; $overallAttnCnt = 0;

foreach ($attSummaryByBatch as $st) {
    $overallTotal += $st['total'];
    $overallPresent += $st['present'];
}
foreach ($liveSummaryByBatch as $lst) {
    $overallLiveHeld += $lst['held'];
    $overallLiveJoined += $lst['joined'];
    $overallAttnSum += $lst['attn_sum'];
    $overallAttnCnt += $lst['attn_cnt'];
}
$overallDailyPct = $overallTotal > 0 ? round(($overallPresent / $overallTotal) * 100) : 0;
$overallLivePct  = $overallLiveHeld > 0 ? round(($overallLiveJoined / $overallLiveHeld) * 100) : 0;
$overallAvgAttn  = $overallAttnCnt > 0 ? round($overallAttnSum / $overallAttnCnt, 1) : null;

$firstBatchId = !empty($batchIdsList) ? (int)$batchIdsList[0] : 0;
$defaultOpenBatchId = ($activeBatchParam > 0 && isset($enrolledBatches[$activeBatchParam])) ? $activeBatchParam : $firstBatchId;
?>
<div class="page-header">
    <div>
        <h1>My Attendance by Batch</h1>
        <p>View class attendance, live class participation, attention scores, and exams inside each batch</p>
    </div>
    <?php if (count($enrolledBatches) > 1): ?>
    <div class="page-actions" style="display:flex;gap:8px;flex-wrap:wrap;">
        <button type="button" class="btn btn-outline btn-sm" onclick="toggleAllBatches(true)"><i class="fa-solid fa-angles-down"></i> Expand All</button>
        <button type="button" class="btn btn-outline btn-sm" onclick="toggleAllBatches(false)"><i class="fa-solid fa-angles-up"></i> Collapse All</button>
    </div>
    <?php endif; ?>
</div>

<!-- Overall Summary -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(190px,1fr));margin-bottom:22px;">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-layer-group"></i></div></div>
        <div class="stat-value"><?= count($enrolledBatches) ?></div>
        <div class="stat-label">Joined Batches</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header">
            <div class="stat-icon <?= $overallDailyPct >= 75 ? 'green' : 'orange' ?>"><i class="fa-solid fa-calendar-check"></i></div>
            <span class="stat-change <?= $overallDailyPct >= 75 ? 'up' : 'down' ?>"><?= $overallDailyPct ?>%</span>
        </div>
        <div class="stat-value"><?= $overallPresent ?> / <?= $overallTotal ?></div>
        <div class="stat-label">Overall Daily Attendance</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header">
            <div class="stat-icon blue"><i class="fa-solid fa-video"></i></div>
            <?php if ($overallLiveHeld > 0): ?><span class="stat-change up"><?= $overallLivePct ?>%</span><?php endif; ?>
        </div>
        <div class="stat-value"><?= $overallLiveJoined ?> / <?= $overallLiveHeld ?></div>
        <div class="stat-label">Live Classes Joined</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-eye"></i></div></div>
        <div class="stat-value"><?= $overallAvgAttn !== null ? ($overallAvgAttn . '%') : '—' ?></div>
        <div class="stat-label">Avg Live Attention</div>
    </div>
</div>

<?php if (empty($enrolledBatches)): ?>
<div class="card" style="padding:36px;text-align:center;color:var(--text-secondary);">
    <i class="fa-solid fa-layer-group" style="font-size:2rem;margin-bottom:10px;opacity:0.5;"></i>
    <p style="margin:0;">You have not joined any batches yet. Once enrolled, each batch's attendance and live class records will appear here.</p>
</div>
<?php else: ?>

<!-- Batch Cards (click any batch to open its live class & attendance details inside) -->
<div style="display:flex;flex-direction:column;gap:18px;">
    <?php foreach ($enrolledBatches as $bid => $batch):
        $bAtt  = $attSummaryByBatch[$bid] ?? ['total' => 0, 'present' => 0, 'late' => 0, 'absent' => 0];
        $bLive = $liveSummaryByBatch[$bid] ?? ['held' => 0, 'joined' => 0, 'attn_sum' => 0.0, 'attn_cnt' => 0];
        $bDailyRows   = $dailyByBatch[$bid] ?? [];
        $bMonthlyRows = $monthlyByBatch[$bid] ?? [];
        $bLiveRows    = $liveByBatch[$bid] ?? [];
        $bExamRows    = $examsByBatch[$bid] ?? [];

        $dailyPct = $bAtt['total'] > 0 ? round(($bAtt['present'] / $bAtt['total']) * 100) : null;
        $livePct  = $bLive['held'] > 0 ? round(($bLive['joined'] / $bLive['held']) * 100) : null;
        $avgAttn  = $bLive['attn_cnt'] > 0 ? round($bLive['attn_sum'] / $bLive['attn_cnt'], 1) : null;
        $isOpen   = ($bid === $defaultOpenBatchId);
    ?>
    <div class="table-card batch-att-card" id="batch-card-<?= $bid ?>" style="overflow:hidden;border:1px solid var(--border-color,#e2e8f0);">
        <!-- Clickable Batch Summary Header -->
        <div onclick="toggleBatchCard(<?= $bid ?>)" role="button" tabindex="0"
             style="padding:18px 20px;cursor:pointer;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:14px;background:var(--surface,#ffffff);">
            <div style="min-width:220px;flex:1;">
                <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;">
                    <h3 style="margin:0;font-size:1.05rem;"><?= htmlspecialchars($batch['name']) ?></h3>
                    <?php if (!empty($batch['subject_name'])): ?>
                        <span class="badge-pill badge-info"><?= htmlspecialchars($batch['subject_name']) ?></span>
                    <?php endif; ?>
                    <?php if (($batch['batch_status'] ?? 'active') !== 'active'): ?>
                        <span class="badge-pill badge-warning">Inactive</span>
                    <?php endif; ?>
                </div>
                <div style="font-size:0.82rem;color:var(--text-secondary);margin-top:4px;">
                    <i class="fa-solid fa-chalkboard-user"></i> <?= htmlspecialchars($batch['teacher_name'] ?? 'Teacher') ?>
                    <?php if (!empty($batch['schedule'])): ?>
                        &nbsp;&middot;&nbsp;<i class="fa-regular fa-clock"></i> <?= htmlspecialchars($batch['schedule']) ?>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Batch Attendance Summary Pills -->
            <div style="display:flex;align-items:center;gap:16px;flex-wrap:wrap;">
                <div style="min-width:130px;">
                    <div style="font-size:0.75rem;color:var(--text-secondary);">Daily Attendance</div>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <strong><?= $bAtt['present'] ?>/<?= $bAtt['total'] ?></strong>
                        <?php if ($dailyPct !== null): ?>
                            <span class="badge-pill <?= $dailyPct >= 75 ? 'badge-success' : 'badge-danger' ?>"><?= $dailyPct ?>%</span>
                        <?php else: ?>
                            <span style="font-size:0.78rem;color:var(--text-secondary);">No logs</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="min-width:130px;">
                    <div style="font-size:0.75rem;color:var(--text-secondary);">Live Classes</div>
                    <div style="display:flex;align-items:center;gap:8px;">
                        <strong><?= $bLive['joined'] ?>/<?= $bLive['held'] ?></strong>
                        <?php if ($livePct !== null): ?>
                            <span class="badge-pill <?= $livePct >= 75 ? 'badge-success' : 'badge-warning' ?>"><?= $livePct ?>% joined</span>
                        <?php else: ?>
                            <span style="font-size:0.78rem;color:var(--text-secondary);">None yet</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="min-width:95px;">
                    <div style="font-size:0.75rem;color:var(--text-secondary);">Attention</div>
                    <strong><?= $avgAttn !== null ? ($avgAttn . '%') : '—' ?></strong>
                </div>

                <span class="btn btn-outline btn-sm" id="batch-toggle-btn-<?= $bid ?>">
                    <i class="fa-solid <?= $isOpen ? 'fa-chevron-up' : 'fa-chevron-down' ?>"></i>
                    <span><?= $isOpen ? 'Hide' : 'Details' ?></span>
                </span>
            </div>
        </div>

        <!-- Expandable Inside-Batch Details -->
        <div id="batch-body-<?= $bid ?>" class="batch-att-body" style="display:<?= $isOpen ? 'block' : 'none' ?>;border-top:1px solid var(--border-color,#e2e8f0);background:var(--bg-secondary,#f8fafc);padding:18px 20px;">
            <!-- Sub-tabs inside this batch -->
            <div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:16px;">
                <button type="button" class="btn btn-primary btn-sm batch-subtab-btn" data-batch="<?= $bid ?>" data-tab="all" onclick="switchBatchTab(<?= $bid ?>, 'all', this)">All Overview</button>
                <button type="button" class="btn btn-outline btn-sm batch-subtab-btn" data-batch="<?= $bid ?>" data-tab="live" onclick="switchBatchTab(<?= $bid ?>, 'live', this)">Live Class Attendance (<?= count($bLiveRows) ?>)</button>
                <button type="button" class="btn btn-outline btn-sm batch-subtab-btn" data-batch="<?= $bid ?>" data-tab="daily" onclick="switchBatchTab(<?= $bid ?>, 'daily', this)">Daily Attendance (<?= count($bDailyRows) ?>)</button>
                <button type="button" class="btn btn-outline btn-sm batch-subtab-btn" data-batch="<?= $bid ?>" data-tab="exams" onclick="switchBatchTab(<?= $bid ?>, 'exams', this)">Exams (<?= count($bExamRows) ?>)</button>
            </div>

            <!-- Section 1: Live Class Attendance & Attention -->
            <div class="batch-sec" data-batch="<?= $bid ?>" data-sec="live" style="background:var(--surface,#fff);border-radius:12px;border:1px solid var(--border-color,#e2e8f0);margin-bottom:16px;overflow:hidden;">
                <div style="padding:12px 16px;border-bottom:1px solid var(--border-color,#e2e8f0);display:flex;justify-content:space-between;align-items:center;">
                    <h4 style="margin:0;font-size:0.95rem;"><i class="fa-solid fa-video" style="color:var(--primary);"></i> Live Class Attendance &amp; Attention</h4>
                    <span style="font-size:0.8rem;color:var(--text-secondary);"><?= $bLive['joined'] ?> of <?= $bLive['held'] ?> joined</span>
                </div>
                <div class="table-responsive">
                    <table>
                        <thead><tr><th>Live Class</th><th>Schedule / Date</th><th>Status</th><th>Joined / Left</th><th>Duration</th><th>Attention Score</th></tr></thead>
                        <tbody>
                            <?php if (empty($bLiveRows)): ?>
                            <tr><td colspan="6" style="text-align:center;padding:22px;color:var(--text-secondary);">No live classes for this batch yet.</td></tr>
                            <?php else: foreach ($bLiveRows as $la):
                                $joined = !empty($la['att_id']);
                                $dur = (int)($la['duration'] ?? 0) > 0 ? round((int)$la['duration'] / 60) . ' min' : '—';
                                $attn = ($joined && $la['attention_score'] !== null) ? round((float)$la['attention_score'], 1) : null;
                                $classWhen = $la['start_time'] ?: ($la['scheduled_at'] ?: $la['created_at']);
                            ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($la['title']) ?></strong></td>
                                <td style="font-size:0.82rem;color:var(--text-secondary);"><?= $classWhen ? date('M d, Y h:i A', strtotime($classWhen)) : '—' ?></td>
                                <td>
                                    <?php if ($joined): ?>
                                        <span class="badge-pill badge-success">Present</span>
                                    <?php elseif ($la['class_status'] === 'scheduled'): ?>
                                        <span class="badge-pill badge-info">Scheduled</span>
                                    <?php else: ?>
                                        <span class="badge-pill badge-danger">Absent</span>
                                    <?php endif; ?>
                                </td>
                                <td style="font-size:0.82rem;">
                                    <?php if ($joined && !empty($la['join_time'])): ?>
                                        <?= date('M d, h:i A', strtotime($la['join_time'])) ?>
                                        <?php if (!empty($la['leave_time'])): ?> &rarr; <?= date('h:i A', strtotime($la['leave_time'])) ?><?php endif; ?>
                                    <?php else: ?>
                                        —
                                    <?php endif; ?>
                                </td>
                                <td><?= $joined ? $dur : '—' ?></td>
                                <td>
                                    <?php if (!$joined): ?>
                                        <span style="color:var(--text-secondary);">—</span>
                                    <?php elseif ($attn !== null): ?>
                                        <span class="badge-pill <?= $attn >= 75 ? 'badge-success' : ($attn >= 50 ? 'badge-warning' : 'badge-danger') ?>"><?= $attn ?>%</span>
                                        <small style="margin-left:4px;color:var(--text-secondary);"><?= htmlspecialchars($la['attention_state'] ?? '') ?></small>
                                    <?php else: ?>
                                        <span style="color:var(--text-secondary);">No Cam / Pending</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Section 2: Daily & Monthly Class Attendance -->
            <div class="batch-sec" data-batch="<?= $bid ?>" data-sec="daily" style="background:var(--surface,#fff);border-radius:12px;border:1px solid var(--border-color,#e2e8f0);margin-bottom:16px;overflow:hidden;">
                <div style="padding:12px 16px;border-bottom:1px solid var(--border-color,#e2e8f0);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                    <h4 style="margin:0;font-size:0.95rem;"><i class="fa-solid fa-calendar-check" style="color:var(--success,#16a34a);"></i> Daily Class Attendance</h4>
                    <?php if (!empty($bMonthlyRows)): ?>
                    <div style="display:flex;gap:8px;flex-wrap:wrap;">
                        <?php foreach (array_slice($bMonthlyRows, 0, 4, true) as $ym => $mStats):
                            $mPct = $mStats['total'] > 0 ? round(($mStats['present'] / $mStats['total']) * 100) : 0;
                        ?>
                        <span style="font-size:0.75rem;padding:3px 9px;border-radius:999px;background:var(--bg-secondary,#f1f5f9);border:1px solid var(--border-color,#e2e8f0);">
                            <strong><?= date('M Y', strtotime($ym . '-01')) ?>:</strong> <?= $mStats['present'] ?>/<?= $mStats['total'] ?> (<?= $mPct ?>%)
                        </span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="table-responsive">
                    <table>
                        <thead><tr><th>Date</th><th>Status</th><th>Remarks</th></tr></thead>
                        <tbody>
                            <?php if (empty($bDailyRows)): ?>
                            <tr><td colspan="3" style="text-align:center;padding:22px;color:var(--text-secondary);">No daily attendance records for this batch yet.</td></tr>
                            <?php else: foreach (array_slice($bDailyRows, 0, 30) as $ar): ?>
                            <tr>
                                <td><?= date('D, M d Y', strtotime($ar['date'])) ?></td>
                                <td><span class="badge-pill <?= $ar['status']==='present'?'badge-success':($ar['status']==='late'?'badge-warning':'badge-danger') ?>"><?= ucfirst($ar['status']) ?></span></td>
                                <td><?= htmlspecialchars($ar['remarks'] ?? '-') ?></td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- Section 3: Batch Exam Attendance -->
            <div class="batch-sec" data-batch="<?= $bid ?>" data-sec="exams" style="background:var(--surface,#fff);border-radius:12px;border:1px solid var(--border-color,#e2e8f0);overflow:hidden;">
                <div style="padding:12px 16px;border-bottom:1px solid var(--border-color,#e2e8f0);">
                    <h4 style="margin:0;font-size:0.95rem;"><i class="fa-solid fa-pen-to-square" style="color:var(--info,#0ea5e9);"></i> Exam Attendance</h4>
                </div>
                <div class="table-responsive">
                    <table>
                        <thead><tr><th>Exam</th><th>Date</th><th>Status</th><th>Score</th></tr></thead>
                        <tbody>
                            <?php if (empty($bExamRows)): ?>
                            <tr><td colspan="4" style="text-align:center;padding:22px;color:var(--text-secondary);">No exams scheduled for this batch yet.</td></tr>
                            <?php else: foreach ($bExamRows as $ea):
                                $attended = $ea['manual_status'] ? ($ea['manual_status'] === 'present') : ($ea['submitted_at'] !== null || $ea['marks_obtained'] !== null);
                            ?>
                            <tr>
                                <td><strong><?= htmlspecialchars($ea['title']) ?></strong></td>
                                <td><?= !empty($ea['exam_date']) ? date('M d, Y', strtotime($ea['exam_date'])) : '—' ?></td>
                                <td><span class="badge-pill <?= $attended ? 'badge-success' : 'badge-danger' ?>"><?= $attended ? 'Attended' : 'Not Attended' ?></span></td>
                                <td><?= $ea['marks_obtained'] !== null ? ($ea['marks_obtained'] . ' / ' . (int)$ea['total_marks']) : '—' ?></td>
                            </tr>
                            <?php endforeach; endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if (!empty($dailyByBatch[0]) || !empty($liveByBatch[0]) || !empty($examsByBatch[0])): ?>
<div class="table-card" style="margin-top:22px;">
    <div class="table-header"><h3>General / Open Records (No Specific Batch)</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Type</th><th>Title / Date</th><th>Status</th><th>Details</th></tr></thead>
            <tbody>
                <?php foreach (($liveByBatch[0] ?? []) as $la): ?>
                <tr>
                    <td><span class="badge-pill badge-info">Live Class</span></td>
                    <td><strong><?= htmlspecialchars($la['title']) ?></strong></td>
                    <td><span class="badge-pill badge-success">Present</span></td>
                    <td><?= !empty($la['attention_score']) ? ('Attention: ' . round((float)$la['attention_score'], 1) . '%') : 'Open Class' ?></td>
                </tr>
                <?php endforeach; ?>
                <?php foreach (($dailyByBatch[0] ?? []) as $ar): ?>
                <tr>
                    <td><span class="badge-pill badge-warning">Daily</span></td>
                    <td><?= date('M d, Y', strtotime($ar['date'])) ?></td>
                    <td><span class="badge-pill <?= $ar['status']==='present'?'badge-success':'badge-danger' ?>"><?= ucfirst($ar['status']) ?></span></td>
                    <td><?= htmlspecialchars($ar['remarks'] ?? '-') ?></td>
                </tr>
                <?php endforeach; ?>
                <?php foreach (($examsByBatch[0] ?? []) as $ea):
                    $attended = $ea['manual_status'] ? ($ea['manual_status'] === 'present') : ($ea['submitted_at'] !== null || $ea['marks_obtained'] !== null);
                ?>
                <tr>
                    <td><span class="badge-pill badge-purple">Exam</span></td>
                    <td><strong><?= htmlspecialchars($ea['title']) ?></strong></td>
                    <td><span class="badge-pill <?= $attended ? 'badge-success' : 'badge-danger' ?>"><?= $attended ? 'Attended' : 'Not Attended' ?></span></td>
                    <td><?= $ea['marks_obtained'] !== null ? ($ea['marks_obtained'] . ' / ' . (int)$ea['total_marks']) : '—' ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<script>
function setBatchOpen(bid, open) {
    var body = document.getElementById('batch-body-' + bid);
    var btn = document.getElementById('batch-toggle-btn-' + bid);
    if (!body || !btn) return;
    body.style.display = open ? 'block' : 'none';
    btn.innerHTML = open
        ? '<i class="fa-solid fa-chevron-up"></i> <span>Hide</span>'
        : '<i class="fa-solid fa-chevron-down"></i> <span>Details</span>';
}

function toggleBatchCard(bid) {
    var body = document.getElementById('batch-body-' + bid);
    if (!body) return;
    setBatchOpen(bid, body.style.display === 'none' || body.style.display === '');
}

function toggleAllBatches(open) {
    document.querySelectorAll('.batch-att-card').forEach(function (card) {
        var idStr = card.id.replace('batch-card-', '');
        setBatchOpen(parseInt(idStr, 10), open);
    });
}

function switchBatchTab(bid, tab, btnEl) {
    document.querySelectorAll('.batch-subtab-btn[data-batch="' + bid + '"]').forEach(function (b) {
        b.classList.remove('btn-primary');
        b.classList.add('btn-outline');
    });
    if (btnEl) {
        btnEl.classList.remove('btn-outline');
        btnEl.classList.add('btn-primary');
    }
    document.querySelectorAll('.batch-sec[data-batch="' + bid + '"]').forEach(function (sec) {
        if (tab === 'all' || sec.getAttribute('data-sec') === tab) {
            sec.style.display = 'block';
        } else {
            sec.style.display = 'none';
        }
    });
}
</script>
<?php require_once '../includes/footer.php'; ?>
