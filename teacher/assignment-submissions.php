<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ocr_ai_analyze') {
    require_once '../includes/auth.php';
    require_once '../config/db.php';
    require_once '../includes/ocr_helper.php';
    requireRole('teacher');
    handleOcrAiPostRequest($conn, 'teacher', $_SESSION['name'] ?? 'Teacher', $_SESSION['user_id'] ?? 0);
}
require_once '../includes/header.php';
requireRole('teacher');

$teacher = $conn->query("SELECT t.id FROM teachers t WHERE t.user_id={$_SESSION['user_id']}")->fetch_assoc();
$tid = $teacher['id'];

$aid = (int)($_GET['id'] ?? 0);
if (!$aid) {
    echo '<div class="alert alert-error">Assignment ID is missing.</div>';
    require_once '../includes/footer.php';
    exit;
}

// Verify teacher owns this assignment's batch
$assignment = $conn->query("
    SELECT a.*, b.name as batch_name 
    FROM assignments a 
    JOIN batches b ON a.batch_id = b.id 
    WHERE a.id = $aid AND b.teacher_id = $tid
")->fetch_assoc();

if (!$assignment) {
    echo '<div class="alert alert-error">Assignment not found or access denied.</div>';
    require_once '../includes/footer.php';
    exit;
}

// Ensure submissions table has feedback column
$subColCheck = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'submissions' AND COLUMN_NAME = 'feedback'");
if ($subColCheck && $subColCheck->num_rows === 0) {
    $conn->query("ALTER TABLE submissions ADD COLUMN feedback TEXT NULL AFTER marks");
}

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'grade') {
    $sid = (int)$_POST['submission_id'];
    $rawMarks = trim((string)($_POST['marks'] ?? ''));
    $rawFeedback = trim((string)($_POST['feedback'] ?? ''));

    if (!is_numeric($rawMarks)) {
        $msg = '<div class="alert alert-danger">Please enter a numeric mark (e.g. 85).</div>';
    } else {
        $marksVal = (float)$rawMarks;
        $stmt = $conn->prepare("UPDATE submissions SET marks=?, feedback=?, status='graded' WHERE id=?");
        if ($stmt && $stmt->bind_param('dsi', $marksVal, $rawFeedback, $sid) && $stmt->execute()) {
            require_once __DIR__ . '/../includes/notification_helper.php';
            notifyAssignmentGraded($conn, $sid, $rawMarks, $rawFeedback);
            $msg = '<div class="alert alert-success">Submission graded successfully!</div>';
        } else {
            $msg = '<div class="alert alert-danger">Could not save grade: ' . htmlspecialchars($conn->error) . '</div>';
        }
    }
}

