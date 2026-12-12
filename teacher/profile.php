<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['ocr_ai_analyze', 'save_ocr_analysis'], true)) {
    require_once '../includes/auth.php';
    require_once '../config/db.php';
    require_once '../includes/ocr_helper.php';
    requireRole('teacher');
    ensureTeacherOcrColumn($conn);
    $uidAjax = (int)($_SESSION['user_id'] ?? 0);

    if (($_POST['action'] ?? '') === 'ocr_ai_analyze') {
        handleOcrAiPostRequest($conn, 'teacher', $_SESSION['name'] ?? 'Teacher', $uidAjax);
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    $decoded = parseTeacherOcrAnalysis((string)($_POST['ocr_analysis_json'] ?? ''));
    if (!$decoded) {
        echo json_encode(['success' => false, 'msg' => 'Invalid OCR payload']);
        exit;
    }
    $esc = $conn->real_escape_string(json_encode($decoded, JSON_UNESCAPED_UNICODE));
    $ok = $conn->query("UPDATE teachers SET ocr_analysis='$esc' WHERE user_id=$uidAjax");
    echo json_encode(['success' => (bool)$ok]);
    exit;
}

require_once '../includes/header.php';
require_once '../includes/ocr_helper.php';
requireRole('teacher');
ensureTeacherOcrColumn($conn);
$uid     = $_SESSION['user_id'];
$teacher = $conn->query("SELECT t.* FROM teachers t WHERE t.user_id=$uid")->fetch_assoc();
$tid     = $teacher['id'];
$msg     = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'update_profile') {
        $qual  = trim($_POST['qualification']);
        $spec  = trim($_POST['specialization']);
        $phone = trim($_POST['phone']);
        $addr  = trim($_POST['address']);
        $exp   = (int)$_POST['experience_years'];
        $name  = trim($_POST['name']);
        $gender= $_POST['gender'];

        // Handle avatar upload
        handleAvatarUpload($conn, $uid);

        $conn->query("UPDATE users SET name='".mysqli_real_escape_string($conn,$name)."' WHERE id=$uid");
        $stmt = $conn->prepare("UPDATE teachers SET qualification=?, specialization=?, phone=?, address=?, gender=?, experience_years=? WHERE id=?");
        $stmt->bind_param('sssssii', $qual, $spec, $phone, $addr, $gender, $exp, $tid);
        $stmt->execute();
        $_SESSION['name'] = $name;
        $msg = '<div class="alert alert-success">Profile updated!</div>';
        $teacher = $conn->query("SELECT t.* FROM teachers t WHERE t.user_id=$uid")->fetch_assoc();
    } elseif ($action === 'update_verification') {
        $aadharNum = $conn->real_escape_string(trim((string)($_POST['aadhar_number'] ?? ($teacher['aadhar_number'] ?? ''))));
        $uploadDir = __DIR__ . '/../uploads/documents/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

        $aadharFile = $teacher['aadhar_file'] ?? '';
        $certFile   = $teacher['certificate_file'] ?? '';
        $hasNewUpload = false;

        if (isset($_FILES['aadhar_doc']) && $_FILES['aadhar_doc']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['aadhar_doc']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
                $aadharFile = 'aadhar_' . $uid . '_' . time() . '.' . $ext;
                move_uploaded_file($_FILES['aadhar_doc']['tmp_name'], $uploadDir . $aadharFile);
                $hasNewUpload = true;
            }
        }
        if (isset($_FILES['certificate_doc']) && $_FILES['certificate_doc']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['certificate_doc']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
                $certFile = 'cert_' . $uid . '_' . time() . '.' . $ext;
                move_uploaded_file($_FILES['certificate_doc']['tmp_name'], $uploadDir . $certFile);
                $hasNewUpload = true;
            }
        }

        $ocrDecoded = parseTeacherOcrAnalysis((string)($_POST['ocr_analysis_json'] ?? ''));

        if ($hasNewUpload) {
            if (!verifyAadhaarVerhoeffPhp($aadharNum)) {
                $msg = '<div class="alert alert-danger">Cannot save verification documents: entered Aadhaar number is invalid (checksum check failed).</div>';
            } elseif (!$ocrDecoded || empty($ocrDecoded['passed'])) {
                $issuesList = !empty($ocrDecoded['issues']) && is_array($ocrDecoded['issues'])
                    ? implode(' ', array_map('htmlspecialchars', $ocrDecoded['issues']))
                    : 'Uploaded documents must be scanned and match your profile Name & Aadhaar before saving.';
                $msg = '<div class="alert alert-danger"><strong>Verification Failed:</strong> ' . $issuesList . '</div>';
            }
        }

        if (!$msg) {
            $ocrSql = $ocrDecoded ? ("'" . $conn->real_escape_string(json_encode($ocrDecoded, JSON_UNESCAPED_UNICODE)) . "'") : "ocr_analysis";
            $newStatusSql = '';
            if ($hasNewUpload && ($teacher['verification_status'] ?? '') !== 'verified') {
                $newStatusSql = ", verification_status='submitted'";
            }

            $sqlUpd = "UPDATE teachers SET
                aadhar_number='$aadharNum',
                aadhar_file='" . $conn->real_escape_string($aadharFile) . "',
                certificate_file='" . $conn->real_escape_string($certFile) . "',
                ocr_analysis=$ocrSql
                $newStatusSql
                WHERE id=$tid";

            if ($conn->query($sqlUpd)) {
                $msg = '<div class="alert alert-success">Verification documents saved and matched with your profile!</div>';
                $teacher = $conn->query("SELECT t.* FROM teachers t WHERE t.user_id=$uid")->fetch_assoc();
            } else {
                $msg = '<div class="alert alert-danger">Could not update verification details.</div>';
            }
        }
    }
}

