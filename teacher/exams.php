<?php
require_once '../includes/header.php';
requireRole('teacher');

$tid = (int)$_SESSION['user_id'];
ensureExamSchema($conn);
$msg = '';
$tab = $_GET['tab'] ?? 'exams';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_exam') {
        $title    = $_POST['title'];
        $sub_id   = isset($_POST['subject_id']) && $_POST['subject_id'] !== '' ? (int) $_POST['subject_id'] : null;
        $batch_id = isset($_POST['batch_id']) && $_POST['batch_id'] !== '' ? (int) $_POST['batch_id'] : null;
        $date     = trim((string) ($_POST['exam_date'] ?? ''));
        $date     = $date === '' ? null : $date;
        $total    = (int)$_POST['total_marks'];
        $pass     = (int)$_POST['pass_marks'];
        $type     = $_POST['exam_type'];
        $uid      = $_SESSION['user_id'];
        $stmt = $conn->prepare("INSERT INTO assessments (title,subject_id,batch_id,exam_date,total_marks,pass_marks,assessment_type,is_published,questions_json,created_by) VALUES (?,?,?,?,?,?,?,0,'[]',?)");
        if ($stmt) {
            $stmt->bind_param('siisiisi', $title, $sub_id, $batch_id, $date, $total, $pass, $type, $uid);
            if ($stmt->execute()) {
                $newExamId = (int)$conn->insert_id;
                $stmt->close();
                require_once __DIR__ . '/../includes/notification_helper.php';
                $notified = notifyExamCreated($conn, $newExamId);
                $msg = '<div class="alert alert-success">Exam created!' . ($notified > 0 ? ' Notified ' . $notified . ' enrolled student' . ($notified === 1 ? '' : 's') . '.' : '') . ' Add all questions and publish when ready.</div>';
            } else {
                $msg = '<div class="alert alert-danger">Could not create exam: ' . htmlspecialchars($stmt->error) . '</div>';
                $stmt->close();
            }
        } else {
            $msg = '<div class="alert alert-danger">Error: ' . $conn->error . '</div>';
        }
    } elseif ($action === 'publish_exam') {
        $eid = (int)($_POST['exam_id'] ?? 0);
        $own = $conn->query("SELECT e.id, e.is_published, e.questions_json FROM assessments e LEFT JOIN batches b ON e.batch_id=b.id WHERE e.id=$eid AND e.assessment_type != 'aptitude' AND (b.teacher_id=$tid OR e.created_by={$_SESSION['user_id']}) LIMIT 1")->fetch_assoc();
        if ($own) {
            $qsArr = json_decode((string)($own['questions_json'] ?? '[]'), true);
            $qc = is_array($qsArr) ? count($qsArr) : 0;
            if ($qc <= 0) {
                $msg = '<div class="alert alert-warning">Add at least one question before publishing this exam.</div>';
            } else {
                $wasPub = ((int)($own['is_published'] ?? 0) === 1);
                $conn->query("UPDATE assessments SET is_published = 1 WHERE id = $eid");
                $notified = !$wasPub ? notifyExamReady($conn, $eid) : 0;
                $msg = '<div class="alert alert-success">Exam published and ready to attempt!' . ($notified > 0 ? ' Notified ' . $notified . ' enrolled student' . ($notified === 1 ? '' : 's') . '.' : '') . '</div>';
            }
        }
    } elseif ($action === 'add_result') {
        $eid   = (int)$_POST['exam_id'];
        $sid   = (int)$_POST['student_id'];
        $marks = floatval($_POST['marks_obtained']);
        // Auto-calculate grade
        $exam = $conn->query("SELECT total_marks FROM assessments WHERE id=$eid")->fetch_assoc();
        $denom = ($exam && $exam['total_marks'] > 0) ? (float)$exam['total_marks'] : 100.0;
        $pct   = $denom > 0 ? round(($marks / $denom) * 100) : 0;
        $grade = calculateExamGrade($pct);
        $check = $conn->query("SELECT id FROM assessment_results WHERE assessment_id=$eid AND student_id=$sid");
        if ($check->num_rows > 0) {
            $stmt = $conn->prepare("UPDATE assessment_results SET marks_obtained=?, total_marks=?, grade_letter=?, is_evaluated=1, is_published=1, evaluated_at=NOW() WHERE assessment_id=? AND student_id=?");
            $stmt->bind_param('ddsii', $marks, $denom, $grade, $eid, $sid);
            $stmt->execute();
            $stmt->close();
        } else {
            $stmt = $conn->prepare("INSERT INTO assessment_results (student_id, assessment_id, marks_obtained, total_marks, grade_letter, is_evaluated, is_published, evaluated_at) VALUES (?,?,?,?,?,1,1,NOW())");
            $stmt->bind_param('iidds', $sid, $eid, $marks, $denom, $grade);
            $stmt->execute();
            $stmt->close();
        }
        notifyExamResultPublished($conn, $eid, $sid, $marks, $denom, $grade);
        $msg = '<div class="alert alert-success">Result saved &amp; published! Grade: '.$grade.'</div>';
        $tab = 'results';
    }
}

