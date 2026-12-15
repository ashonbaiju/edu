<?php
require_once '../includes/header.php';
requireRole('teacher');

$uid = (int)$_SESSION['user_id'];
$tid = $uid;

$msg = '';

// Handle Location Update directly on users
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_location') {
    $address = trim((string)($_POST['address'] ?? ''));
    $city    = trim((string)($_POST['city'] ?? ''));
    $pincode = trim((string)($_POST['pincode'] ?? ''));
    $lan     = (float)$_POST['latitude'];
    $lon     = (float)$_POST['longitude'];
    $active  = isset($_POST['is_offline_active']) ? 1 : 0;

    $stmtLoc = $conn->prepare("UPDATE users SET address=?, city=?, pincode=?, latitude=?, longitude=?, is_offline_active=? WHERE id=?");
    if ($stmtLoc && $stmtLoc->bind_param('sssddii', $address, $city, $pincode, $lan, $lon, $active, $uid) && $stmtLoc->execute()) {
        $msg = '<div class="alert alert-success">Location settings updated successfully!</div>';
    } else {
        $msg = '<div class="alert alert-danger">Error: ' . htmlspecialchars($conn->error) . '</div>';
    }
    if ($stmtLoc) $stmtLoc->close();
}

// Handle Batch Creation
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'add_batch') {
    $subject_id = (int)$_POST['subject_id'];
    $grade = trim((string)$_POST['grade']);
    $timings = trim((string)$_POST['timings']);
    $fees = (float)$_POST['fees'];
    $seats = (int)$_POST['seats'];
    $subRow = $conn->query("SELECT setting_value FROM app_settings WHERE id=$subject_id AND setting_group='subject'")->fetch_assoc();
    $bName = ($subRow['setting_value'] ?? 'Offline') . ' - ' . $grade;

    $stmtB = $conn->prepare("INSERT INTO batches (batch_type, name, teacher_id, subject_id, grade, schedule, price, max_students, available_seats, status) VALUES ('offline_batch', ?, ?, ?, ?, ?, ?, ?, ?, 'active')");
    if ($stmtB && $stmtB->bind_param('siissdii', $bName, $tid, $subject_id, $grade, $timings, $fees, $seats, $seats) && $stmtB->execute()) {
        $msg = '<div class="alert alert-success">Offline batch created successfully!</div>';
    } else {
        $msg = '<div class="alert alert-danger">Error creating batch: ' . htmlspecialchars($conn->error) . '</div>';
    }
    if ($stmtB) $stmtB->close();
}

// Handle Request Approval
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'handle_request') {
    $req_id = (int)$_POST['request_id'];
    $status = in_array($_POST['status'] ?? '', ['approved', 'rejected'], true) ? $_POST['status'] : 'rejected';
    $batch_id = (int)$_POST['batch_id'];

    $conn->begin_transaction();
    try {
        $stmtUpd = $conn->prepare("UPDATE batch_enrollments SET status=?, enrolled_at=IF(?='approved', NOW(), enrolled_at) WHERE id=?");
        $stmtUpd->bind_param('ssi', $status, $status, $req_id);
        $stmtUpd->execute();
        $stmtUpd->close();
        if ($status === 'approved') {
            $conn->query("UPDATE batches SET available_seats = GREATEST(0, available_seats - 1) WHERE id=$batch_id AND batch_type='offline_batch'");
        }
        // Notify student
        $req_info = $conn->query("SELECT obr.student_id AS suid, u.name as tname FROM batch_enrollments obr JOIN batches ob ON obr.batch_id=ob.id JOIN users u ON ob.teacher_id=u.id WHERE obr.id=$req_id")->fetch_assoc();
        if ($req_info) {
            $suid = (int)$req_info['suid'];
            $tname = $req_info['tname'];
            $nTitle = "Enrollment {$status}";
            $nBody = "Your enrollment request to {$tname} has been {$status}.";
            $stmtNf = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', ?, ?, ?, ?)");
            if ($stmtNf) {
                $stmtNf->bind_param('siss', $status, $suid, $nTitle, $nBody);
                $stmtNf->execute();
                $stmtNf->close();
            }
        }
        $conn->commit();
        $msg = '<div class="alert alert-success">Request ' . $status . ' updated!</div>';
    } catch (Exception $e) {
        $conn->rollback();
        $msg = '<div class="alert alert-danger">Error updating request.</div>';
    }
}

