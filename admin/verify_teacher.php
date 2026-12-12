<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/ocr_helper.php';
requireRole('admin');

ensureTeacherOcrColumn($conn);
handleOcrAiPostRequest($conn, 'admin', $_SESSION['name'] ?? 'Admin', $_SESSION['user_id'] ?? 0);

function renderAdminOcrReportHtml(?array $report, string $scope = 'both'): string {
    if (!$report) {
        return '<p style="font-size:0.83rem;color:var(--text-secondary);margin:0;">OCR check has not been run yet. Click the OCR button above to scan and verify.</p>';
    }

    $passed = !empty($report['passed']);
    $issues = is_array($report['issues'] ?? null) ? $report['issues'] : [];
    $ac = is_array($report['aadhaar_check'] ?? null) ? $report['aadhaar_check'] : [];
    $cc = is_array($report['certificate_check'] ?? null) ? $report['certificate_check'] : [];

    $namePct = $scope === 'aadhaar'
        ? (int)($ac['name_match_pct'] ?? $report['name_match_pct'] ?? 0)
        : ($scope === 'certificate' ? (int)($cc['name_match_pct'] ?? $report['name_match_pct'] ?? 0) : (int)($report['name_match_pct'] ?? 0));
    $clarityLabel = htmlspecialchars((string)($report['clarity_label'] ?? 'N/A'));
    $clarityScore = (int)($report['clarity_score'] ?? 0);
    $qualPct = (int)($cc['qualification_match_pct'] ?? $report['qualification_match_pct'] ?? 0);
    $aadhaarMatched = !empty($ac['number_matched']) || !empty($ac['masked_last4_matched']) || !empty($report['aadhaar_exact_match']);

    $html = '<div class="alert alert-' . ($passed ? 'success' : 'danger') . '" style="margin-bottom:10px;padding:10px 12px;font-size:0.83rem;">';
    if ($passed) {
        $html .= '<i class="fa-solid fa-circle-check"></i> <strong>OCR Match Passed</strong>';
    } else {
        $html .= '<strong><i class="fa-solid fa-triangle-exclamation"></i> OCR Flagged Issues:</strong>';
        if (!empty($issues)) {
            $html .= '<ul style="margin:5px 0 0 18px;padding:0;">';
            foreach ($issues as $iss) {
                $html .= '<li>' . htmlspecialchars((string)$iss) . '</li>';
            }
            $html .= '</ul>';
        }
    }
    $html .= '</div>';

    $html .= '<ul style="list-style:none;padding:0;margin:0;font-size:0.84rem;line-height:1.85;">';
    $html .= '<li><i class="fa-solid fa-' . ($namePct >= 60 ? 'check' : 'xmark') . '" style="color:var(--' . ($namePct >= 60 ? 'success' : 'danger') . ')"></i> Profile Name Match: <strong>' . $namePct . '%</strong></li>';
    $html .= '<li><i class="fa-solid fa-eye" style="color:var(--primary)"></i> Document Clarity: <strong>' . $clarityLabel . ' (' . $clarityScore . '%)</strong></li>';
    if ($scope === 'aadhaar' || $scope === 'both') {
        $html .= '<li><i class="fa-solid fa-id-card" style="color:var(--' . ($aadhaarMatched ? 'success' : 'danger') . ')"></i> Aadhaar Number Check: <strong>' . ($aadhaarMatched ? 'Matched' : 'Not Matched') . '</strong></li>';
    }
    if ($scope === 'certificate' || $scope === 'both') {
        $html .= '<li><i class="fa-solid fa-graduation-cap" style="color:var(--primary)"></i> Qualification Match: <strong>' . $qualPct . '%</strong></li>';
    }
    $html .= '</ul>';

    if (!empty($report['ai_summary'])) {
        $html .= '<div style="margin-top:10px;padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);font-size:0.82rem;">'
            . '<strong><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Verification Summary:</strong> '
            . htmlspecialchars((string)$report['ai_summary']) . '</div>';
    }
    if (!empty($report['extracted_text_preview'])) {
        $html .= '<details style="margin-top:8px;"><summary style="cursor:pointer;font-size:0.82rem;font-weight:600;color:var(--primary);">View Extracted OCR Text</summary>'
            . '<pre style="margin-top:6px;padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);white-space:pre-wrap;font-size:0.76rem;max-height:180px;overflow:auto;">'
            . htmlspecialchars((string)$report['extracted_text_preview']) . '</pre></details>';
    }

    return $html;
}