$submissions = $conn->query("
    SELECT sub.*, u.name as student_name, s.roll_number
    FROM submissions sub
    JOIN students s ON sub.student_id = s.id
    JOIN users u ON s.user_id = u.id
    WHERE sub.assignment_id = $aid
    ORDER BY sub.submitted_at DESC
");
?>

<div class="page-header">
    <div style="display:flex;align-items:center;gap:15px;">
        <a href="assignments.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
            <h1>Submissions</h1>
            <p><?= htmlspecialchars($assignment['title']) ?> &middot; <?= htmlspecialchars($assignment['batch_name']) ?></p>
        </div>
    </div>
</div>

<?= $msg ?>

<div class="table-card">
    <div class="table-header">
        <h3>Total Submissions: <?= $submissions->num_rows ?></h3>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Submitted At</th>
                    <th>File/Content</th>
                    <th>Marks</th>
                    <th>Feedback</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($submissions->num_rows === 0): ?>
                <tr><td colspan="6" class="empty-msg">No submissions yet.</td></tr>
                <?php else: while ($s = $submissions->fetch_assoc()): ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars($s['student_name']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= $s['roll_number'] ?></small>
                    </td>
                    <td><?= date('M d, Y h:i A', strtotime($s['submitted_at'])) ?></td>
                    <td>
                        <?php if ($s['file_path']):
                            $subExt = strtolower(pathinfo($s['file_path'], PATHINFO_EXTENSION));
                            $ocrSupported = in_array($subExt, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true);
                            $subFileUrl = BASE_URL . 'uploads/submissions/' . $s['file_path'];
                        ?>
                        <a href="<?= $subFileUrl ?>" target="_blank" class="btn btn-outline btn-sm">
                            <i class="fa-solid fa-download"></i> Download
                        </a>
                        <?php if ($ocrSupported): ?>
                        <button type="button" class="btn btn-outline btn-sm" style="border-color:var(--primary);color:var(--primary);" onclick='openSubmissionOcrModal(<?= (int)$s["id"] ?>, <?= json_encode((string)$s["student_name"]) ?>, <?= json_encode($subFileUrl) ?>, <?= json_encode((string)$s["file_path"]) ?>)'>
                            <i class="fa-solid fa-magnifying-glass-chart"></i> OCR &amp; Analyze
                        </button>
                        <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($s['remarks']): ?>
                        <button class="btn btn-outline btn-sm" onclick="showContent('<?= addslashes(htmlspecialchars_decode($s['remarks'])) ?>')">
                            <i class="fa-solid fa-file-text"></i> View Text
                        </button>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="badge-pill <?= $s['status'] === 'graded' ? 'badge-success' : 'badge-warning' ?>">
                            <?= $s['marks'] ? $s['marks'] . ' pts' : 'Pending' ?>
                        </span>
                    </td>
                    <td><small style="color:var(--text-secondary);"><?= mb_strimwidth($s['feedback'] ?? '', 0, 30, '...') ?></small></td>
                    <td>
                        <button class="btn btn-primary btn-sm" onclick='openGradeModal(<?= $s['id'] ?>, <?= json_encode((string)($s['marks'] ?? '')) ?>, <?= json_encode((string)($s['feedback'] ?? '')) ?>)'>
                            <i class="fa-solid fa-pen-to-square"></i> Grade
                        </button>
                    </td>
                </tr>
                <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Grade Modal -->
<div class="modal-overlay" id="gradeModal">
    <div class="modal">
        <div class="modal-header">
            <h3>Grade Submission</h3>
            <button class="modal-close" onclick="closeModal('gradeModal')"><i class="fa-solid fa-times"></i></button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" value="grade">
            <input type="hidden" name="submission_id" id="modal_sub_id">
            <div class="form-group">
                <label>Marks / Score *</label>
                <input type="number" step="0.01" min="0" max="999.99" name="marks" id="modal_marks" class="form-control" placeholder="e.g. 85" required>
            </div>
            <div class="form-group" style="margin-top:15px;">
                <label>Teacher's Feedback</label>
                <textarea name="feedback" id="modal_feedback" class="form-control" rows="4" placeholder="Good work, but..."></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('gradeModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Save Grade</button>
            </div>
        </form>
    </div>
</div>

<!-- Content View Modal -->
<div class="modal-overlay" id="contentModal">
    <div class="modal">
        <div class="modal-header">
            <h3>Submission Text Content</h3>
            <button class="modal-close" onclick="closeModal('contentModal')"><i class="fa-solid fa-times"></i></button>
        </div>
        <div id="submission_content_body" style="padding:20px; white-space: pre-wrap; max-height:400px; overflow-y:auto; line-height:1.6;"></div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline" onclick="closeModal('contentModal')">Close</button>
        </div>
    </div>
</div>

<!-- Submission OCR & AI Analysis Modal -->
<div class="modal-overlay" id="subOcrModal">
    <div class="modal" style="max-width:960px; width:95%;">
        <div class="modal-header">
            <h3 id="subOcrModalTitle"><i class="fa-solid fa-microchip" style="color:var(--primary);"></i> Document OCR &amp; AI Analysis</h3>
            <button class="modal-close" onclick="closeModal('subOcrModal')"><i class="fa-solid fa-times"></i></button>
        </div>
        <div style="padding:18px; max-height:76vh; overflow-y:auto;">
            <div style="display:flex; flex-wrap:wrap; gap:10px; align-items:center; justify-content:space-between; margin-bottom:12px;">
                <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
                    <span id="subOcrConfidenceBadge" class="badge badge-info">Ready</span>
                    <span id="subOcrClarityBadge" class="badge badge-secondary" style="display:none;"></span>
                    <span id="subOcrMethodBadge" class="badge badge-secondary" style="display:none;"></span>
                </div>
                <label style="font-size:0.82rem; display:flex; align-items:center; gap:6px; cursor:pointer;">
                    <input type="checkbox" id="subOcrForceDeep"> Deep Image OCR (for scanned / handwritten PDFs)
                </label>
            </div>

            <div id="subOcrProgressWrap" style="display:none; margin-bottom:14px;">
                <div style="display:flex; justify-content:space-between; font-size:0.82rem; color:var(--text-secondary); margin-bottom:4px;">
                    <span id="subOcrStatus">Preparing scan...</span>
                    <span id="subOcrPct">0%</span>
                </div>
                <div style="height:8px; background:var(--border-color); border-radius:99px; overflow:hidden;">
                    <div id="subOcrBar" style="height:100%; width:0%; background:var(--primary); transition:width .2s;"></div>
                </div>
            </div>

            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(290px, 1fr)); gap:16px; align-items:start;">
                <div>
                    <div style="font-size:0.84rem; font-weight:600; margin-bottom:6px;">Uploaded Document Preview</div>
                    <div id="subOcrPreviewBox" style="padding:10px; border-radius:10px; background:var(--bg-secondary); border:1px solid var(--border-color); max-height:420px; overflow:auto; text-align:center;">
                        <p class="empty-msg" style="padding:20px;">Preview will appear here...</p>
                    </div>
                </div>
                <div>
                    <div style="font-size:0.84rem; font-weight:600; margin-bottom:6px;">AI Document Analysis</div>
                    <div id="subOcrAiPanel" style="padding:12px; border-radius:10px; background:var(--bg-secondary); border:1px solid var(--border-color); font-size:0.85rem; margin-bottom:12px;">
                        Click Rescan or wait for OCR completion...
                    </div>
                    <div style="display:flex; gap:8px; margin-bottom:12px;">
                        <input type="text" id="subOcrCustomQuestion" class="form-control" placeholder="Optional: ask AI a specific check (e.g. verify formulas/steps)...">
                        <button type="button" class="btn btn-outline btn-sm" onclick="runSubmissionAiOnly()"><i class="fa-solid fa-wand-magic-sparkles"></i> Analyze</button>
                    </div>
                    <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                        <span style="font-size:0.84rem; font-weight:600;">Extracted Text</span>
                        <button type="button" class="btn btn-outline btn-sm" onclick="copySubOcrText()"><i class="fa-regular fa-copy"></i> Copy</button>
                    </div>
                    <textarea id="subOcrExtractedText" class="form-control" rows="8" style="font-size:0.8rem; line-height:1.45;" placeholder="Extracted OCR text..."></textarea>
                </div>
            </div>
        </div>
        <div class="modal-footer" style="justify-content:space-between; flex-wrap:wrap; gap:8px;">
            <button type="button" class="btn btn-outline" onclick="rescanCurrentSubmission()"><i class="fa-solid fa-rotate"></i> Re-Scan Document</button>
            <div style="display:flex; gap:8px;">
                <button type="button" id="applyGradeSuggestBtn" class="btn btn-primary" style="display:none;" onclick="applySuggestedGradeFromOcr()"><i class="fa-solid fa-check-double"></i> Use Suggested Grade</button>
                <button type="button" class="btn btn-outline" onclick="closeModal('subOcrModal')">Close</button>
            </div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>js/edusys_ocr.js"></script>
<script>
const SUB_ASSIGNMENT_TITLE = <?= json_encode((string)($assignment['title'] ?? '')) ?>;
const SUB_ASSIGNMENT_DESC = <?= json_encode((string)($assignment['description'] ?? '')) ?>;
const SUB_MAX_MARKS = <?= (float)($assignment['total_marks'] ?? ($assignment['max_marks'] ?? 100)) ?>;

let _ocrCtx = { subId: 0, studentName: '', fileUrl: '', fileName: '', suggestedMarks: '', suggestedFeedback: '' };

function openGradeModal(sid, marks, feedback) {
    document.getElementById('modal_sub_id').value = sid;
    document.getElementById('modal_marks').value = marks;
    document.getElementById('modal_feedback').value = feedback;
    openModal('gradeModal');
}

function showContent(content) {
    document.getElementById('submission_content_body').innerText = content;
    openModal('contentModal');
}

function openSubmissionOcrModal(subId, studentName, fileUrl, fileName) {
    _ocrCtx = { subId, studentName, fileUrl, fileName, suggestedMarks: '', suggestedFeedback: '' };
    document.getElementById('subOcrModalTitle').innerHTML = '<i class="fa-solid fa-microchip" style="color:var(--primary);"></i> OCR &amp; AI Review &middot; ' + EduSysOCR.escapeHtml(studentName);
    document.getElementById('subOcrExtractedText').value = '';
    document.getElementById('subOcrPreviewBox').innerHTML = '<p class="empty-msg" style="padding:20px;">Rendering preview...</p>';
    document.getElementById('subOcrAiPanel').innerHTML = 'Scanning document pages...';
    document.getElementById('applyGradeSuggestBtn').style.display = 'none';
    openModal('subOcrModal');
    rescanCurrentSubmission();
}

async function rescanCurrentSubmission() {
    if (!_ocrCtx.fileUrl) return;
    const progWrap = document.getElementById('subOcrProgressWrap');
    const st = document.getElementById('subOcrStatus');
    const pct = document.getElementById('subOcrPct');
    const bar = document.getElementById('subOcrBar');
    const confBadge = document.getElementById('subOcrConfidenceBadge');
    const clarBadge = document.getElementById('subOcrClarityBadge');
    const methBadge = document.getElementById('subOcrMethodBadge');
    const previewBox = document.getElementById('subOcrPreviewBox');
    const textArea = document.getElementById('subOcrExtractedText');

    progWrap.style.display = 'block';
    confBadge.textContent = 'Scanning...';
    confBadge.className = 'badge badge-info';
    clarBadge.style.display = 'none';
    methBadge.style.display = 'none';

    try {
        const forceDeep = !!document.getElementById('subOcrForceDeep')?.checked;
        const res = await EduSysOCR.scanDocument(_ocrCtx.fileUrl, {
            fileName: _ocrCtx.fileName,
            maxPages: 6,
            forceOcr: forceDeep,
            deepScan: forceDeep,
            onProgress: (p, m) => {
                st.textContent = m;
                pct.textContent = p + '%';
                bar.style.width = p + '%';
            }
        });

        textArea.value = res.text || '';
        confBadge.textContent = 'Confidence: ' + res.confidence + '%';
        confBadge.className = res.confidence >= 65 ? 'badge badge-success' : 'badge badge-warning';
        clarBadge.style.display = 'inline-flex';
        clarBadge.textContent = 'Clarity: ' + res.clarity.label + ' (' + res.clarity.score + '%)';
        methBadge.style.display = 'inline-flex';
        methBadge.textContent = res.method + (res.totalPages > 1 ? (' (' + res.pagesProcessed + '/' + res.totalPages + ' pages)') : '');

        if (res.previewDataUrls && res.previewDataUrls.length) {
            previewBox.innerHTML = res.previewDataUrls.map((u, idx) =>
                `<div style="margin-bottom:10px;"><img src="${u}" style="max-width:100%; border-radius:6px; border:1px solid var(--border-color);" alt="Page ${idx + 1}"></div>`
            ).join('');
        } else {
            previewBox.innerHTML = '<p class="empty-msg">No raster preview available.</p>';
        }

        await runSubmissionAiOnly();
    } catch (err) {
        confBadge.textContent = 'Scan Failed';
        confBadge.className = 'badge badge-danger';
        document.getElementById('subOcrAiPanel').innerHTML = '<span style="color:var(--danger);">' + EduSysOCR.escapeHtml(err.message || 'Could not scan file') + '</span>';
    } finally {
        progWrap.style.display = 'none';
    }
}

async function runSubmissionAiOnly() {
    const text = (document.getElementById('subOcrExtractedText')?.value || '').trim();
    const aiPanel = document.getElementById('subOcrAiPanel');
    const applyBtn = document.getElementById('applyGradeSuggestBtn');
    const question = (document.getElementById('subOcrCustomQuestion')?.value || '').trim();

    if (!text) {
        aiPanel.innerHTML = '<span style="color:var(--warning);">No readable text extracted from this document. Check "Deep Image OCR" or inspect preview manually.</span>';
        return;
    }

    aiPanel.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Analyzing submission inside website...';
    try {
        const resp = await EduSysOCR.requestAiAnalysis(window.location.href, {
            text,
            mode: 'submission',
            context: {
                assignment_title: SUB_ASSIGNMENT_TITLE,
                assignment_description: SUB_ASSIGNMENT_DESC,
                question
            }
        });
        if (!resp || !resp.success || !resp.analysis) {
            aiPanel.innerHTML = '<span style="color:var(--danger);">' + EduSysOCR.escapeHtml((resp && resp.msg) || 'Analysis failed') + '</span>';
            return;
        }
        const a = resp.analysis;
        const pct = typeof a.suggested_percentage === 'number' ? a.suggested_percentage : null;
        if (pct !== null) {
            _ocrCtx.suggestedMarks = String(Math.round(((pct / 100) * SUB_MAX_MARKS) * 10) / 10);
        }
        _ocrCtx.suggestedFeedback = a.suggested_feedback || a.summary || '';
        applyBtn.style.display = 'inline-flex';

        const listHtml = (title, arr, color) => (arr && arr.length)
            ? `<div style="margin-top:8px;"><strong style="color:${color};">${title}:</strong><ul style="margin:4px 0 0 18px;padding:0;">` + arr.map(x => `<li>${EduSysOCR.escapeHtml(x)}</li>`).join('') + '</ul></div>'
            : '';

        aiPanel.innerHTML = `
            <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:6px;">
                <strong><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Summary (${EduSysOCR.escapeHtml(a.model || 'analyzer')})</strong>
                ${pct !== null ? `<span class="badge badge-primary">Suggested Score: ${_ocrCtx.suggestedMarks} / ${SUB_MAX_MARKS} (${pct}%)</span>` : ''}
            </div>
            <div>${EduSysOCR.escapeHtml(a.summary)}</div>
            ${listHtml('Strengths', a.strengths, 'var(--success)')}
            ${listHtml('Gaps / Check', a.gaps, 'var(--warning)')}
            ${listHtml('Key Concepts', a.key_points, 'var(--primary)')}
            ${a.suggested_feedback ? `<div style="margin-top:8px;padding:8px;border-radius:6px;background:var(--surface);border:1px solid var(--border-color);"><strong>Suggested Feedback:</strong> ${EduSysOCR.escapeHtml(a.suggested_feedback)}</div>` : ''}
        `;
    } catch (err) {
        aiPanel.innerHTML = '<span style="color:var(--danger);">' + EduSysOCR.escapeHtml(err.message || 'Error analyzing text') + '</span>';
    }
}

function applySuggestedGradeFromOcr() {
    closeModal('subOcrModal');
    openGradeModal(_ocrCtx.subId, _ocrCtx.suggestedMarks, _ocrCtx.suggestedFeedback);
}

function copySubOcrText() {
    const val = document.getElementById('subOcrExtractedText')?.value || '';
    if (!val) return;
    navigator.clipboard?.writeText(val);
}
</script>

<?php require_once '../includes/footer.php'; ?>
