<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/ocr_helper.php';
requireRole('teacher');

$user_id = $_SESSION['user_id'];
ensureTeacherOcrColumn($conn);
handleOcrAiPostRequest($conn, 'teacher', $_SESSION['name'] ?? 'Teacher', $user_id);

$teacher = $conn->query("SELECT * FROM teachers WHERE user_id = $user_id")->fetch_assoc();

if (!$teacher) {
    echo "Teacher record not found.";
    exit;
}

$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aadhar_number = $conn->real_escape_string(trim($_POST['aadhar_number'] ?? ''));
    $address = $conn->real_escape_string(trim($_POST['address'] ?? ''));
    $specialization = $conn->real_escape_string(trim($_POST['specialization'] ?? ''));
    $qualification = $conn->real_escape_string(trim($_POST['qualification'] ?? ''));
    $experience_years = (int)($_POST['experience_years'] ?? 0);
    $phone = $conn->real_escape_string(trim($_POST['phone'] ?? ''));
    $rawOcrJson = trim((string)($_POST['ocr_analysis_json'] ?? ''));
    $ocrDecoded = parseTeacherOcrAnalysis($rawOcrJson);
    $ocrJsonSql = $ocrDecoded ? ("'" . $conn->real_escape_string(json_encode($ocrDecoded, JSON_UNESCAPED_UNICODE)) . "'") : "ocr_analysis";
    
    $upload_dir = __DIR__ . '/../uploads/documents/';
    if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
    
    $aadhar_file = $teacher['aadhar_file'];
    $certificate_file = $teacher['certificate_file'];
    
    if (isset($_FILES['aadhar_doc']) && $_FILES['aadhar_doc']['error'] == UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['aadhar_doc']['name'], PATHINFO_EXTENSION));
        $aadhar_file = 'aadhar_' . $user_id . '_' . time() . '.' . $ext;
        move_uploaded_file($_FILES['aadhar_doc']['tmp_name'], $upload_dir . $aadhar_file);
    }
    
    if (isset($_FILES['certificate_doc']) && $_FILES['certificate_doc']['error'] == UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['certificate_doc']['name'], PATHINFO_EXTENSION));
        $certificate_file = 'cert_' . $user_id . '_' . time() . '.' . $ext;
        move_uploaded_file($_FILES['certificate_doc']['tmp_name'], $upload_dir . $certificate_file);
    }
    
    if (!empty($aadhar_number) && !empty($address) && $aadhar_file && $certificate_file) {
        if (!verifyAadhaarVerhoeffPhp($aadhar_number)) {
            $msg = '<div class="alert alert-danger">Invalid Aadhaar number: 12-digit checksum verification failed. Please enter your genuine Aadhaar number.</div>';
        } elseif (!$ocrDecoded || empty($ocrDecoded['passed'])) {
            $issuesTxt = !empty($ocrDecoded['issues']) && is_array($ocrDecoded['issues'])
                ? implode(' ', array_map('htmlspecialchars', $ocrDecoded['issues']))
                : 'Uploaded documents did not match your profile Name and Aadhaar number.';
            $msg = '<div class="alert alert-danger"><strong>Submission Blocked:</strong> ' . $issuesTxt . '</div>';
        } else {
            // Submit for verification
            $status = 'submitted';
            $sql = "UPDATE teachers SET 
                aadhar_number='$aadhar_number', 
                address='$address', 
                specialization='$specialization',
                qualification='$qualification',
                experience_years=$experience_years,
                phone='$phone',
                aadhar_file='$aadhar_file', 
                certificate_file='$certificate_file', 
                ocr_analysis=$ocrJsonSql,
                verification_status='$status' 
                WHERE user_id=$user_id";
                
            if ($conn->query($sql)) {
                $msg = '<div class="alert alert-success">Documents submitted successfully and matched with your profile! Please wait for admin approval.</div>';
                $teacher['verification_status'] = 'submitted';
                $teacher['aadhar_number'] = $aadhar_number;
                $teacher['address'] = $address;
                $teacher['specialization'] = $specialization;
                $teacher['qualification'] = $qualification;
                $teacher['experience_years'] = $experience_years;
                $teacher['phone'] = $phone;
                if ($ocrDecoded) {
                    $teacher['ocr_analysis'] = json_encode($ocrDecoded, JSON_UNESCAPED_UNICODE);
                }
            } else {
                $msg = '<div class="alert alert-danger">Error saving data.</div>';
            }
        }
    } else {
        $msg = '<div class="alert alert-warning">Please fill all fields and upload documents.</div>';
    }
}

