<?php
require_once '../includes/header.php';
requireRole('student');
$uid     = $_SESSION['user_id'];
$student = $conn->query("SELECT s.id FROM students s WHERE s.user_id=$uid")->fetch_assoc();
$sid     = $student['id'];
$msg     = '';

if (!empty($studentFeeStatus['is_restricted'])) {
    renderStudentFeeLockedPageAndExit($studentFeeStatus, 'Exams');
}

// Ensure exam readiness & question type columns exist
ensureExamSchema($conn);

function isStudentEligibleForExam(mysqli $conn, int $sid, array $exam): bool {
    $eid = (int)($exam['id'] ?? 0);
    if ($eid <= 0) return false;
    $res = $conn->query("
        SELECT e.id FROM exams e
        WHERE e.id = $eid AND (
            e.batch_id IN (SELECT batch_id FROM batch_students WHERE student_id=$sid)
            OR (e.subject_id IS NOT NULL AND e.subject_id IN (
                SELECT DISTINCT b2.subject_id
                FROM batch_students bs2
                JOIN batches b2 ON bs2.batch_id=b2.id
                WHERE bs2.student_id=$sid AND b2.subject_id IS NOT NULL
            ))
            OR (e.batch_id IS NULL AND e.subject_id IS NULL)
        )
        LIMIT 1
    ");
    return $res && $res->num_rows > 0;
}

// Handle test submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'submit_test') {
    $exam_id = (int)$_POST['exam_id'];
    $examRow = $conn->query("SELECT * FROM exams WHERE id=$exam_id LIMIT 1")->fetch_assoc();
    if (!$examRow || empty($examRow['is_published'])) {
        $msg = '<div class="alert alert-warning">This exam is not ready to attempt yet. Please wait until your teacher uploads all questions.</div>';
    } elseif (!isStudentEligibleForExam($conn, (int)$sid, $examRow)) {
        $msg = '<div class="alert alert-danger">You are not enrolled in this exam\'s subject or batch.</div>';
    } else {
        $questions = $conn->query("SELECT id, type, correct_answer, marks FROM test_questions WHERE exam_id=$exam_id");
        if (!$questions || $questions->num_rows === 0) {
            $msg = '<div class="alert alert-warning">No questions available for this exam yet.</div>';
        } else {
            $score = 0.0; $total = 0;
            $answers = [];
            $mcqMarksMap = [];
            $hasText = false;
            while ($q = $questions->fetch_assoc()) {
                $given = $_POST['answer_'.$q['id']] ?? '';
                $answers[$q['id']] = $given;
                $qType = $q['type'] ?? 'mcq';
                if ($qType === 'text') {
                    $hasText = true;
                } elseif ($qType === 'mcq') {
                    $qAwarded = ($given === $q['correct_answer']) ? (float)$q['marks'] : 0.0;
                    $score += $qAwarded;
                    $mcqMarksMap[$q['id']] = $qAwarded;
                }
                $total += (int)$q['marks'];
            }
            $answers_json = json_encode($answers);
            $qMarksJson   = !empty($mcqMarksMap) ? json_encode($mcqMarksMap) : null;
            $isEvaluated  = $hasText ? 0 : 1;
            $evalAt       = $hasText ? null : date('Y-m-d H:i:s');

            // Check not already attempted
            $already = $conn->query("SELECT id FROM test_attempts WHERE exam_id=$exam_id AND student_id=$sid")->num_rows;
            if (!$already) {
                $stmt = $conn->prepare("INSERT INTO test_attempts (student_id, exam_id, answers, score, total_questions, is_evaluated, question_marks, evaluated_at) VALUES (?,?,?,?,?,?,?,?)");
                $stmt->bind_param('iisdiiss', $sid, $exam_id, $answers_json, $score, $total, $isEvaluated, $qMarksJson, $evalAt);
                $stmt->execute();
                $stmt->close();

                if (!$hasText) {
                    // MCQ-only exam: publish result immediately without manual review
                    $denom = $total > 0 ? $total : (int)$examRow['total_marks'];
                    $pct = $denom > 0 ? round(($score / $denom) * 100) : 0;
                    $grade = calculateExamGrade($pct);
                    $r_check = $conn->query("SELECT id FROM results WHERE exam_id=$exam_id AND student_id=$sid");
                    if ($r_check && $r_check->num_rows === 0) {
                        $stmt2 = $conn->prepare("INSERT INTO results (student_id, exam_id, marks_obtained, grade_letter, is_published) VALUES (?,?,?,?,1)");
                        $stmt2->bind_param('iids', $sid, $exam_id, $score, $grade);
                        $stmt2->execute();
                        $stmt2->close();
                    }
                    $msg = "<div class=\"alert alert-success\"><i class=\"fa-solid fa-check-circle\"></i> Test submitted! Your score: <strong>$score/$total</strong> (Grade: <strong>$grade</strong>).</div>";
                } else {
                    $msg = '<div class="alert alert-success"><i class="fa-solid fa-check-circle"></i> Test submitted! Your answers have been sent to your teacher for review. You will be notified once your result is published.</div>';
                }
            } else {
                $msg = '<div class="alert alert-warning">You have already attempted this test.</div>';
            }
        }
    }
}

