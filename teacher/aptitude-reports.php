<?php
require_once '../includes/header.php';
$role = $_SESSION['role'];
if ($role !== 'teacher' && $role !== 'admin') {
    header("Location: ../index.php");
    exit;
}

$tid = 0;
if ($role === 'teacher') {
    $t_row = $conn->query("SELECT id FROM teachers WHERE user_id={$_SESSION['user_id']}")->fetch_assoc();
    $tid = (int)($t_row['id'] ?? 0);
}

$tab = $_GET['tab'] ?? 'aptitude';
$search = isset($_GET['search']) ? $conn->real_escape_string($_GET['search']) : '';
$batch_filter = isset($_GET['batch_id']) ? (int)$_GET['batch_id'] : 0;

// Ensure ai_predictions and aptitude_results tables exist
$conn->query("
    CREATE TABLE IF NOT EXISTS `aptitude_results` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `student_id` INT NOT NULL,
        `total_score` INT NOT NULL DEFAULT 0,
        `interest_prediction` VARCHAR(255) DEFAULT NULL,
        `scores` TEXT DEFAULT NULL,
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");
$conn->query("
    CREATE TABLE IF NOT EXISTS `ai_predictions` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `student_id` INT NOT NULL,
        `prediction_type` VARCHAR(50) NOT NULL DEFAULT 'performance',
        `predicted_value` VARCHAR(100) NOT NULL,
        `confidence_score` DECIMAL(5,2) NOT NULL DEFAULT 0,
        `factors` TEXT NULL,
        `generated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY `idx_student_type` (`student_id`, `prediction_type`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Batches dropdown (teacher sees only their own active batches)
$batch_where = $role === 'teacher' ? "WHERE teacher_id=$tid AND status='active'" : "WHERE status='active'";
$batches = $conn->query("SELECT id, name FROM batches $batch_where ORDER BY name");

if ($tab === 'ai') {
    // Auto-generate missing AI predictions for students in teacher's batches
    $missing_sql = "
        SELECT DISTINCT s.id
        FROM students s
        JOIN batch_students bs ON s.id = bs.student_id
        JOIN batches b ON bs.batch_id = b.id
        LEFT JOIN ai_predictions ap ON ap.student_id = s.id AND ap.prediction_type = 'performance'
        WHERE ap.id IS NULL
    ";
    if ($role === 'teacher') $missing_sql .= " AND b.teacher_id = $tid";
    $missing_res = $conn->query($missing_sql);
    if ($missing_res && $missing_res->num_rows > 0) {
        while ($m = $missing_res->fetch_assoc()) {
            $sid = (int)$m['id'];
            $att_r = $conn->query("SELECT COUNT(*) as total, COALESCE(SUM(status='present'), 0) as present FROM attendance WHERE student_id=$sid")->fetch_assoc();
            $att_pct = $att_r['total'] > 0 ? round(($att_r['present'] / $att_r['total']) * 100) : 50;
            $avg_marks_r = $conn->query("SELECT AVG(r.marks_obtained / NULLIF(e.total_marks, 0)) * 100 as avg_pct FROM results r JOIN exams e ON r.exam_id=e.id WHERE r.student_id=$sid")->fetch_assoc();
            $avg_pct = round($avg_marks_r['avg_pct'] ?? 60);
            $pending_assign = (int)($conn->query("SELECT COUNT(*) as cnt FROM assignments a JOIN batch_students bs2 ON bs2.batch_id=a.batch_id WHERE bs2.student_id=$sid AND a.id NOT IN (SELECT assignment_id FROM submissions WHERE student_id=$sid)")->fetch_assoc()['cnt'] ?? 0);
            $score = min(100, max(0, round(($att_pct * 0.4) + ($avg_pct * 0.5) + (max(0, 10 - $pending_assign) * 1))));
            $risk = $score >= 75 ? 'Low Risk' : ($score >= 50 ? 'Medium Risk' : 'High Risk');
            $factors = json_encode(['attendance_pct' => $att_pct, 'avg_marks_pct' => $avg_pct, 'pending_assignments' => $pending_assign]);
            $stmt = $conn->prepare("INSERT INTO ai_predictions (student_id, prediction_type, predicted_value, confidence_score, factors) VALUES (?, 'performance', ?, ?, ?)");
            $stmt->bind_param('isds', $sid, $risk, $score, $factors);
            $stmt->execute();
        }
    }

    $ai_sql = "SELECT DISTINCT ap.*, u.name as student_name, s.roll_number, s.grade, b.name as batch_name
               FROM ai_predictions ap
               JOIN students s ON ap.student_id = s.id
               JOIN users u ON s.user_id = u.id
               JOIN batch_students bs ON s.id = bs.student_id
               JOIN batches b ON bs.batch_id = b.id
               WHERE ap.prediction_type = 'performance'";
    if ($role === 'teacher') $ai_sql .= " AND b.teacher_id = $tid";
    if ($search) $ai_sql .= " AND (u.name LIKE '%$search%' OR s.roll_number LIKE '%$search%')";
    if ($batch_filter) $ai_sql .= " AND b.id = $batch_filter";
    $ai_sql .= " ORDER BY ap.confidence_score ASC";
    $ai_results = $conn->query($ai_sql);
} else {
    // Query to get student aptitude results
    $sql = "SELECT r.*, u.name as student_name, s.roll_number, b.name as batch_name 
            FROM aptitude_results r 
            JOIN students s ON r.student_id = s.id 
            JOIN users u ON s.user_id = u.id 
            LEFT JOIN batch_students bs ON s.id = bs.student_id
            LEFT JOIN batches b ON bs.batch_id = b.id
            WHERE 1=1";

    if ($role === 'teacher') $sql .= " AND b.teacher_id = $tid";
    if ($search) $sql .= " AND (u.name LIKE '%$search%' OR s.roll_number LIKE '%$search%')";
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
        <h3>AI Performance Predictions (<?= $ai_results ? $ai_results->num_rows : 0 ?>)</h3>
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
                <?php if (!$ai_results || $ai_results->num_rows === 0): ?>
                <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-secondary);">No AI performance predictions found for your batch students.</td></tr>
                <?php else: ?>
                <?php while ($p = $ai_results->fetch_assoc()):
                    $factors = json_decode($p['factors'], true);
                    $risk_class = $p['predicted_value'] === 'Low Risk' ? 'badge-success' : ($p['predicted_value'] === 'Medium Risk' ? 'badge-warning' : 'badge-danger');
                ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars($p['student_name']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= htmlspecialchars($p['roll_number'] ?? '') ?></small>
                    </td>
                    <td><?= htmlspecialchars($p['batch_name'] ?? 'N/A') ?></td>
                    <td><span class="badge-pill <?= $risk_class ?>"><?= htmlspecialchars($p['predicted_value']) ?></span></td>
                    <td>
                        <div style="display:flex;align-items:center;gap:8px;">
                            <div class="progress-bar-wrap" style="width:80px;height:6px;"><div class="progress-bar <?= $p['confidence_score'] >= 75 ? 'success' : 'primary' ?>" style="width:<?= $p['confidence_score'] ?>%"></div></div>
                            <strong><?= $p['confidence_score'] ?>%</strong>
                        </div>
                    </td>
                    <td style="font-size:0.8rem;color:var(--text-secondary);">
                        Att: <?= $factors['attendance_pct'] ?? '?' ?>% |
                        Marks: <?= $factors['avg_marks_pct'] ?? '?' ?>% |
                        Pending: <?= $factors['pending_assignments'] ?? '?' ?>
                    </td>
                    <td><?= date('M d, Y', strtotime($p['generated_at'])) ?></td>
                </tr>
                <?php endwhile; ?>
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