require_once '../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Instructor Verification</h1>
        <p>Complete your profile and upload documents to get verified and start teaching.</p>
    </div>
</div>

<?= $msg ?>

<?php if ($teacher['verification_status'] === 'verified'): ?>
    <div class="alert alert-success">
        <i class="fa-solid fa-check-circle"></i> Your profile is completely verified by the administrators. You can now take classes.
    </div>
<?php elseif ($teacher['verification_status'] === 'submitted'): ?>
    <div class="alert alert-info">
        <i class="fa-solid fa-clock"></i> Your documents are currently under review by our team. You'll be notified once verified.
    </div>
<?php elseif ($teacher['verification_status'] === 'rejected'): ?>
    <div class="alert alert-danger">
        <i class="fa-solid fa-times-circle"></i> Your verification request was rejected. Please update your details and submit valid documents.
    </div>
<?php else: ?>
    <div class="alert alert-warning">
        <i class="fa-solid fa-triangle-exclamation"></i> You must complete this verification process before you can access most features or take active classes.
    </div>
<?php endif; ?>

<div class="form-card" style="max-width: 800px; margin: 0 auto; padding: 30px;">
    <h3>Teacher Details</h3>
    <form method="POST" enctype="multipart/form-data">
        <div class="form-grid">
            <div class="form-group">
                <label>Aadhaar Number *</label>
                <input type="text" name="aadhar_number" class="form-control" value="<?= htmlspecialchars($teacher['aadhar_number'] ?? '') ?>" <?= $teacher['verification_status'] === 'submitted' ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group">
                <label>Phone Number *</label>
                <input type="text" name="phone" class="form-control" value="<?= htmlspecialchars($teacher['phone'] ?? '') ?>" <?= $teacher['verification_status'] === 'submitted' ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group">
                <label>Qualification *</label>
                <input type="text" name="qualification" class="form-control" value="<?= htmlspecialchars($teacher['qualification'] ?? '') ?>" <?= $teacher['verification_status'] === 'submitted' ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group">
                <label>Specialization *</label>
                <input type="text" name="specialization" class="form-control" value="<?= htmlspecialchars($teacher['specialization'] ?? '') ?>" <?= $teacher['verification_status'] === 'submitted' ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group">
                <label>Experience (Years) *</label>
                <input type="number" name="experience_years" class="form-control" value="<?= htmlspecialchars($teacher['experience_years'] ?? '') ?>" <?= $teacher['verification_status'] === 'submitted' ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group" style="grid-column: 1 / -1;">
                <label>Full Address *</label>
                <textarea name="address" class="form-control" rows="3" <?= $teacher['verification_status'] === 'submitted' ? 'readonly' : 'required' ?>><?= htmlspecialchars($teacher['address'] ?? '') ?></textarea>
            </div>
            
            <?php if ($teacher['verification_status'] !== 'submitted'): ?>
            <div class="form-group" style="grid-column: 1 / -1; padding-top:15px; border-top: 1px solid var(--border-color);">
                <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                    <div>
                        <h3 style="margin:0;">Verification Documents</h3>
                        <p style="font-size: 0.85rem; color: var(--text-secondary); margin: 4px 0 0;">Uploaded documents are verified against your Profile Name &amp; Aadhaar before submission.</p>
                    </div>
                    <button type="button" id="runKycOcrBtn" class="btn btn-outline btn-sm" onclick="scanVerificationDocuments()">
                        <i class="fa-solid fa-magnifying-glass-chart"></i> Verify Documents Now
                    </button>
                </div>
            </div>
            
            <div class="form-group">
                <label>Aadhaar Card (PDF/Image) *</label>
                <input type="file" name="aadhar_doc" id="aadhar_doc_input" class="form-control" accept=".pdf, .jpg, .jpeg, .png, .webp" required onchange="onKycDocSelected()">
            </div>
            <div class="form-group">
                <label>+2 / Degree Certificate (PDF/Image) *</label>
                <input type="file" name="certificate_doc" id="certificate_doc_input" class="form-control" accept=".pdf, .jpg, .jpeg, .png, .webp" required onchange="onKycDocSelected()">
            </div>

            <input type="hidden" name="ocr_analysis_json" id="ocr_analysis_json" value="">

            <!-- Live Document Verification Analysis Panel -->
            <div id="kycOcrPanel" style="grid-column: 1 / -1; display:none; padding:16px; border-radius:12px; background:var(--bg-secondary); border:1px solid var(--border-color);">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; margin-bottom:10px; flex-wrap:wrap;">
                    <h4 style="margin:0; font-size:0.98rem;"><i class="fa-solid fa-shield-halved" style="color:var(--primary);"></i> Verification Report</h4>
                    <span id="kycOcrBadge" class="badge badge-info" style="font-size:0.78rem;">Ready</span>
                </div>
                <div id="kycOcrProgressWrap" style="display:none; margin-bottom:12px;">
                    <div style="display:flex; justify-content:space-between; font-size:0.8rem; color:var(--text-secondary); margin-bottom:4px;">
                        <span id="kycOcrStatus">Verifying documents...</span>
                        <span id="kycOcrPct">0%</span>
                    </div>
                    <div style="height:7px; background:var(--border-color); border-radius:99px; overflow:hidden;">
                        <div id="kycOcrBar" style="height:100%; width:0%; background:var(--primary); transition:width .2s;"></div>
                    </div>
                </div>
                <div id="kycOcrVerdict" style="margin-bottom:10px; display:none;"></div>
                <div id="kycOcrMetrics" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(175px, 1fr)); gap:10px; margin-bottom:12px;"></div>
                <div id="kycOcrAiBox" style="display:none; padding:12px; border-radius:10px; background:var(--surface); border:1px solid var(--border-color); margin-bottom:12px; font-size:0.85rem;"></div>
                <details id="kycOcrTextDetails" style="display:none;">
                    <summary style="cursor:pointer; font-size:0.84rem; font-weight:600; color:var(--primary);">Inspect Extracted Text</summary>
                    <pre id="kycOcrExtractedText" style="margin-top:8px; padding:12px; border-radius:8px; background:var(--surface); border:1px solid var(--border-color); white-space:pre-wrap; font-size:0.78rem; max-height:220px; overflow:auto;"></pre>
                </details>
            </div>
            
            <div class="form-group" style="grid-column: 1 / -1; margin-top: 20px;">
                <button type="submit" id="kycSubmitBtn" class="btn btn-primary btn-lg" style="width: 100%;" onclick="return validateKycSubmitBeforeSend();"><i class="fa-solid fa-paper-plane"></i> Submit for Verification</button>
            </div>
            <?php else: ?>
            <?php $savedOcr = parseTeacherOcrAnalysis($teacher['ocr_analysis'] ?? ''); ?>
            <?php if ($savedOcr): ?>
            <div class="form-group" style="grid-column: 1 / -1; padding:16px; border-radius:12px; background:var(--bg-secondary); border:1px solid var(--border-color);">
                <h4 style="margin:0 0 8px;"><i class="fa-solid fa-shield-halved" style="color:var(--primary);"></i> Submitted Verification Summary</h4>
                <div style="display:flex; flex-wrap:wrap; gap:12px; font-size:0.84rem;">
                    <span><strong>Profile Match:</strong> <?= !empty($savedOcr['passed']) ? '<span style="color:var(--success)">Verified</span>' : '<span style="color:var(--danger)">Mismatch</span>' ?></span>
                    <span><strong>Name Match:</strong> <?= (int)($savedOcr['name_match_pct'] ?? 0) ?>%</span>
                    <span><strong>Clarity:</strong> <?= htmlspecialchars($savedOcr['clarity_label'] ?? 'N/A') ?> (<?= (int)($savedOcr['clarity_score'] ?? 0) ?>%)</span>
                    <span><strong>Aadhaar Match:</strong> <?= !empty($savedOcr['aadhaar_exact_match']) ? '<span style="color:var(--success)">Valid</span>' : '<span style="color:var(--danger)">Mismatch</span>' ?></span>
                </div>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </form>
