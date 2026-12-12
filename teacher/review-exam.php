<?php
require_once '../includes/header.php';
requireRole('teacher');

ensureExamSchema($conn);

$teacher = $conn->query("SELECT t.id FROM teachers t WHERE t.user_id={$_SESSION['user_id']}")->fetch_assoc();
if (!$teacher) {
    echo '<div class="alert alert-danger">Your teacher profile could not be loaded.</div>';
    require_once '../includes/footer.php';
    exit;
}
$tid = (int)$teacher['id'];
$teacherUserId = (int)$_SESSION['user_id'];
$exam_id = (int)($_GET['exam_id'] ?? 0);

$exam = $conn->query("
    SELECT e.*, sub.name AS subject_name, b.name AS batch_name
    FROM exams e
    LEFT JOIN batches b ON e.batch_id = b.id
    LEFT JOIN subjects sub ON e.subject_id = sub.id
    WHERE e.id = $exam_id AND (b.teacher_id = $tid OR e.created_by = $teacherUserId)
    LIMIT 1
")->fetch_assoc();

if (!$exam) {
    echo '<div class="alert alert-danger">Exam not found or access denied.</div><a href="exams.php" class="btn btn-outline btn-sm">Back to Exams</a>';
    require_once '../includes/footer.php';
    exit;
}

// Fetch questions for this exam
$qRes = $conn->query("SELECT * FROM test_questions WHERE exam_id = $exam_id ORDER BY id ASC");
$questions = $qRes ? $qRes->fetch_all(MYSQLI_ASSOC) : [];
$textQuestionCount = 0;
$totalQuestionMarks = 0.0;
foreach ($questions as $q) {
    if (($q['type'] ?? 'mcq') === 'text') $textQuestionCount++;
    $totalQuestionMarks += (float)$q['marks'];
}

$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'grade_attempt') {
    $attemptId   = (int)($_POST['attempt_id'] ?? 0);
    $publishMode = ($_POST['publish_mode'] ?? 'publish') === 'draft' ? 'draft' : 'publish';
    $remarks     = trim((string)($_POST['remarks'] ?? ''));

    $attemptRow = $conn->query("SELECT * FROM test_attempts WHERE id = $attemptId AND exam_id = $exam_id LIMIT 1")->fetch_assoc();
    if (!$attemptRow) {
        $msg = '<div class="alert alert-danger">Attempt not found for this exam.</div>';
    } else {
        $studentAnswers = json_decode((string)($attemptRow['answers'] ?? ''), true) ?: [];
        $givenMarksPost = $_POST['q_marks'] ?? [];
        $qMarksMap      = [];
        $totalAwarded   = 0.0;
        $totalMax       = 0.0;
        $errors         = [];

        foreach ($questions as $idx => $q) {
            $qid   = (int)$q['id'];
            $qMax  = (float)$q['marks'];
            $qType = $q['type'] ?? 'mcq';
            $totalMax += $qMax;

            if ($qType === 'mcq') {
                $givenAns = $studentAnswers[$qid] ?? ($studentAnswers[(string)$qid] ?? '');
                $m = ($givenAns === $q['correct_answer']) ? $qMax : 0.0;
                $qMarksMap[$qid] = $m;
                $totalAwarded += $m;
            } else {
                $rawVal = trim((string)($givenMarksPost[$qid] ?? ''));
                if ($rawVal === '' || !is_numeric($rawVal)) {
                    $errors[] = 'Question #' . ($idx + 1) . ' requires a numeric mark.';
                    continue;
                }
                $m = (float)$rawVal;
                if ($m < 0 || $m > $qMax) {
                    $errors[] = 'Question #' . ($idx + 1) . " mark must be between 0 and $qMax.";
                    continue;
                }
                $qMarksMap[$qid] = round($m, 2);
                $totalAwarded += $qMarksMap[$qid];
            }
        }

        if (!empty($errors)) {
            $msg = '<div class="alert alert-danger">' . implode('<br>', array_map('htmlspecialchars', $errors)) . '</div>';
        } else {
            $totalAwarded = round($totalAwarded, 2);
            $denom        = $totalMax > 0 ? $totalMax : (float)($exam['total_marks'] ?? 100);
            $pct          = $denom > 0 ? round(($totalAwarded / $denom) * 100) : 0;
            $grade        = calculateExamGrade($pct);
            $qMarksJson   = json_encode($qMarksMap);
            $studentId    = (int)$attemptRow['student_id'];

            if ($publishMode === 'publish') {
                $stmt = $conn->prepare("UPDATE test_attempts SET score=?, total_questions=?, question_marks=?, teacher_remarks=?, is_evaluated=1, evaluated_at=NOW() WHERE id=? AND exam_id=?");
                $totalMaxInt = (int)round($totalMax);
                $stmt->bind_param('dissii', $totalAwarded, $totalMaxInt, $qMarksJson, $remarks, $attemptId, $exam_id);
                $okAttempt = $stmt->execute();
                $stmt->close();

                if ($okAttempt) {
                    $rCheck = $conn->query("SELECT id FROM results WHERE exam_id=$exam_id AND student_id=$studentId LIMIT 1")->fetch_assoc();
                    if ($rCheck) {
                        $rid = (int)$rCheck['id'];
                        $stmt2 = $conn->prepare("UPDATE results SET marks_obtained=?, grade_letter=?, remarks=?, is_published=1 WHERE id=?");
                        $stmt2->bind_param('dssi', $totalAwarded, $grade, $remarks, $rid);
                        $stmt2->execute();
                        $stmt2->close();
                    } else {
                        $stmt2 = $conn->prepare("INSERT INTO results (student_id, exam_id, marks_obtained, grade_letter, remarks, is_published) VALUES (?,?,?,?,?,1)");
                        $stmt2->bind_param('iidss', $studentId, $exam_id, $totalAwarded, $grade, $remarks);
                        $stmt2->execute();
                        $stmt2->close();
                    }

                    $notified = notifyExamResultPublished($conn, $exam_id, $studentId, $totalAwarded, $denom, $grade);
                    $msg = '<div class="alert alert-success"><i class="fa-solid fa-check-circle"></i> Result published! Total: <strong>'
                        . $totalAwarded . '/' . $denom . ' (' . $pct . '%)</strong> · Grade: <strong>' . htmlspecialchars($grade) . '</strong>'
                        . ($notified ? ' · Student notified.' : '') . '</div>';
                } else {
                    $msg = '<div class="alert alert-danger">Could not save evaluation: ' . htmlspecialchars($conn->error) . '</div>';
                }
            } else {
                $stmt = $conn->prepare("UPDATE test_attempts SET score=?, total_questions=?, question_marks=?, teacher_remarks=?, is_evaluated=0 WHERE id=? AND exam_id=?");
                $totalMaxInt = (int)round($totalMax);
                $stmt->bind_param('dissii', $totalAwarded, $totalMaxInt, $qMarksJson, $remarks, $attemptId, $exam_id);
                if ($stmt->execute()) {
                    $msg = '<div class="alert alert-info">Draft marks saved (Total: <strong>' . $totalAwarded . '/' . $denom . '</strong>, Preview Grade: <strong>' . htmlspecialchars($grade) . '</strong>). Click <strong>Save Marks &amp; Publish Result</strong> to publish and notify the student.</div>';
                } else {
                    $msg = '<div class="alert alert-danger">Could not save draft: ' . htmlspecialchars($conn->error) . '</div>';
                }
                $stmt->close();
            }
        }
    }
}

