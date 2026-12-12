<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/ocr_helper.php';
requireRole('admin');

ensureTeacherOcrColumn($conn);
handleOcrAiPostRequest($conn, 'admin', $_SESSION['name'] ?? 'Admin', $_SESSION['user_id'] ?? 0);

$tid = (int)($_GET['id'] ?? 0);
if (!$tid) {
    echo "Invalid teacher ID.";
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_ocr_analysis') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    $decoded = parseTeacherOcrAnalysis((string)($_POST['ocr_analysis_json'] ?? ''));
    if (!$decoded) {
        echo json_encode(['success' => false, 'msg' => 'Invalid OCR payload']);
        exit;
    }
    $escaped = $conn->real_escape_string(json_encode($decoded, JSON_UNESCAPED_UNICODE));
    $ok = $conn->query("UPDATE teachers SET ocr_analysis='$escaped' WHERE id=$tid");
    echo json_encode(['success' => (bool)$ok]);
    exit;
}

$msg = '';

$teacherPre = $conn->query("
    SELECT t.*, u.name, u.email, u.status 
    FROM teachers t 
    JOIN users u ON t.user_id = u.id 
    WHERE t.id = $tid
")->fetch_assoc();

if (!$teacherPre) {
    echo "Teacher not found.";
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'verify') {
        $forceVerify = !empty($_POST['force_verify']);
        $preReport = parseTeacherOcrAnalysis($teacherPre['ocr_analysis'] ?? '');
        $preGate = evaluateKycVerificationGate($teacherPre, $preReport);
        if (!$preGate['passed'] && !$forceVerify) {
            $msg = '<div class="alert alert-danger"><strong>Verification Blocked:</strong> Uploaded documents have not matched the teacher profile yet ('
                . implode(' ', array_map('htmlspecialchars', $preGate['issues']))
                . '). Click <strong>Verify Documents</strong> below or tick Manual Admin Override if physically verified.</div>';
        } else {
            $conn->query("UPDATE teachers SET verification_status='verified', approval_status='approved' WHERE id=$tid");
            $conn->query("UPDATE users SET status='active' WHERE id=(SELECT user_id FROM teachers WHERE id=$tid)");
            $msg = '<div class="alert alert-success">Teacher documents verified and profile approved.</div>';
        }
    } elseif ($action === 'reject') {
        $conn->query("UPDATE teachers SET verification_status='rejected' WHERE id=$tid");
        $msg = '<div class="alert alert-error">Teacher documents rejected. They will need to re-upload.</div>';
    }
}

