<?php
require_once '../includes/header.php';
requireRole('admin');
require_once '../includes/ml_predictor.php';

$msg = '';
$retrainOutput = '';
$simInputs = [
    'assignment' => 8.5,
    'exam'       => 82.0,
    'attention'  => 90.0,
    'attendance' => 92.0,
];
$simResult = null;

ensureAiPredictionsTable($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['generate'])) {
        $generated_count = generateAllStudentMlPredictions($conn, null, true);
        $msg = '<div class="alert alert-success"><i class="fa-solid fa-brain"></i> XGBoost ML predictions updated for all ' . $generated_count . ' students using attendance, exam scores, live class attention score, and assignment marks!</div>';
    } elseif (isset($_POST['retrain_python'])) {
        $scriptPath = realpath(__DIR__ . '/../ml/train_and_export.py');
        $canExec = function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', (string)ini_get('disable_functions'))), true);
        if (!$canExec || !$scriptPath || !is_file($scriptPath)) {
            $msg = '<div class="alert alert-warning"><i class="fa-solid fa-circle-info"></i> Local Python execution is unavailable on this server. Pure-PHP XGBoost inference continues to run from <code>ml/student_performance_model.json</code>.</div>';
        } else {
            $pyBin = trim((string)@shell_exec('where python 2>NUL || which python3 2>/dev/null'));
            if ($pyBin === '') {
                $msg = '<div class="alert alert-warning"><i class="fa-solid fa-circle-info"></i> Python interpreter not found on this host (typical on shared hosting). Run <code>python ml/train_and_export.py</code> locally to retrain and upload <code>ml/student_performance_model.json</code>.</div>';
            } else {
                $firstPy = trim(explode("\n", $pyBin)[0]);
                $cmd = escapeshellarg($firstPy) . ' ' . escapeshellarg($scriptPath) . ' 2>&1';
                $retrainOutput = trim((string)@shell_exec($cmd));
                if (strpos($retrainOutput, 'Exported JSON model') !== false) {
                    loadMlModel(true);
                    $updated = generateAllStudentMlPredictions($conn, null, true);
                    $msg = '<div class="alert alert-success"><i class="fa-solid fa-check-circle"></i> Python ML model retrained, evaluated (80/20 split), re-exported to JSON, and refreshed for ' . $updated . ' students!</div>';
                } else {
                    $msg = '<div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation"></i> Python training script finished with warnings/errors. See log below.</div>';
                }
            }
        }
    } elseif (isset($_POST['simulate_ml'])) {
        $simInputs = [
            'assignment' => max(0.0, min(10.0, (float)($_POST['sim_assignment'] ?? 8.5))),
            'exam'       => max(0.0, min(100.0, (float)($_POST['sim_exam'] ?? 82))),
            'attention'  => max(0.0, min(100.0, (float)($_POST['sim_attention'] ?? 90))),
            'attendance' => max(0.0, min(100.0, (float)($_POST['sim_attendance'] ?? 92))),
        ];
        $simResult = mlPredictRaw(
            $simInputs['assignment'],
            $simInputs['exam'],
            $simInputs['attention'],
            $simInputs['attendance']
        );
    }
}

