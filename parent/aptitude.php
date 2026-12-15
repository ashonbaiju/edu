<?php
/** Parent — Aptitude Results */
require_once '../includes/header.php';
require_once '_parent_helper.php';
require_once '../includes/ml_predictor.php';

// Ensure live XGBoost ML performance prediction is up-to-date for this child
$mlChildPred = mlPredictStudent($conn, (int)$sid);
$predRow = $conn->query("SELECT prediction_json FROM users WHERE id=" . (int)$sid . " LIMIT 1")->fetch_assoc();
$existingMl = !empty($predRow['prediction_json']) ? json_decode($predRow['prediction_json'], true) : null;
$factorsStr = is_array($existingMl['factors'] ?? null) ? json_encode($existingMl['factors']) : (string)($existingMl['factors'] ?? '');
if (!$existingMl || strpos($factorsStr, 'attention_score_percent') === false) {
    generateAllStudentMlPredictions($conn, [(int)$sid], true);
    $predRow = $conn->query("SELECT prediction_json FROM users WHERE id=" . (int)$sid . " LIMIT 1")->fetch_assoc();
    $existingMl = !empty($predRow['prediction_json']) ? json_decode($predRow['prediction_json'], true) : null;
}

// Get aptitude test results from consolidated assessment_results
$apt_results = $conn->query("SELECT r.*, r.category_scores_json AS scores FROM assessment_results r JOIN assessments a ON r.assessment_id=a.id WHERE a.assessment_type='aptitude' AND r.student_id=$sid ORDER BY r.created_at DESC LIMIT 1");

// AI prediction insight rows from prediction_json
$predRows = [];
if (is_array($existingMl) && isset($existingMl['predicted_value'])) {
    $predRows[] = [
        'prediction_type'  => 'performance',
        'predicted_value'  => $existingMl['predicted_value'],
        'confidence_score' => $existingMl['confidence_score'] ?? 0,
        'generated_at'     => $existingMl['generated_at'] ?? date('Y-m-d H:i:s'),
    ];
}
?>
<div class="page-header"><div><h1>Aptitude Results</h1><p>View <?= htmlspecialchars($child_name) ?>'s aptitude test results & insights</p></div></div>

<?php if ($apt_results && $apt_results->num_rows > 0):
    $apt = $apt_results->fetch_assoc();
    $rawCat = json_decode($apt['scores'] ?? '{}', true) ?: [];
    if (!empty($rawCat['raw_scores'])) {
        $decodedRaw = is_string($rawCat['raw_scores']) ? json_decode($rawCat['raw_scores'], true) : $rawCat['raw_scores'];
        if (is_array($decodedRaw) && $decodedRaw) {
            $scores = $decodedRaw;
        } else {
            unset($rawCat['raw_scores']);
            $scores = $rawCat;
        }
    } else {
        unset($rawCat['raw_scores']);
        $scores = $rawCat;
    }
?>
<div class="chart-card" style="margin-bottom:20px;">
    <div class="chart-title">Latest Aptitude Test Result</div>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:14px;padding-top:10px;">
        <?php if ($scores): foreach ($scores as $cat => $score):
            $color = $score >= 70 ? 'var(--success)' : ($score >= 40 ? 'var(--warning)' : 'var(--danger)');
        ?>
        <div style="background:var(--background);border-radius:14px;padding:16px;box-shadow:var(--neu-sm);text-align:center;">
            <div style="font-size:1.5rem;font-weight:800;color:<?= $color ?>;margin-bottom:4px;"><?= $score ?>%</div>
            <div style="font-size:0.82rem;font-weight:600;"><?= htmlspecialchars(ucfirst($cat)) ?></div>
            <div class="progress-bar-wrap" style="margin-top:8px;"><div class="progress-bar" style="width:<?= $score ?>%;background:<?= $color ?>;"></div></div>
        </div>
        <?php endforeach; endif; ?>
    </div>
    <?php if (isset($apt['interest_prediction'])): ?>
    <div style="margin-top:16px;padding:14px;background:rgba(108,99,255,.06);border-radius:12px;">
        <p style="font-weight:700;font-size:0.9rem;"><i class="fa-solid fa-lightbulb" style="color:var(--warning);"></i> Interest Prediction</p>
        <p style="font-size:0.85rem;color:var(--text-secondary);margin-top:6px;"><?= htmlspecialchars($apt['interest_prediction']) ?></p>
    </div>
    <?php endif; ?>