// Get exams mapped to student's enrolled batches, enrolled subjects, or general exams
$view_exam = (int)($_GET['exam'] ?? 0);
$tests = $conn->query("
    SELECT e.*, sub.name as subject_name, b.name as batch_name,
           (SELECT COUNT(*) FROM test_questions WHERE exam_id=e.id) as q_count,
           (SELECT id FROM test_attempts WHERE exam_id=e.id AND student_id=$sid LIMIT 1) as attempted,
           (SELECT is_evaluated FROM test_attempts WHERE exam_id=e.id AND student_id=$sid LIMIT 1) as attempt_evaluated
    FROM exams e
    LEFT JOIN batches b ON e.batch_id=b.id
    LEFT JOIN subjects sub ON e.subject_id=sub.id
    WHERE (
        e.batch_id IN (SELECT batch_id FROM batch_students WHERE student_id=$sid)
        OR (e.subject_id IS NOT NULL AND e.subject_id IN (
            SELECT DISTINCT b2.subject_id
            FROM batch_students bs2
            JOIN batches b2 ON bs2.batch_id=b2.id
            WHERE bs2.student_id=$sid AND b2.subject_id IS NOT NULL
        ))
        OR (e.batch_id IS NULL AND e.subject_id IS NULL)
    )
    ORDER BY e.id DESC
");
?>
<div class="page-header"><div><h1>Exams</h1><p>Take online exams and track your performance</p></div></div>
<?php if (!empty($studentFeeStatus)) echo renderStudentFeeAccessBanner($studentFeeStatus, false); ?>
<?= $msg ?>

<?php if ($view_exam):
    $exam = $conn->query("SELECT * FROM exams WHERE id=$view_exam")->fetch_assoc();
    $eligible = $exam ? isStudentEligibleForExam($conn, (int)$sid, $exam) : false;
    $already = $conn->query("SELECT * FROM test_attempts WHERE exam_id=$view_exam AND student_id=$sid")->fetch_assoc();
    $questions = $conn->query("SELECT * FROM test_questions WHERE exam_id=$view_exam ORDER BY id");
    if ($exam && $eligible && !empty($exam['is_published']) && !$already && $questions && $questions->num_rows > 0):
?>
<div class="form-card">
    <h3 style="margin-bottom:4px;"><?= htmlspecialchars($exam['title']) ?></h3>
    <p style="color:var(--text-secondary);font-size:0.85rem;margin-bottom:20px;">Total marks: <?= $exam['total_marks'] ?> · Time: Self-paced</p>
    <form method="POST">
        <input type="hidden" name="action" value="submit_test">
        <input type="hidden" name="exam_id" value="<?= $view_exam ?>">
        <?php $qn = 1; while ($q = $questions->fetch_assoc()): ?>
        <div style="background:var(--background);border-radius:14px;padding:18px;margin-bottom:16px;box-shadow:var(--neu-sm);">
            <p style="font-weight:600;margin:0 0 14px;">Q<?= $qn++ ?>. <?= htmlspecialchars($q['question']) ?> <small style="color:var(--text-secondary);">(<?= $q['marks'] ?> mark)</small></p>
            <?php if ($q['type'] === 'text'): ?>
                <textarea name="answer_<?= $q['id'] ?>" class="form-control" rows="4" placeholder="Type your answer here..." style="width:100%;resize:vertical;"></textarea>
            <?php else: ?>
                <?php foreach (['a'=>$q['option_a'],'b'=>$q['option_b'],'c'=>$q['option_c'],'d'=>$q['option_d']] as $key => $opt): ?>
                <?php if ($opt): ?>
                <label style="display:flex;align-items:center;gap:10px;padding:8px 12px;border-radius:10px;cursor:pointer;margin-bottom:6px;background:var(--background);box-shadow:var(--neu-sm);font-size:0.88rem;">
                    <input type="radio" name="answer_<?= $q['id'] ?>" value="<?= $key ?>"> <strong style="text-transform:uppercase;color:var(--secondary);min-width:16px;"><?= $key ?>.</strong> <?= htmlspecialchars($opt) ?>
                </label>
                <?php endif; ?>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php endwhile; ?>
        <button type="submit" class="btn btn-primary" style="width:100%;padding:14px;font-size:1rem;"><i class="fa-solid fa-paper-plane"></i> Submit Test</button>
    </form>
</div>
<?php elseif ($already): ?>
<div class="form-card" style="text-align:center;">
    <?php if (!empty($already['is_evaluated'])): ?>
        <i class="fa-solid fa-check-circle" style="font-size:2.5rem;color:var(--success);margin-bottom:16px;"></i>
        <h3>Already Attempted</h3>
        <p style="color:var(--text-secondary);">You scored <strong><?= $already['score'] ?>/<?= $already['total_questions'] ?: ($exam['total_marks'] ?? 100) ?></strong> in this test.</p>
    <?php else: ?>
        <i class="fa-solid fa-hourglass-half" style="font-size:2.5rem;color:var(--info,#3b82f6);margin-bottom:16px;"></i>
        <h3>Submitted · Pending Teacher Review</h3>
        <p style="color:var(--text-secondary);">Your teacher is reviewing your answers. You will be notified when your result is published.</p>
    <?php endif; ?>
    <a href="tests.php" class="btn btn-outline btn-sm" style="margin-top:12px;">Back to Exams</a>
</div>
<?php elseif ($exam && $eligible && empty($exam['is_published'])): ?>
<div class="form-card" style="text-align:center;padding:32px;">
    <i class="fa-solid fa-hourglass-half" style="font-size:2.2rem;color:var(--warning,#f59e0b);margin-bottom:12px;"></i>
    <h3>Exam Not Ready Yet</h3>
    <p class="empty-msg" style="margin-bottom:14px;">Your teacher is still uploading all questions for this exam. You will get a notification when it is ready to attempt.</p>
    <a href="tests.php" class="btn btn-outline btn-sm">Back to Exams</a>
</div>
<?php else: ?>
<div class="form-card"><p class="empty-msg">Exam unavailable or no questions added yet.</p><a href="tests.php" class="btn btn-outline btn-sm">Back</a></div>
<?php endif; ?>

<?php else: ?>
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:16px;">
    <?php if (!$tests || $tests->num_rows === 0): ?>
    <div style="grid-column:1/-1;"><p class="empty-msg">No exams available yet for your enrolled batches.</p></div>
    <?php else: while ($t = $tests->fetch_assoc()):
        $isReady = !empty($t['is_published']) && (int)$t['q_count'] > 0;
        $isAttempted = !empty($t['attempted']);
        $isEvaluated = !empty($t['attempt_evaluated']);
    ?>
    <div style="background:var(--background);border-radius:18px;box-shadow:var(--neu-md);padding:22px;">
        <div style="width:44px;height:44px;border-radius:14px;background:<?= $isAttempted?'rgba(76,175,80,0.1)':'rgba(108,99,255,0.1)' ?>;display:flex;align-items:center;justify-content:center;color:<?= $isAttempted?'var(--success)':'var(--secondary)' ?>;margin-bottom:14px;">
            <i class="fa-solid <?= $isAttempted?'fa-check-circle':'fa-question' ?>"></i>
        </div>
        <h4 style="margin:0 0 6px;"><?= htmlspecialchars($t['title']) ?></h4>
        <p style="font-size:0.82rem;color:var(--text-secondary);margin:0 0 4px;"><?= htmlspecialchars($t['subject_name'] ?? 'General') ?><?= !empty($t['batch_name']) ? ' · ' . htmlspecialchars($t['batch_name']) : '' ?></p>
        <p style="font-size:0.82rem;color:var(--text-secondary);margin:0 0 12px;"><?= $isReady ? ($t['q_count'] . ' Questions · ') : '' ?><?= $t['total_marks'] ?> Marks<?= !empty($t['exam_date']) ? ' · ' . date('M d, Y', strtotime($t['exam_date'])) : '' ?></p>
        <?php if ($isAttempted): ?>
            <?php if ($isEvaluated): ?>
                <span class="badge-pill badge-success">Completed</span>
            <?php else: ?>
                <span class="badge-pill badge-info">Pending Review</span>
            <?php endif; ?>
        <?php elseif ($isReady): ?>
        <a href="?exam=<?= $t['id'] ?>" class="btn btn-primary btn-sm"><i class="fa-solid fa-play"></i> Start Exam</a>
        <?php else: ?>
        <span class="badge-pill badge-warning">Preparing Questions</span>
        <?php endif; ?>
    </div>
    <?php endwhile; endif; ?>
</div>
<?php endif; ?>
<?php require_once '../includes/footer.php'; ?>
