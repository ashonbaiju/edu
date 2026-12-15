<?php
/** Teacher — Parent-Teacher Meeting (PTM) Requests & Video Call Meetings */
require_once '../includes/header.php';
requireRole('teacher');
require_once '../includes/ensure_parent_tables.php';
ensureParentSchema($conn);

$uid = (int)$_SESSION['user_id'];
$tid = $uid;
$teacherName = (string)($_SESSION['name'] ?? 'Teacher');
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tid > 0) {
    $action  = $_POST['action'] ?? '';
    $ptmId   = (int)($_POST['ptm_id'] ?? 0);
    $remarks = trim((string)($_POST['teacher_remarks'] ?? ''));

    $ptmRow = $conn->query("SELECT * FROM sessions WHERE id=$ptmId AND session_type='ptm' AND teacher_id=$tid LIMIT 1")->fetch_assoc();
    if ($ptmRow) {
        if ($action === 'approve') {
            $displayRemarks = $remarks !== '' ? $remarks : 'Approved — join the video call at the scheduled time.';
            $stmt = $conn->prepare("UPDATE sessions SET status='approved', remarks=? WHERE id=? AND session_type='ptm' AND teacher_id=?");
            if ($stmt && $stmt->bind_param('sii', $displayRemarks, $ptmId, $tid) && $stmt->execute()) {
                notifyPtmStatusUpdated($conn, (int)$ptmRow['parent_id'], $teacherName, 'approved', $displayRemarks);
                markPtmNotificationsRead($conn, $uid);
                $msg = '<div class="alert alert-success"><i class="fa-solid fa-check-circle"></i> PTM request approved! You can now start the 1:1 video call with the parent.</div>';
            }
            if ($stmt) $stmt->close();
        } elseif ($action === 'reject') {
            $displayRemarks = $remarks !== '' ? $remarks : 'Unable to attend at the requested slot. Please request another time.';
            $stmt = $conn->prepare("UPDATE sessions SET status='rejected', remarks=? WHERE id=? AND session_type='ptm' AND teacher_id=?");
            if ($stmt && $stmt->bind_param('sii', $displayRemarks, $ptmId, $tid) && $stmt->execute()) {
                notifyPtmStatusUpdated($conn, (int)$ptmRow['parent_id'], $teacherName, 'rejected', $displayRemarks);
                markPtmNotificationsRead($conn, $uid);
                $msg = '<div class="alert alert-warning"><i class="fa-solid fa-circle-xmark"></i> PTM request declined.</div>';
            }
            if ($stmt) $stmt->close();
        } elseif ($action === 'complete') {
            $conn->query("UPDATE sessions SET status='completed', meeting_status='ended' WHERE id=$ptmId AND session_type='ptm' AND teacher_id=$tid");
            $msg = '<div class="alert alert-success"><i class="fa-solid fa-check-double"></i> PTM marked as completed.</div>';
        }
    } else {
        $msg = '<div class="alert alert-danger">PTM request not found or unauthorized.</div>';
    }
}

$statusFilter = $_GET['status'] ?? '';
$allowedStatuses = ['pending', 'approved', 'completed', 'rejected'];
$whereStatus = in_array($statusFilter, $allowedStatuses, true)
    ? "AND ptm.status = '" . $conn->real_escape_string($statusFilter) . "'"
    : '';

$counts = ['pending' => 0, 'approved' => 0, 'completed' => 0, 'rejected' => 0, 'total' => 0];
$cntRes = $conn->query("SELECT status, COUNT(*) AS c FROM sessions WHERE session_type='ptm' AND teacher_id=$tid GROUP BY status");
if ($cntRes) {
    while ($cr = $cntRes->fetch_assoc()) {
        $st = $cr['status'];
        if (isset($counts[$st])) $counts[$st] = (int)$cr['c'];
        $counts['total'] += (int)$cr['c'];
    }
}