$attemptsRes = $conn->query("
    SELECT ta.*, s.roll_number, u.name AS student_name,
           r.marks_obtained AS res_marks, r.grade_letter AS res_grade, r.is_published AS res_published
    FROM test_attempts ta
    JOIN students s ON ta.student_id = s.id
    JOIN users u ON s.user_id = u.id
    LEFT JOIN results r ON r.exam_id = ta.exam_id AND r.student_id = ta.student_id
    WHERE ta.exam_id = $exam_id
    ORDER BY ta.is_evaluated ASC, ta.submitted_at DESC
");
$attempts = $attemptsRes ? $attemptsRes->fetch_all(MYSQLI_ASSOC) : [];

$selectedAttemptId = (int)($_GET['attempt_id'] ?? ($_POST['attempt_id'] ?? 0));
$selectedAttempt = null;
if (!empty($attempts)) {
    foreach ($attempts as $att) {
        if ((int)$att['id'] === $selectedAttemptId) {
            $selectedAttempt = $att;
            break;
        }
    }
    if (!$selectedAttempt) {
        $selectedAttempt = $attempts[0];
        $selectedAttemptId = (int)$selectedAttempt['id'];
    }
}
?>

<div class="page-header">
    <div>
        <a href="exams.php" class="btn btn-sm btn-outline mb-3"><i class="fa-solid fa-arrow-left"></i> Back to Exams</a>
        <h1 style="margin:6px 0 4px;">Review Student Answers: <?= htmlspecialchars($exam['title']) ?></h1>
        <p><?= htmlspecialchars($exam['subject_name'] ?? 'General') ?><?= !empty($exam['batch_name']) ? ' · ' . htmlspecialchars($exam['batch_name']) : '' ?> · <?= count($attempts) ?> Attempt<?= count($attempts) === 1 ? '' : 's' ?></p>
    </div>
</div>

<?= $msg ?>

<?php if ($textQuestionCount === 0): ?>
<div class="alert alert-info">
    <i class="fa-solid fa-circle-info"></i>
    <strong>Multiple-choice exam:</strong> All questions in this exam are MCQ and are graded automatically on submission. Manual answer review is not needed.
</div>
<?php endif; ?>

<?php if (empty($attempts)): ?>
<div class="form-card" style="text-align:center;padding:36px;">
    <p class="empty-msg">No student has submitted answers for this exam yet.</p>
    <a href="exams.php" class="btn btn-outline btn-sm">Back to Exams</a>
</div>
<?php else: ?>

<div class="table-card" style="margin-bottom:22px;">
    <div class="table-header"><h3>Student Submissions (<?= count($attempts) ?>)</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Student</th><th>Submitted</th><th>Score</th><th>Grade</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
                <?php foreach ($attempts as $att):
                    $attId = (int)$att['id'];
                    $denom = (float)($att['total_questions'] ?: $totalQuestionMarks ?: $exam['total_marks']);
                    $attPct = $denom > 0 ? round(((float)$att['score'] / $denom) * 100) : 0;
                    $isEval = !empty($att['is_evaluated']);
                    $hasDraft = !$isEval && !empty($att['question_marks']);
                    $displayGrade = $isEval && !empty($att['res_grade']) ? $att['res_grade'] : ($hasDraft ? calculateExamGrade($attPct) : '-');
                ?>
                <tr style="<?= $attId === $selectedAttemptId ? 'background:rgba(108,99,255,0.06);' : '' ?>">
                    <td><strong><?= htmlspecialchars($att['student_name']) ?></strong> <small style="color:var(--text-secondary);"><?= htmlspecialchars($att['roll_number'] ?? '') ?></small></td>
                    <td><?= date('M d, Y h:i A', strtotime($att['submitted_at'])) ?></td>
                    <td><?= $isEval || $hasDraft ? (rtrim(rtrim(number_format((float)$att['score'], 2, '.', ''), '0'), '.') . '/' . $denom) : ('0/' . $denom) ?></td>
                    <td><span class="badge-pill <?= $displayGrade === '-' ? 'badge-gray' : ($attPct >= 70 ? 'badge-success' : ($attPct >= 40 ? 'badge-warning' : 'badge-danger')) ?>"><?= htmlspecialchars($displayGrade) ?></span></td>
                    <td>
                        <?php if ($isEval): ?>
                            <span class="badge-pill badge-success">Published</span>
                        <?php elseif ($hasDraft): ?>
                            <span class="badge-pill badge-info">Draft Marked</span>
                        <?php else: ?>
                            <span class="badge-pill badge-warning">Pending Review</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <a href="?exam_id=<?= $exam_id ?>&attempt_id=<?= $attId ?>" class="btn btn-sm <?= $attId === $selectedAttemptId ? 'btn-primary' : 'btn-outline' ?>">
                            <i class="fa-solid fa-pen-to-square"></i> <?= $isEval ? 'Edit Marks' : 'Review & Grade' ?>
                        </a>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if ($selectedAttempt):
    $selAnswers = json_decode((string)($selectedAttempt['answers'] ?? ''), true) ?: [];
    $selQMarks  = json_decode((string)($selectedAttempt['question_marks'] ?? ''), true) ?: [];
    $selEval    = !empty($selectedAttempt['is_evaluated']);
    $selMcqSum  = 0.0;
?>
<div class="form-card">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:18px;padding-bottom:12px;border-bottom:1px solid var(--border-color,rgba(0,0,0,0.08));">
        <div>
            <h3 style="margin:0 0 4px;">Evaluating: <?= htmlspecialchars($selectedAttempt['student_name']) ?> (<?= htmlspecialchars($selectedAttempt['roll_number'] ?? '') ?>)</h3>
            <small style="color:var(--text-secondary);">Submitted <?= date('M d, Y · h:i A', strtotime($selectedAttempt['submitted_at'])) ?></small>
        </div>
        <span class="badge-pill <?= $selEval ? 'badge-success' : 'badge-warning' ?>"><?= $selEval ? 'Published' : 'Pending Review' ?></span>
    </div>

    <form method="POST" id="reviewGradeForm">
        <input type="hidden" name="action" value="grade_attempt">
        <input type="hidden" name="attempt_id" value="<?= (int)$selectedAttempt['id'] ?>">

        <?php $qn = 1; foreach ($questions as $q):
            $qid   = (int)$q['id'];
            $qType = $q['type'] ?? 'mcq';
            $qMax  = (float)$q['marks'];
            $ans   = $selAnswers[$qid] ?? ($selAnswers[(string)$qid] ?? '');
        ?>
        <div style="background:var(--background);border-radius:14px;padding:18px;margin-bottom:16px;box-shadow:var(--neu-sm);">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;margin-bottom:10px;">
                <p style="font-weight:600;margin:0;">Q<?= $qn++ ?>. <?= htmlspecialchars($q['question']) ?> <small style="color:var(--text-secondary);">(Max: <?= $qMax ?> marks)</small></p>
                <span class="badge-pill badge-info"><?= $qType === 'text' ? 'Written Answer' : 'MCQ (Auto)' ?></span>
            </div>

            <?php if ($qType === 'mcq'):
                $isCorrect = ($ans === $q['correct_answer']);
                $mcqMark   = $isCorrect ? $qMax : 0.0;
                $selMcqSum += $mcqMark;
                $optText = $ans !== '' ? ($q['option_' . $ans] ?? '') : '';
                $corText = $q['option_' . $q['correct_answer']] ?? '';
            ?>
                <div style="font-size:0.88rem;color:var(--text-secondary);margin-bottom:6px;">
                    <strong>Student Choice:</strong>
                    <?= $ans !== '' ? (strtoupper(htmlspecialchars($ans)) . '. ' . htmlspecialchars($optText)) : '<em>Not answered</em>' ?>
                    &nbsp;|&nbsp;
                    <strong>Correct:</strong> <?= strtoupper(htmlspecialchars($q['correct_answer'] ?? '')) ?>. <?= htmlspecialchars($corText) ?>
                </div>
                <span class="badge-pill <?= $isCorrect ? 'badge-success' : 'badge-danger' ?>">Auto Score: <?= $mcqMark ?> / <?= $qMax ?></span>
            <?php else:
                $savedVal = $selQMarks[$qid] ?? ($selQMarks[(string)$qid] ?? '');
            ?>
                <div style="background:rgba(148,163,184,0.08);border:1px solid var(--border-color,rgba(0,0,0,0.08));border-radius:10px;padding:12px 14px;margin-bottom:12px;font-size:0.92rem;line-height:1.55;">
                    <?php if (trim((string)$ans) !== ''): ?>
                        <?= nl2br(htmlspecialchars((string)$ans)) ?>
                    <?php else: ?>
                        <em style="color:var(--text-secondary);">[No answer submitted]</em>
                    <?php endif; ?>
                </div>
                <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                    <label style="font-weight:600;font-size:0.86rem;margin:0;">Marks Awarded:</label>
                    <input type="number"
                           name="q_marks[<?= $qid ?>]"
                           class="form-control review-mark-input"
                           style="width:120px;"
                           min="0"
                           max="<?= $qMax ?>"
                           step="0.5"
                           value="<?= htmlspecialchars((string)$savedVal) ?>"
                           placeholder="0 - <?= $qMax ?>"
                           required
                           oninput="updateLiveGradeSummary()">
                    <span style="font-size:0.86rem;color:var(--text-secondary);">/ <?= $qMax ?></span>
                </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <div class="form-group" style="margin-top:16px;">
            <label>Teacher Remarks / Feedback (optional)</label>
            <textarea name="remarks" class="form-control" rows="2" placeholder="Add overall feedback for the student..."><?= htmlspecialchars((string)($selectedAttempt['teacher_remarks'] ?? '')) ?></textarea>
        </div>

        <div style="background:rgba(108,99,255,0.08);border-radius:14px;padding:16px 18px;margin:16px 0;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
            <div>
                <div style="font-size:0.82rem;color:var(--text-secondary);">Calculated Total &amp; Auto Grade</div>
                <div style="font-size:1.25rem;font-weight:800;">
                    <span id="liveTotalScore">0</span> / <span id="liveMaxScore"><?= $totalQuestionMarks ?></span>
                    <span style="font-size:0.95rem;font-weight:600;color:var(--text-secondary);">(<span id="livePct">0</span>%)</span>
                </div>
            </div>
            <div style="display:flex;align-items:center;gap:10px;">
                <span style="font-size:0.86rem;color:var(--text-secondary);">Auto Grade:</span>
                <span id="liveGradeBadge" class="badge-pill badge-info" style="font-size:1rem;padding:6px 14px;">-</span>
            </div>
        </div>

        <div style="display:flex;gap:10px;flex-wrap:wrap;justify-content:flex-end;">
            <button type="submit" name="publish_mode" value="draft" class="btn btn-outline"><i class="fa-solid fa-floppy-disk"></i> Save Draft</button>
            <button type="submit" name="publish_mode" value="publish" class="btn btn-primary"><i class="fa-solid fa-paper-plane"></i> Save Marks &amp; Publish Result</button>
        </div>
    </form>
</div>

<script>
const _mcqBaseScore = <?= json_encode($selMcqSum) ?>;
const _maxTotalScore = <?= json_encode($totalQuestionMarks > 0 ? $totalQuestionMarks : (float)($exam['total_marks'] ?? 100)) ?>;

function calcGradeFromPct(pct) {
    if (pct >= 90) return 'A+';
    if (pct >= 80) return 'A';
    if (pct >= 70) return 'B+';
    if (pct >= 60) return 'B';
    if (pct >= 50) return 'C';
    if (pct >= 40) return 'D';
    return 'F';
}

function updateLiveGradeSummary() {
    let textSum = 0;
    document.querySelectorAll('.review-mark-input').forEach(inp => {
        const v = parseFloat(inp.value);
        if (!isNaN(v)) textSum += v;
    });
    const total = Math.round((_mcqBaseScore + textSum) * 100) / 100;
    const pct = _maxTotalScore > 0 ? Math.round((total / _maxTotalScore) * 100) : 0;
    const grade = calcGradeFromPct(pct);

    document.getElementById('liveTotalScore').textContent = total;
    document.getElementById('livePct').textContent = pct;
    const badge = document.getElementById('liveGradeBadge');
    badge.textContent = grade;
    badge.className = 'badge-pill ' + (pct >= 70 ? 'badge-success' : (pct >= 40 ? 'badge-warning' : 'badge-danger'));
}

document.addEventListener('DOMContentLoaded', updateLiveGradeSummary);
</script>
<?php endif; ?>

<?php endif; ?>
<?php require_once '../includes/footer.php'; ?>
