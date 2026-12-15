<?php
require_once '../config/db.php';
require_once '../includes/auth.php';
require_once '../includes/ocr_helper.php';
requireRole('teacher');

$user_id = (int)$_SESSION['user_id'];
ensureTeacherOcrColumn($conn);

$teacher = $conn->query("SELECT * FROM users WHERE id = $user_id AND role = 'teacher'")->fetch_assoc();
if (!$teacher) {
    echo "Teacher record not found.";
    exit;
}

$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $aadhar_number    = trim((string)($_POST['aadhar_number'] ?? ''));
    $address          = trim((string)($_POST['address'] ?? ''));
    $specialization   = trim((string)($_POST['specialization'] ?? ''));
    $qualification    = trim((string)($_POST['qualification'] ?? ''));
    $experience_years = (int)($_POST['experience_years'] ?? 0);
    $phone            = trim((string)($_POST['phone'] ?? ''));

    $upload_dir = __DIR__ . '/../uploads/documents/';
    if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);

    $aadhar_file = $teacher['aadhar_file'] ?? '';
    $certificate_file = $teacher['certificate_file'] ?? '';
    $aadharUploaded = false;
    $certUploaded = false;

    if (isset($_FILES['aadhar_doc']) && $_FILES['aadhar_doc']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['aadhar_doc']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
            $aadhar_file = 'aadhar_' . $user_id . '_' . time() . '.' . $ext;
            move_uploaded_file($_FILES['aadhar_doc']['tmp_name'], $upload_dir . $aadhar_file);
            $aadharUploaded = true;
        }
    }

    if (isset($_FILES['certificate_doc']) && $_FILES['certificate_doc']['error'] === UPLOAD_ERR_OK) {
        $ext = strtolower(pathinfo($_FILES['certificate_doc']['name'], PATHINFO_EXTENSION));
        if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
            $certificate_file = 'cert_' . $user_id . '_' . time() . '.' . $ext;
            move_uploaded_file($_FILES['certificate_doc']['tmp_name'], $upload_dir . $certificate_file);
            $certUploaded = true;
        }
    }

    if ($aadhar_number !== '' && $address !== '' && $aadhar_file !== '' && $certificate_file !== '') {
        $newStatus = ($teacher['verification_status'] === 'verified') ? 'verified' : 'submitted';
        $newAadhaarStatus = $aadharUploaded ? 'pending' : ($teacher['aadhar_status'] ?? 'pending');
        $newCertStatus = $certUploaded ? 'pending' : ($teacher['certificate_status'] ?? 'pending');
        $clearOcr = ($aadharUploaded || $certUploaded);

        $sql = "UPDATE users SET
                    aadhar_number = ?,
                    address = ?,
                    specialization = ?,
                    qualification = ?,
                    experience_years = ?,
                    phone = ?,
                    aadhar_file = ?,
                    certificate_file = ?,
                    aadhar_status = ?,
                    certificate_status = ?,
                    verification_status = ?"
            . ($clearOcr ? ", ocr_analysis = NULL" : "")
            . " WHERE id = ?";
        $stmt = $conn->prepare($sql);
        if ($stmt) {
            $stmt->bind_param(
                'ssssissssssi',
                $aadhar_number,
                $address,
                $specialization,
                $qualification,
                $experience_years,
                $phone,
                $aadhar_file,
                $certificate_file,
                $newAadhaarStatus,
                $newCertStatus,
                $newStatus,
                $user_id
            );
            if ($stmt->execute()) {
                $msg = '<div class="alert alert-success">Details &amp; documents uploaded! Your status will change to Verified once Admin verifies your documents.</div>';
                $teacher = $conn->query("SELECT * FROM users WHERE id = $user_id AND role = 'teacher'")->fetch_assoc();
            } else {
                $msg = '<div class="alert alert-danger">Error saving data.</div>';
            }
            $stmt->close();
        }
    } else {
        $msg = '<div class="alert alert-warning">Please fill all required fields and upload both documents.</div>';
    }
}

$isVerified = (($teacher['verification_status'] ?? '') === 'verified');
$isSubmitted = (($teacher['verification_status'] ?? '') === 'submitted');
$isRejected = (($teacher['verification_status'] ?? '') === 'rejected');

require_once '../includes/header.php';
?>

<div class="page-header">
    <div>
        <h1>Verification Status</h1>
        <p>Submit your details and documents for Administrator verification.</p>
    </div>
    <div class="page-actions">
        <span class="badge-pill <?= $isVerified ? 'badge-success' : 'badge-danger' ?>" style="font-size:0.9rem;padding:8px 16px;">
            <i class="fa-solid <?= $isVerified ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i>
            <?= $isVerified ? 'Verified' : 'Not Verified' ?>
        </span>
    </div>
</div>

<?= $msg ?>