// Auto-generate or upgrade stale predictions for students without attention_score_percent
$missing_res = $conn->query("
    SELECT id
    FROM users
    WHERE role = 'student' AND (prediction_json IS NULL OR prediction_json = '' OR prediction_json NOT LIKE '%attention_score_percent%')
");
if ($missing_res && $missing_res->num_rows > 0) {
    $missing_ids = [];
    while ($row = $missing_res->fetch_assoc()) {
        $missing_ids[] = (int)$row['id'];
    }
    generateAllStudentMlPredictions($conn, $missing_ids, true);
}

$mlSummary = getMlModelSummary();

$predList = [];
$predRes = $conn->query("SELECT id, name as student_name, roll_number, grade, prediction_json FROM users WHERE role = 'student' AND prediction_json IS NOT NULL AND prediction_json != ''");
if ($predRes) {
    while ($u = $predRes->fetch_assoc()) {
        $pj = json_decode((string)$u['prediction_json'], true);
        if (!is_array($pj)) continue;
        $predList[] = [
            'student_name'     => $u['student_name'],
            'roll_number'      => $u['roll_number'],
            'grade'            => $u['grade'],
            'predicted_value'  => $pj['predicted_value'] ?? 'Medium Risk',
            'confidence_score' => (float)($pj['confidence_score'] ?? 0),
            'factors'          => is_array($pj['factors'] ?? null) ? json_encode($pj['factors']) : ($pj['factors'] ?? '{}'),
            'generated_at'     => $pj['generated_at'] ?? date('Y-m-d H:i:s'),
        ];
    }
}
usort($predList, function($a, $b) { return $a['confidence_score'] <=> $b['confidence_score']; });
?>
<div class="page-header">
    <div><h1>AI Performance Predictions</h1><p>Trained XGBoost ML regression model (<?= number_format((int)$mlSummary['train_rows'] + (int)$mlSummary['test_rows']) ?> dataset rows)</p></div>
    <div class="page-actions" style="display:flex;gap:10px;flex-wrap:wrap;">
        <form method="POST" style="display:inline;">
            <button name="retrain_python" class="btn btn-outline" onclick="this.innerHTML='<i class=\'fa-solid fa-spinner fa-spin\'></i> Training Python ML...';"><i class="fa-solid fa-flask"></i> Train & Test Python Model</button>
        </form>
        <form method="POST" style="display:inline;">
            <button name="generate" class="btn btn-primary"><i class="fa-solid fa-brain"></i> Refresh Student Predictions</button>
        </form>
    </div>
</div>
<?= $msg ?>
<?php if ($retrainOutput !== ''): ?>
<div class="chart-card" style="margin-bottom:20px;">
    <div class="chart-title"><i class="fa-solid fa-terminal"></i> Python Training & Evaluation Log</div>
    <pre style="margin:0;padding:12px;border-radius:10px;background:var(--background);font-size:0.82rem;overflow-x:auto;white-space:pre-wrap;"><?= htmlspecialchars($retrainOutput) ?></pre>
</div>
<?php endif; ?>

<div class="chart-card" style="margin-bottom:20px;">
    <div class="chart-title" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
        <span><i class="fa-solid fa-microchip"></i> Active ML Model: <?= htmlspecialchars($mlSummary['model_name']) ?> (<?= (int)$mlSummary['num_trees'] ?> trees)</span>
        <span class="badge-pill badge-success"><?= $mlSummary['available'] ? 'Pure PHP Inference Active' : 'Fallback Mode' ?></span>
    </div>
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:14px;margin-bottom:18px;">
        <div style="background:var(--background);border-radius:14px;padding:14px;box-shadow:var(--neu-sm);">
            <small style="color:var(--text-secondary);">R² Accuracy</small>
            <div style="font-size:1.35rem;font-weight:700;color:var(--success);"><?= $mlSummary['r2_score'] !== null ? number_format((float)$mlSummary['r2_score'], 2) . '%' : 'N/A' ?></div>
        </div>
        <div style="background:var(--background);border-radius:14px;padding:14px;box-shadow:var(--neu-sm);">
            <small style="color:var(--text-secondary);">Mean Absolute Error (MAE)</small>
            <div style="font-size:1.35rem;font-weight:700;color:var(--primary);"><?= $mlSummary['mae'] !== null ? number_format((float)$mlSummary['mae'], 2) : 'N/A' ?></div>
        </div>
        <div style="background:var(--background);border-radius:14px;padding:14px;box-shadow:var(--neu-sm);">
            <small style="color:var(--text-secondary);">RMSE</small>
            <div style="font-size:1.35rem;font-weight:700;color:var(--secondary);"><?= $mlSummary['rmse'] !== null ? number_format((float)$mlSummary['rmse'], 2) : 'N/A' ?></div>
        </div>
        <div style="background:var(--background);border-radius:14px;padding:14px;box-shadow:var(--neu-sm);">
            <small style="color:var(--text-secondary);">Train / Test Split (80/20)</small>
            <div style="font-size:1.05rem;font-weight:700;margin-top:4px;"><?= number_format((int)$mlSummary['train_rows']) ?> / <?= number_format((int)$mlSummary['test_rows']) ?></div>
            <?php if (!empty($mlSummary['trained_at'])): ?>
            <small style="color:var(--text-secondary);display:block;margin-top:2px;">Trained: <?= htmlspecialchars($mlSummary['trained_at']) ?></small>
            <?php endif; ?>
        </div>
    </div>

    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(280px,1fr));gap:18px;align-items:start;">
        <div>
            <h4 style="margin:0 0 10px 0;font-size:0.95rem;">Trained Model Comparison</h4>
            <div class="table-responsive">
                <table>
                    <thead><tr><th>Model</th><th>R² Score</th><th>MAE</th><th>RMSE</th></tr></thead>
                    <tbody>
                        <?php foreach ($mlSummary['comparison'] as $cmp): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($cmp['Model']) ?></strong><?= $cmp['Model'] === $mlSummary['model_name'] ? ' <span class="badge-pill badge-success" style="font-size:0.7rem;">Active</span>' : '' ?></td>
                            <td><?= number_format((float)$cmp['R2 Score (%)'], 2) ?>%</td>
                            <td><?= number_format((float)$cmp['MAE'], 2) ?></td>
                            <td><?= number_format((float)$cmp['RMSE'], 2) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div style="background:var(--background);border-radius:14px;padding:16px;box-shadow:var(--neu-sm);">
            <h4 style="margin:0 0 10px 0;font-size:0.95rem;"><i class="fa-solid fa-sliders"></i> Interactive What-If ML Simulator</h4>
            <form method="POST" style="display:grid;grid-template-columns:repeat(2,1fr);gap:10px;">
                <div>
                    <label style="font-size:0.78rem;color:var(--text-secondary);">Assignment Mark (0–10)</label>
                    <input type="number" step="0.1" min="0" max="10" name="sim_assignment" class="form-control" value="<?= htmlspecialchars((string)$simInputs['assignment']) ?>" required>
                </div>
                <div>
                    <label style="font-size:0.78rem;color:var(--text-secondary);">Exam Score (0–100%)</label>
                    <input type="number" step="0.1" min="0" max="100" name="sim_exam" class="form-control" value="<?= htmlspecialchars((string)$simInputs['exam']) ?>" required>
                </div>
                <div>
                    <label style="font-size:0.78rem;color:var(--text-secondary);">Live Attention Score (0–100%)</label>
                    <input type="number" step="0.1" min="0" max="100" name="sim_attention" class="form-control" value="<?= htmlspecialchars((string)$simInputs['attention']) ?>" required>
                </div>
                <div>
                    <label style="font-size:0.78rem;color:var(--text-secondary);">Attendance (0–100%)</label>
                    <input type="number" step="0.1" min="0" max="100" name="sim_attendance" class="form-control" value="<?= htmlspecialchars((string)$simInputs['attendance']) ?>" required>
                </div>
                <div style="grid-column:span 2;">
                    <button type="submit" name="simulate_ml" class="btn btn-primary" style="width:100%;"><i class="fa-solid fa-bolt"></i> Predict Performance</button>
                </div>
            </form>
            <?php if ($simResult !== null): ?>
            <div style="margin-top:12px;padding:12px;border-radius:12px;background:rgba(108,99,255,0.08);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;">
                <div>
                    <small style="color:var(--text-secondary);display:block;">Predicted Performance</small>
                    <strong style="font-size:1.3rem;"><?= number_format($simResult['predicted_score'], 2) ?>%</strong>
                </div>
                <div style="display:flex;gap:6px;">
                    <span class="badge-pill <?= $simResult['grade_badge'] ?>"><?= htmlspecialchars($simResult['grade']) ?></span>
                    <span class="badge-pill <?= $simResult['risk_badge'] ?>"><?= htmlspecialchars($simResult['risk']) ?></span>
                </div>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="table-card">
    <div class="table-header"><h3>Student Predictions (<?= count($predList) ?>)</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Student</th><th>Roll No.</th><th>Class</th><th>Risk / Grade</th><th>Predicted Score</th><th>ML Input Features (DB)</th><th>Generated</th></tr></thead>
            <tbody>
                <?php if (empty($predList)): ?>
                <tr><td colspan="7" style="text-align:center;padding:40px;color:var(--text-secondary);">No predictions yet. Click "Refresh Student Predictions" to start.</td></tr>
                <?php else: ?>
                <?php foreach ($predList as $p):
                    $factors = json_decode((string)$p['factors'], true) ?: [];
                    $risk_class = $p['predicted_value'] === 'Low Risk' ? 'badge-success' : ($p['predicted_value'] === 'Medium Risk' ? 'badge-warning' : 'badge-danger');
                    $mlGrade = $factors['ml_grade'] ?? ($p['confidence_score'] >= 80 ? 'Excellent' : ($p['confidence_score'] >= 60 ? 'Good' : ($p['confidence_score'] >= 40 ? 'Average' : 'Needs Improvement')));
                    $assgn10 = $factors['assignment_mark_out_of_10'] ?? (isset($factors['avg_marks_pct']) ? round($factors['avg_marks_pct'] / 10, 1) : '?');
                    $examPct = $factors['exam_mark_percent'] ?? ($factors['avg_marks_pct'] ?? '?');
                    $attnPct = $factors['attention_score_percent'] ?? ($factors['teacher_Score_percent'] ?? '?');
                    $attPct = $factors['attendance_percent'] ?? ($factors['attendance_pct'] ?? '?');
                ?>
                <tr>
                    <td><strong><?= htmlspecialchars($p['student_name']) ?></strong></td>
                    <td><?= htmlspecialchars((string)$p['roll_number']) ?></td>
                    <td><?= htmlspecialchars((string)$p['grade']) ?></td>
                    <td>
                        <span class="badge-pill <?= $risk_class ?>"><?= htmlspecialchars($p['predicted_value']) ?></span>
                        <small style="display:block;margin-top:3px;color:var(--text-secondary);"><?= htmlspecialchars($mlGrade) ?></small>
                    </td>
                    <td>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <div class="progress-bar-wrap" style="flex:1;"><div class="progress-bar <?= $p['confidence_score'] >= 75 ? 'success' : 'primary' ?>" style="width:<?= min(100, (float)$p['confidence_score']) ?>%"></div></div>
                            <strong><?= number_format((float)$p['confidence_score'], 2) ?>%</strong>
                        </div>
                    </td>
                    <td style="font-size:0.8rem;color:var(--text-secondary);">
                        Assgn: <strong><?= $assgn10 ?>/10</strong> |
                        Exam: <strong><?= $examPct ?>%</strong> |
                        Attention: <strong><?= $attnPct ?>%</strong> |
                        Att: <strong><?= $attPct ?>%</strong>
                    </td>
                    <td><?= date('M d, Y', strtotime($p['generated_at'])) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>