$my_batches = $conn->query("SELECT b.*, sub.setting_value as subject_name FROM batches b LEFT JOIN app_settings sub ON b.subject_id=sub.id AND sub.setting_group='subject' WHERE b.teacher_id=$tid AND b.batch_type='online_batch' AND b.status='active'");
$subjects   = $conn->query("SELECT id, setting_key AS code, setting_value AS name FROM app_settings WHERE setting_group='subject' ORDER BY setting_value");
$my_exams   = $conn->query("
    SELECT e.*, e.assessment_type AS exam_type, sub.setting_value as subject_name, b.name as batch_name,
           (SELECT COUNT(*) FROM assessment_results ta WHERE ta.assessment_id=e.id) as attempt_count,
           (SELECT COUNT(*) FROM assessment_results ta WHERE ta.assessment_id=e.id AND ta.is_evaluated=0) as pending_review_count
    FROM assessments e
    LEFT JOIN app_settings sub ON e.subject_id=sub.id AND sub.setting_group='subject'
    LEFT JOIN batches b ON e.batch_id=b.id
    WHERE e.assessment_type != 'aptitude' AND (b.teacher_id=$tid OR e.created_by={$_SESSION['user_id']})
    ORDER BY e.id DESC
");
$my_results = $conn->query("
    SELECT r.*, u.name as student_name, u.roll_number, e.title as exam_title,
           COALESCE(NULLIF(r.total_marks, 0), e.total_marks) as total_marks
    FROM assessment_results r
    JOIN users u ON r.student_id=u.id
    JOIN assessments e ON r.assessment_id=e.id
    WHERE e.assessment_type != 'aptitude' AND e.created_by={$_SESSION['user_id']} AND COALESCE(r.is_published, 1) = 1
    ORDER BY r.id DESC LIMIT 100
");
$exams_for_result = $conn->query("SELECT e.id, e.title, e.total_marks FROM assessments e WHERE e.assessment_type != 'aptitude' AND e.created_by={$_SESSION['user_id']} ORDER BY e.exam_date DESC");

// Students in my batches
$my_students_q = $conn->query("SELECT DISTINCT u.id, u.name, u.roll_number FROM batch_enrollments bs JOIN batches b ON bs.batch_id=b.id JOIN users u ON bs.student_id=u.id WHERE b.teacher_id=$tid AND bs.status='approved' ORDER BY u.name");
?>
<div class="page-header">
    <div><h1>Exams & Results</h1><p>Create exams and record student results</p></div>
    <div class="page-actions">
        <button type="button" class="btn btn-primary" onclick="openModal('createExamModal')"><i class="fa-solid fa-plus"></i> Create Exam</button>
        <button type="button" class="btn btn-secondary" onclick="openModal('addResultModal')"><i class="fa-solid fa-pen"></i> Add Result</button>
    </div>
</div>
<?= $msg ?>

<div style="display:flex;gap:10px;margin-bottom:20px;">
    <a href="?tab=exams"   class="btn <?= $tab === 'exams'   ? 'btn-primary' : 'btn-outline' ?> btn-sm">My Exams</a>
    <a href="?tab=results" class="btn <?= $tab === 'results' ? 'btn-primary' : 'btn-outline' ?> btn-sm">Results</a>
</div>

<?php if ($tab === 'exams'): ?>
<div class="table-card">
    <div class="table-header"><h3>My Exams (<?= $my_exams ? $my_exams->num_rows : 0 ?>)</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Title</th><th>Subject</th><th>Batch</th><th>Date</th><th>Total</th><th>Type</th><th>Status</th><th>Actions</th></tr></thead>
            <tbody>
                <?php if (!$my_exams || $my_exams->num_rows === 0): ?>
                <tr><td colspan="8" style="text-align:center;padding:30px;color:var(--text-secondary);">No exams yet.</td></tr>
                <?php else: ?>
                <?php while ($e = $my_exams->fetch_assoc()):
                    $qsArr = json_decode((string)($e['questions_json'] ?? '[]'), true) ?: [];
                    $qc = count($qsArr);
                    $textQc = 0;
                    foreach ($qsArr as $qq) { if (($qq['type'] ?? 'mcq') === 'text') $textQc++; }
                    $attCnt = (int)($e['attempt_count'] ?? 0);
                    $pendCnt = (int)($e['pending_review_count'] ?? 0);
                    $isPub = ((int)($e['is_published'] ?? 0) === 1) && $qc > 0;
                ?>
                <tr>
                    <td><strong><?= htmlspecialchars($e['title']) ?></strong></td>
                    <td><?= htmlspecialchars($e['subject_name'] ?? '-') ?></td>
                    <td><?= htmlspecialchars($e['batch_name'] ?? '-') ?></td>
                    <td><?= $e['exam_date'] ? date('M d, Y', strtotime($e['exam_date'])) : '-' ?></td>
                    <td><?= $e['total_marks'] ?></td>
                    <td><span class="badge-pill badge-info"><?= str_replace('_',' ',ucfirst($e['exam_type'])) ?></span></td>
                    <td>
                        <?php if ($isPub): ?>
                            <span class="badge-pill badge-success">Ready (<?= $qc ?> Qs)</span>
                        <?php else: ?>
                            <span class="badge-pill badge-warning">Draft (<?= $qc ?> Qs)</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <a href="manage-questions.php?exam_id=<?= $e['id'] ?>" class="btn btn-sm btn-outline"><i class="fa-solid fa-list-check"></i> Questions</a>
                            <?php if (!$isPub && $qc > 0): ?>
                            <form method="POST" style="display:inline;" onsubmit="return confirm('Publish exam and notify enrolled students?');">
                                <input type="hidden" name="action" value="publish_exam">
                                <input type="hidden" name="exam_id" value="<?= $e['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-success" title="Publish & Notify Students"><i class="fa-solid fa-paper-plane"></i> Publish</button>
                            </form>
                            <?php endif; ?>
                            <?php if ($textQc > 0): ?>
                            <a href="review-exam.php?exam_id=<?= $e['id'] ?>" class="btn btn-sm <?= $pendCnt > 0 ? 'btn-primary' : 'btn-outline' ?>" title="Review Written Answers & Grade">
                                <i class="fa-solid fa-spell-check"></i>
                                <?= $pendCnt > 0 ? "Review ($pendCnt pending)" : "Review ($attCnt)" ?>
                            </a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endwhile; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php else: ?>
<div class="table-card">
    <div class="table-header"><h3>Results</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Student</th><th>Exam</th><th>Marks</th><th>Grade</th><th>%</th></tr></thead>
            <tbody>
                <?php if (!$my_results || $my_results->num_rows === 0): ?>
                <tr><td colspan="5" style="text-align:center;padding:30px;color:var(--text-secondary);">No results yet.</td></tr>
                <?php else: ?>
                <?php while ($r = $my_results->fetch_assoc()):
                    $pct = $r['total_marks'] > 0 ? round(($r['marks_obtained']/$r['total_marks'])*100) : 0; ?>
                <tr>
                    <td><strong><?= htmlspecialchars($r['student_name']) ?></strong> <small style="color:var(--text-secondary);"><?= $r['roll_number'] ?></small></td>
                    <td><?= htmlspecialchars($r['exam_title']) ?></td>
                    <td><?= $r['marks_obtained'] ?>/<?= $r['total_marks'] ?></td>
                    <td><span class="badge-pill <?= $pct>=70?'badge-success':($pct>=40?'badge-warning':'badge-danger') ?>"><?= $r['grade_letter'] ?? 'N/A' ?></span></td>
                    <td><?= $pct ?>%</td>
                </tr>
                <?php endwhile; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<?php endif; ?>

<!-- Create Exam Modal -->
<div class="modal-overlay" id="createExamModal">
    <div class="modal">
        <div class="modal-header"><h3>Create Exam</h3><button class="modal-close" onclick="closeModal('createExamModal')"><i class="fa-solid fa-times"></i></button></div>
        <form method="POST"><input type="hidden" name="action" value="create_exam">
            <div class="form-grid">
                <div class="form-group" style="grid-column:1/-1;"><label>Title *</label><input name="title" class="form-control" required placeholder="Exam title"></div>
                <div class="form-group"><label>Subject</label><select name="subject_id" class="form-control"><option value="">--</option><?php $subjects->data_seek(0); while ($s=$subjects->fetch_assoc()): ?><option value="<?=$s['id']?>"><?=htmlspecialchars($s['name'])?></option><?php endwhile; ?></select></div>
                <div class="form-group"><label>Batch</label><select name="batch_id" class="form-control"><option value="">--</option><?php $my_batches->data_seek(0); while ($b=$my_batches->fetch_assoc()): ?><option value="<?=$b['id']?>"><?=htmlspecialchars($b['name'])?></option><?php endwhile; ?></select></div>
                <div class="form-group"><label>Date</label><input name="exam_date" type="date" class="form-control"></div>
                <div class="form-group"><label>Type</label><select name="exam_type" class="form-control"><option value="unit_test">Unit Test</option><option value="mid_term">Mid Term</option><option value="final">Final</option><option value="practice">Practice</option></select></div>
                <div class="form-group"><label>Total Marks</label><input name="total_marks" type="number" class="form-control" value="100"></div>
                <div class="form-group"><label>Pass Marks</label><input name="pass_marks" type="number" class="form-control" value="40"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('createExamModal')">Cancel</button><button type="submit" class="btn btn-primary">Create</button></div>
        </form>
    </div>
</div>

<!-- Add Result Modal -->
<div class="modal-overlay" id="addResultModal">
    <div class="modal">
        <div class="modal-header"><h3>Record Result</h3><button class="modal-close" onclick="closeModal('addResultModal')"><i class="fa-solid fa-times"></i></button></div>
        <form method="POST"><input type="hidden" name="action" value="add_result">
            <div class="form-grid">
                <div class="form-group"><label>Exam *</label><select name="exam_id" class="form-control" required><option value="">--</option><?php $exams_for_result->data_seek(0); while ($ef=$exams_for_result->fetch_assoc()): ?><option value="<?=$ef['id']?>"><?=htmlspecialchars($ef['title'])?> (<?=$ef['total_marks']?> marks)</option><?php endwhile; ?></select></div>
                <div class="form-group"><label>Student *</label><select name="student_id" class="form-control" required><option value="">--</option><?php while ($ms=$my_students_q->fetch_assoc()): ?><option value="<?=$ms['id']?>"><?=htmlspecialchars($ms['name'])?> (<?=$ms['roll_number']?>)</option><?php endwhile; ?></select></div>
                <div class="form-group"><label>Marks *</label><input name="marks_obtained" type="number" step="0.5" class="form-control" required></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('addResultModal')">Cancel</button><button type="submit" class="btn btn-primary">Save</button></div>
        </form>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>