$user = $conn->query("SELECT * FROM users WHERE id=$uid")->fetch_assoc();
$savedOcr = parseTeacherOcrAnalysis($teacher['ocr_analysis'] ?? '');
$savedGate = evaluateKycVerificationGate(array_merge($teacher, ['name' => $user['name'] ?? '']), $savedOcr);
$verStatus = $teacher['verification_status'] ?? 'pending_submission';
$verBadge = $verStatus === 'verified' ? 'badge-success' : ($verStatus === 'submitted' ? 'badge-info' : ($verStatus === 'rejected' ? 'badge-danger' : 'badge-warning'));
?>
<div class="page-header"><div><h1>My Profile</h1><p>Manage your personal and professional information</p></div></div>
<?= $msg ?>

<div class="charts-grid">
    <div class="form-card" style="grid-column:1/-1;">
        <form method="POST" enctype="multipart/form-data"><input type="hidden" name="action" value="update_profile">
            <div style="display:flex;align-items:center;gap:24px;margin-bottom:28px;padding-bottom:22px;border-bottom:1px solid var(--shadow-dark);">
                <?= renderProfileAvatarPicker($user['avatar'] ?? '', $user['name']) ?>
                <div>
                    <h3 style="margin:0 0 4px;"><?= htmlspecialchars($user['name']) ?></h3>
                    <p style="color:var(--text-secondary);font-size:0.85rem;margin:0;"><?= htmlspecialchars($user['email']) ?></p>
                    <span class="badge-pill <?= $teacher['approval_status']==='approved'?'badge-success':'badge-warning' ?>" style="margin-top:8px;display:inline-block;"><?= ucfirst($teacher['approval_status']) ?></span>
                </div>
            </div>

            <div class="form-grid">
                <div class="form-group"><label>Full Name *</label><input name="name" class="form-control" value="<?= htmlspecialchars($user['name']) ?>" required></div>
                <div class="form-group"><label>Phone</label><input name="phone" class="form-control" value="<?= htmlspecialchars($teacher['phone'] ?? '') ?>"></div>
                <div class="form-group"><label>Qualification</label><input name="qualification" class="form-control" value="<?= htmlspecialchars($teacher['qualification'] ?? '') ?>" placeholder="e.g. M.Sc Mathematics"></div>
                <div class="form-group"><label>Specialization</label><input name="specialization" class="form-control" value="<?= htmlspecialchars($teacher['specialization'] ?? '') ?>" placeholder="e.g. Mathematics, Physics"></div>
                <div class="form-group"><label>Experience (Years)</label><input name="experience_years" type="number" class="form-control" value="<?= $teacher['experience_years'] ?? 0 ?>"></div>
                <div class="form-group"><label>Gender</label>
                    <select name="gender" class="form-control">
                        <option value="male"   <?= ($teacher['gender']??'') === 'male'   ? 'selected' : '' ?>>Male</option>
                        <option value="female" <?= ($teacher['gender']??'') === 'female' ? 'selected' : '' ?>>Female</option>
                        <option value="other"  <?= ($teacher['gender']??'') === 'other'  ? 'selected' : '' ?>>Other</option>
                    </select>
                </div>
                <div class="form-group" style="grid-column:1/-1;"><label>Address</label><textarea name="address" class="form-control" rows="2"><?= htmlspecialchars($teacher['address'] ?? '') ?></textarea></div>
            </div>
            <div style="margin-top:20px;"><button type="submit" class="btn btn-primary"><i class="fa-solid fa-save"></i> Save Changes</button></div>
        </form>
    </div>

    <!-- Verification Documents Section -->
    <div class="form-card" id="ocr-verification" style="grid-column:1/-1;">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:18px;padding-bottom:14px;border-bottom:1px solid var(--border-color);">
            <div>
                <h3 style="margin:0;"><i class="fa-solid fa-id-card-clip" style="color:var(--primary);"></i> Verification Documents</h3>
                <p style="margin:4px 0 0;font-size:0.85rem;color:var(--text-secondary);">Upload your Aadhaar card &amp; educational certificates. Documents are checked against your profile before submission and reviewed by Admin.</p>
            </div>
            <span class="badge-pill <?= $verBadge ?>"><?= ucfirst(str_replace('_', ' ', $verStatus)) ?></span>
        </div>

        <form method="POST" enctype="multipart/form-data" id="profileVerificationForm" onsubmit="return validateProfileVerificationSubmit();">
            <input type="hidden" name="action" value="update_verification">
            <input type="hidden" name="ocr_analysis_json" id="profile_ocr_analysis_json" value="<?= $savedOcr ? htmlspecialchars(json_encode($savedOcr, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') : '' ?>">

            <div class="form-grid">
                <div class="form-group">
                    <label>Aadhaar Number</label>
                    <input type="text" name="aadhar_number" id="profile_aadhar_number" class="form-control" value="<?= htmlspecialchars($teacher['aadhar_number'] ?? '') ?>" placeholder="12-digit Aadhaar Number">
                </div>
                <div class="form-group" style="display:flex;align-items:flex-end;gap:10px;flex-wrap:wrap;">
                    <button type="button" id="profileScanDocsBtn" class="btn btn-outline" onclick="scanProfileVerificationDocs()">
                        <i class="fa-solid fa-magnifying-glass-chart"></i> Verify Documents Now
                    </button>
                </div>

                <div class="form-group">
                    <label>Aadhaar Card (PDF / Image)</label>
                    <input type="file" name="aadhar_doc" id="profile_aadhar_doc" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp" onchange="scanProfileVerificationDocs()">
                    <?php if (!empty($teacher['aadhar_file'])): ?>
                        <small style="display:inline-block;margin-top:6px;">
                            Uploaded: <a href="<?= BASE_URL ?>uploads/documents/<?= htmlspecialchars($teacher['aadhar_file']) ?>" target="_blank" style="color:var(--primary);"><?= htmlspecialchars($teacher['aadhar_file']) ?></a>
                        </small>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label>+2 / Degree Certificate (PDF / Image)</label>
                    <input type="file" name="certificate_doc" id="profile_cert_doc" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp" onchange="scanProfileVerificationDocs()">
                    <?php if (!empty($teacher['certificate_file'])): ?>
                        <small style="display:inline-block;margin-top:6px;">
                            Uploaded: <a href="<?= BASE_URL ?>uploads/documents/<?= htmlspecialchars($teacher['certificate_file']) ?>" target="_blank" style="color:var(--primary);"><?= htmlspecialchars($teacher['certificate_file']) ?></a>
                        </small>
                    <?php endif; ?>
                </div>
            </div>

            <!-- Live Document Verification Results Panel -->
            <div id="profileOcrPanel" style="margin-top:16px;padding:16px;border-radius:12px;background:var(--bg-secondary);border:1px solid var(--border-color);">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:10px;">
                    <h4 style="margin:0;font-size:0.95rem;"><i class="fa-solid fa-shield-halved" style="color:var(--primary);"></i> Verification Report</h4>
                    <div style="display:flex;gap:8px;align-items:center;">
                        <label style="font-size:0.8rem;display:flex;align-items:center;gap:5px;cursor:pointer;">
                            <input type="checkbox" id="profileOcrDeepMode"> Deep Scan
                        </label>
                        <span id="profileOcrBadge" class="badge <?= $savedOcr ? ($savedGate['passed'] ? 'badge-success' : 'badge-danger') : 'badge-info' ?>"><?= $savedOcr ? ($savedGate['passed'] ? 'Profile Matched' : 'Mismatch Detected') : 'Pending Check' ?></span>
                    </div>
                </div>

                <div id="profileOcrProgressWrap" style="display:none;margin-bottom:12px;">
                    <div style="display:flex;justify-content:space-between;font-size:0.8rem;color:var(--text-secondary);margin-bottom:4px;">
                        <span id="profileOcrStatus">Verifying documents...</span>
                        <span id="profileOcrPct">0%</span>
                    </div>
                    <div style="height:7px;background:var(--border-color);border-radius:99px;overflow:hidden;">
                        <div id="profileOcrBar" style="height:100%;width:0%;background:var(--primary);transition:width .2s;"></div>
                    </div>
                </div>

                <div id="profileOcrVerdictBanner" style="margin-bottom:10px;<?= $savedOcr ? '' : 'display:none;' ?>">
                    <?php if ($savedOcr): ?>
                        <?php if ($savedGate['passed']): ?>
                            <div class="alert alert-success" style="margin:0;">
                                <i class="fa-solid fa-circle-check"></i> Uploaded Aadhaar &amp; Certificate match your profile details.
                            </div>
                        <?php else: ?>
                            <div class="alert alert-danger" style="margin:0;">
                                <strong><i class="fa-solid fa-triangle-exclamation"></i> Document Mismatch:</strong>
                                <ul style="margin:6px 0 0 18px;padding:0;font-size:0.84rem;">
                                    <?php foreach ($savedGate['issues'] as $iss): ?>
                                        <li><?= htmlspecialchars($iss) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <div id="profileOcrMetrics" style="display:grid;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));gap:10px;margin-bottom:10px;">
                    <?php if ($savedOcr): ?>
                        <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                            <div style="font-size:0.74rem;color:var(--text-secondary);">Profile Name Match</div>
                            <div style="font-size:1.05rem;font-weight:700;color:var(--<?= ((int)($savedOcr['name_match_pct'] ?? 0) >= 60 ? 'success' : 'danger') ?>);"><?= (int)($savedOcr['name_match_pct'] ?? 0) ?>%</div>
                        </div>
                        <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                            <div style="font-size:0.74rem;color:var(--text-secondary);">Document Clarity</div>
                            <div style="font-size:1.05rem;font-weight:700;"><?= htmlspecialchars($savedOcr['clarity_label'] ?? 'N/A') ?> (<?= (int)($savedOcr['clarity_score'] ?? 0) ?>%)</div>
                        </div>
                        <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                            <div style="font-size:0.74rem;color:var(--text-secondary);">Aadhaar Check</div>
                            <div style="font-size:0.86rem;font-weight:700;margin-top:2px;color:var(--<?= !empty($savedOcr['aadhaar_exact_match']) ? 'success' : 'danger' ?>);">
                                <?= !empty($savedOcr['aadhaar_exact_match']) ? 'Matched & Valid' : (!empty($savedOcr['aadhaar_detected']) ? ('Mismatch: ' . htmlspecialchars($savedOcr['aadhaar_detected'])) : 'Not Matched') ?>
                            </div>
                        </div>
                        <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                            <div style="font-size:0.74rem;color:var(--text-secondary);">Qualification Match</div>
                            <div style="font-size:1.05rem;font-weight:700;"><?= (int)($savedOcr['qualification_match_pct'] ?? 0) ?>%</div>
                        </div>
                    <?php else: ?>
                        <div style="grid-column:1/-1;font-size:0.85rem;color:var(--text-secondary);">
                            Click <strong>Verify Documents Now</strong> (or select new files above) to verify your Aadhaar and Certificate against your profile details.
                        </div>
                    <?php endif; ?>
                </div>

                <div id="profileOcrAiBox" style="<?= !empty($savedOcr['ai_summary']) ? '' : 'display:none;' ?>padding:10px 12px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);font-size:0.84rem;margin-bottom:10px;">
                    <?php if (!empty($savedOcr['ai_summary'])): ?>
                        <strong><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Analysis Summary:</strong> <?= htmlspecialchars($savedOcr['ai_summary']) ?>
                    <?php endif; ?>
                </div>

                <div id="profileOcrPreviewGrid" style="display:none;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px;margin-bottom:10px;"></div>

                <details id="profileOcrTextDetails" <?= !empty($savedOcr['extracted_text_preview']) ? '' : 'style="display:none;"' ?>>
                    <summary style="cursor:pointer;font-size:0.84rem;font-weight:600;color:var(--primary);">Inspect Extracted Text</summary>
                    <pre id="profileOcrExtractedText" style="margin-top:8px;padding:12px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);white-space:pre-wrap;font-size:0.78rem;max-height:240px;overflow:auto;"><?= htmlspecialchars($savedOcr['extracted_text_preview'] ?? '') ?></pre>
                </details>
            </div>

            <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                <button type="submit" id="profileSaveVerBtn" class="btn btn-primary"><i class="fa-solid fa-floppy-disk"></i> Save Verification Documents</button>
                <small style="color:var(--text-secondary);">New uploads must match your profile Name &amp; Aadhaar before saving.</small>
            </div>
        </form>
    </div>