$loc = $conn->query("SELECT address, city, pincode, latitude, longitude, is_offline_active FROM users WHERE id=$uid")->fetch_assoc();
$batches = $conn->query("SELECT ob.*, ob.schedule AS timings, ob.price AS fees, ob.max_students AS total_seats, s.setting_value as subject_name FROM batches ob JOIN app_settings s ON ob.subject_id=s.id AND s.setting_group='subject' WHERE ob.batch_type='offline_batch' AND ob.teacher_id=$tid");
$subjects = $conn->query("SELECT id, setting_key AS code, setting_value AS name FROM app_settings WHERE setting_group='subject' ORDER BY setting_value");
$requests = $conn->query("SELECT obr.*, obr.remarks AS request_note, u.name as student_name, u.roll_number, ob.grade, sub.setting_value as subject_name, ob.id as b_id FROM batch_enrollments obr JOIN users u ON obr.student_id=u.id JOIN batches ob ON obr.batch_id=ob.id JOIN app_settings sub ON ob.subject_id=sub.id AND sub.setting_group='subject' WHERE ob.batch_type='offline_batch' AND ob.teacher_id=$tid AND obr.status='pending'");

?>

<div class="page-header">
    <div>
        <h1>Offline Tuition Setup</h1>
        <p>Set your center location and manage offline batches.</p>
    </div>
    <div class="page-actions">
        <button class="btn btn-primary" onclick="openModal('addBatchModal')"><i class="fa-solid fa-plus"></i> New Offline Batch</button>
    </div>
</div>

<?= $msg ?>

<div class="charts-grid">
    <!-- Location Setup Card -->
    <div class="form-card">
        <div class="chart-title">Center Location & Visibility</div>
        <form method="POST">
            <input type="hidden" name="action" value="update_location">
            <div class="form-group">
                <label>Tuition Address *</label>
                <textarea name="address" class="form-control" required rows="2"><?= $loc['address'] ?? '' ?></textarea>
            </div>
            <div class="form-grid">
                <div class="form-group">
                    <label>City *</label>
                    <input type="text" name="city" class="form-control" value="<?= $loc['city'] ?? '' ?>" required>
                </div>
                <div class="form-group">
                    <label>Pincode *</label>
                    <input type="text" name="pincode" class="form-control" value="<?= $loc['pincode'] ?? '' ?>" required>
                </div>
            </div>
            <div class="form-grid">
                <div class="form-group">
                    <label>Latitude <small>(Auto-detected or Manual)</small></label>
                    <input type="text" id="lat" name="latitude" class="form-control" value="<?= $loc['latitude'] ?? '' ?>" required>
                </div>
                <div class="form-group">
                    <label>Longitude <small>(Auto-detected or Manual)</small></label>
                    <input type="text" id="lng" name="longitude" class="form-control" value="<?= $loc['longitude'] ?? '' ?>" required>
                </div>
            </div>
            <div style="margin:15px 0;">
                <button type="button" class="btn btn-outline btn-sm" onclick="getLocation()"><i class="fa-solid fa-location-crosshairs"></i> Get Current Location</button>
            </div>
            <label class="toggle-switch">
                <input type="checkbox" name="is_offline_active" <?= (isset($loc['is_offline_active']) && $loc['is_offline_active']) ? 'checked' : '' ?>>
                <span class="slider"></span>
                <span>Enable Offline Tuition Mode</span>
            </label>
            <div style="margin-top:20px;">
                <button type="submit" class="btn btn-primary">Save Settings</button>
            </div>
        </form>
    </div>

    <!-- Active Offline Batches -->
    <div class="chart-card">
        <div class="chart-title">Offline Batches</div>
        <?php if (!$batches || $batches->num_rows === 0): ?>
        <p class="empty-msg">No offline batches created yet.</p>
        <?php else: while($b = $batches->fetch_assoc()): ?>
        <div style="padding:15px;background:var(--background);border-radius:15px;margin-bottom:12px;box-shadow:var(--neu-sm);">
            <div style="display:flex;justify-content:space-between;align-items:flex-start;">
                <div>
                    <strong style="font-size:1rem;"><?= htmlspecialchars($b['subject_name']) ?></strong><br>
                    <span style="font-size:0.8rem;color:var(--text-secondary);"><?= $b['grade'] ?> &middot; <?= htmlspecialchars($b['timings']) ?></span>
                </div>
                <span class="badge-pill badge-info">₹<?= number_format($b['fees']) ?></span>
            </div>
            <div style="margin-top:10px;display:flex;justify-content:space-between;align-items:center;">
                <span style="font-size:0.85rem;"><i class="fa-solid fa-users"></i> <?= $b['available_seats'] ?> / <?= $b['total_seats'] ?> seats left</span>
                <?php if ($b['available_seats'] == 0): ?><span class="badge-pill badge-danger">FULL</span><?php endif; ?>
            </div>
        </div>
        <?php endwhile; endif; ?>
    </div>
</div>

