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
            $msg = '<div class="alert alert-success">Documents submitted successfully with automated OCR verification report! Please wait for admin approval.</div>';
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
                        <h3 style="margin:0;">Document Upload & In-Website OCR Verification</h3>
                        <p style="font-size: 0.85rem; color: var(--text-secondary); margin: 4px 0 0;">Uploaded documents are scanned & analyzed locally in your browser using multi-pass OCR before submission.</p>
                    </div>
                    <button type="button" id="runKycOcrBtn" class="btn btn-outline btn-sm" onclick="scanVerificationDocuments()">
                        <i class="fa-solid fa-magnifying-glass-chart"></i> Scan & Analyze Documents Now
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

            <!-- Live In-Page OCR Analysis Panel -->
            <div id="kycOcrPanel" style="grid-column: 1 / -1; display:none; padding:16px; border-radius:12px; background:var(--bg-secondary); border:1px solid var(--border-color);">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; margin-bottom:10px; flex-wrap:wrap;">
                    <h4 style="margin:0; font-size:0.98rem;"><i class="fa-solid fa-microchip" style="color:var(--primary);"></i> Live OCR Document Analysis</h4>
                    <span id="kycOcrBadge" class="badge badge-info" style="font-size:0.78rem;">Ready</span>
                </div>
                <div id="kycOcrProgressWrap" style="display:none; margin-bottom:12px;">
                    <div style="display:flex; justify-content:space-between; font-size:0.8rem; color:var(--text-secondary); margin-bottom:4px;">
                        <span id="kycOcrStatus">Initializing OCR...</span>
                        <span id="kycOcrPct">0%</span>
                    </div>
                    <div style="height:7px; background:var(--border-color); border-radius:99px; overflow:hidden;">
                        <div id="kycOcrBar" style="height:100%; width:0%; background:var(--primary); transition:width .2s;"></div>
                    </div>
                </div>
                <div id="kycOcrMetrics" style="display:grid; grid-template-columns:repeat(auto-fit, minmax(175px, 1fr)); gap:10px; margin-bottom:12px;"></div>
                <div id="kycOcrAiBox" style="display:none; padding:12px; border-radius:10px; background:var(--surface); border:1px solid var(--border-color); margin-bottom:12px; font-size:0.85rem;"></div>
                <details id="kycOcrTextDetails" style="display:none;">
                    <summary style="cursor:pointer; font-size:0.84rem; font-weight:600; color:var(--primary);">Inspect Extracted OCR Text</summary>
                    <pre id="kycOcrExtractedText" style="margin-top:8px; padding:12px; border-radius:8px; background:var(--surface); border:1px solid var(--border-color); white-space:pre-wrap; font-size:0.78rem; max-height:220px; overflow:auto;"></pre>
                </details>
            </div>
            
            <div class="form-group" style="grid-column: 1 / -1; margin-top: 20px;">
                <button type="submit" class="btn btn-primary btn-lg" style="width: 100%;"><i class="fa-solid fa-paper-plane"></i> Submit for Verification</button>
            </div>
            <?php else: ?>
            <?php $savedOcr = parseTeacherOcrAnalysis($teacher['ocr_analysis'] ?? ''); ?>
            <?php if ($savedOcr): ?>
            <div class="form-group" style="grid-column: 1 / -1; padding:16px; border-radius:12px; background:var(--bg-secondary); border:1px solid var(--border-color);">
                <h4 style="margin:0 0 8px;"><i class="fa-solid fa-microchip" style="color:var(--primary);"></i> Submitted OCR Verification Summary</h4>
                <div style="display:flex; flex-wrap:wrap; gap:12px; font-size:0.84rem;">
                    <span><strong>Name Match:</strong> <?= (int)($savedOcr['name_match_pct'] ?? 0) ?>%</span>
                    <span><strong>Clarity:</strong> <?= htmlspecialchars($savedOcr['clarity_label'] ?? 'N/A') ?> (<?= (int)($savedOcr['clarity_score'] ?? 0) ?>%)</span>
                    <span><strong>OCR Confidence:</strong> <?= (int)($savedOcr['confidence'] ?? 0) ?>%</span>
                    <span><strong>Aadhaar Checksum:</strong> <?= !empty($savedOcr['aadhaar_input_valid']) || !empty($savedOcr['aadhaar_verhoeff_detected']) ? '<span style="color:var(--success)">Valid</span>' : '<span style="color:var(--warning)">Needs Review</span>' ?></span>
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

function onKycDocSelected() {
    const a = document.getElementById('aadhar_doc_input')?.files?.[0];
    const c = document.getElementById('certificate_doc_input')?.files?.[0];
    if (a || c) {
        scanVerificationDocuments();
    }
}