</div>

<script src="<?= BASE_URL ?>js/edusys_ocr.js"></script>
<script>
const PROFILE_TEACHER_NAME = <?= json_encode($user['name'] ?? '') ?>;
const PROFILE_EXISTING_AADHAR_URL = <?= json_encode(!empty($teacher['aadhar_file']) ? (BASE_URL . 'uploads/documents/' . $teacher['aadhar_file']) : '') ?>;
const PROFILE_EXISTING_CERT_URL = <?= json_encode(!empty($teacher['certificate_file']) ? (BASE_URL . 'uploads/documents/' . $teacher['certificate_file']) : '') ?>;
let _profileScanInFlight = false;
let _lastProfileReport = <?= $savedOcr ? json_encode($savedOcr) : 'null' ?>;

function validateProfileVerificationSubmit() {
    if (_profileScanInFlight) {
        alert('Please wait until document verification finishes scanning.');
        return false;
    }
    const aFile = document.getElementById('profile_aadhar_doc')?.files?.[0] || null;
    const cFile = document.getElementById('profile_cert_doc')?.files?.[0] || null;
    if ((aFile || cFile) && (!_lastProfileReport || !_lastProfileReport.passed)) {
        alert('Cannot save: uploaded document(s) did not pass profile verification. Please upload valid documents matching your profile Name and Aadhaar number.');
        return false;
    }
    return true;
}