<!-- Joining Requests -->
<div class="table-card" style="margin-top:25px;">
    <div class="table-header"><h3>Offline Enrollment Requests</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Student</th><th>Batch Target</th><th>Note</th><th>Action</th></tr></thead>
            <tbody>
                <?php if (!$requests || $requests->num_rows === 0): ?>
                <tr><td colspan="4" class="empty-msg">No pending requests.</td></tr>
                <?php else: while($r = $requests->fetch_assoc()): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($r['student_name']) ?></strong><br><small><?= $r['roll_number'] ?></small></td>
                    <td><?= htmlspecialchars($r['subject_name']) ?> (<?= $r['grade'] ?>)</td>
                    <td><small style="color:var(--text-secondary);"><?= htmlspecialchars($r['request_note'] ?: '-') ?></small></td>
                    <td>
                        <div style="display:flex;gap:5px;">
                            <form method="POST"><input type="hidden" name="action" value="handle_request"><input type="hidden" name="request_id" value="<?= $r['id'] ?>"><input type="hidden" name="batch_id" value="<?= $r['b_id'] ?>"><button type="submit" name="status" value="approved" class="btn btn-sm btn-primary">Approve</button></form>
                            <form method="POST"><input type="hidden" name="action" value="handle_request"><input type="hidden" name="request_id" value="<?= $r['id'] ?>"><input type="hidden" name="batch_id" value="<?= $r['b_id'] ?>"><button type="submit" name="status" value="rejected" class="btn btn-sm btn-outline">Reject</button></form>
                        </div>
                    </td>
                </tr>
                <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add Batch Modal -->
<div class="modal-overlay" id="addBatchModal">
    <div class="modal">
        <div class="modal-header"><h3>Create Offline Batch</h3><button class="modal-close" onclick="closeModal('addBatchModal')">&times;</button></div>
        <form method="POST">
            <input type="hidden" name="action" value="add_batch">
            <div class="form-group"><label>Subject *</label><select name="subject_id" class="form-control" required><?php if ($subjects) { while($s = $subjects->fetch_assoc()) echo "<option value='{$s['id']}'>{$s['name']}</option>"; } ?></select></div>
            <div class="form-group"><label>Grade / Class *</label><input type="text" name="grade" class="form-control" placeholder="e.g. Class 10th" required></div>
            <div class="form-group"><label>Timings *</label><input type="text" name="timings" class="form-control" placeholder="e.g. Mon, Wed 4PM-5PM" required></div>
            <div class="form-grid">
                <div class="form-group"><label>Monthly Fees (₹) *</label><input type="number" name="fees" class="form-control" required></div>
                <div class="form-group"><label>Total Seats *</label><input type="number" name="seats" class="form-control" required></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('addBatchModal')">Cancel</button><button type="submit" class="btn btn-primary">Create Batch</button></div>
        </form>
    </div>
</div>

<script>
function getLocation() {
    if (navigator.geolocation) {
        navigator.geolocation.getCurrentPosition(pos => {
            document.getElementById('lat').value = pos.coords.latitude.toFixed(8);
            document.getElementById('lng').value = pos.coords.longitude.toFixed(8);
        }, err => alert("Please allow location access or enter coordinates manually."));
    } else {
        alert("Geolocation is not supported by this browser.");
    }
}
function openModal(id) { document.getElementById(id).style.display = 'flex'; }
function closeModal(id) { document.getElementById(id).style.display = 'none'; }
// ── Real-time: Poll for new enrollment requests every 15s ──
let lastReqSeen = 0;
setInterval(() => {
    fetch(BASE_URL + 'check-offline-reqs.php', { method:'POST', headers:{'Content-Type':'application/x-www-form-urlencoded'}, body:'since=' + lastReqSeen })
        .then(r => r.json())
        .then(d => {
            if (d.count > 0) {
                showToast(d.count + ' new enrollment request(s)! Refreshing...', 'info');
                setTimeout(() => location.reload(), 2000);
            }
        })
        .catch(() => {});
}, 15000);
function showToast(text, type) {
    let tc = document.getElementById('toastContainer');
    if (!tc) { tc = document.createElement('div'); tc.style.cssText = 'position:fixed;top:20px;right:20px;z-index:9999;display:flex;flex-direction:column;gap:8px;'; document.body.appendChild(tc); }
    const t = document.createElement('div');
    t.style.cssText = 'padding:12px 20px;border-radius:12px;background:' + (type === 'info' ? '#6c63ff' : '#f44336') + ';color:#fff;box-shadow:0 4px 15px rgba(0,0,0,.2);font-size:0.85rem;font-weight:600;animation:slideIn .3s ease-out;';
    t.innerHTML = '<i class="fa-solid fa-bell"></i> ' + text;
    tc.appendChild(t);
    setTimeout(() => { t.style.opacity = '0'; t.style.transform = 'translateX(100%)'; setTimeout(() => t.remove(), 300); }, 5000);
}
</script>
<style>@keyframes slideIn { from { transform: translateX(100%); opacity: 0; } to { transform: translateX(0); opacity: 1; } }</style>

<?php require_once '../includes/footer.php'; ?>