</div>
<?php else: ?>
<div class="chart-card" style="text-align:center;padding:40px;">
    <i class="fa-solid fa-brain" style="font-size:3rem;color:var(--text-secondary);margin-bottom:12px;"></i>
    <h3 style="color:var(--text-secondary);">No Aptitude Test Results</h3>
    <p style="color:var(--text-secondary);font-size:0.85rem;">Your child hasn't taken an aptitude test yet. Encourage them to try the Aptitude Test in their student portal!</p>
</div>
<?php endif; ?>

<!-- Live XGBoost ML Performance Summary -->
<?php $mlFx = $mlChildPred['db_features']; ?>
<div class="chart-card" style="margin-top:20px;">
    <div class="chart-title" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
        <span><i class="fa-solid fa-robot" style="color:var(--primary);"></i> AI Academic Performance Prediction (<?= htmlspecialchars($mlChildPred['model_name']) ?>)</span>
        <div style="display:flex;gap:8px;align-items:center;">
            <span class="badge-pill <?= $mlChildPred['grade_badge'] ?>"><?= htmlspecialchars($mlChildPred['grade']) ?></span>
            <span class="badge-pill <?= $mlChildPred['risk_badge'] ?>"><?= htmlspecialchars($mlChildPred['risk']) ?></span>
            <strong><?= number_format((float)$mlChildPred['predicted_score'], 2) ?>%</strong>
        </div>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:12px;margin-top:10px;">
        <div style="background:var(--background);border-radius:12px;padding:12px;box-shadow:var(--neu-sm);">
            <small style="color:var(--text-secondary);">Assignment Mark</small>
            <div style="font-weight:700;font-size:1.1rem;"><?= $mlFx['assignment_mark_out_of_10'] ?> / 10</div>
        </div>
        <div style="background:var(--background);border-radius:12px;padding:12px;box-shadow:var(--neu-sm);">
            <small style="color:var(--text-secondary);">Exam Score</small>
            <div style="font-weight:700;font-size:1.1rem;"><?= $mlFx['exam_mark_percent'] ?>%</div>
        </div>
        <div style="background:var(--background);border-radius:12px;padding:12px;box-shadow:var(--neu-sm);">
            <small style="color:var(--text-secondary);">Live Class Attention</small>
            <div style="font-weight:700;font-size:1.1rem;"><?= $mlFx['attention_score_percent'] ?>%</div>
        </div>
        <div style="background:var(--background);border-radius:12px;padding:12px;box-shadow:var(--neu-sm);">
            <small style="color:var(--text-secondary);">Attendance Rate</small>
            <div style="font-weight:700;font-size:1.1rem;"><?= $mlFx['attendance_percent'] ?>%</div>
        </div>
    </div>
</div>

<!-- AI Predictions / Insights -->
<div class="table-card" style="margin-top:20px;">
    <div class="table-header"><h3>AI Predictions & Insights</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Type</th><th>Prediction</th><th>Confidence</th><th>Date</th></tr></thead>
            <tbody>
            <?php if (empty($predRows)): ?>
            <tr><td colspan="4" style="text-align:center;padding:30px;color:var(--text-secondary);">No AI predictions generated yet.</td></tr>
            <?php else: foreach ($predRows as $p): ?>
            <tr>
                <td><span class="badge-pill badge-info"><?= htmlspecialchars($p['prediction_type']) ?></span></td>
                <td style="max-width:300px;"><?= htmlspecialchars($p['predicted_value']) ?></td>
                <td><span class="badge-pill <?= $p['confidence_score'] >= 70 ? 'badge-success' : 'badge-warning' ?>"><?= $p['confidence_score'] ?>%</span></td>
                <td><?= date('M d, Y', strtotime($p['generated_at'])) ?></td>
            </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
