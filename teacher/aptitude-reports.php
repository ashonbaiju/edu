<?php
require_once '../includes/header.php';
$role = $_SESSION['role'];
if ($role !== 'teacher' && $role !== 'admin') {
    header("Location: ../index.php");
    exit;
}

$tid = 0;
if ($role === 'teacher') {
    $tid = (int)$_SESSION['user_id'];
}

$tab = $_GET['tab'] ?? 'aptitude';
$search = isset($_GET['search']) ? $conn->real_escape_string($_GET['search']) : '';
$batch_filter = isset($_GET['batch_id']) ? (int)$_GET['batch_id'] : 0;

// Batches dropdown (teacher sees only their own active batches)
$batch_where = $role === 'teacher' ? "WHERE teacher_id=$tid AND batch_type='online_batch' AND status='active'" : "WHERE batch_type='online_batch' AND status='active'";
$batches = $conn->query("SELECT id, name FROM batches $batch_where ORDER BY name");

$aiList = [];
if ($tab === 'ai') {
    require_once '../includes/ml_predictor.php';
    // Auto-generate or upgrade stale AI predictions for students in teacher's batches
    $missing_sql = "
        SELECT DISTINCT u.id
        FROM users u
        JOIN batch_enrollments bs ON u.id = bs.student_id AND bs.status = 'approved'
        JOIN batches b ON bs.batch_id = b.id
        WHERE u.role = 'student' AND (u.prediction_json IS NULL OR u.prediction_json = '' OR u.prediction_json NOT LIKE '%attention_score_percent%')
    ";
    if ($role === 'teacher') $missing_sql .= " AND b.teacher_id = $tid";
    $missing_res = $conn->query($missing_sql);
    if ($missing_res && $missing_res->num_rows > 0) {
        $missing_ids = [];
        while ($m = $missing_res->fetch_assoc()) {
            $missing_ids[] = (int)$m['id'];
        }
        generateAllStudentMlPredictions($conn, $missing_ids, true);
    }

    $ai_sql = "SELECT DISTINCT u.id, u.name as student_name, u.roll_number, u.grade, u.prediction_json, b.name as batch_name
               FROM users u
               JOIN batch_enrollments bs ON u.id = bs.student_id AND bs.status = 'approved'
               JOIN batches b ON bs.batch_id = b.id
               WHERE u.role = 'student' AND u.prediction_json IS NOT NULL AND u.prediction_json != ''";
    if ($role === 'teacher') $ai_sql .= " AND b.teacher_id = $tid";
    if ($search) $ai_sql .= " AND (u.name LIKE '%$search%' OR u.roll_number LIKE '%$search%')";
    if ($batch_filter) $ai_sql .= " AND b.id = $batch_filter";
    $ai_res = $conn->query($ai_sql);
    if ($ai_res) {
        while ($uRow = $ai_res->fetch_assoc()) {
            $pj = json_decode((string)$uRow['prediction_json'], true);
            if (!is_array($pj)) continue;
            $aiList[] = [
                'student_name'     => $uRow['student_name'],
                'roll_number'      => $uRow['roll_number'],
                'grade'            => $uRow['grade'],
                'batch_name'       => $uRow['batch_name'],
                'predicted_value'  => $pj['predicted_value'] ?? 'Medium Risk',
                'confidence_score' => (float)($pj['confidence_score'] ?? 0),
                'factors'          => is_array($pj['factors'] ?? null) ? json_encode($pj['factors']) : ($pj['factors'] ?? '{}'),
                'generated_at'     => $pj['generated_at'] ?? date('Y-m-d H:i:s'),
            ];
        }
        usort($aiList, function ($a, $b) { return $a['confidence_score'] <=> $b['confidence_score']; });
    }
} else {
    // Query to get student aptitude results
    $sql = "SELECT r.*, r.marks_obtained AS total_score, u.name as student_name, u.roll_number, b.name as batch_name 
            FROM assessment_results r 
            JOIN assessments a ON r.assessment_id = a.id AND a.assessment_type = 'aptitude'
            JOIN users u ON r.student_id = u.id 
            LEFT JOIN batch_enrollments bs ON u.id = bs.student_id AND bs.status = 'approved'
            LEFT JOIN batches b ON bs.batch_id = b.id
            WHERE 1=1";

    if ($role === 'teacher') $sql .= " AND b.teacher_id = $tid";
    if ($search) $sql .= " AND (u.name LIKE '%$search%' OR u.roll_number LIKE '%$search%')";
    if ($batch_filter) $sql .= " AND b.id = $batch_filter";

    $sql .= " ORDER BY r.created_at DESC";
    $results = $conn->query($sql);
}
?>

<div class="page-header">
    <div>
        <h1>Aptitude & AI Performance Reports</h1>
        <p>Review your batch students' aptitude strengths and AI performance predictions.</p>
    </div>
</div>

<div style="display:flex;gap:10px;margin-bottom:20px;">
    <a href="?tab=aptitude" class="btn <?= $tab === 'aptitude' ? 'btn-primary' : 'btn-outline' ?> btn-sm"><i class="fa-solid fa-compass"></i> Aptitude Reports</a>
    <a href="?tab=ai" class="btn <?= $tab === 'ai' ? 'btn-primary' : 'btn-outline' ?> btn-sm"><i class="fa-solid fa-brain"></i> AI Performance</a>
</div>