async function scanProfileVerificationDocs() {
    const aFile = document.getElementById('profile_aadhar_doc')?.files?.[0] || null;
    const cFile = document.getElementById('profile_cert_doc')?.files?.[0] || null;
    const aSource = aFile || (PROFILE_EXISTING_AADHAR_URL || null);
    const cSource = cFile || (PROFILE_EXISTING_CERT_URL || null);

    if (!aSource && !cSource) {
        alert('Please select or upload an Aadhaar or Certificate file first.');
        return;
    }

    const btn = document.getElementById('profileScanDocsBtn');
    const progWrap = document.getElementById('profileOcrProgressWrap');
    const st = document.getElementById('profileOcrStatus');
    const pct = document.getElementById('profileOcrPct');
    const bar = document.getElementById('profileOcrBar');
    const badge = document.getElementById('profileOcrBadge');
    const verdictBox = document.getElementById('profileOcrVerdictBanner');
    const metricsEl = document.getElementById('profileOcrMetrics');
    const aiBox = document.getElementById('profileOcrAiBox');
    const previewGrid = document.getElementById('profileOcrPreviewGrid');
    const textDetails = document.getElementById('profileOcrTextDetails');
    const textPre = document.getElementById('profileOcrExtractedText');
    const deepMode = !!document.getElementById('profileOcrDeepMode')?.checked;

    _profileScanInFlight = true;
    if (btn) btn.disabled = true;
    progWrap.style.display = 'block';
    badge.textContent = 'Verifying...';
    badge.className = 'badge badge-info';
    previewGrid.innerHTML = '';
    previewGrid.style.display = 'none';

    try {
        let aadharRes = null;
        let certRes = null;
        let previews = [];

        if (aSource) {
            aadharRes = await EduSysOCR.scanDocument(aSource, {
                maxPages: 2,
                forceOcr: deepMode,
                deepScan: deepMode,
                onProgress: (p, m) => {
                    const scaled = cSource ? Math.round(p * 0.5) : p;
                    st.textContent = 'Aadhaar: ' + m;
                    pct.textContent = scaled + '%';
                    bar.style.width = scaled + '%';
                }
            });
            if (aadharRes.previewDataUrls && aadharRes.previewDataUrls[0]) previews.push({ label: 'Aadhaar Preview', url: aadharRes.previewDataUrls[0] });
        }

        if (cSource) {
            certRes = await EduSysOCR.scanDocument(cSource, {
                maxPages: 4,
                forceOcr: deepMode,
                deepScan: deepMode,
                onProgress: (p, m) => {
                    const scaled = aSource ? 50 + Math.round(p * 0.5) : p;
                    st.textContent = 'Certificate: ' + m;
                    pct.textContent = scaled + '%';
                    bar.style.width = scaled + '%';
                }
            });
            if (certRes.previewDataUrls && certRes.previewDataUrls[0]) previews.push({ label: 'Certificate Preview', url: certRes.previewDataUrls[0] });
        }

        const expectedName = document.querySelector('input[name="name"]')?.value || PROFILE_TEACHER_NAME;
        const expectedAadhaar = document.getElementById('profile_aadhar_number')?.value || '';
        const expectedQual = document.querySelector('input[name="qualification"]')?.value || '';

        const report = EduSysOCR.analyzeKycDocument(
            { aadharRes, certRes },
            { expectedName, expectedAadhaar, expectedQualification: expectedQual }
        );
        _lastProfileReport = report;
        document.getElementById('profile_ocr_analysis_json').value = JSON.stringify(report);

        badge.textContent = report.passed ? 'Profile Matched (' + report.confidence + '%)' : 'Mismatch Detected';
        badge.className = report.passed ? 'badge badge-success' : 'badge badge-danger';

        verdictBox.style.display = 'block';
        if (report.passed) {
            verdictBox.innerHTML = `<div class="alert alert-success" style="margin:0;"><i class="fa-solid fa-circle-check"></i> Documents match your profile Name (${report.name_match_pct}%) and Aadhaar details.</div>`;
        } else {
            verdictBox.innerHTML = `<div class="alert alert-danger" style="margin:0;"><strong><i class="fa-solid fa-triangle-exclamation"></i> Verification Mismatch:</strong><ul style="margin:6px 0 0 18px;padding:0;font-size:0.84rem;">`
                + (report.issues || []).map(x => `<li>${EduSysOCR.escapeHtml(x)}</li>`).join('') + '</ul></div>';
        }

        const aadhaarStatus = report.aadhaar_exact_match
            ? '<span style="color:var(--success);font-weight:700;">Matched &amp; Valid</span>'
            : (report.aadhaar_check && report.aadhaar_check.conflicting_number
                ? '<span style="color:var(--danger);font-weight:700;">Conflict (' + EduSysOCR.escapeHtml(report.aadhaar_check.conflicting_number) + ')</span>'
                : '<span style="color:var(--danger);font-weight:700;">Not Matched</span>');

        metricsEl.innerHTML = `
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.74rem;color:var(--text-secondary);">Profile Name Match</div>
                <div style="font-size:1.05rem;font-weight:700;color:${report.name_match_pct >= 60 ? 'var(--success)' : 'var(--danger)'};">${report.name_match_pct}%</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.74rem;color:var(--text-secondary);">Document Clarity</div>
                <div style="font-size:1.05rem;font-weight:700;">${EduSysOCR.escapeHtml(report.clarity_label)} (${report.clarity_score}%)</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.74rem;color:var(--text-secondary);">Aadhaar Check</div>
                <div style="font-size:0.86rem;margin-top:2px;">${aadhaarStatus}</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);">
                <div style="font-size:0.74rem;color:var(--text-secondary);">Qualification Match</div>
                <div style="font-size:1.05rem;font-weight:700;">${report.qualification_match_pct}%</div>
            </div>
        `;

        if (previews.length) {
            previewGrid.style.display = 'grid';
            previewGrid.innerHTML = previews.map(p => `
                <div style="padding:8px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);text-align:center;">
                    <div style="font-size:0.75rem;color:var(--text-secondary);margin-bottom:6px;">${EduSysOCR.escapeHtml(p.label)}</div>
                    <img src="${p.url}" style="max-width:100%;max-height:220px;border-radius:6px;" alt="${EduSysOCR.escapeHtml(p.label)}">
                </div>
            `).join('');
        }

        const combinedText = [
            aadharRes ? ('=== AADHAAR ===\n' + (aadharRes.text || '')) : '',
            certRes ? ('=== CERTIFICATE ===\n' + (certRes.text || '')) : ''
        ].filter(Boolean).join('\n\n');

        textPre.textContent = combinedText.trim() || '(No readable text detected — document rejected as unreadable/unrelated)';
        textDetails.style.display = 'block';

        if (combinedText.trim().length >= 15) {
            aiBox.style.display = 'block';
            aiBox.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Generating verification summary...';
            try {
                const aiRes = await EduSysOCR.requestAiAnalysis('profile.php', {
                    text: combinedText,
                    mode: 'kyc',
                    context: {
                        doc_type: 'Teacher Profile Verification Documents',
                        expected_name: expectedName,
                        expected_aadhaar: expectedAadhaar ? ('**** **** ' + expectedAadhaar.replace(/\D/g, '').slice(-4)) : '',
                        expected_qualification: expectedQual
                    }
                });
                if (aiRes && aiRes.success && aiRes.analysis) {
                    report.ai_summary = aiRes.analysis.summary || '';
                    report.ai_key_points = aiRes.analysis.key_points || [];
                    report.ai_gaps = aiRes.analysis.gaps || [];
                    _lastProfileReport = report;
                    document.getElementById('profile_ocr_analysis_json').value = JSON.stringify(report);
                    aiBox.innerHTML = '<strong><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Analysis Summary:</strong> '
                        + EduSysOCR.escapeHtml(aiRes.analysis.summary);
                }
            } catch (e) {}
        } else {
            aiBox.style.display = 'none';
        }

        // Persist updated verification report automatically when scanning already-saved files
        if (!aFile && !cFile) {
            const fd = new FormData();
            fd.append('action', 'save_ocr_analysis');
            fd.append('ocr_analysis_json', JSON.stringify(report));
            await fetch('profile.php', { method: 'POST', credentials: 'same-origin', body: fd });
        }
    } catch (err) {
        badge.textContent = 'Check Failed';
        badge.className = 'badge badge-danger';
        aiBox.style.display = 'block';
        aiBox.innerHTML = '<span style="color:var(--danger);">' + EduSysOCR.escapeHtml(err.message || 'Verification failed') + '</span>';
    } finally {
        _profileScanInFlight = false;
        progWrap.style.display = 'none';
        if (btn) btn.disabled = false;
    }
}
</script>
<?php require_once '../includes/footer.php'; ?>