</div>

<script src="<?= BASE_URL ?>js/edusys_ocr.js"></script>
<script>
const KYC_EXPECTED_NAME = <?= json_encode($_SESSION['name'] ?? '') ?>;
let _kycScanRunning = false;
let _lastKycReport = null;

function validateKycSubmitBeforeSend() {
    if (_kycScanRunning) {
        alert('Please wait for document verification to finish.');
        return false;
    }
    if (!_lastKycReport) {
        alert('Please select both documents and wait for verification to complete before submitting.');
        return false;
    }
    if (!_lastKycReport.passed) {
        alert('Submission blocked: uploaded documents do not match your profile details. Please upload valid documents matching your Name and Aadhaar number.');
        return false;
    }
    return true;
}

function onKycDocSelected() {
    const a = document.getElementById('aadhar_doc_input')?.files?.[0];
    const c = document.getElementById('certificate_doc_input')?.files?.[0];
    if (a || c) {
        scanVerificationDocuments();
    }
}

async function scanVerificationDocuments() {
    const aFile = document.getElementById('aadhar_doc_input')?.files?.[0] || null;
    const cFile = document.getElementById('certificate_doc_input')?.files?.[0] || null;
    if (!aFile && !cFile) {
        alert('Please select at least one document file first.');
        return;
    }

    const panel = document.getElementById('kycOcrPanel');
    const progWrap = document.getElementById('kycOcrProgressWrap');
    const statusEl = document.getElementById('kycOcrStatus');
    const pctEl = document.getElementById('kycOcrPct');
    const barEl = document.getElementById('kycOcrBar');
    const badgeEl = document.getElementById('kycOcrBadge');
    const verdictEl = document.getElementById('kycOcrVerdict');
    const metricsEl = document.getElementById('kycOcrMetrics');
    const aiBox = document.getElementById('kycOcrAiBox');
    const textDetails = document.getElementById('kycOcrTextDetails');
    const textPre = document.getElementById('kycOcrExtractedText');
    const btn = document.getElementById('runKycOcrBtn');

    _kycScanRunning = true;
    panel.style.display = 'block';
    progWrap.style.display = 'block';
    badgeEl.textContent = 'Verifying...';
    badgeEl.className = 'badge badge-info';
    if (btn) btn.disabled = true;

    try {
        let aadharRes = null;
        let certRes = null;

        if (aFile) {
            aadharRes = await EduSysOCR.scanDocument(aFile, {
                maxPages: 2,
                deepScan: true,
                onProgress: (p, m) => {
                    const scaled = cFile ? Math.round(p * 0.5) : p;
                    statusEl.textContent = 'Aadhaar: ' + m;
                    pctEl.textContent = scaled + '%';
                    barEl.style.width = scaled + '%';
                }
            });
        }

        if (cFile) {
            certRes = await EduSysOCR.scanDocument(cFile, {
                maxPages: 3,
                deepScan: true,
                onProgress: (p, m) => {
                    const scaled = aFile ? 50 + Math.round(p * 0.5) : p;
                    statusEl.textContent = 'Certificate: ' + m;
                    pctEl.textContent = scaled + '%';
                    barEl.style.width = scaled + '%';
                }
            });
        }

        const expectedAadhaar = document.querySelector('input[name="aadhar_number"]')?.value || '';
        const expectedQual = document.querySelector('input[name="qualification"]')?.value || '';

        const report = EduSysOCR.analyzeKycDocument(
            { aadharRes, certRes },
            { expectedName: KYC_EXPECTED_NAME, expectedAadhaar, expectedQualification: expectedQual }
        );
        _lastKycReport = report;
        document.getElementById('ocr_analysis_json').value = JSON.stringify(report);

        badgeEl.textContent = report.passed ? 'Profile Matched (' + report.confidence + '%)' : 'Mismatch Detected';
        badgeEl.className = report.passed ? 'badge badge-success' : 'badge badge-danger';

        verdictEl.style.display = 'block';
        if (report.passed) {
            verdictEl.innerHTML = `<div class="alert alert-success" style="margin:0;"><i class="fa-solid fa-circle-check"></i> Uploaded Aadhaar &amp; Certificate verified against your profile Name &amp; Aadhaar number.</div>`;
        } else {
            verdictEl.innerHTML = `<div class="alert alert-danger" style="margin:0;"><strong><i class="fa-solid fa-triangle-exclamation"></i> Verification Failed:</strong><ul style="margin:6px 0 0 18px;padding:0;font-size:0.84rem;">`
                + (report.issues || []).map(x => `<li>${EduSysOCR.escapeHtml(x)}</li>`).join('') + '</ul></div>';
        }

        const aadhaarStatus = report.aadhaar_exact_match
            ? '<span style="color:var(--success);font-weight:700;">Matched &amp; Valid</span>'
            : (report.aadhaar_check && report.aadhaar_check.conflicting_number
                ? '<span style="color:var(--danger);font-weight:700;">Conflict (' + EduSysOCR.escapeHtml(report.aadhaar_check.conflicting_number) + ')</span>'
                : '<span style="color:var(--danger);font-weight:700;">Not Matched</span>');

        metricsEl.innerHTML = `
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.75rem;color:var(--text-secondary);">Profile Name Match</div>
                <div style="font-size:1.05rem;font-weight:700;color:${report.name_match_pct >= 60 ? 'var(--success)' : 'var(--danger)'};">${report.name_match_pct}%</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.75rem;color:var(--text-secondary);">Document Clarity</div>
                <div style="font-size:1.05rem;font-weight:700;">${EduSysOCR.escapeHtml(report.clarity_label)} (${report.clarity_score}%)</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.75rem;color:var(--text-secondary);">Aadhaar Match</div>
                <div style="font-size:0.86rem;margin-top:2px;">${aadhaarStatus}</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.75rem;color:var(--text-secondary);">Qualification Match</div>
                <div style="font-size:1.05rem;font-weight:700;">${report.qualification_match_pct}%</div>
            </div>
        `;

        const combinedText = [
            aadharRes ? ('=== AADHAAR ===\n' + (aadharRes.text || '')) : '',
            certRes ? ('=== CERTIFICATE ===\n' + (certRes.text || '')) : ''
        ].filter(Boolean).join('\n\n');

        textPre.textContent = combinedText.trim() || '(No readable text detected — document rejected as unreadable/unrelated)';
        textDetails.style.display = 'block';

        if (combinedText.trim().length >= 15) {
            aiBox.style.display = 'block';
            aiBox.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Running document verification analysis...';
            try {
                const aiRes = await EduSysOCR.requestAiAnalysis('verify.php', {
                    text: combinedText,
                    mode: 'kyc',
                    context: {
                        doc_type: 'Teacher Aadhaar & Qualification Certificate',
                        expected_name: KYC_EXPECTED_NAME,
                        expected_aadhaar: expectedAadhaar ? ('**** **** ' + expectedAadhaar.replace(/\D/g, '').slice(-4)) : '',
                        expected_qualification: expectedQual
                    }
                });
                if (aiRes && aiRes.success && aiRes.analysis) {
                    report.ai_summary = aiRes.analysis.summary || '';
                    report.ai_key_points = aiRes.analysis.key_points || [];
                    report.ai_gaps = aiRes.analysis.gaps || [];
                    _lastKycReport = report;
                    document.getElementById('ocr_analysis_json').value = JSON.stringify(report);
                    const gapsHtml = (aiRes.analysis.gaps || []).length
                        ? '<div style="margin-top:6px;color:var(--warning);"><strong>Review Notes:</strong> ' + aiRes.analysis.gaps.map(EduSysOCR.escapeHtml).join(' | ') + '</div>'
                        : '';
                    aiBox.innerHTML = '<strong><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Verification Analysis:</strong> '
                        + EduSysOCR.escapeHtml(aiRes.analysis.summary) + gapsHtml;
                } else {
                    aiBox.style.display = 'none';
                }
            } catch (e) {
                aiBox.style.display = 'none';
            }
        }
    } catch (err) {
        badgeEl.textContent = 'Check Error';
        badgeEl.className = 'badge badge-danger';
        statusEl.textContent = err.message || 'Verification failed';
    } finally {
        _kycScanRunning = false;
        progWrap.style.display = 'none';
        if (btn) btn.disabled = false;
    }
}
</script>

<?php require_once '../includes/footer.php'; ?>