$teacher = $conn->query("
    SELECT t.*, u.name, u.email, u.status 
    FROM teachers t 
    JOIN users u ON t.user_id = u.id 
    WHERE t.id = $tid
")->fetch_assoc();

if (!$teacher) {
    echo "Teacher not found.";
    exit;
}

require_once '../includes/header.php';
?>

<div class="page-header">
    <div style="display:flex;align-items:center;gap:15px;">
        <a href="teachers.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
            <h1>Document Verification</h1>
            <p>Review KYC documents and verify teacher: <?= htmlspecialchars($teacher['name']) ?></p>
        </div>
    </div>
</div>

<?= $msg ?>

<div class="form-card" style="margin-bottom: 20px;">
    <div style="display:flex; justify-content:space-between; align-items:center;">
        <div>
            <h3>Current Status: 
                <?php if ($teacher['verification_status'] === 'verified'): ?>
                <span class="badge-pill badge-success">Verified</span>
                <?php elseif ($teacher['verification_status'] === 'submitted'): ?>
                <span class="badge-pill badge-warning">Review Pending</span>
                <?php elseif ($teacher['verification_status'] === 'rejected'): ?>
                <span class="badge-pill badge-danger">Rejected</span>
                <?php else: ?>
                <span class="badge-pill badge-info">Pending Submission</span>
                <?php endif; ?>
            </h3>
        </div>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <?php
                $ocrReportTop = parseTeacherOcrAnalysis($teacher['ocr_analysis'] ?? '');
                $gateTop = evaluateKycVerificationGate($teacher, $ocrReportTop);
            ?>
            <?php if ($teacher['verification_status'] === 'submitted'): ?>
            <form method="POST" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;" onsubmit="return confirm('Confirm approval & verification for this teacher?');">
                <input type="hidden" name="action" value="verify">
                <?php if (!$gateTop['passed']): ?>
                <label style="font-size:0.78rem;color:var(--warning);display:flex;align-items:center;gap:5px;cursor:pointer;">
                    <input type="checkbox" name="force_verify" value="1"> Manual Override
                </label>
                <?php endif; ?>
                <button type="submit" id="adminApproveVerifyBtn" class="btn btn-success"><i class="fa-solid fa-check-circle"></i> Approve &amp; Verify</button>
            </form>
            <form method="POST" onsubmit="return confirm('Reject these documents? Teacher will have to re-upload.');">
                <input type="hidden" name="action" value="reject">
                <button type="submit" class="btn btn-danger"><i class="fa-solid fa-times-circle"></i> Reject Documents</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 2fr;gap:20px;">
    <div class="form-card">
        <h3>Profile Details</h3>
        <ul style="list-style:none;padding:0;line-height:2.2;font-size:0.9rem;">
            <li><strong>Name:</strong> <?= htmlspecialchars($teacher['name']) ?></li>
            <li><strong>Email:</strong> <?= htmlspecialchars($teacher['email']) ?></li>
            <li><strong>Phone:</strong> <?= htmlspecialchars($teacher['phone'] ?? 'N/A') ?></li>
            <li><strong>Aadhaar Number:</strong> <?= htmlspecialchars($teacher['aadhar_number'] ?? 'N/A') ?></li>
            <li><strong>Qualification:</strong> <?= htmlspecialchars($teacher['qualification'] ?? 'N/A') ?></li>
            <li><strong>Specialization:</strong> <?= htmlspecialchars($teacher['specialization'] ?? 'N/A') ?></li>
            <li><strong>Experience:</strong> <?= $teacher['experience_years'] ?> Years</li>
            <li><strong>Address:</strong> <?= htmlspecialchars($teacher['address'] ?? 'N/A') ?></li>
        </ul>
        
        <?php
            $ocrReport = $ocrReportTop;
            $adminGate = $gateTop;
            $aadhaarDigits = preg_replace('/\D/', '', (string)($teacher['aadhar_number'] ?? ''));
            $hasDocs = !empty($teacher['aadhar_file']) || !empty($teacher['certificate_file']);
        ?>
        <?php if ($teacher['verification_status'] !== 'pending_submission' || $hasDocs): ?>
        <div id="adminOcrCard" style="margin-top:20px;padding:15px;background:var(--bg-secondary);border-radius:10px;border:1px solid var(--border-color);">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
                <h4 style="color:var(--primary);margin:0;"><i class="fa-solid fa-shield-halved"></i> Automated Document Verification</h4>
                <?php if ($hasDocs): ?>
                <button type="button" id="adminRescanBtn" class="btn btn-outline btn-sm" onclick="runAdminOcrScan()">
                    <i class="fa-solid fa-rotate"></i> <?= $ocrReport ? 'Re-Verify Documents' : 'Verify Documents Now' ?>
                </button>
                <?php endif; ?>
            </div>
            <div id="adminOcrProgress" style="display:none;margin-bottom:10px;">
                <div style="font-size:0.78rem;color:var(--text-secondary);margin-bottom:4px;" id="adminOcrStatusText">Checking documents...</div>
                <div style="height:6px;background:var(--border-color);border-radius:99px;overflow:hidden;">
                    <div id="adminOcrBar" style="height:100%;width:0%;background:var(--primary);transition:width .2s;"></div>
                </div>
            </div>
            <div id="adminOcrContent">
                <?php if ($ocrReport): ?>
                <div class="alert alert-<?= $adminGate['passed'] ? 'success' : 'danger' ?>" style="margin-bottom:10px;padding:10px 12px;font-size:0.84rem;">
                    <?php if ($adminGate['passed']): ?>
                        <i class="fa-solid fa-circle-check"></i> <strong>Documents Matched Profile</strong>
                    <?php else: ?>
                        <strong><i class="fa-solid fa-triangle-exclamation"></i> Profile Mismatch / Invalid Document:</strong>
                        <ul style="margin:5px 0 0 18px;padding:0;">
                            <?php foreach ($adminGate['issues'] as $iss): ?>
                                <li><?= htmlspecialchars($iss) ?></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
                <ul style="list-style:none;padding:0;margin:0;font-size:0.85rem;line-height:1.8;">
                    <li><i class="fa-solid fa-<?= ((int)($ocrReport['name_match_pct'] ?? 0) >= 60 ? 'check' : 'xmark') ?>" style="color:var(--<?= ((int)($ocrReport['name_match_pct'] ?? 0) >= 60 ? 'success' : 'danger') ?>)"></i> Profile Name Match: <strong><?= (int)($ocrReport['name_match_pct'] ?? 0) ?>%</strong></li>
                    <li><i class="fa-solid fa-eye" style="color:var(--primary)"></i> Document Clarity: <strong><?= htmlspecialchars($ocrReport['clarity_label'] ?? 'N/A') ?> (<?= (int)($ocrReport['clarity_score'] ?? 0) ?>%)</strong></li>
                    <li><i class="fa-solid fa-id-card" style="color:var(--<?= !empty($ocrReport['aadhaar_exact_match']) ? 'success' : 'danger' ?>)"></i> Aadhaar Check: <strong><?= !empty($ocrReport['aadhaar_exact_match']) ? 'Matches Profile & Valid' : (!empty($ocrReport['aadhaar_detected']) ? ('Mismatch (' . htmlspecialchars($ocrReport['aadhaar_detected']) . ')') : 'Not Matched') ?></strong></li>
                    <li><i class="fa-solid fa-graduation-cap" style="color:var(--primary)"></i> Qualification Match: <strong><?= (int)($ocrReport['qualification_match_pct'] ?? 0) ?>%</strong></li>
                </ul>
                <?php if (!empty($ocrReport['ai_summary'])): ?>
                <div style="margin-top:10px;padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);font-size:0.82rem;">
                    <strong><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Verification Summary:</strong> <?= htmlspecialchars($ocrReport['ai_summary']) ?>
                </div>
                <?php endif; ?>
                <?php if (!empty($ocrReport['extracted_text_preview'])): ?>
                <details style="margin-top:10px;">
                    <summary style="cursor:pointer;font-size:0.82rem;font-weight:600;color:var(--primary);">View Extracted Text</summary>
                    <pre style="margin-top:6px;padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);white-space:pre-wrap;font-size:0.76rem;max-height:200px;overflow:auto;"><?= htmlspecialchars($ocrReport['extracted_text_preview']) ?></pre>
                </details>
                <?php endif; ?>
                <?php else: ?>
                <p style="font-size:0.84rem;color:var(--text-secondary);margin:0;">Verification check starting automatically...</p>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>

    <div class="form-card">
        <h3>Uploaded Documents</h3>
        
        <?php if ($teacher['verification_status'] === 'pending_submission'): ?>
        <div class="empty-msg" style="padding:40px;">Teacher has not submitted documents yet.</div>
        <?php else: ?>
        
        <div style="margin-bottom:25px;">
            <h4>Aadhaar Card</h4>
            <?php if (!empty($teacher['aadhar_file'])): ?>
            <div style="padding:10px; border:1px solid var(--border-color); border-radius:10px; background:var(--bg-secondary); text-align:center;">
                <?php 
                    $ext = strtolower(pathinfo($teacher['aadhar_file'], PATHINFO_EXTENSION));
                    $docUrl = BASE_URL . "uploads/documents/" . $teacher['aadhar_file'];
                ?>
                <?php if (in_array($ext, ['jpg','jpeg','png','webp'])): ?>
                    <img src="<?= $docUrl ?>" style="max-width:100%; max-height:400px; border-radius:5px;">
                <?php else: ?>
                    <a href="<?= $docUrl ?>" target="_blank" class="btn btn-primary"><i class="fa-solid fa-file-pdf"></i> View Aadhaar PDF</a>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <p style="color:var(--danger)">Not uploaded</p>
            <?php endif; ?>
        </div>

        <div>
            <h4>Educational Certificate (+2/Degree)</h4>
            <?php if (!empty($teacher['certificate_file'])): ?>
            <div style="padding:10px; border:1px solid var(--border-color); border-radius:10px; background:var(--bg-secondary); text-align:center;">
                <?php 
                    $ext2 = strtolower(pathinfo($teacher['certificate_file'], PATHINFO_EXTENSION));
                    $docUrl2 = BASE_URL . "uploads/documents/" . $teacher['certificate_file'];
                ?>
                <?php if (in_array($ext2, ['jpg','jpeg','png','webp'])): ?>
                    <img src="<?= $docUrl2 ?>" style="max-width:100%; max-height:400px; border-radius:5px;">
                <?php else: ?>
                    <a href="<?= $docUrl2 ?>" target="_blank" class="btn btn-primary"><i class="fa-solid fa-file-pdf"></i> View Certificate PDF</a>
                <?php endif; ?>
            </div>
            <?php else: ?>
            <p style="color:var(--danger)">Not uploaded</p>
            <?php endif; ?>
        </div>
        
        <?php endif; ?>
    </div>
</div>

<script src="<?= BASE_URL ?>js/edusys_ocr.js"></script>
<script>
const ADMIN_HAS_SAVED_REPORT = <?= $ocrReport ? 'true' : 'false' ?>;
const ADMIN_HAS_DOCS = <?= $hasDocs ? 'true' : 'false' ?>;

document.addEventListener('DOMContentLoaded', function () {
    if (ADMIN_HAS_DOCS && !ADMIN_HAS_SAVED_REPORT) {
        runAdminOcrScan();
    }
});

async function runAdminOcrScan() {
    const aadharUrl = <?= json_encode(!empty($teacher['aadhar_file']) ? (BASE_URL . 'uploads/documents/' . $teacher['aadhar_file']) : '') ?>;
    const certUrl = <?= json_encode(!empty($teacher['certificate_file']) ? (BASE_URL . 'uploads/documents/' . $teacher['certificate_file']) : '') ?>;
    const expectedName = <?= json_encode($teacher['name'] ?? '') ?>;
    const expectedAadhaar = <?= json_encode($teacher['aadhar_number'] ?? '') ?>;
    const expectedQual = <?= json_encode($teacher['qualification'] ?? '') ?>;

    if (!aadharUrl && !certUrl) return;

    const btn = document.getElementById('adminRescanBtn');
    const prog = document.getElementById('adminOcrProgress');
    const st = document.getElementById('adminOcrStatusText');
    const bar = document.getElementById('adminOcrBar');
    const content = document.getElementById('adminOcrContent');
    if (btn) btn.disabled = true;
    if (prog) prog.style.display = 'block';

    try {
        let aadharRes = null;
        let certRes = null;

        if (aadharUrl) {
            aadharRes = await EduSysOCR.scanDocument(aadharUrl, {
                maxPages: 2,
                deepScan: true,
                onProgress: (p, m) => {
                    const sc = certUrl ? Math.round(p * 0.5) : p;
                    st.textContent = 'Aadhaar: ' + m;
                    bar.style.width = sc + '%';
                }
            });
        }

        if (certUrl) {
            certRes = await EduSysOCR.scanDocument(certUrl, {
                maxPages: 3,
                deepScan: true,
                onProgress: (p, m) => {
                    const sc = aadharUrl ? 50 + Math.round(p * 0.5) : p;
                    st.textContent = 'Certificate: ' + m;
                    bar.style.width = sc + '%';
                }
            });
        }

        const report = EduSysOCR.analyzeKycDocument(
            { aadharRes, certRes },
            { expectedName, expectedAadhaar, expectedQualification: expectedQual }
        );

        const combinedText = [
            aadharRes ? ('=== AADHAAR ===\n' + (aadharRes.text || '')) : '',
            certRes ? ('=== CERTIFICATE ===\n' + (certRes.text || '')) : ''
        ].filter(Boolean).join('\n\n');

        if (combinedText.trim().length >= 15) {
            st.textContent = 'Running verification analysis...';
            try {
                const aiRes = await EduSysOCR.requestAiAnalysis('verify_teacher.php?id=<?= $tid ?>', {
                    text: combinedText,
                    mode: 'kyc',
                    context: {
                        doc_type: 'Teacher KYC Documents',
                        expected_name: expectedName,
                        expected_aadhaar: expectedAadhaar,
                        expected_qualification: expectedQual
                    }
                });
                if (aiRes && aiRes.success && aiRes.analysis) {
                    report.ai_summary = aiRes.analysis.summary || '';
                }
            } catch (e) {}
        }

        const fd = new FormData();
        fd.append('action', 'save_ocr_analysis');
        fd.append('ocr_analysis_json', JSON.stringify(report));
        await fetch('verify_teacher.php?id=<?= $tid ?>', { method: 'POST', credentials: 'same-origin', body: fd });

        const verdictHtml = report.passed
            ? `<div class="alert alert-success" style="margin-bottom:10px;padding:10px 12px;font-size:0.84rem;"><i class="fa-solid fa-circle-check"></i> <strong>Documents Matched Profile</strong></div>`
            : `<div class="alert alert-danger" style="margin-bottom:10px;padding:10px 12px;font-size:0.84rem;"><strong><i class="fa-solid fa-triangle-exclamation"></i> Profile Mismatch / Invalid Document:</strong><ul style="margin:5px 0 0 18px;padding:0;">${(report.issues || []).map(x => `<li>${EduSysOCR.escapeHtml(x)}</li>`).join('')}</ul></div>`;

        const aadhaarLine = report.aadhaar_exact_match
            ? 'Matches Profile &amp; Valid'
            : (report.aadhaar_check && report.aadhaar_check.conflicting_number
                ? ('Mismatch (' + EduSysOCR.escapeHtml(report.aadhaar_check.conflicting_number) + ')')
                : 'Not Matched');

        content.innerHTML = verdictHtml + `
            <ul style="list-style:none;padding:0;margin:0;font-size:0.85rem;line-height:1.8;">
                <li><i class="fa-solid fa-${report.name_match_pct >= 60 ? 'check' : 'xmark'}" style="color:var(--${report.name_match_pct >= 60 ? 'success' : 'danger'})"></i> Profile Name Match: <strong>${report.name_match_pct}%</strong></li>
                <li><i class="fa-solid fa-eye" style="color:var(--primary)"></i> Document Clarity: <strong>${EduSysOCR.escapeHtml(report.clarity_label)} (${report.clarity_score}%)</strong></li>
                <li><i class="fa-solid fa-id-card" style="color:var(--${report.aadhaar_exact_match ? 'success' : 'danger'})"></i> Aadhaar Check: <strong>${aadhaarLine}</strong></li>
                <li><i class="fa-solid fa-graduation-cap" style="color:var(--primary)"></i> Qualification Match: <strong>${report.qualification_match_pct}%</strong></li>
            </ul>
            ${report.ai_summary ? `<div style="margin-top:10px;padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);font-size:0.82rem;"><strong><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Verification Summary:</strong> ${EduSysOCR.escapeHtml(report.ai_summary)}</div>` : ''}
            <details style="margin-top:10px;">
                <summary style="cursor:pointer;font-size:0.82rem;font-weight:600;color:var(--primary);">View Extracted Text</summary>
                <pre style="margin-top:6px;padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);white-space:pre-wrap;font-size:0.76rem;max-height:200px;overflow:auto;">${EduSysOCR.escapeHtml(combinedText.trim() || '(No readable text detected)')}</pre>
            </details>
        `;
    } catch (err) {
        content.innerHTML = '<div class="alert alert-error">' + EduSysOCR.escapeHtml(err.message || 'Verification failed') + '</div>';
    } finally {
        if (prog) prog.style.display = 'none';
        if (btn) btn.disabled = false;
    }
}
</script>

<?php require_once '../includes/footer.php'; ?>