<div class="form-card" style="margin-bottom:25px;">
    <form method="GET" style="display:flex;gap:15px;align-items:flex-end;flex-wrap:wrap;">
        <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
        <div class="form-group" style="flex:1;min-width:200px;margin:0;">
            <label>Search Student</label>
            <input type="text" name="search" class="form-control" value="<?= htmlspecialchars($search) ?>" placeholder="Name or Roll Number...">
        </div>
        <div class="form-group" style="flex:1;min-width:200px;margin:0;">
            <label>Filter by Batch</label>
            <select name="batch_id" class="form-control">
                <option value="0">All Batches</option>
                <?php while($b = $batches->fetch_assoc()): ?>
                <option value="<?= $b['id'] ?>" <?= $batch_filter == $b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option>
                <?php endwhile; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-primary">Filter</button>
        <a href="aptitude-reports.php" class="btn btn-outline">Reset</a>
    </form>
</div>

<?php if ($tab === 'ai'): ?>
<div class="table-card">
    <div class="table-header">
        <h3>AI Performance Predictions (<?= count($aiList) ?>)</h3>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Batch</th>
                    <th>Prediction</th>
                    <th>Score</th>
                    <th>Factors</th>
                    <th>Generated</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($aiList)): ?>
                <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-secondary);">No AI performance predictions found for your batch students.</td></tr>
                <?php else: ?>
                <?php foreach ($aiList as $p):
                    $factors = json_decode((string)$p['factors'], true) ?: [];
                    $risk_class = $p['predicted_value'] === 'Low Risk' ? 'badge-success' : ($p['predicted_value'] === 'Medium Risk' ? 'badge-warning' : 'badge-danger');
                    $mlGrade = $factors['ml_grade'] ?? ($p['confidence_score'] >= 80 ? 'Excellent' : ($p['confidence_score'] >= 60 ? 'Good' : ($p['confidence_score'] >= 40 ? 'Average' : 'Needs Improvement')));
                    $assgn10 = $factors['assignment_mark_out_of_10'] ?? '?';
                    $examPct = $factors['exam_mark_percent'] ?? ($factors['avg_marks_pct'] ?? '?');
                    $attnPct = $factors['attention_score_percent'] ?? ($factors['teacher_Score_percent'] ?? '?');
                    $attPct = $factors['attendance_percent'] ?? ($factors['attendance_pct'] ?? '?');
                ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars($p['student_name']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= htmlspecialchars($p['roll_number'] ?? '') ?></small>
                    </td>
                    <td><?= htmlspecialchars($p['batch_name'] ?? 'N/A') ?></td>
                    <td>
                        <span class="badge-pill <?= $risk_class ?>"><?= htmlspecialchars($p['predicted_value']) ?></span>
                        <small style="display:block;margin-top:3px;color:var(--text-secondary);"><?= htmlspecialchars($mlGrade) ?></small>
                    </td>
                    <td>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <div class="progress-bar-wrap" style="width:80px;height:6px;"><div class="progress-bar <?= $p['confidence_score'] >= 75 ? 'success' : 'primary' ?>" style="width:<?= min(100, (float)$p['confidence_score']) ?>%"></div></div>
                            <strong><?= number_format((float)$p['confidence_score'], 2) ?>%</strong>
                        </div>
                    </td>
                    <td style="font-size:0.8rem;color:var(--text-secondary);">
                        Assgn: <?= $assgn10 ?>/10 |
                        Exam: <?= $examPct ?>% |
                        Attention: <?= $attnPct ?>% |
                        Att: <?= $attPct ?>%
                    </td>
                    <td><?= date('M d, Y', strtotime($p['generated_at'])) ?></td>
                </tr>
                <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php else: ?>
<div class="table-card">
    <div class="table-header">
        <h3>Student Performance Overview</h3>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Batch</th>
                    <th>Score</th>
                    <th>Primary Interest</th>
                    <th>Analysis</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($results->num_rows === 0): ?>
                <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-secondary);">No aptitude results found matching your criteria.</td></tr>
                <?php else: ?>
                <?php while ($r = $results->fetch_assoc()): 
                    $pct = round(($r['total_score']/30)*100);
                    $color = $pct >= 75 ? 'badge-success' : ($pct >= 50 ? 'badge-info' : 'badge-warning');
                ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars($r['student_name']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= $r['roll_number'] ?></small>
                    </td>
                    <td><?= htmlspecialchars($r['batch_name'] ?? 'N/A') ?></td>
                    <td>
                        <div style="font-weight:700;"><?= $r['total_score'] ?>/30</div>
                        <div class="progress-bar-wrap" style="width:80px;height:5px;"><div class="progress-bar" style="width:<?= $pct ?>%;background:var(--secondary);"></div></div>
                    </td>
                    <td><span class="badge-pill <?= $color ?>"><?= str_replace('_',' ',ucfirst($r['interest_area'])) ?></span></td>
                    <td style="max-width:300px;">
                        <p style="font-size:0.78rem;line-height:1.4;margin:0;color:var(--text-secondary);"><?= htmlspecialchars(substr($r['learning_path'], 0, 80)) ?>...</p>
                    </td>
                    <td>
                        <a href="../student/aptitude-results.php?id=<?= $r['id'] ?>" class="btn btn-sm btn-outline"><i class="fa-solid fa-eye"></i> View Detail</a>
                    </td>
                </tr>
                <?php endwhile; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<?php require_once '../includes/footer.php'; ?>
