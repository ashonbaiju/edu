<?php
require_once '../includes/header.php';
require_once '../includes/ocr_helper.php';
requireRole('teacher');
ensureTeacherOcrColumn($conn);

$uid     = (int)$_SESSION['user_id'];
$teacher = $conn->query("SELECT t.* FROM teachers t WHERE t.user_id=$uid")->fetch_assoc();
$tid     = (int)$teacher['id'];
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

        handleAvatarUpload($conn, $uid);

        $uStmt = $conn->prepare("UPDATE users SET name=? WHERE id=?");
        $uStmt->bind_param('si', $name, $uid);
        $uStmt->execute();
        $uStmt->close();

        $stmt = $conn->prepare("UPDATE teachers SET qualification=?, specialization=?, phone=?, address=?, gender=?, experience_years=? WHERE id=?");
        $stmt->bind_param('sssssii', $qual, $spec, $phone, $addr, $gender, $exp, $tid);
        $stmt->execute();
        $stmt->close();

        $_SESSION['name'] = $name;
        $msg = '<div class="alert alert-success">Profile updated!</div>';
        $teacher = $conn->query("SELECT t.* FROM teachers t WHERE t.user_id=$uid")->fetch_assoc();
    } elseif ($action === 'update_documents') {
        $aadharNum = trim((string)($_POST['aadhar_number'] ?? ($teacher['aadhar_number'] ?? '')));
        $uploadDir = __DIR__ . '/../uploads/documents/';
        if (!is_dir($uploadDir)) mkdir($uploadDir, 0777, true);

        $aadharFile = $teacher['aadhar_file'] ?? '';
        $certFile   = $teacher['certificate_file'] ?? '';
        $aadharUploaded = false;
        $certUploaded   = false;

        if (isset($_FILES['aadhar_doc']) && $_FILES['aadhar_doc']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['aadhar_doc']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
                $aadharFile = 'aadhar_' . $uid . '_' . time() . '.' . $ext;
                move_uploaded_file($_FILES['aadhar_doc']['tmp_name'], $uploadDir . $aadharFile);
                $aadharUploaded = true;
            }
        }
        if (isset($_FILES['certificate_doc']) && $_FILES['certificate_doc']['error'] === UPLOAD_ERR_OK) {
            $ext = strtolower(pathinfo($_FILES['certificate_doc']['name'], PATHINFO_EXTENSION));
            if (in_array($ext, ['pdf', 'jpg', 'jpeg', 'png', 'webp'], true)) {
                $certFile = 'cert_' . $uid . '_' . time() . '.' . $ext;
                move_uploaded_file($_FILES['certificate_doc']['tmp_name'], $uploadDir . $certFile);
                $certUploaded = true;
            }
        }

        $hasNewUpload = $aadharUploaded || $certUploaded;
        $newStatus = $teacher['verification_status'] ?? 'pending_submission';
        if ($hasNewUpload && $newStatus !== 'verified') {
            $newStatus = 'submitted';
        }
        $newAadhaarStatus = $aadharUploaded ? 'pending' : ($teacher['aadhar_status'] ?? 'pending');
        $newCertStatus    = $certUploaded ? 'pending' : ($teacher['certificate_status'] ?? 'pending');

        $sql = "UPDATE teachers SET
                    aadhar_number = ?,
                    aadhar_file = ?,
                    certificate_file = ?,
                    aadhar_status = ?,
                    certificate_status = ?,
                    verification_status = ?"
            . ($hasNewUpload ? ", ocr_analysis = NULL" : "")
            . " WHERE id = ?";
        $stmt = $conn->prepare($sql);
        if ($stmt && $stmt->bind_param('ssssssi', $aadharNum, $aadharFile, $certFile, $newAadhaarStatus, $newCertStatus, $newStatus, $tid) && $stmt->execute()) {
            $msg = '<div class="alert alert-success">Documents saved! Admin will review and verify your profile.</div>';
            $teacher = $conn->query("SELECT t.* FROM teachers t WHERE t.user_id=$uid")->fetch_assoc();
        } else {
            $msg = '<div class="alert alert-danger">Could not update document details.</div>';
        }
        if ($stmt) $stmt->close();
    }
}

$user = $conn->query("SELECT * FROM users WHERE id=$uid")->fetch_assoc();
$isVerified = (($teacher['verification_status'] ?? '') === 'verified');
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
                    <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:8px;">
                        <span class="badge-pill <?= $isVerified ? 'badge-success' : 'badge-danger' ?>">
                            <i class="fa-solid <?= $isVerified ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i>
                            <?= $isVerified ? 'Verified' : 'Not Verified' ?>
                        </span>
                    </div>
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

    <!-- Verification Status & Document Upload Section (Verification performed by Admin) -->
    <div class="form-card" style="grid-column:1/-1;">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;margin-bottom:18px;padding-bottom:14px;border-bottom:1px solid var(--border-color);">
            <div>
                <h3 style="margin:0;"><i class="fa-solid fa-id-card-clip" style="color:var(--primary);"></i> Verification Status &amp; Documents</h3>
                <p style="margin:4px 0 0;font-size:0.85rem;color:var(--text-secondary);">Upload your Aadhaar card &amp; educational certificate. Verification is completed by the Administrator.</p>
            </div>
            <span class="badge-pill <?= $isVerified ? 'badge-success' : 'badge-danger' ?>" style="font-size:0.85rem;padding:6px 14px;">
                <i class="fa-solid <?= $isVerified ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i>
                <?= $isVerified ? 'Verified' : 'Not Verified' ?>
            </span>
        </div>

        <form method="POST" enctype="multipart/form-data">
            <input type="hidden" name="action" value="update_documents">
            <div class="form-grid">
                <div class="form-group">
                    <label>Aadhaar Number</label>
                    <input type="text" name="aadhar_number" class="form-control" value="<?= htmlspecialchars($teacher['aadhar_number'] ?? '') ?>" placeholder="12-digit Aadhaar Number">
                </div>
                <div></div>

                <div class="form-group">
                    <label>Aadhaar Card (PDF / Image)</label>
                    <input type="file" name="aadhar_doc" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp">
                    <?php if (!empty($teacher['aadhar_file'])): ?>
                        <small style="display:inline-block;margin-top:6px;">
                            Uploaded: <a href="<?= BASE_URL ?>uploads/documents/<?= htmlspecialchars($teacher['aadhar_file']) ?>" target="_blank" style="color:var(--primary);"><?= htmlspecialchars($teacher['aadhar_file']) ?></a>
                        </small>
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label>+2 / Degree Certificate (PDF / Image)</label>
                    <input type="file" name="certificate_doc" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp">
                    <?php if (!empty($teacher['certificate_file'])): ?>
                        <small style="display:inline-block;margin-top:6px;">
                            Uploaded: <a href="<?= BASE_URL ?>uploads/documents/<?= htmlspecialchars($teacher['certificate_file']) ?>" target="_blank" style="color:var(--primary);"><?= htmlspecialchars($teacher['certificate_file']) ?></a>
                        </small>
                    <?php endif; ?>
                </div>
            </div>

            <div style="margin-top:16px;display:flex;gap:10px;flex-wrap:wrap;align-items:center;">
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-upload"></i> Upload Documents</button>
                <small style="color:var(--text-secondary);">Status will show Verified once Admin verifies your documents.</small>
            </div>
        </form>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>
