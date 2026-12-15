<?php
require_once '../includes/header.php';
requireRole('teacher');

$uid = (int)$_SESSION['user_id'];
$tid = $uid;

$msg = '';

// Handle Status Update
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $booking_id = (int)$_POST['booking_id'];
    $status = $_POST['status'];
    
    if ($status === 'approved') {
        $meeting_id = 'EduSys1v1-' . $booking_id . '-' . bin2hex(random_bytes(4));
        $stmt = $conn->prepare("UPDATE sessions SET status='approved', room_id=? WHERE id=? AND session_type='one_on_one' AND teacher_id=?");
        $stmt->bind_param('sii', $meeting_id, $booking_id, $tid);
    } else {
        $stmt = $conn->prepare("UPDATE sessions SET status=? WHERE id=? AND session_type='one_on_one' AND teacher_id=?");
        $stmt->bind_param('sii', $status, $booking_id, $tid);
    }
    
    if ($stmt->execute()) {
        // Notify student
        $b_info = $conn->query("SELECT sb.student_id as suid, u.name as tname FROM sessions sb JOIN users u ON sb.teacher_id=u.id WHERE sb.id=$booking_id")->fetch_assoc();
        if ($b_info) {
            $suid = (int)$b_info['suid'];
            $nTitle = "Session {$status}";
            $nBody = "Your 1:1 session request has been {$status} by {$b_info['tname']}.";
            $stmtN = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification',?,?,?,?)");
            if ($stmtN) {
                $stmtN->bind_param('siss', $status, $suid, $nTitle, $nBody);
                $stmtN->execute();
                $stmtN->close();
            }
        }
        $msg = '<div class="alert alert-success">Session ' . $status . ' successfully!</div>';
    } else {
        $msg = '<div class="alert alert-danger">Error: ' . $conn->error . '</div>';
    }
}

// Get all bookings for this teacher
$bookings = $conn->query("
    SELECT b.*, b.duration_minutes AS duration, b.room_id AS meeting_id, u.name as student_name, u.roll_number 
    FROM sessions b 
    JOIN users u ON b.student_id = u.id 
    WHERE b.session_type = 'one_on_one' AND b.teacher_id = $tid 
    ORDER BY b.scheduled_at DESC
");
?>

<div class="page-header">
    <div>
        <h1>Private Sessions</h1>
        <p>Manage your 1:1 bookings and private student interactions.</p>
    </div>
</div>

<?= $msg ?>

<div class="table-card">
    <div class="table-header"><h3>Session Requests</h3></div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Student</th>
                    <th>Topic</th>
                    <th>Scheduled At</th>
                    <th>Duration</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($bookings->num_rows === 0): ?>
                <tr><td colspan="6" style="text-align:center;padding:30px;color:var(--text-secondary);">No session requests yet.</td></tr>
                <?php else: ?>
                <?php while ($b = $bookings->fetch_assoc()): ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars($b['student_name']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= $b['roll_number'] ?></small>
                    </td>
                    <td><?= htmlspecialchars($b['title']) ?></td>
                    <td><?= date('M d, h:i A', strtotime($b['scheduled_at'])) ?></td>
                    <td><?= $b['duration'] ?> mins</td>
                    <td>
                        <span class="badge-pill <?= $b['status'] === 'approved' ? 'badge-success' : ($b['status'] === 'pending' ? 'badge-info' : 'badge-danger') ?>">
                            <?= ucfirst($b['status']) ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($b['status'] === 'pending'): ?>
                        <div style="display:flex;gap:5px;">
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                                <input type="hidden" name="status" value="approved">
                                <input type="hidden" name="action" value="update_status">
                                <button type="submit" class="btn btn-sm btn-primary">Approve</button>
                            </form>
                            <form method="POST" style="display:inline;">
                                <input type="hidden" name="booking_id" value="<?= $b['id'] ?>">
                                <input type="hidden" name="status" value="rejected">
                                <input type="hidden" name="action" value="update_status">
                                <button type="submit" class="btn btn-sm btn-outline">Reject</button>
                            </form>
                        </div>
                        <?php elseif ($b['status'] === 'approved'): ?>
                        <a href="../session_room.php?session_id=<?= $b['id'] ?>" target="_blank" class="btn btn-sm btn-primary"><i class="fa-solid fa-video"></i> Join Live</a>
                        <?php else: ?>
                        <span style="color:var(--text-secondary);font-size:0.85rem;">No actions</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endwhile; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php if (0): ?><style>
@keyframes slideIn { from { transform: translateX(100%); opacity: 0; } to { transform: translateX(0); opacity: 1; } }
</style><?php endif; ?>
<script>
// ── Real-time: Check for new session requests every 15s ──
let lastSessionCount = <?= ($bookings && $bookings->num_rows) ? $bookings->num_rows : 0 ?>;
setInterval(() => {
    fetch(BASE_URL + 'notif-count.php', { method:'POST' })
        .then(r => r.json())
        .then(d => {
            if (d.count > 0) {
                location.reload();
            }
        })
        .catch(() => {});
}, 15000);
</script>
<?php require_once '../includes/footer.php'; ?>