async function scanVerificationDocuments() {
    const aFile = document.getElementById('aadhar_doc_input')?.files?.[0];
    const cFile = document.getElementById('certificate_doc_input')?.files?.[0];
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
    const metricsEl = document.getElementById('kycOcrMetrics');
    const aiBox = document.getElementById('kycOcrAiBox');
    const textDetails = document.getElementById('kycOcrTextDetails');
    const textPre = document.getElementById('kycOcrExtractedText');
    const btn = document.getElementById('runKycOcrBtn');

    panel.style.display = 'block';
    progWrap.style.display = 'block';
    badgeEl.textContent = 'Scanning...';
    if (btn) btn.disabled = true;

    try {
        let combinedText = '';
        let confidences = [];
        let clarities = [];
        let methods = [];

        if (aFile) {
            const r1 = await EduSysOCR.scanDocument(aFile, {
                maxPages: 2,
                onProgress: (p, m) => {
                    const scaled = cFile ? Math.round(p * 0.5) : p;
                    statusEl.textContent = 'Aadhaar: ' + m;
                    pctEl.textContent = scaled + '%';
                    barEl.style.width = scaled + '%';
                }
            });
            combinedText += '=== AADHAAR DOCUMENT ===\n' + r1.text + '\n\n';
            confidences.push(r1.confidence);
            clarities.push(r1.clarity);
            methods.push(r1.method);
        }

        if (cFile) {
            const r2 = await EduSysOCR.scanDocument(cFile, {
                maxPages: 3,
                onProgress: (p, m) => {
                    const scaled = aFile ? 50 + Math.round(p * 0.5) : p;
                    statusEl.textContent = 'Certificate: ' + m;
                    pctEl.textContent = scaled + '%';
                    barEl.style.width = scaled + '%';
                }
            });
            combinedText += '=== CERTIFICATE DOCUMENT ===\n' + r2.text;
            confidences.push(r2.confidence);
            clarities.push(r2.clarity);
            methods.push(r2.method);
        }

        const avgConf = Math.round(confidences.reduce((s, v) => s + v, 0) / Math.max(1, confidences.length));
        const avgClarityScore = Math.round(clarities.reduce((s, c) => s + (c ? c.score : 0), 0) / Math.max(1, clarities.length));
        const clarityLabel = avgClarityScore >= 78 ? 'Sharp' : (avgClarityScore >= 58 ? 'Good' : (avgClarityScore >= 40 ? 'Fair' : 'Blurry'));

        const expectedAadhaar = document.querySelector('input[name="aadhar_number"]')?.value || '';
        const expectedQual = document.querySelector('input[name="qualification"]')?.value || '';

        const report = EduSysOCR.analyzeKycDocument(
            { text: combinedText, confidence: avgConf, clarity: { score: avgClarityScore, label: clarityLabel }, method: methods.join(' + ') },
            { expectedName: KYC_EXPECTED_NAME, expectedAadhaar, expectedQualification: expectedQual }
        );

        document.getElementById('ocr_analysis_json').value = JSON.stringify(report);
        badgeEl.textContent = 'OCR Complete (' + avgConf + '% conf)';
        badgeEl.className = avgConf >= 65 ? 'badge badge-success' : 'badge badge-warning';

        const aadhaarStatus = report.aadhaar_exact_match
            ? '<span style="color:var(--success);font-weight:700;">Exact Match & Valid</span>'
            : (report.aadhaar_verhoeff_detected
                ? '<span style="color:var(--success);font-weight:700;">Valid (' + EduSysOCR.escapeHtml(report.aadhaar_detected) + ')</span>'
                : (report.aadhaar_input_valid ? '<span style="color:var(--warning);font-weight:600;">Input Valid / Scan Unclear</span>' : '<span style="color:var(--danger);font-weight:600;">Verify Number</span>'));

        metricsEl.innerHTML = `
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.75rem;color:var(--text-secondary);">Name Match</div>
                <div style="font-size:1.05rem;font-weight:700;color:${report.name_match_pct >= 70 ? 'var(--success)' : 'var(--warning)'};">${report.name_match_pct}%</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.75rem;color:var(--text-secondary);">Document Clarity</div>
                <div style="font-size:1.05rem;font-weight:700;">${EduSysOCR.escapeHtml(report.clarity_label)} (${report.clarity_score}%)</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.75rem;color:var(--text-secondary);">Aadhaar Validation</div>
                <div style="font-size:0.86rem;margin-top:2px;">${aadhaarStatus}</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.75rem;color:var(--text-secondary);">Qualification Match</div>
                <div style="font-size:1.05rem;font-weight:700;">${report.qualification_match_pct}%</div>
            </div>
        `;

        textPre.textContent = combinedText.trim() || '(No readable text extracted — please upload a clearer, brighter photo or PDF)';
        textDetails.style.display = 'block';

        // Request server AI analysis on extracted OCR text inside the page
        if (combinedText.trim().length >= 15) {
            aiBox.style.display = 'block';
            aiBox.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Running in-website AI verification analysis...';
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
                    document.getElementById('ocr_analysis_json').value = JSON.stringify(report);
                    const gapsHtml = (aiRes.analysis.gaps || []).length
                        ? '<div style="margin-top:6px;color:var(--warning);"><strong>Review Notes:</strong> ' + aiRes.analysis.gaps.map(EduSysOCR.escapeHtml).join(' | ') + '</div>'
                        : '';
                    aiBox.innerHTML = '<strong><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> AI Analysis (' + EduSysOCR.escapeHtml(aiRes.analysis.model || 'local') + '):</strong> '
                        + EduSysOCR.escapeHtml(aiRes.analysis.summary) + gapsHtml;
                } else {
                    aiBox.style.display = 'none';
                }
            } catch (e) {
                aiBox.style.display = 'none';
            }
        }
    } catch (err) {
        badgeEl.textContent = 'Scan Error';
        badgeEl.className = 'badge badge-danger';
        statusEl.textContent = err.message || 'OCR failed';
    } finally {
        progWrap.style.display = 'none';
        if (btn) btn.disabled = false;
    }
}
</script>

<?php require_once '../includes/footer.php'; ?>
