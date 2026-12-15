<?php
require_once '../includes/header.php';
requireRole('teacher');

ensureExamSchema($conn);

if (!isset($_GET['exam_id'])) {
    die("Exam ID required");
}

$exam_id = (int)$_GET['exam_id'];
$teacher_id = (int)$_SESSION['user_id'];

$tid = $teacher_id;

function fetchTeacherExam(mysqli $conn, int $examId, int $tid, int $teacherUserId): ?array {
    $res = $conn->query("SELECT e.*, e.assessment_type AS exam_type FROM assessments e LEFT JOIN batches b ON e.batch_id=b.id WHERE e.id=$examId AND e.assessment_type != 'aptitude' AND (b.teacher_id=$tid OR e.created_by=$teacherUserId) LIMIT 1");
    return $res ? $res->fetch_assoc() : null;
}

function getExamQuestionsArray(array $exam): array {
    $arr = json_decode((string)($exam['questions_json'] ?? '[]'), true);
    return is_array($arr) ? array_values($arr) : [];
}

function saveExamQuestionsArray(mysqli $conn, int $examId, array $questions): bool {
    $json = json_encode(array_values($questions), JSON_UNESCAPED_UNICODE);
    $stmt = $conn->prepare("UPDATE assessments SET questions_json=? WHERE id=?");
    if (!$stmt) return false;
    $stmt->bind_param('si', $json, $examId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

$exam = fetchTeacherExam($conn, $exam_id, $tid, $teacher_id);
if (!$exam) {
    die("Exam not found or you don't have permission.");
}

function normalizeExamQuestionPayload(array $raw): array {
    $type = strtolower(trim((string)($raw['type'] ?? 'mcq')));
    if ($type === '') {
        $hasOpts = trim((string)($raw['option_a'] ?? '')) !== '' || trim((string)($raw['option_b'] ?? '')) !== '';
        $type = $hasOpts ? 'mcq' : 'text';
    }
    if (!in_array($type, ['mcq', 'text'], true)) {
        return ['ok' => false, 'error' => "Invalid question type '$type'. Use 'mcq' or 'text'."];
    }

    $question = trim((string)($raw['question'] ?? ''));
    if ($question === '') {
        return ['ok' => false, 'error' => 'Question text cannot be empty.'];
    }

    $marks = (int)($raw['marks'] ?? 1);
    if ($marks < 1) $marks = 1;

    if ($type === 'mcq') {
        $optA = trim((string)($raw['option_a'] ?? ''));
        $optB = trim((string)($raw['option_b'] ?? ''));
        $optC = trim((string)($raw['option_c'] ?? ''));
        $optD = trim((string)($raw['option_d'] ?? ''));
        if ($optA === '' || $optB === '') {
            return ['ok' => false, 'error' => 'MCQ questions require at least Option A and Option B.'];
        }

        $ansRaw = strtolower(trim((string)($raw['correct_answer'] ?? 'a')));
        $ansMap = ['1' => 'a', '2' => 'b', '3' => 'c', '4' => 'd', 'option a' => 'a', 'option b' => 'b', 'option c' => 'c', 'option d' => 'd'];
        $correct = $ansMap[$ansRaw] ?? $ansRaw;
        if (!in_array($correct, ['a', 'b', 'c', 'd'], true)) {
            return ['ok' => false, 'error' => "Correct answer must be a, b, c, or d (got '$ansRaw')."];
        }

        return [
            'ok' => true,
            'data' => [
                'type' => 'mcq',
                'question' => $question,
                'option_a' => $optA,
                'option_b' => $optB,
                'option_c' => $optC !== '' ? $optC : null,
                'option_d' => $optD !== '' ? $optD : null,
                'correct_answer' => $correct,
                'marks' => $marks,
            ],
        ];
    }

    return [
        'ok' => true,
        'data' => [
            'type' => 'text',
            'question' => $question,
            'option_a' => null,
            'option_b' => null,
            'option_c' => null,
            'option_d' => null,
            'correct_answer' => null,
            'marks' => $marks,
        ],
    ];
}

function insertExamQuestionRow(mysqli $conn, int $examId, array $d): bool {
    $row = $conn->query("SELECT questions_json FROM assessments WHERE id=$examId LIMIT 1")->fetch_assoc();
    $qs = $row ? getExamQuestionsArray($row) : [];
    $maxId = 0;
    foreach ($qs as $q) { $maxId = max($maxId, (int)($q['id'] ?? 0)); }
    $qs[] = array_merge(['id' => $maxId + 1], $d);
    return saveExamQuestionsArray($conn, $examId, $qs);
}

function publishExamAndNotify(mysqli $conn, int $examId, bool $wasPublished): array {
    $row = $conn->query("SELECT questions_json FROM assessments WHERE id=$examId LIMIT 1")->fetch_assoc();
    $qCount = $row ? count(getExamQuestionsArray($row)) : 0;
    if ($qCount <= 0) {
        return ['ok' => false, 'error' => 'Please add at least one question before publishing the exam.'];
    }

    if (!$conn->query("UPDATE assessments SET is_published = 1 WHERE id = $examId")) {
        return ['ok' => false, 'error' => 'Could not publish exam: ' . $conn->error];
    }

    $notified = 0;
    if (!$wasPublished) {
        $notified = notifyExamReady($conn, $examId);
    }
    return ['ok' => true, 'notified' => $notified, 'was_published' => $wasPublished];
}

function bulkInsertExamQuestions(mysqli $conn, int $examId, array $rowsToInsert, bool $publishNow, bool $wasPublished): string {
    $row = $conn->query("SELECT questions_json FROM assessments WHERE id=$examId LIMIT 1")->fetch_assoc();
    $qs = $row ? getExamQuestionsArray($row) : [];
    $maxId = 0;
    foreach ($qs as $q) { $maxId = max($maxId, (int)($q['id'] ?? 0)); }
    foreach ($rowsToInsert as $qd) {
        $qs[] = array_merge(['id' => ++$maxId], $qd);
    }
    if (!saveExamQuestionsArray($conn, $examId, $qs)) {
        return '<div class="alert alert-danger">Bulk upload failed: ' . htmlspecialchars($conn->error ?: 'Save failed') . '</div>';
    }
    $extra = '';
    if ($publishNow) {
        $pubRes = publishExamAndNotify($conn, $examId, $wasPublished);
        if ($pubRes['ok']) {
            $extra = !$wasPublished
                ? ' Exam published and ' . $pubRes['notified'] . ' student(s) notified!'
                : ' Exam is published.';
        }
    }
    return '<div class="alert alert-success">Uploaded ' . count($rowsToInsert) . ' question(s) at once!' . htmlspecialchars($extra) . '</div>';
}

$msg = '';
$reopenAddModal = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $wasPublished = ((int)($exam['is_published'] ?? 0) === 1);

    if ($action === 'add_question') {
        $norm = normalizeExamQuestionPayload([
            'type' => $_POST['type'] ?? 'mcq',
            'question' => $_POST['question'] ?? '',
            'option_a' => $_POST['option_a'] ?? '',
            'option_b' => $_POST['option_b'] ?? '',
            'option_c' => $_POST['option_c'] ?? '',
            'option_d' => $_POST['option_d'] ?? '',
            'correct_answer' => $_POST['correct_answer_mcq'] ?? 'a',
            'marks' => $_POST['marks'] ?? 1,
        ]);
        if (!$norm['ok']) {
            $msg = '<div class="alert alert-danger">' . htmlspecialchars($norm['error']) . '</div>';
        } elseif (insertExamQuestionRow($conn, $exam_id, $norm['data'])) {
            $msg = '<div class="alert alert-success">Question added successfully!</div>';
            if (!empty($_POST['add_another'])) {
                $reopenAddModal = true;
            }
        } else {
            $msg = '<div class="alert alert-danger">Error adding question: ' . htmlspecialchars($conn->error) . '</div>';
        }
    } elseif ($action === 'bulk_upload_csv') {
        $publishNow = !empty($_POST['publish_after_upload']);
        if (empty($_FILES['csv_file']['tmp_name']) || !is_uploaded_file($_FILES['csv_file']['tmp_name'])) {
            $msg = '<div class="alert alert-danger">Please select a valid CSV file to upload.</div>';
        } else {
            $handle = fopen($_FILES['csv_file']['tmp_name'], 'r');
            if (!$handle) {
                $msg = '<div class="alert alert-danger">Could not read the uploaded CSV file.</div>';
            } else {
                $rowsToInsert = [];
                $errors = [];
                $lineNum = 0;
                while (($row = fgetcsv($handle)) !== false) {
                    $lineNum++;
                    if ($lineNum === 1 && isset($row[0])) {
                        $row[0] = preg_replace('/^\xEF\xBB\xBF/', '', $row[0]);
                    }
                    $joined = trim(implode('', $row));
                    if ($joined === '') continue;

                    // Skip header row if present
                    $firstCol = strtolower(trim((string)($row[0] ?? '')));
                    $secondCol = strtolower(trim((string)($row[1] ?? '')));
                    if ($lineNum === 1 && ($firstCol === 'type' || $firstCol === 'question' || $secondCol === 'question')) {
                        continue;
                    }

                    $norm = normalizeExamQuestionPayload([
                        'type' => $row[0] ?? 'mcq',
                        'question' => $row[1] ?? '',
                        'option_a' => $row[2] ?? '',
                        'option_b' => $row[3] ?? '',
                        'option_c' => $row[4] ?? '',
                        'option_d' => $row[5] ?? '',
                        'correct_answer' => $row[6] ?? 'a',
                        'marks' => $row[7] ?? 1,
                    ]);
                    if (!$norm['ok']) {
                        $errors[] = "Row $lineNum: " . $norm['error'];
                    } else {
                        $rowsToInsert[] = $norm['data'];
                    }
                }
                fclose($handle);

                if (!empty($errors)) {
                    $msg = '<div class="alert alert-danger"><strong>CSV upload failed:</strong><br>' . implode('<br>', array_map('htmlspecialchars', array_slice($errors, 0, 8))) . '</div>';
                } elseif (empty($rowsToInsert)) {
                    $msg = '<div class="alert alert-warning">No valid question rows found in the CSV file.</div>';
                } else {
                    $msg = bulkInsertExamQuestions($conn, $exam_id, $rowsToInsert, $publishNow, $wasPublished);
                }
            }
        }
    } elseif ($action === 'bulk_add_rows') {
        $publishNow = !empty($_POST['publish_after_upload']);
        $questionsArr = $_POST['q_question'] ?? [];
        $typesArr     = $_POST['q_type'] ?? [];
        $optAArr      = $_POST['q_option_a'] ?? [];
        $optBArr      = $_POST['q_option_b'] ?? [];
        $optCArr      = $_POST['q_option_c'] ?? [];
        $optDArr      = $_POST['q_option_d'] ?? [];
        $correctArr   = $_POST['q_correct'] ?? [];
        $marksArr     = $_POST['q_marks'] ?? [];

        $rowsToInsert = [];
        $errors = [];
        foreach ($questionsArr as $idx => $qText) {
            $qTrim = trim((string)$qText);
            $aTrim = trim((string)($optAArr[$idx] ?? ''));
            $bTrim = trim((string)($optBArr[$idx] ?? ''));
            if ($qTrim === '' && $aTrim === '' && $bTrim === '') {
                continue;
            }
            $norm = normalizeExamQuestionPayload([
                'type' => $typesArr[$idx] ?? 'mcq',
                'question' => $qTrim,
                'option_a' => $aTrim,
                'option_b' => $bTrim,
                'option_c' => $optCArr[$idx] ?? '',
                'option_d' => $optDArr[$idx] ?? '',
                'correct_answer' => $correctArr[$idx] ?? 'a',
                'marks' => $marksArr[$idx] ?? 1,
            ]);
            if (!$norm['ok']) {
                $errors[] = 'Question #' . ($idx + 1) . ': ' . $norm['error'];
            } else {
                $rowsToInsert[] = $norm['data'];
            }
        }

        if (!empty($errors)) {
            $msg = '<div class="alert alert-danger"><strong>Please fix the following:</strong><br>' . implode('<br>', array_map('htmlspecialchars', $errors)) . '</div>';
        } elseif (empty($rowsToInsert)) {
            $msg = '<div class="alert alert-warning">Please fill in at least one question before uploading.</div>';
        } else {
            $msg = bulkInsertExamQuestions($conn, $exam_id, $rowsToInsert, $publishNow, $wasPublished);
        }
    } elseif ($action === 'edit_question') {
        $qid = (int)$_POST['question_id'];
        $norm = normalizeExamQuestionPayload([
            'type' => $_POST['type'] ?? 'mcq',
            'question' => $_POST['question'] ?? '',
            'option_a' => $_POST['option_a'] ?? '',
            'option_b' => $_POST['option_b'] ?? '',
            'option_c' => $_POST['option_c'] ?? '',
            'option_d' => $_POST['option_d'] ?? '',
            'correct_answer' => $_POST['correct_answer_mcq'] ?? 'a',
            'marks' => $_POST['marks'] ?? 1,
        ]);
        if (!$norm['ok']) {
            $msg = '<div class="alert alert-danger">' . htmlspecialchars($norm['error']) . '</div>';
        } else {
            $d = $norm['data'];
            $qs = getExamQuestionsArray($exam);
            $updated = false;
            foreach ($qs as &$qItem) {
                if ((int)($qItem['id'] ?? 0) === $qid) {
                    $qItem = array_merge(['id' => $qid], $d);
                    $updated = true;
                    break;
                }
            }
            unset($qItem);
            if ($updated && saveExamQuestionsArray($conn, $exam_id, $qs)) {
                $msg = '<div class="alert alert-success">Question updated successfully!</div>';
            } else {
                $msg = '<div class="alert alert-danger">Error updating question: ' . htmlspecialchars($conn->error) . '</div>';
            }
        }
    } elseif ($action === 'delete_question') {
        $qid = (int)$_POST['question_id'];
        $qs = array_values(array_filter(getExamQuestionsArray($exam), function ($qItem) use ($qid) {
            return (int)($qItem['id'] ?? 0) !== $qid;
        }));
        saveExamQuestionsArray($conn, $exam_id, $qs);
        if (count($qs) === 0) {
            $conn->query("UPDATE assessments SET is_published = 0 WHERE id=$exam_id");
        }
        $msg = '<div class="alert alert-success">Question deleted.</div>';
    } elseif ($action === 'publish_exam') {
        $pubRes = publishExamAndNotify($conn, $exam_id, $wasPublished);
        if (!$pubRes['ok']) {
            $msg = '<div class="alert alert-warning">' . htmlspecialchars($pubRes['error']) . '</div>';
        } elseif (!$wasPublished) {
            $notified = (int)$pubRes['notified'];
            $msg = '<div class="alert alert-success"><i class="fa-solid fa-bell"></i> Exam is now ready to attempt! Notified ' . $notified . ' enrolled student' . ($notified === 1 ? '' : 's') . '.</div>';
        } else {
            $msg = '<div class="alert alert-info">Exam is already published and ready for students.</div>';
        }
    } elseif ($action === 'unpublish_exam') {
        $conn->query("UPDATE assessments SET is_published = 0 WHERE id=$exam_id");
        $msg = '<div class="alert alert-info">Exam set back to Draft. Students cannot attempt it until you publish again.</div>';
    }

    // Refresh exam state after POST
    $exam = fetchTeacherExam($conn, $exam_id, $tid, $teacher_id) ?? $exam;
}

$questionsList = getExamQuestionsArray($exam);
$qCount = count($questionsList);
$isPublished = ((int)($exam['is_published'] ?? 0) === 1) && $qCount > 0;
?>
<div class="page-header">
    <div>
        <a href="exams.php" class="btn btn-sm btn-outline mb-3"><i class="fa-solid fa-arrow-left"></i> Back to Exams</a>
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin-top:6px;">
            <h1 style="margin:0;">Manage Questions: <?= htmlspecialchars($exam['title']) ?></h1>
            <?php if ($isPublished): ?>
                <span class="badge-pill badge-success"><i class="fa-solid fa-circle-check"></i> Ready to Attempt</span>
            <?php else: ?>
                <span class="badge-pill badge-warning"><i class="fa-solid fa-clock"></i> Draft (Not Ready Yet)</span>
            <?php endif; ?>
        </div>
        <p>Add questions one by one or upload all at once, then publish when ready for students to attempt.</p>
    </div>
    <div class="page-actions" style="display:flex;gap:10px;flex-wrap:wrap;">
        <button type="button" class="btn btn-primary" onclick="openAddQuestionModal()"><i class="fa-solid fa-plus"></i> Add One by One</button>
        <button type="button" class="btn btn-secondary" onclick="openBulkUploadModal()"><i class="fa-solid fa-file-arrow-up"></i> Upload All at Once</button>
        <?php if (!$isPublished): ?>
        <form method="POST" style="display:inline;" onsubmit="return confirm('Mark all questions uploaded and notify enrolled students that this exam is ready to attempt?');">
            <input type="hidden" name="action" value="publish_exam">
            <button type="submit" class="btn btn-success" <?= $qCount === 0 ? 'disabled title="Add at least 1 question first"' : '' ?>>
                <i class="fa-solid fa-paper-plane"></i> Publish &amp; Notify Students
            </button>
        </form>
        <?php else: ?>
        <form method="POST" style="display:inline;" onsubmit="return confirm('Pause exam and set back to Draft? Students will not be able to start new attempts.');">
            <input type="hidden" name="action" value="unpublish_exam">
            <button type="submit" class="btn btn-outline"><i class="fa-solid fa-pause"></i> Set to Draft</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<?= $msg ?>

<?php if (!$isPublished): ?>
<div class="alert alert-info" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
    <div>
        <i class="fa-solid fa-lock"></i>
        <strong>Students cannot attempt this exam yet.</strong>
        Upload all questions (one by one or all at once), then click <strong>Publish &amp; Notify Students</strong> so students are notified and can start the exam.
    </div>
</div>
<?php endif; ?>

<div class="form-card">
    <h3>Questions (<?= $qCount ?>)</h3>
    <?php if ($qCount === 0): ?>
        <p class="empty-msg">No questions added yet. Click <strong>Add One by One</strong> or <strong>Upload All at Once</strong> to add questions.</p>
    <?php else: ?>
        <?php $num=1; foreach($questionsList as $q): ?>
            <div style="background:var(--background);border-radius:14px;padding:18px;margin-bottom:16px;box-shadow:var(--neu-sm);position:relative;">
                <div style="position:absolute;top:18px;right:18px;display:flex;gap:6px;">
                    <button type="button" class="btn btn-sm" style="color:var(--primary);background:transparent;border:none;" onclick='openEditQuestionModal(<?= htmlspecialchars(json_encode($q), ENT_QUOTES) ?>)' title="Edit Question"><i class="fa-solid fa-pen"></i></button>
                    <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this question?');">
                        <input type="hidden" name="action" value="delete_question">
                        <input type="hidden" name="question_id" value="<?= $q['id'] ?>">
                        <button type="submit" class="btn btn-sm" style="color:var(--danger);background:transparent;border:none;" title="Delete Question"><i class="fa-solid fa-trash"></i></button>
                    </form>
                </div>
                <div style="display:flex; justify-content:space-between;padding-right:70px;">
                    <p style="font-weight:600;margin:0 0 10px;">Q<?= $num++ ?>. <?= htmlspecialchars($q['question']) ?> <small style="color:var(--text-secondary);">(<?= $q['marks'] ?> marks)</small></p>
                    <span class="badge-pill badge-info"><?= $q['type'] === 'text' ? 'Text Box' : 'Multiple Choice' ?></span>
                </div>

                <?php if ($q['type'] === 'mcq'): ?>
                    <ul style="list-style:none;padding:0;margin:0;">
                        <li><strong>A.</strong> <?= htmlspecialchars($q['option_a']) ?> <?= $q['correct_answer']=='a' ? '<i class="fa-solid fa-check text-success"></i>' : '' ?></li>
                        <li><strong>B.</strong> <?= htmlspecialchars($q['option_b']) ?> <?= $q['correct_answer']=='b' ? '<i class="fa-solid fa-check text-success"></i>' : '' ?></li>
                        <?php if($q['option_c']): ?><li><strong>C.</strong> <?= htmlspecialchars($q['option_c']) ?> <?= $q['correct_answer']=='c' ? '<i class="fa-solid fa-check text-success"></i>' : '' ?></li><?php endif; ?>
                        <?php if($q['option_d']): ?><li><strong>D.</strong> <?= htmlspecialchars($q['option_d']) ?> <?= $q['correct_answer']=='d' ? '<i class="fa-solid fa-check text-success"></i>' : '' ?></li><?php endif; ?>
                    </ul>
                <?php else: ?>
                    <div style="padding:10px; border: 1px dashed var(--border); border-radius: 8px; color:var(--text-secondary);">
                        <em>[ Student will type their answer in a text box here ]</em>
                    </div>
                <?php endif; ?>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<!-- Add / Edit Single Question Modal (One by One) -->
<div class="modal-overlay" id="addQuestionModal">
    <div class="modal" style="max-width: 600px;">
        <div class="modal-header">
            <h3 id="questionModalTitle">Add New Question</h3>
            <button class="modal-close" onclick="closeModal('addQuestionModal')"><i class="fa-solid fa-times"></i></button>
        </div>
        <form method="POST" id="questionForm">
            <input type="hidden" name="action" id="questionFormAction" value="add_question">
            <input type="hidden" name="question_id" id="questionFormId" value="">

            <div class="form-group">
                <label>Question Type</label>
                <select name="type" id="qTypeSelect" class="form-control" onchange="toggleQuestionType()">
                    <option value="mcq">Multiple Choice (Options)</option>
                    <option value="text">Text Box (Paragraph Answer)</option>
                </select>
            </div>

            <div class="form-group">
                <label>Question Text *</label>
                <textarea name="question" class="form-control" rows="3" required></textarea>
            </div>

            <div id="mcqOptions">
                <div class="form-grid">
                    <div class="form-group"><label>Option A *</label><input type="text" name="option_a" class="form-control mcq-req" required></div>
                    <div class="form-group"><label>Option B *</label><input type="text" name="option_b" class="form-control mcq-req" required></div>
                    <div class="form-group"><label>Option C</label><input type="text" name="option_c" class="form-control"></div>
                    <div class="form-group"><label>Option D</label><input type="text" name="option_d" class="form-control"></div>
                </div>
                <div class="form-group">
                    <label>Correct Answer *</label>
                    <select name="correct_answer_mcq" class="form-control mcq-req" required>
                        <option value="a">Option A</option>
                        <option value="b">Option B</option>
                        <option value="c">Option C</option>
                        <option value="d">Option D</option>
                    </select>
                </div>
            </div>

            <div class="form-group">
                <label>Marks *</label>
                <input type="number" name="marks" class="form-control" value="1" min="1" required>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('addQuestionModal')">Cancel</button>
                <button type="submit" name="add_another" value="1" class="btn btn-secondary" id="saveAddAnotherBtn">Save &amp; Add Another</button>
                <button type="submit" class="btn btn-primary" id="questionModalSubmit">Save Question</button>
            </div>
        </form>
    </div>
</div>

<!-- Bulk Upload All Questions Modal -->
<div class="modal-overlay" id="bulkUploadModal">
    <div class="modal" style="max-width: 780px; max-height: 90vh; overflow-y: auto;">
        <div class="modal-header">
            <h3>Upload All Questions at Once</h3>
            <button class="modal-close" onclick="closeModal('bulkUploadModal')"><i class="fa-solid fa-times"></i></button>
        </div>

        <div style="display:flex;gap:10px;margin-bottom:18px;">
            <button type="button" class="btn btn-primary btn-sm" id="tabBtnRows" onclick="switchBulkTab('rows')"><i class="fa-solid fa-list-ol"></i> Multiple Questions Form</button>
            <button type="button" class="btn btn-outline btn-sm" id="tabBtnCsv" onclick="switchBulkTab('csv')"><i class="fa-solid fa-file-csv"></i> Upload CSV File</button>
        </div>

        <!-- Tab 1: Multiple Questions Builder -->
        <div id="bulkTabRows">
            <form method="POST" id="bulkRowsForm">
                <input type="hidden" name="action" value="bulk_add_rows">
                <div id="bulkRowsContainer"></div>
                <div style="margin:12px 0;">
                    <button type="button" class="btn btn-outline btn-sm" onclick="addBulkQuestionRow()"><i class="fa-solid fa-plus"></i> Add Another Question Row</button>
                </div>
                <?php if (!$isPublished): ?>
                <label style="display:flex;align-items:center;gap:8px;margin:12px 0;font-size:0.9rem;cursor:pointer;">
                    <input type="checkbox" name="publish_after_upload" value="1" checked>
                    <span>Mark exam as ready &amp; notify enrolled students immediately after upload</span>
                </label>
                <?php endif; ?>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeModal('bulkUploadModal')">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-upload"></i> Upload All Questions</button>
                </div>
            </form>
        </div>

        <!-- Tab 2: CSV File Upload -->
        <div id="bulkTabCsv" style="display:none;">
            <form method="POST" enctype="multipart/form-data">
                <input type="hidden" name="action" value="bulk_upload_csv">
                <div class="alert alert-info" style="font-size:0.85rem;">
                    <strong>CSV Columns:</strong> <code>type, question, option_a, option_b, option_c, option_d, correct_answer, marks</code><br>
                    Use <code>mcq</code> (with <code>a</code>/<code>b</code>/<code>c</code>/<code>d</code>) or <code>text</code> (leave options empty).
                    <div style="margin-top:8px;">
                        <button type="button" class="btn btn-outline btn-sm" onclick="downloadCsvTemplate()"><i class="fa-solid fa-download"></i> Download Sample CSV</button>
                    </div>
                </div>
                <div class="form-group">
                    <label>Select CSV File *</label>
                    <input type="file" name="csv_file" class="form-control" accept=".csv,text/csv" required>
                </div>
                <?php if (!$isPublished): ?>
                <label style="display:flex;align-items:center;gap:8px;margin:12px 0;font-size:0.9rem;cursor:pointer;">
                    <input type="checkbox" name="publish_after_upload" value="1" checked>
                    <span>Mark exam as ready &amp; notify enrolled students immediately after upload</span>
                </label>
                <?php endif; ?>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline" onclick="closeModal('bulkUploadModal')">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-file-arrow-up"></i> Upload CSV</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openAddQuestionModal() {
    document.getElementById('questionModalTitle').textContent = 'Add New Question';
    document.getElementById('questionModalSubmit').textContent = 'Save Question';
    document.getElementById('saveAddAnotherBtn').style.display = 'inline-flex';
    document.getElementById('questionFormAction').value = 'add_question';
    document.getElementById('questionFormId').value = '';
    document.getElementById('questionForm').reset();
    document.getElementById('qTypeSelect').value = 'mcq';
    toggleQuestionType();
    openModal('addQuestionModal');
}

function openEditQuestionModal(q) {
    document.getElementById('questionModalTitle').textContent = 'Edit Question';
    document.getElementById('questionModalSubmit').textContent = 'Update Question';
    document.getElementById('saveAddAnotherBtn').style.display = 'none';
    document.getElementById('questionFormAction').value = 'edit_question';
    document.getElementById('questionFormId').value = q.id;

    const form = document.getElementById('questionForm');
    document.getElementById('qTypeSelect').value = q.type || 'mcq';
    toggleQuestionType();

    form.elements['question'].value = q.question || '';
    form.elements['marks'].value = q.marks || 1;
    form.elements['option_a'].value = q.option_a || '';
    form.elements['option_b'].value = q.option_b || '';
    form.elements['option_c'].value = q.option_c || '';
    form.elements['option_d'].value = q.option_d || '';
    form.elements['correct_answer_mcq'].value = q.correct_answer || 'a';

    openModal('addQuestionModal');
}

function toggleQuestionType() {
    const type = document.getElementById('qTypeSelect').value;
    const mcqBlock = document.getElementById('mcqOptions');
    const reqs = document.querySelectorAll('.mcq-req');
    if (type === 'mcq') {
        mcqBlock.style.display = 'block';
        reqs.forEach(el => el.setAttribute('required', 'required'));
    } else {
        mcqBlock.style.display = 'none';
        reqs.forEach(el => el.removeAttribute('required'));
    }
}

function openBulkUploadModal() {
    const container = document.getElementById('bulkRowsContainer');
    if (container.children.length === 0) {
        addBulkQuestionRow();
        addBulkQuestionRow();
    }
    switchBulkTab('rows');
    openModal('bulkUploadModal');
}

function switchBulkTab(tab) {
    const isRows = tab === 'rows';
    document.getElementById('bulkTabRows').style.display = isRows ? 'block' : 'none';
    document.getElementById('bulkTabCsv').style.display = isRows ? 'none' : 'block';
    document.getElementById('tabBtnRows').className = 'btn btn-sm ' + (isRows ? 'btn-primary' : 'btn-outline');
    document.getElementById('tabBtnCsv').className = 'btn btn-sm ' + (isRows ? 'btn-outline' : 'btn-primary');
}

function renumberBulkRows() {
    const rows = document.querySelectorAll('#bulkRowsContainer .bulk-q-row');
    rows.forEach((row, i) => {
        const lbl = row.querySelector('.bulk-q-num');
        if (lbl) lbl.textContent = 'Question #' + (i + 1);
    });
}

function addBulkQuestionRow() {
    const container = document.getElementById('bulkRowsContainer');
    const card = document.createElement('div');
    card.className = 'bulk-q-row';
    card.style.cssText = 'background:var(--background);border:1px solid var(--border-color, rgba(0,0,0,0.08));border-radius:12px;padding:14px;margin-bottom:12px;';
    card.innerHTML = `
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
            <strong class="bulk-q-num">Question</strong>
            <button type="button" class="btn btn-sm" style="color:var(--danger);background:transparent;border:none;" onclick="removeBulkQuestionRow(this)" title="Remove row"><i class="fa-solid fa-trash"></i></button>
        </div>
        <div class="form-grid">
            <div class="form-group">
                <label>Type</label>
                <select name="q_type[]" class="form-control" onchange="toggleBulkRowType(this)">
                    <option value="mcq">Multiple Choice</option>
                    <option value="text">Text Box</option>
                </select>
            </div>
            <div class="form-group">
                <label>Marks</label>
                <input type="number" name="q_marks[]" class="form-control" value="1" min="1">
            </div>
            <div class="form-group" style="grid-column:1/-1;">
                <label>Question Text *</label>
                <input type="text" name="q_question[]" class="form-control" placeholder="Enter question...">
            </div>
        </div>
        <div class="bulk-mcq-opts">
            <div class="form-grid">
                <div class="form-group"><label>Option A *</label><input type="text" name="q_option_a[]" class="form-control"></div>
                <div class="form-group"><label>Option B *</label><input type="text" name="q_option_b[]" class="form-control"></div>
                <div class="form-group"><label>Option C</label><input type="text" name="q_option_c[]" class="form-control"></div>
                <div class="form-group"><label>Option D</label><input type="text" name="q_option_d[]" class="form-control"></div>
                <div class="form-group">
                    <label>Correct Answer</label>
                    <select name="q_correct[]" class="form-control">
                        <option value="a">Option A</option>
                        <option value="b">Option B</option>
                        <option value="c">Option C</option>
                        <option value="d">Option D</option>
                    </select>
                </div>
            </div>
        </div>
    `;
    container.appendChild(card);
    renumberBulkRows();
}

function removeBulkQuestionRow(btn) {
    const container = document.getElementById('bulkRowsContainer');
    if (container.children.length <= 1) return;
    btn.closest('.bulk-q-row').remove();
    renumberBulkRows();
}

function toggleBulkRowType(sel) {
    const mcq = sel.closest('.bulk-q-row').querySelector('.bulk-mcq-opts');
    if (mcq) mcq.style.display = sel.value === 'mcq' ? 'block' : 'none';
}

function downloadCsvTemplate() {
    const csv = [
        'type,question,option_a,option_b,option_c,option_d,correct_answer,marks',
        'mcq,"What is 2 + 2?","3","4","5","6",b,2',
        'text,"Explain Newton\'s second law of motion.","","","","",,5'
    ].join('\r\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'exam_questions_template.csv';
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    URL.revokeObjectURL(url);
}

<?php if ($reopenAddModal): ?>
document.addEventListener('DOMContentLoaded', function() {
    openAddQuestionModal();
});
<?php endif; ?>
</script>

<?php require_once '../includes/footer.php'; ?>