$tid = (int)($_GET['id'] ?? 0);

// Queue view when no teacher ID is specified: verify all teachers separately
if (!$tid) {
    require_once '../includes/header.php';
    $allTeachers = $conn->query("
        SELECT t.id, u.name, u.email, t.qualification, t.verification_status, t.aadhar_file, t.certificate_file, t.aadhar_status, t.certificate_status, t.ocr_analysis
        FROM teachers t
        JOIN users u ON t.user_id = u.id
        ORDER BY (t.verification_status = 'submitted') DESC, (t.verification_status != 'verified') DESC, t.id DESC
    ");
    ?>
    <div class="page-header">
        <div>
            <h1>Teacher OCR Document Verification</h1>
            <p>Select a teacher below to run OCR verification and verify their documents separately.</p>
        </div>
        <div class="page-actions">
            <a href="teachers.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> All Teachers</a>
        </div>
    </div>

    <div class="table-card">
        <div class="table-header"><h3>Teachers Verification Queue</h3></div>
        <div class="table-responsive">
            <table>
                <thead><tr><th>Teacher</th><th>Qualification</th><th>Aadhaar Doc</th><th>Certificate Doc</th><th>OCR Check</th><th>Status</th><th>Action</th></tr></thead>
                <tbody>
                    <?php if (!$allTeachers || $allTeachers->num_rows === 0): ?>
                    <tr><td colspan="7" style="text-align:center;padding:30px;color:var(--text-secondary);">No teachers found.</td></tr>
                    <?php else: while ($row = $allTeachers->fetch_assoc()):
                        $isV = ($row['verification_status'] === 'verified');
                        $rowOcr = parseTeacherOcrAnalysis($row['ocr_analysis'] ?? '');
                        $hasOcr = !empty($rowOcr);
                    ?>
                    <tr>
                        <td><strong><?= htmlspecialchars($row['name']) ?></strong><br><small style="color:var(--text-secondary);"><?= htmlspecialchars($row['email']) ?></small></td>
                        <td><?= htmlspecialchars($row['qualification'] ?? '-') ?></td>
                        <td>
                            <?php if (!empty($row['aadhar_file'])): ?>
                                <span class="badge-pill <?= $row['aadhar_status'] === 'verified' ? 'badge-success' : ($row['aadhar_status'] === 'rejected' ? 'badge-danger' : 'badge-warning') ?>">
                                    <?= $row['aadhar_status'] === 'verified' ? 'Verified' : ($row['aadhar_status'] === 'rejected' ? 'Rejected' : 'Uploaded') ?>
                                </span>
                            <?php else: ?>
                                <span class="badge-pill badge-gray">Not Uploaded</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if (!empty($row['certificate_file'])): ?>
                                <span class="badge-pill <?= $row['certificate_status'] === 'verified' ? 'badge-success' : ($row['certificate_status'] === 'rejected' ? 'badge-danger' : 'badge-warning') ?>">
                                    <?= $row['certificate_status'] === 'verified' ? 'Verified' : ($row['certificate_status'] === 'rejected' ? 'Rejected' : 'Uploaded') ?>
                                </span>
                            <?php else: ?>
                                <span class="badge-pill badge-gray">Not Uploaded</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($hasOcr):
                                $bothReports = !empty($rowOcr['aadhaar_report']) && !empty($rowOcr['certificate_report']);
                                $ocrPassed = isset($rowOcr['passed'])
                                    ? !empty($rowOcr['passed'])
                                    : ($bothReports && !empty($rowOcr['aadhaar_report']['passed']) && !empty($rowOcr['certificate_report']['passed']));
                            ?>
                                <span class="badge-pill <?= $ocrPassed ? 'badge-info' : 'badge-warning' ?>">
                                    <?= $ocrPassed ? 'OCR Matched' : ($bothReports || isset($rowOcr['passed']) ? 'OCR Flagged' : 'Partial OCR') ?>
                                </span>
                            <?php else: ?>
                                <span class="badge-pill badge-gray">Not Scanned</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="badge-pill <?= $isV ? 'badge-success' : 'badge-danger' ?>">
                                <?= $isV ? 'Verified' : 'Not Verified' ?>
                            </span>
                        </td>
                        <td>
                            <a href="verify_teacher.php?id=<?= (int)$row['id'] ?>" class="btn btn-sm <?= $isV ? 'btn-outline' : 'btn-primary' ?>">
                                <i class="fa-solid fa-magnifying-glass-chart"></i> <?= $isV ? 'Review / OCR' : 'OCR Verify' ?>
                            </a>
                        </td>
                    </tr>
                    <?php endwhile; endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
    require_once '../includes/footer.php';
    exit;
}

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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_ocr_analysis') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');
    $decoded = parseTeacherOcrAnalysis((string)($_POST['ocr_analysis_json'] ?? ''));
    $docPart = $_POST['doc'] ?? '';
    if (!$decoded) {
        echo json_encode(['success' => false, 'msg' => 'Invalid OCR payload']);
        exit;
    }

    $existing = parseTeacherOcrAnalysis($teacherPre['ocr_analysis'] ?? '') ?: [];
    if ($docPart === 'aadhaar') {
        $existing['aadhaar_report'] = $decoded;
    } elseif ($docPart === 'certificate') {
        $existing['certificate_report'] = $decoded;
    } else {
        $existing = array_merge($existing, $decoded);
    }

    $escaped = $conn->real_escape_string(json_encode($existing, JSON_UNESCAPED_UNICODE));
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
    if ($action === 'verify_doc') {
        $doc = $_POST['doc'] ?? '';
        $docStatus = ($_POST['doc_status'] ?? '') === 'rejected' ? 'rejected' : 'verified';
        if ($doc === 'aadhaar') {
            $conn->query("UPDATE teachers SET aadhar_status='$docStatus' WHERE id=$tid");
            $msg = '<div class="alert alert-' . ($docStatus === 'verified' ? 'success' : 'warning') . '">Aadhaar document marked as <strong>' . ucfirst($docStatus) . '</strong>. Click <strong>Verify Teacher</strong> when ready to mark the teacher Verified.</div>';
        } elseif ($doc === 'certificate') {
            $conn->query("UPDATE teachers SET certificate_status='$docStatus' WHERE id=$tid");
            $msg = '<div class="alert alert-' . ($docStatus === 'verified' ? 'success' : 'warning') . '">Educational Certificate marked as <strong>' . ucfirst($docStatus) . '</strong>. Click <strong>Verify Teacher</strong> when ready to mark the teacher Verified.</div>';
        }
    } elseif ($action === 'verify') {
        $forceVerify = !empty($_POST['force_verify']);
        $preReport = parseTeacherOcrAnalysis($teacherPre['ocr_analysis'] ?? '');
        $preGate = evaluateKycVerificationGate($teacherPre, $preReport);
        if (!$preGate['passed'] && !$forceVerify) {
            $msg = '<div class="alert alert-danger"><strong>Verification Blocked:</strong> Uploaded documents have not matched the teacher profile yet ('
                . implode(' ', array_map('htmlspecialchars', $preGate['issues']))
                . '). Run OCR Verification below or tick Manual Admin Override if physically verified.</div>';
        } else {
            $conn->query("UPDATE teachers SET verification_status='verified', approval_status='approved' WHERE id=$tid");
            $conn->query("UPDATE users SET status='active' WHERE id=(SELECT user_id FROM teachers WHERE id=$tid)");
            $msg = '<div class="alert alert-success">Teacher has been verified! Status is now <strong>Verified</strong>.</div>';
        }
    } elseif ($action === 'reject') {
        $conn->query("UPDATE teachers SET verification_status='rejected' WHERE id=$tid");
        $msg = '<div class="alert alert-danger">Teacher verification rejected. Status remains <strong>Not Verified</strong> until re-submitted and verified.</div>';
    } elseif ($action === 'unverify') {
        $hasAnyDoc = !empty($teacherPre['aadhar_file']) || !empty($teacherPre['certificate_file']);
        $fallbackStatus = $hasAnyDoc ? 'submitted' : 'pending_submission';
        $conn->query("UPDATE teachers SET verification_status='$fallbackStatus' WHERE id=$tid");
        $msg = '<div class="alert alert-info">Teacher verification status set back to <strong>Not Verified</strong>.</div>';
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

$isVerified   = (($teacher['verification_status'] ?? '') === 'verified');
$aadharStatus = $teacher['aadhar_status'] ?? 'pending';
$certStatus   = $teacher['certificate_status'] ?? 'pending';
$hasAadhaar   = !empty($teacher['aadhar_file']);
$hasCert      = !empty($teacher['certificate_file']);
$hasAnyDoc    = $hasAadhaar || $hasCert;

$storedOcr    = parseTeacherOcrAnalysis($teacher['ocr_analysis'] ?? '') ?: [];
$overallOcr   = !empty($storedOcr['scanned_at']) ? $storedOcr : null;
$aadhaarOcr   = $storedOcr['aadhaar_report'] ?? (!empty($storedOcr['aadhaar_check']['provided']) ? $storedOcr : null);
$certOcr      = $storedOcr['certificate_report'] ?? (!empty($storedOcr['certificate_check']['provided']) ? $storedOcr : null);

require_once '../includes/header.php';
?>

<div class="page-header">
    <div style="display:flex;align-items:center;gap:15px;">
        <a href="teachers.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i></a>
        <div>
            <h1>OCR Document Verification</h1>
            <p>Verify documents separately using OCR for: <strong><?= htmlspecialchars($teacher['name']) ?></strong></p>
        </div>
    </div>
    <div class="page-actions">
        <a href="verify_teacher.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-users"></i> All Teachers Queue</a>
    </div>
</div>

<?= $msg ?>

<!-- Teacher Overall Verification Status & OCR Trigger Card -->
<div class="form-card" style="margin-bottom: 20px;">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:14px;">
        <div>
            <h3 style="margin:0 0 4px;">
                Teacher Status:
                <span class="badge-pill <?= $isVerified ? 'badge-success' : 'badge-danger' ?>">
                    <i class="fa-solid <?= $isVerified ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i>
                    <?= $isVerified ? 'Verified' : 'Not Verified' ?>
                </span>
            </h3>
            <small style="color:var(--text-secondary);">
                <?php if ($isVerified): ?>
                    Verified by Admin. Teacher can access all features.
                <?php elseif (($teacher['verification_status'] ?? '') === 'submitted'): ?>
                    Documents submitted by teacher. Run OCR verification below and click <strong>Verify Teacher</strong>.
                <?php elseif (($teacher['verification_status'] ?? '') === 'rejected'): ?>
                    Rejected by Admin. Teacher status remains Not Verified.
                <?php else: ?>
                    Teacher has not submitted documents yet.
                <?php endif; ?>
            </small>
        </div>
        <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap;">
            <?php
                $gateTop = evaluateKycVerificationGate($teacher, $overallOcr);
            ?>
            <?php if ($hasAnyDoc): ?>
            <button type="button" id="scanBothBtn" class="btn btn-primary" onclick="executeAdminOcrScan('both')">
                <i class="fa-solid fa-magnifying-glass-chart"></i> Run OCR Verification
            </button>
            <?php endif; ?>
            <?php if (!$isVerified): ?>
            <form method="POST" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;" onsubmit="return confirm('Mark <?= htmlspecialchars($teacher['name'], ENT_QUOTES) ?> as Verified?');">
                <input type="hidden" name="action" value="verify">
                <?php if (!$gateTop['passed']): ?>
                <label style="font-size:0.78rem;color:var(--warning);display:flex;align-items:center;gap:5px;cursor:pointer;">
                    <input type="checkbox" name="force_verify" value="1"> Manual Override
                </label>
                <?php endif; ?>
                <button type="submit" id="adminApproveVerifyBtn" class="btn btn-success"><i class="fa-solid fa-check-circle"></i> Verify Teacher</button>
            </form>
            <form method="POST" style="display:inline;" onsubmit="return confirm('Reject this teacher\'s verification?');">
                <input type="hidden" name="action" value="reject">
                <button type="submit" class="btn btn-danger"><i class="fa-solid fa-times-circle"></i> Reject</button>
            </form>
            <?php else: ?>
            <form method="POST" style="display:inline;" onsubmit="return confirm('Set this teacher back to Not Verified?');">
                <input type="hidden" name="action" value="unverify">
                <button type="submit" class="btn btn-outline"><i class="fa-solid fa-rotate-left"></i> Set Not Verified</button>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<div style="display:grid;grid-template-columns:1fr 2fr;gap:20px;align-items:start;">
    <!-- Left: Profile Details & Combined OCR Report -->
    <div style="display:flex;flex-direction:column;gap:20px;">
        <div class="form-card">
            <h3>Profile Details</h3>
            <ul style="list-style:none;padding:0;line-height:2.1;font-size:0.9rem;">
                <li><strong>Name:</strong> <?= htmlspecialchars($teacher['name']) ?></li>
                <li><strong>Email:</strong> <?= htmlspecialchars($teacher['email']) ?></li>
                <li><strong>Phone:</strong> <?= htmlspecialchars($teacher['phone'] ?? 'N/A') ?></li>
                <li><strong>Aadhaar Number:</strong> <?= htmlspecialchars($teacher['aadhar_number'] ?? 'N/A') ?></li>
                <li><strong>Qualification:</strong> <?= htmlspecialchars($teacher['qualification'] ?? 'N/A') ?></li>
                <li><strong>Specialization:</strong> <?= htmlspecialchars($teacher['specialization'] ?? 'N/A') ?></li>
                <li><strong>Experience:</strong> <?= (int)$teacher['experience_years'] ?> Years</li>
                <li><strong>Address:</strong> <?= htmlspecialchars($teacher['address'] ?? 'N/A') ?></li>
            </ul>
        </div>

        <div class="form-card">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px;">
                <h3 style="margin:0;"><i class="fa-solid fa-shield-halved" style="color:var(--primary);"></i> OCR Verification Report</h3>
            </div>
            <div id="bothOcrProgress" style="display:none;margin-bottom:10px;">
                <div style="font-size:0.78rem;color:var(--text-secondary);margin-bottom:4px;" id="bothOcrStatusText">Running OCR verification...</div>
                <div style="height:6px;background:var(--border-color);border-radius:99px;overflow:hidden;"><div id="bothOcrBar" style="height:100%;width:0%;background:var(--primary);"></div></div>
            </div>
            <div id="bothOcrResult"><?= renderAdminOcrReportHtml($overallOcr, 'both') ?></div>
        </div>
    </div>

    <!-- Right: Separate Per-Document Verification Cards -->
    <div style="display:flex;flex-direction:column;gap:20px;">
        <!-- Document 1: Aadhaar Card -->
        <div class="form-card">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
                <div>
                    <h3 style="margin:0;">1. Aadhaar Card</h3>
                    <small style="color:var(--text-secondary);">Profile Aadhaar: <?= htmlspecialchars($teacher['aadhar_number'] ?: 'Not provided') ?></small>
                </div>
                <span class="badge-pill <?= $aadharStatus === 'verified' ? 'badge-success' : ($aadharStatus === 'rejected' ? 'badge-danger' : 'badge-warning') ?>">
                    <?= $aadharStatus === 'verified' ? 'Aadhaar Verified' : ($aadharStatus === 'rejected' ? 'Aadhaar Rejected' : 'Pending Check') ?>
                </span>
            </div>

            <?php if ($hasAadhaar):
                $ext = strtolower(pathinfo($teacher['aadhar_file'], PATHINFO_EXTENSION));
                $docUrl = BASE_URL . 'uploads/documents/' . $teacher['aadhar_file'];
            ?>
            <div style="padding:10px;border:1px solid var(--border-color);border-radius:10px;background:var(--bg-secondary);text-align:center;margin-bottom:14px;">
                <?php if (in_array($ext, ['jpg','jpeg','png','webp'], true)): ?>
                    <img src="<?= htmlspecialchars($docUrl) ?>" style="max-width:100%;max-height:360px;border-radius:6px;">
                <?php else: ?>
                    <a href="<?= htmlspecialchars($docUrl) ?>" target="_blank" class="btn btn-primary btn-sm"><i class="fa-solid fa-file-pdf"></i> Open Aadhaar PDF</a>
                <?php endif; ?>
            </div>

            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px;">
                <button type="button" id="scanAadhaarBtn" class="btn btn-outline btn-sm" onclick="executeAdminOcrScan('aadhaar')">
                    <i class="fa-solid fa-magnifying-glass-chart"></i> Run Aadhaar OCR
                </button>
                <form method="POST" style="display:inline;">
                    <input type="hidden" name="action" value="verify_doc">
                    <input type="hidden" name="doc" value="aadhaar">
                    <input type="hidden" name="doc_status" value="verified">
                    <button type="submit" class="btn btn-success btn-sm"><i class="fa-solid fa-check"></i> Mark Aadhaar Verified</button>
                </form>
                <form method="POST" style="display:inline;">
                    <input type="hidden" name="action" value="verify_doc">
                    <input type="hidden" name="doc" value="aadhaar">
                    <input type="hidden" name="doc_status" value="rejected">
                    <button type="submit" class="btn btn-danger btn-sm"><i class="fa-solid fa-times"></i> Reject Aadhaar</button>
                </form>
            </div>

            <div id="aadhaarOcrProgress" style="display:none;margin-bottom:10px;">
                <div style="font-size:0.78rem;color:var(--text-secondary);margin-bottom:4px;" id="aadhaarOcrStatusText">Scanning Aadhaar...</div>
                <div style="height:6px;background:var(--border-color);border-radius:99px;overflow:hidden;"><div id="aadhaarOcrBar" style="height:100%;width:0%;background:var(--primary);"></div></div>
            </div>

            <div id="aadhaarOcrResult" style="font-size:0.84rem;"><?= renderAdminOcrReportHtml($aadhaarOcr, 'aadhaar') ?></div>
            <?php else: ?>
                <p class="empty-msg" style="padding:18px 0;">Aadhaar Card not uploaded yet.</p>
            <?php endif; ?>
        </div>

        <!-- Document 2: Educational Certificate -->
        <div class="form-card">
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
                <div>
                    <h3 style="margin:0;">2. Educational Certificate (+2 / Degree)</h3>
                    <small style="color:var(--text-secondary);">Profile Qualification: <?= htmlspecialchars($teacher['qualification'] ?: 'Not provided') ?></small>
                </div>
                <span class="badge-pill <?= $certStatus === 'verified' ? 'badge-success' : ($certStatus === 'rejected' ? 'badge-danger' : 'badge-warning') ?>">
                    <?= $certStatus === 'verified' ? 'Certificate Verified' : ($certStatus === 'rejected' ? 'Certificate Rejected' : 'Pending Check') ?>
                </span>
            </div>

            <?php if ($hasCert):
                $ext2 = strtolower(pathinfo($teacher['certificate_file'], PATHINFO_EXTENSION));
                $docUrl2 = BASE_URL . 'uploads/documents/' . $teacher['certificate_file'];
            ?>
            <div style="padding:10px;border:1px solid var(--border-color);border-radius:10px;background:var(--bg-secondary);text-align:center;margin-bottom:14px;">
                <?php if (in_array($ext2, ['jpg','jpeg','png','webp'], true)): ?>
                    <img src="<?= htmlspecialchars($docUrl2) ?>" style="max-width:100%;max-height:360px;border-radius:6px;">
                <?php else: ?>
                    <a href="<?= htmlspecialchars($docUrl2) ?>" target="_blank" class="btn btn-primary btn-sm"><i class="fa-solid fa-file-pdf"></i> Open Certificate PDF</a>
                <?php endif; ?>
            </div>

            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px;">
                <button type="button" id="scanCertBtn" class="btn btn-outline btn-sm" onclick="executeAdminOcrScan('certificate')">
                    <i class="fa-solid fa-magnifying-glass-chart"></i> Run Certificate OCR
                </button>
                <form method="POST" style="display:inline;">
                    <input type="hidden" name="action" value="verify_doc">
                    <input type="hidden" name="doc" value="certificate">
                    <input type="hidden" name="doc_status" value="verified">
                    <button type="submit" class="btn btn-success btn-sm"><i class="fa-solid fa-check"></i> Mark Certificate Verified</button>
                </form>
                <form method="POST" style="display:inline;">
                    <input type="hidden" name="action" value="verify_doc">
                    <input type="hidden" name="doc" value="certificate">
                    <input type="hidden" name="doc_status" value="rejected">
                    <button type="submit" class="btn btn-danger btn-sm"><i class="fa-solid fa-times"></i> Reject Certificate</button>
                </form>
            </div>

            <div id="certOcrProgress" style="display:none;margin-bottom:10px;">
                <div style="font-size:0.78rem;color:var(--text-secondary);margin-bottom:4px;" id="certOcrStatusText">Scanning Certificate...</div>
                <div style="height:6px;background:var(--border-color);border-radius:99px;overflow:hidden;"><div id="certOcrBar" style="height:100%;width:0%;background:var(--primary);"></div></div>
            </div>

            <div id="certOcrResult" style="font-size:0.84rem;"><?= renderAdminOcrReportHtml($certOcr, 'certificate') ?></div>
            <?php else: ?>
                <p class="empty-msg" style="padding:18px 0;">Educational Certificate not uploaded yet.</p>
            <?php endif; ?>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>js/edusys_ocr.js"></script>
<script>
const ADMIN_OCR_CFG = {
    tid: <?= (int)$tid ?>,
    hasAnyDoc: <?= $hasAnyDoc ? 'true' : 'false' ?>,
    hasSavedReport: <?= $overallOcr ? 'true' : 'false' ?>,
    aadharUrl: <?= json_encode($hasAadhaar ? (BASE_URL . 'uploads/documents/' . $teacher['aadhar_file']) : '') ?>,
    certUrl: <?= json_encode($hasCert ? (BASE_URL . 'uploads/documents/' . $teacher['certificate_file']) : '') ?>,
    expectedName: <?= json_encode($teacher['name'] ?? '') ?>,
    expectedAadhaar: <?= json_encode($teacher['aadhar_number'] ?? '') ?>,
    expectedQual: <?= json_encode($teacher['qualification'] ?? '') ?>
};

document.addEventListener('DOMContentLoaded', function () {
    if (ADMIN_OCR_CFG.hasAnyDoc && !ADMIN_OCR_CFG.hasSavedReport) {
        executeAdminOcrScan('both');
    }
});

function buildAdminOcrHtml(report, scope, extractedText) {
    const esc = EduSysOCR.escapeHtml;
    const ac = report.aadhaar_check || {};
    const cc = report.certificate_check || {};
    const namePct = scope === 'aadhaar' ? (ac.name_match_pct ?? report.name_match_pct) : (scope === 'certificate' ? (cc.name_match_pct ?? report.name_match_pct) : report.name_match_pct);
    const aadhaarMatched = !!(ac.number_matched || ac.masked_last4_matched || report.aadhaar_exact_match);
    const qualPct = cc.qualification_match_pct ?? report.qualification_match_pct ?? 0;

    let html = report.passed
        ? `<div class="alert alert-success" style="margin-bottom:10px;padding:10px 12px;font-size:0.83rem;"><i class="fa-solid fa-circle-check"></i> <strong>OCR Match Passed</strong></div>`
        : `<div class="alert alert-danger" style="margin-bottom:10px;padding:10px 12px;font-size:0.83rem;"><strong><i class="fa-solid fa-triangle-exclamation"></i> OCR Flagged Issues:</strong><ul style="margin:5px 0 0 18px;padding:0;">${(report.issues || []).map(x => `<li>${esc(x)}</li>`).join('')}</ul></div>`;

    html += `<ul style="list-style:none;padding:0;margin:0;font-size:0.84rem;line-height:1.85;">
        <li><i class="fa-solid fa-${namePct >= 60 ? 'check' : 'xmark'}" style="color:var(--${namePct >= 60 ? 'success' : 'danger'})"></i> Profile Name Match: <strong>${namePct}%</strong></li>
        <li><i class="fa-solid fa-eye" style="color:var(--primary)"></i> Document Clarity: <strong>${esc(report.clarity_label)} (${report.clarity_score}%)</strong></li>`;
    if (scope === 'aadhaar' || scope === 'both') {
        html += `<li><i class="fa-solid fa-id-card" style="color:var(--${aadhaarMatched ? 'success' : 'danger'})"></i> Aadhaar Number Check: <strong>${aadhaarMatched ? 'Matched' : 'Not Matched'}</strong></li>`;
    }
    if (scope === 'certificate' || scope === 'both') {
        html += `<li><i class="fa-solid fa-graduation-cap" style="color:var(--primary)"></i> Qualification Match: <strong>${qualPct}%</strong></li>`;
    }
    html += `</ul>`;

    if (report.ai_summary) {
        html += `<div style="margin-top:10px;padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);font-size:0.82rem;"><strong><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Verification Summary:</strong> ${esc(report.ai_summary)}</div>`;
    }
    if (extractedText) {
        html += `<details style="margin-top:8px;"><summary style="cursor:pointer;font-size:0.82rem;font-weight:600;color:var(--primary);">View Extracted OCR Text</summary><pre style="margin-top:6px;padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);white-space:pre-wrap;font-size:0.76rem;max-height:180px;overflow:auto;">${esc(extractedText)}</pre></details>`;
    }
    return html;
}

async function executeAdminOcrScan(target) {
    const uiMap = {
        aadhaar:     { btn: 'scanAadhaarBtn', prog: 'aadhaarOcrProgress', st: 'aadhaarOcrStatusText', bar: 'aadhaarOcrBar', out: 'aadhaarOcrResult' },
        certificate: { btn: 'scanCertBtn',    prog: 'certOcrProgress',    st: 'certOcrStatusText',    bar: 'certOcrBar',    out: 'certOcrResult' },
        both:        { btn: 'scanBothBtn',    prog: 'bothOcrProgress',    st: 'bothOcrStatusText',    bar: 'bothOcrBar',    out: 'bothOcrResult' }
    };
    const ui = uiMap[target];
    if (!ui) return;

    const scanAadhaar = (target === 'aadhaar' || target === 'both') && !!ADMIN_OCR_CFG.aadharUrl;
    const scanCert    = (target === 'certificate' || target === 'both') && !!ADMIN_OCR_CFG.certUrl;
    if (!scanAadhaar && !scanCert) {
        alert('No document uploaded to scan.');
        return;
    }

    const btn = document.getElementById(ui.btn);
    const prog = document.getElementById(ui.prog);
    const st = document.getElementById(ui.st);
    const bar = document.getElementById(ui.bar);
    const out = document.getElementById(ui.out);

    if (btn) btn.disabled = true;
    if (prog) prog.style.display = 'block';

    try {
        let aadharRes = null;
        let certRes = null;

        if (scanAadhaar) {
            aadharRes = await EduSysOCR.scanDocument(ADMIN_OCR_CFG.aadharUrl, {
                maxPages: 2,
                deepScan: true,
                onProgress: (p, m) => {
                    const pct = scanCert ? Math.round(p * 0.5) : p;
                    if (st) st.textContent = 'Aadhaar: ' + m;
                    if (bar) bar.style.width = pct + '%';
                }
            });
        }
        if (scanCert) {
            certRes = await EduSysOCR.scanDocument(ADMIN_OCR_CFG.certUrl, {
                maxPages: 3,
                deepScan: true,
                onProgress: (p, m) => {
                    const pct = scanAadhaar ? 50 + Math.round(p * 0.5) : p;
                    if (st) st.textContent = 'Certificate: ' + m;
                    if (bar) bar.style.width = pct + '%';
                }
            });
        }

        const kycInput = target === 'aadhaar' ? { aadharRes } : (target === 'certificate' ? { certRes } : { aadharRes, certRes });
        const report = EduSysOCR.analyzeKycDocument(kycInput, {
            expectedName: ADMIN_OCR_CFG.expectedName,
            expectedAadhaar: (target === 'certificate') ? '' : ADMIN_OCR_CFG.expectedAadhaar,
            expectedQualification: (target === 'aadhaar') ? '' : ADMIN_OCR_CFG.expectedQual
        });

        const combinedText = [
            aadharRes ? ('=== AADHAAR ===\n' + (aadharRes.text || '')) : '',
            certRes ? ('=== CERTIFICATE ===\n' + (certRes.text || '')) : ''
        ].filter(Boolean).join('\n\n').trim();

        if (combinedText.length >= 15) {
            if (st) st.textContent = 'Generating AI verification summary...';
            try {
                const aiRes = await EduSysOCR.requestAiAnalysis('verify_teacher.php?id=' + ADMIN_OCR_CFG.tid, {
                    text: combinedText,
                    mode: 'kyc',
                    context: {
                        doc_type: target === 'aadhaar' ? 'Teacher Aadhaar Card' : (target === 'certificate' ? 'Teacher Certificate' : 'Teacher KYC Documents'),
                        expected_name: ADMIN_OCR_CFG.expectedName,
                        expected_aadhaar: ADMIN_OCR_CFG.expectedAadhaar,
                        expected_qualification: ADMIN_OCR_CFG.expectedQual
                    }
                });
                if (aiRes && aiRes.success && aiRes.analysis) {
                    report.ai_summary = aiRes.analysis.summary || '';
                }
            } catch (e) {}
        }

        const fd = new FormData();
        fd.append('action', 'save_ocr_analysis');
        fd.append('doc', target);
        fd.append('ocr_analysis_json', JSON.stringify(report));
        await fetch('verify_teacher.php?id=' + ADMIN_OCR_CFG.tid, { method: 'POST', credentials: 'same-origin', body: fd });

        if (out) out.innerHTML = buildAdminOcrHtml(report, target, combinedText || '(No readable text detected)');
    } catch (err) {
        if (out) out.innerHTML = '<div class="alert alert-danger">' + EduSysOCR.escapeHtml(err.message || 'OCR verification failed') + '</div>';
    } finally {
        if (prog) prog.style.display = 'none';
        if (btn) btn.disabled = false;
    }
}
</script>

<?php require_once '../includes/footer.php'; ?>