$requests = $conn->query("
    SELECT ptm.*, DATE(ptm.scheduled_at) AS requested_date, TIME(ptm.scheduled_at) AS requested_time,
           ptm.remarks AS teacher_remarks, pu.name AS parent_name, pu.email AS parent_email,
           su.name AS student_name, su.roll_number
    FROM sessions ptm
    JOIN users pu ON ptm.parent_id = pu.id
    JOIN users su ON ptm.student_id = su.id
    WHERE ptm.session_type = 'ptm' AND ptm.teacher_id = $tid $whereStatus
    ORDER BY (ptm.status = 'pending') DESC, (ptm.status = 'approved') DESC, ptm.scheduled_at DESC, ptm.id DESC
");
?>
<div class="page-header">
    <div>
        <h1>Parent-Teacher Meetings (PTM)</h1>
        <p>Review parent meeting requests, approve slots, and start 1:1 live video calls with parents</p>
    </div>
</div>

<?= $msg ?>

<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(175px,1fr));margin-bottom:20px;">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon orange"><i class="fa-solid fa-clock"></i></div></div>
        <div class="stat-value"><?= $counts['pending'] ?></div>
        <div class="stat-label">Pending Requests</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-video"></i></div></div>
        <div class="stat-value"><?= $counts['approved'] ?></div>
        <div class="stat-label">Ready for Video Call</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-check-double"></i></div></div>
        <div class="stat-value"><?= $counts['completed'] ?></div>
        <div class="stat-label">Completed PTMs</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-handshake"></i></div></div>
        <div class="stat-value"><?= $counts['total'] ?></div>
        <div class="stat-label">Total Requests</div>
    </div>
</div>

<div style="display:flex;gap:10px;margin-bottom:20px;flex-wrap:wrap;">
    <a href="ptm.php" class="btn <?= $statusFilter === '' ? 'btn-primary' : 'btn-outline' ?> btn-sm">All (<?= $counts['total'] ?>)</a>
    <a href="?status=pending" class="btn <?= $statusFilter === 'pending' ? 'btn-primary' : 'btn-outline' ?> btn-sm">Pending (<?= $counts['pending'] ?>)</a>
    <a href="?status=approved" class="btn <?= $statusFilter === 'approved' ? 'btn-primary' : 'btn-outline' ?> btn-sm">Approved / Video Ready (<?= $counts['approved'] ?>)</a>
    <a href="?status=completed" class="btn <?= $statusFilter === 'completed' ? 'btn-primary' : 'btn-outline' ?> btn-sm">Completed (<?= $counts['completed'] ?>)</a>
    <a href="?status=rejected" class="btn <?= $statusFilter === 'rejected' ? 'btn-primary' : 'btn-outline' ?> btn-sm">Declined (<?= $counts['rejected'] ?>)</a>
</div>