<?php if ($isVerified): ?>
    <div class="alert alert-success">
        <i class="fa-solid fa-check-circle"></i> <strong>Status: Verified.</strong> Your account has been verified by the administrator.
    </div>
<?php elseif ($isSubmitted): ?>
    <div class="alert alert-info">
        <i class="fa-solid fa-clock"></i> <strong>Status: Not Verified.</strong> Your documents have been submitted and are waiting for administrator verification.
    </div>
<?php elseif ($isRejected): ?>
    <div class="alert alert-danger">
        <i class="fa-solid fa-times-circle"></i> <strong>Status: Not Verified.</strong> Your previous submission was rejected by Admin. Please update your details and re-upload valid documents.
    </div>
<?php else: ?>
    <div class="alert alert-warning">
        <i class="fa-solid fa-triangle-exclamation"></i> <strong>Status: Not Verified.</strong> Please upload your details and documents so the administrator can verify your profile.
    </div>
<?php endif; ?>

<div class="form-card" style="max-width: 800px; margin: 0 auto; padding: 30px;">
    <h3>Teacher Details &amp; Documents</h3>
    <form method="POST" enctype="multipart/form-data">
        <div class="form-grid">
            <div class="form-group">
                <label>Aadhaar Number *</label>
                <input type="text" name="aadhar_number" class="form-control" value="<?= htmlspecialchars($teacher['aadhar_number'] ?? '') ?>" <?= ($isSubmitted || $isVerified) ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group">
                <label>Phone Number *</label>
                <input type="text" name="phone" class="form-control" value="<?= htmlspecialchars($teacher['phone'] ?? '') ?>" <?= ($isSubmitted || $isVerified) ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group">
                <label>Qualification *</label>
                <input type="text" name="qualification" class="form-control" value="<?= htmlspecialchars($teacher['qualification'] ?? '') ?>" <?= ($isSubmitted || $isVerified) ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group">
                <label>Specialization *</label>
                <input type="text" name="specialization" class="form-control" value="<?= htmlspecialchars($teacher['specialization'] ?? '') ?>" <?= ($isSubmitted || $isVerified) ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group">
                <label>Experience (Years) *</label>
                <input type="number" name="experience_years" class="form-control" value="<?= htmlspecialchars((string)($teacher['experience_years'] ?? '')) ?>" <?= ($isSubmitted || $isVerified) ? 'readonly' : 'required' ?>>
            </div>
            <div class="form-group" style="grid-column: 1 / -1;">
                <label>Full Address *</label>
                <textarea name="address" class="form-control" rows="3" <?= ($isSubmitted || $isVerified) ? 'readonly' : 'required' ?>><?= htmlspecialchars($teacher['address'] ?? '') ?></textarea>
            </div>

            <?php if (!$isSubmitted && !$isVerified): ?>
            <div class="form-group" style="grid-column: 1 / -1; padding-top:15px; border-top: 1px solid var(--border-color);">
                <h3 style="margin:0;">Upload Documents for Admin Verification</h3>
                <p style="font-size: 0.85rem; color: var(--text-secondary); margin: 4px 0 0;">Admin will review and verify your documents separately.</p>
            </div>

            <div class="form-group">
                <label>Aadhaar Card (PDF/Image) <?= empty($teacher['aadhar_file']) ? '*' : '' ?></label>
                <input type="file" name="aadhar_doc" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp" <?= empty($teacher['aadhar_file']) ? 'required' : '' ?>>
                <?php if (!empty($teacher['aadhar_file'])): ?>
                    <small style="display:inline-block;margin-top:6px;">Current: <a href="<?= BASE_URL ?>uploads/documents/<?= htmlspecialchars($teacher['aadhar_file']) ?>" target="_blank"><?= htmlspecialchars($teacher['aadhar_file']) ?></a></small>
                <?php endif; ?>
            </div>
            <div class="form-group">
                <label>+2 / Degree Certificate (PDF/Image) <?= empty($teacher['certificate_file']) ? '*' : '' ?></label>
                <input type="file" name="certificate_doc" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp" <?= empty($teacher['certificate_file']) ? 'required' : '' ?>>
                <?php if (!empty($teacher['certificate_file'])): ?>
                    <small style="display:inline-block;margin-top:6px;">Current: <a href="<?= BASE_URL ?>uploads/documents/<?= htmlspecialchars($teacher['certificate_file']) ?>" target="_blank"><?= htmlspecialchars($teacher['certificate_file']) ?></a></small>
                <?php endif; ?>
            </div>

            <div class="form-group" style="grid-column: 1 / -1; margin-top: 20px;">
                <button type="submit" class="btn btn-primary btn-lg" style="width: 100%;"><i class="fa-solid fa-paper-plane"></i> Submit Documents</button>
            </div>
            <?php endif; ?>
        </div>
    </form>
</div>

<?php require_once '../includes/footer.php'; ?>
