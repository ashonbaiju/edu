<?php
require_once '../includes/header.php';
requireRole('student');
require_once '../includes/ml_predictor.php';

$student = $conn->query("SELECT s.* FROM students s WHERE s.user_id={$_SESSION['user_id']}")->fetch_assoc();
$sid = (int)$student['id'];

$ml = mlPredictStudent($conn, $sid);
$fx = $ml['db_features'];
$score = (float)$ml['predicted_score'];
$grade = $ml['grade'];
$risk  = $ml['risk'];

$att_pct       = round($fx['attendance_percent'], 1);
$exam_pct      = round($fx['exam_mark_percent'], 1);
$attention_pct = round($fx['attention_score_percent'], 1);
$assign_10     = round($fx['assignment_mark_out_of_10'], 2);
$pending_assignments = (int)$fx['pending_assignments'];

if ($score >= 80) {
    $advice = 'Outstanding trajectory! Maintain your strong attendance, live class attention, assignments, and exam preparation.';
} elseif ($score >= 60) {
    $advice = 'Good progress! Staying focused in live classes and lifting exam scores can push you to Excellent (80%+).';
} elseif ($score >= 40) {
    $advice = 'Average standing — focus on raising attendance, completing assignments on time, and reviewing exam topics.';
} else {
    $advice = 'Needs immediate improvement. Connect with your teachers, attend live classes regularly, and clear pending work.';
}
?>
<div class="page-header">
    <div>
        <h1><i class="fa-solid fa-brain" style="color:var(--secondary);"></i> AI Performance Prediction</h1>
        <p>Powered by trained <?= htmlspecialchars($ml['model_name']) ?> ML model<?= $ml['r2_score'] !== null ? ' (R² ' . number_format($ml['r2_score'], 2) . '%)' : '' ?></p>
    </div>
</div>

<div class="hero-strip" style="background:linear-gradient(135deg, #6C63FF, #a09af5);">
    <div>
        <h2>Predicted Outcome: <?= htmlspecialchars($grade) ?> (<?= htmlspecialchars($risk) ?>)</h2>
        <p><?= htmlspecialchars($advice) ?></p>
    </div>
    <div style="text-align:center;">
        <div style="font-size:3rem;font-weight:800;color:white;"><?= number_format($score, 1) ?>%</div>
        <p style="opacity:0.85;font-size:0.85rem;">ML Predicted Performance</p>
    </div>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr));">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-calendar-check"></i></div></div>
        <div class="stat-value"><?= $att_pct ?>%</div>
        <div class="stat-label">Attendance Rate</div>
        <div class="stat-sub"><?= $fx['sources']['attendance'] === 'db' ? $fx['attendance_records'] . ' session record(s)' : 'Baseline (no logs yet)' ?></div>
        <div class="progress-bar-wrap" style="margin-top:10px;"><div class="progress-bar success" style="width:<?= min(100, $att_pct) ?>%"></div></div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-trophy"></i></div></div>
        <div class="stat-value"><?= $exam_pct ?>%</div>
        <div class="stat-label">Exam Score</div>
        <div class="stat-sub"><?= $fx['sources']['exam'] === 'db' ? $fx['exams_count'] . ' exam(s) averaged' : 'Estimated baseline' ?></div>
        <div class="progress-bar-wrap" style="margin-top:10px;"><div class="progress-bar secondary" style="width:<?= min(100, $exam_pct) ?>%"></div></div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-eye"></i></div></div>
        <div class="stat-value"><?= $attention_pct ?>%</div>
        <div class="stat-label">Live Class Attention</div>
        <div class="stat-sub"><?= $fx['sources']['attention'] === 'db' ? $fx['attention_sessions'] . ' monitored class(es)' : 'Baseline (join live class with cam)' ?></div>
        <div class="progress-bar-wrap" style="margin-top:10px;"><div class="progress-bar primary" style="width:<?= min(100, $attention_pct) ?>%"></div></div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon orange"><i class="fa-solid fa-pen-to-square"></i></div></div>
        <div class="stat-value"><?= $assign_10 ?> / 10</div>
        <div class="stat-label">Assignment Mark</div>
        <div class="stat-sub"><?= $pending_assignments ?> pending assignment(s)</div>
        <div class="progress-bar-wrap" style="margin-top:10px;"><div class="progress-bar warning" style="width:<?= min(100, $assign_10 * 10) ?>%"></div></div>
    </div>
</div>

<div class="chart-card">
    <div class="chart-title">Improvement Tips</div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(250px,1fr));gap:15px;">
        <?php $tips = [
            ['icon'=>'fa-calendar-check','color'=>'green','title'=>'Maintain 75%+ Attendance','desc'=>'Consistent attendance is the #1 factor for success.'],
            ['icon'=>'fa-book-open','color'=>'purple','title'=>'Complete All Assignments','desc'=>'Pending assignments pull down your prediction score significantly.'],
            ['icon'=>'fa-brain','color'=>'blue','title'=>'Practice Daily','desc'=>'Use the practice tests section for 30 minutes of daily revision.'],
            ['icon'=>'fa-question-circle','color'=>'orange','title'=>'Ask Doubts Early','desc'=>'Don\'t let small doubts pile up. Use the doubts tracker.'],
        ];
        foreach ($tips as $tip): ?>
        <div style="display:flex;gap:14px;padding:16px;background:var(--background);border-radius:16px;box-shadow:var(--neu-sm);">
            <div style="width:42px;height:42px;border-radius:12px;background:rgba(108,99,255,0.1);display:flex;align-items:center;justify-content:center;color:var(--secondary);font-size:1rem;flex-shrink:0;"><i class="fa-solid <?= $tip['icon'] ?>"></i></div>
            <div><strong style="font-size:0.88rem;"><?= $tip['title'] ?></strong><p style="font-size:0.78rem;color:var(--text-secondary);margin-top:4px;"><?= $tip['desc'] ?></p></div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>
