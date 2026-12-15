<?php
require_once '../includes/header.php';
requireRole('student');

$uid = $_SESSION['user_id'];
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_ticket') {
    $subject  = trim($_POST['subject'] ?? '');
    $message  = trim($_POST['message'] ?? '');
    $priority = $_POST['priority'] ?? 'medium';
    if (!in_array($priority, ['low', 'medium', 'high'])) $priority = 'medium';

    if ($subject !== '' && $message !== '') {
        $stmt = $conn->prepare("INSERT INTO support_tickets (entry_type, user_id, subject, body, priority, status) VALUES ('ticket', ?, ?, ?, ?, 'open')");
        $stmt->bind_param('isss', $uid, $subject, $message, $priority);
        if ($stmt->execute()) {
            $msg = '<div class="alert alert-success">Support ticket submitted! Our team will respond shortly.</div>';
        } else {
            $msg = '<div class="alert alert-danger">Could not submit ticket. Please try again.</div>';
        }
    }
}

$tickets = $conn->query("SELECT *, body as message FROM support_tickets WHERE entry_type='ticket' AND user_id=$uid ORDER BY created_at DESC");
?>
<div class="page-header">
    <div><h1>Help Desk</h1><p>Submit support tickets and track admin responses</p></div>
    <div class="page-actions"><button class="btn btn-primary" onclick="openModal('ticketModal')"><i class="fa-solid fa-plus"></i> New Ticket</button></div>
</div>
<?= $msg ?>

<div class="table-card">
    <div class="table-header"><h3>My Support Tickets (<?= $tickets ? $tickets->num_rows : 0 ?>)</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Subject</th><th>Priority</th><th>Status</th><th>Admin Response</th><th>Created</th></tr></thead>
            <tbody>
                <?php if (!$tickets || $tickets->num_rows === 0): ?>
                <tr><td colspan="5" style="text-align:center;padding:30px;color:var(--text-secondary);">No support tickets yet.</td></tr>
                <?php else: while ($t = $tickets->fetch_assoc()):
                    $sc = $t['status'] === 'resolved' ? 'badge-success' : ($t['status'] === 'in_progress' ? 'badge-warning' : ($t['status'] === 'closed' ? 'badge-secondary' : 'badge-danger'));
                    $pc = $t['priority'] === 'high' ? 'badge-danger' : ($t['priority'] === 'medium' ? 'badge-warning' : 'badge-info');
                ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars($t['subject']) ?></strong><br>
                        <small style="color:var(--text-secondary);"><?= htmlspecialchars($t['message']) ?></small>
                    </td>
                    <td><span class="badge-pill <?= $pc ?>"><?= ucfirst($t['priority']) ?></span></td>
                    <td><span class="badge-pill <?= $sc ?>"><?= ucfirst(str_replace('_', ' ', $t['status'])) ?></span></td>
                    <td><?= !empty($t['admin_response']) ? htmlspecialchars($t['admin_response']) : '<span style="color:var(--text-secondary);">Awaiting response</span>' ?></td>
                    <td><?= date('M d, Y', strtotime($t['created_at'])) ?></td>
                </tr>
                <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<div class="modal-overlay" id="ticketModal">
    <div class="modal">
        <div class="modal-header"><h3>New Support Ticket</h3><button class="modal-close" onclick="closeModal('ticketModal')"><i class="fa-solid fa-times"></i></button></div>
        <form method="POST">
            <input type="hidden" name="action" value="create_ticket">
            <div class="form-group"><label>Subject *</label><input type="text" name="subject" class="form-control" required placeholder="Brief summary of your issue"></div>
            <div class="form-group">
                <label>Priority</label>
                <select name="priority" class="form-control">
                    <option value="low">Low</option>
                    <option value="medium" selected>Medium</option>
                    <option value="high">High</option>
                </select>
            </div>
            <div class="form-group"><label>Message *</label><textarea name="message" class="form-control" rows="4" required placeholder="Describe your issue in detail..."></textarea></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('ticketModal')">Cancel</button>
                <button type="submit" class="btn btn-primary">Submit Ticket</button>
            </div>
        </form>
    </div>
</div>

<?php require_once '../includes/footer.php'; ?>

