<?php
/** Parent — Learning Packages */
require_once '../includes/header.php';
require_once '_parent_helper.php';

$pid = (int)$_SESSION['user_id'];
$msg = '';

// Handle Parent Package Inquiry / Purchase Request -> notifies teacher & logs message
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'inquire_package') {
    $pkgId = (int)($_POST['package_id'] ?? 0);
    $pkg = $conn->query("
        SELECT p.*, p.teacher_id AS teacher_uid, u.name AS teacher_name
        FROM batches p
        LEFT JOIN users u ON p.teacher_id = u.id
        WHERE p.id = $pkgId AND p.batch_type = 'package'
        LIMIT 1
    ")->fetch_assoc();

    if ($pkg && !empty($pkg['teacher_uid'])) {
        $teacherUid = (int)$pkg['teacher_uid'];
        $text = "Hi, I would like to enroll my child ({$child_name}) in the package: {$pkg['name']} (₹" . number_format((float)$pkg['price'], 2) . "). Please share the next steps.";
        $stmt = $conn->prepare("INSERT INTO communications (channel_type, sender_id, target_id, body) VALUES ('dm', ?, ?, ?)");
        if ($stmt && $stmt->bind_param('iis', $pid, $teacherUid, $text) && $stmt->execute()) {
            require_once __DIR__ . '/../includes/notification_helper.php';
            notifyNewMessage($conn, $pid, (string)($_SESSION['name'] ?? 'Parent'), $teacherUid, 0, $text);
            $msg = '<div class="alert alert-success"><i class="fa-solid fa-check-circle"></i> Inquiry sent to ' . htmlspecialchars($pkg['teacher_name'] ?? 'Teacher') . '! You can continue chatting in <a href="messages.php?with=' . $teacherUid . '">Messages</a>.</div>';
        }
        if ($stmt) $stmt->close();
    }
}

// Mark package notifications as read when visiting Packages page
$conn->query("UPDATE communications SET is_read = 1 WHERE channel_type = 'notification' AND target_id = $pid AND sub_type = 'package' AND is_read = 0");

$typeFilter = $_GET['type'] ?? '';
$allowedTypes = ['all_subjects', 'specific_subject', 'extracurricular'];
$whereType = "WHERE p.batch_type = 'package'" . (in_array($typeFilter, $allowedTypes, true)
    ? " AND p.package_type = '" . $conn->real_escape_string($typeFilter) . "'"
    : '');

$packages = $conn->query("
    SELECT p.*, p.package_type AS type, u.name AS teacher_name, u.id AS teacher_uid
    FROM batches p
    LEFT JOIN users u ON p.teacher_id = u.id
    $whereType
    ORDER BY p.id DESC
");
?>
<div class="page-header">
    <div>
        <h1>Learning Packages</h1>
        <p>Browse special subject &amp; all-subject packages for <?= htmlspecialchars($child_name) ?></p>
    </div>
</div>

<?= $msg ?>

<div style="display:flex;gap:10px;margin-bottom:20px;flex-wrap:wrap;">
    <a href="packages.php" class="btn <?= $typeFilter === '' ? 'btn-primary' : 'btn-outline' ?> btn-sm">All Packages</a>
    <a href="?type=all_subjects" class="btn <?= $typeFilter === 'all_subjects' ? 'btn-primary' : 'btn-outline' ?> btn-sm">All Subjects</a>
    <a href="?type=specific_subject" class="btn <?= $typeFilter === 'specific_subject' ? 'btn-primary' : 'btn-outline' ?> btn-sm">Specific Subject</a>
    <a href="?type=extracurricular" class="btn <?= $typeFilter === 'extracurricular' ? 'btn-primary' : 'btn-outline' ?> btn-sm">Extracurricular</a>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(290px,1fr));gap:20px;">
    <?php if (!$packages || $packages->num_rows === 0): ?>
    <div class="table-card" style="text-align:center;padding:40px;grid-column:1/-1;">
        <i class="fa-solid fa-box-open" style="font-size:3rem;color:var(--text-secondary);margin-bottom:12px;"></i>
        <h3 style="color:var(--text-secondary);">No learning packages available yet</h3>
    </div>
    <?php else: while ($p = $packages->fetch_assoc()): ?>
    <div style="background:var(--background);border-radius:18px;box-shadow:var(--neu-md);padding:24px;border-top:5px solid var(--primary);display:flex;flex-direction:column;position:relative;">
        <span class="badge-pill badge-info" style="position:absolute;top:16px;right:16px;"><?= ucfirst(str_replace('_', ' ', (string)$p['type'])) ?></span>
        <div style="width:46px;height:46px;border-radius:14px;background:rgba(108,99,255,0.12);display:flex;align-items:center;justify-content:center;color:var(--secondary);margin-bottom:14px;font-size:1.2rem;">
            <i class="fa-solid fa-box"></i>
        </div>
        <h4 style="margin:0 0 6px;padding-right:80px;"><?= htmlspecialchars($p['name']) ?></h4>
        <p style="font-size:0.83rem;color:var(--text-secondary);margin:0 0 14px;flex:1;"><?= htmlspecialchars($p['description'] ?? '') ?></p>
        <div style="font-size:1.45rem;font-weight:800;color:var(--primary);margin-bottom:4px;">₹<?= number_format((float)$p['price'], 2) ?></div>
        <div style="font-size:0.8rem;color:var(--text-secondary);margin-bottom:8px;">
            Duration: <strong><?= (int)$p['duration_months'] ?> month<?= (int)$p['duration_months'] !== 1 ? 's' : '' ?></strong>
        </div>
        <div style="font-size:0.82rem;color:var(--text-primary);margin-bottom:16px;">
            <i class="fa-solid fa-chalkboard-user" style="margin-right:6px;"></i>
            <strong>Teacher:</strong> <?= htmlspecialchars($p['teacher_name'] ?? 'EduSys Faculty') ?>
        </div>
        <?php if (!empty($p['teacher_uid'])): ?>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
            <form method="POST" style="flex:1;">
                <input type="hidden" name="action" value="inquire_package">
                <input type="hidden" name="package_id" value="<?= (int)$p['id'] ?>">
                <button type="submit" class="btn btn-primary btn-sm" style="width:100%;">
                    <i class="fa-solid fa-paper-plane"></i> Request Package
                </button>
            </form>
            <a href="messages.php?with=<?= (int)$p['teacher_uid'] ?>" class="btn btn-outline btn-sm" title="Message Teacher">
                <i class="fa-solid fa-comment-dots"></i> Chat
            </a>
        </div>
        <?php endif; ?>
    </div>
    <?php endwhile; endif; ?>
</div>

<?php require_once '../includes/footer.php'; ?>