<div class="table-card">
    <div class="table-header">
        <h3>PTM Requests &amp; Meetings (<?= $requests ? $requests->num_rows : 0 ?>)</h3>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Parent</th>
                    <th>Student</th>
                    <th>Requested Schedule</th>
                    <th>Reason</th>
                    <th>Status</th>
                    <th>Remarks</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$requests || $requests->num_rows === 0): ?>
                <tr><td colspan="7" style="text-align:center;padding:35px;color:var(--text-secondary);">No PTM requests found.</td></tr>
                <?php else: while ($r = $requests->fetch_assoc()):
                    $stClass = $r['status'] === 'approved' ? 'badge-success' : ($r['status'] === 'rejected' ? 'badge-danger' : ($r['status'] === 'completed' ? 'badge-info' : 'badge-warning'));
                    $isLive = ($r['meeting_status'] ?? 'not_started') === 'live';
                ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars($r['parent_name']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= htmlspecialchars($r['parent_email'] ?? '') ?></small>
                    </td>
                    <td>
                        <strong><?= htmlspecialchars($r['student_name']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= htmlspecialchars($r['roll_number'] ?? '') ?></small>
                    </td>
                    <td>
                        <?= date('M d, Y', strtotime($r['requested_date'])) ?><br>
                        <small style="color:var(--text-secondary);"><?= $r['requested_time'] ? date('h:i A', strtotime($r['requested_time'])) : 'Flexible time' ?></small>
                    </td>
                    <td style="max-width:240px;font-size:0.82rem;"><?= htmlspecialchars($r['reason'] ?: '—') ?></td>
                    <td>
                        <span class="badge-pill <?= $stClass ?>"><?= ucfirst($r['status']) ?></span>
                        <?php if ($r['status'] === 'approved' && $isLive): ?>
                        <span class="badge-pill badge-danger" style="display:inline-block;margin-top:4px;font-size:0.68rem;">LIVE CALL</span>
                        <?php endif; ?>
                    </td>
                    <td style="max-width:220px;font-size:0.8rem;color:var(--text-secondary);"><?= htmlspecialchars($r['teacher_remarks'] ?: '—') ?></td>
                    <td>
                        <?php if ($r['status'] === 'pending'): ?>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <button type="button" class="btn btn-primary btn-sm" onclick="openPtmActionModal(<?= (int)$r['id'] ?>, 'approve', '<?= htmlspecialchars(addslashes($r['parent_name'])) ?>')">
                                <i class="fa-solid fa-check"></i> Accept
                            </button>
                            <button type="button" class="btn btn-outline btn-sm" style="color:var(--danger);border-color:var(--danger);" onclick="openPtmActionModal(<?= (int)$r['id'] ?>, 'reject', '<?= htmlspecialchars(addslashes($r['parent_name'])) ?>')">
                                <i class="fa-solid fa-xmark"></i> Decline
                            </button>
                        </div>
                        <?php elseif ($r['status'] === 'approved'): ?>
                        <div style="display:flex;gap:6px;flex-wrap:wrap;">
                            <a href="../session_room.php?ptm_id=<?= (int)$r['id'] ?>" target="_blank" class="btn btn-primary btn-sm">
                                <i class="fa-solid fa-video"></i> <?= $isLive ? 'Rejoin Video Call' : 'Start Video Call' ?>
                            </a>
                            <form method="POST" style="display:inline;" onsubmit="return confirm('Mark this PTM meeting as completed?')">
                                <input type="hidden" name="action" value="complete">
                                <input type="hidden" name="ptm_id" value="<?= (int)$r['id'] ?>">
                                <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-check-double"></i> Done</button>
                            </form>
                        </div>
                        <?php else: ?>
                        <span style="color:var(--text-secondary);font-size:0.8rem;">Closed</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Approve / Decline PTM Modal -->
<div class="modal-overlay" id="ptmActionModal">
    <div class="modal">
        <div class="modal-header">
            <h3 id="ptmModalTitle">Respond to PTM Request</h3>
            <button class="modal-close" onclick="closeModal('ptmActionModal')"><i class="fa-solid fa-times"></i></button>
        </div>
        <form method="POST">
            <input type="hidden" name="action" id="ptmModalAction" value="approve">
            <input type="hidden" name="ptm_id" id="ptmModalId" value="">
            <div class="form-group">
                <label>Message / Remarks for Parent</label>
                <textarea name="teacher_remarks" id="ptmModalRemarks" class="form-control" rows="3" placeholder="e.g. Approved! Please join the PTM video call at 4:00 PM."></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('ptmActionModal')">Cancel</button>
                <button type="submit" id="ptmModalSubmitBtn" class="btn btn-primary">Confirm</button>
            </div>
        </form>
    </div>
</div>

<script>
function openPtmActionModal(id, action, parentName) {
    document.getElementById('ptmModalId').value = id;
    document.getElementById('ptmModalAction').value = action;
    document.getElementById('ptmModalTitle').textContent = (action === 'approve' ? 'Accept PTM Request — ' : 'Decline PTM Request — ') + parentName;
    document.getElementById('ptmModalRemarks').value = action === 'approve'
        ? 'Approved! Click Join Video Call in your PTM page at the scheduled time.'
        : 'Sorry, this slot is unavailable. Please request another time.';
    const btn = document.getElementById('ptmModalSubmitBtn');
    btn.className = action === 'approve' ? 'btn btn-primary' : 'btn btn-danger';
    btn.textContent = action === 'approve' ? 'Accept & Enable Video Call' : 'Decline Request';
    openModal('ptmActionModal');
}
</script>
<?php require_once '../includes/footer.php'; ?>
