<?php
require_once '../includes/header.php';
require_once '../includes/fee_revenue_helper.php';
requireRole('teacher');
ensureFeeBillingSchema($conn);
$teacher = $conn->query("SELECT t.* FROM teachers t WHERE t.user_id={$_SESSION['user_id']}")->fetch_assoc();
$tid     = $teacher['id'];

// Salary brief (latest 5 entries with batch & student info, full details on salary-history.php)
$hasSalaryFeeId = false;
$sfChk = $conn->query("SHOW COLUMNS FROM `salary` LIKE 'fee_id'");
if ($sfChk && $sfChk->num_rows > 0) $hasSalaryFeeId = true;

if ($hasSalaryFeeId) {
    $salaries = $conn->query("
        SELECT s.*,
               f.student_id, f.batch_id,
               su.name AS student_name,
               COALESCE(
                   b.name,
                   (SELECT GROUP_CONCAT(b2.name SEPARATOR ', ')
                    FROM batch_students bs2
                    JOIN batches b2 ON bs2.batch_id = b2.id
                    WHERE bs2.student_id = f.student_id AND b2.teacher_id = $tid)
               ) AS batch_name
        FROM salary s
        LEFT JOIN fees f ON s.fee_id = f.id
        LEFT JOIN students st ON f.student_id = st.id
        LEFT JOIN users su ON st.user_id = su.id
        LEFT JOIN batches b ON f.batch_id = b.id
        WHERE s.teacher_id = $tid
        ORDER BY COALESCE(s.paid_date, DATE(s.created_at)) DESC, s.id DESC
        LIMIT 5
    ");
} else {
    $salaries = $conn->query("SELECT *, NULL AS student_name, NULL AS batch_name FROM salary WHERE teacher_id=$tid ORDER BY year DESC, id DESC LIMIT 5");
}
$total_salary_rows = (int)($conn->query("SELECT COUNT(*) as c FROM salary WHERE teacher_id=$tid")->fetch_assoc()['c'] ?? 0);
$total_earned = $conn->query("SELECT SUM(amount) as t FROM salary WHERE teacher_id=$tid AND status='paid'")->fetch_assoc()['t'] ?? 0;
$pending      = $conn->query("SELECT SUM(amount) as t FROM salary WHERE teacher_id=$tid AND status='pending'")->fetch_assoc()['t'] ?? 0;

// Payout requests
$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request_payout') {
    $amount = floatval($_POST['amount']);
    $bank   = trim($_POST['bank_details']);
    $stmt   = $conn->prepare("INSERT INTO payout_requests (teacher_id, amount, bank_details) VALUES (?,?,?)");
    $stmt->bind_param('ids', $tid, $amount, $bank);
    $stmt->execute();
    $msg = '<div class="alert alert-success">Payout request submitted!</div>';
}
$payouts = $conn->query("SELECT * FROM payout_requests WHERE teacher_id=$tid ORDER BY id DESC");
?>
<div class="page-header">
    <div><h1>Earnings & Payouts</h1><p>Quick earnings brief and payout requests</p></div>
    <div class="page-actions" style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="salary-history.php" class="btn btn-outline"><i class="fa-solid fa-clock-rotate-left"></i> View Detailed History</a>
        <a href="salary-history.php?download=csv" class="btn btn-primary"><i class="fa-solid fa-download"></i> Download Transactions</a>
    </div>
</div>
<?= $msg ?>

<div class="stats-grid stats-grid-3" style="margin-bottom:20px;">
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-rupee-sign"></i></div></div><div class="stat-value">₹<?= number_format($total_earned, 2) ?></div><div class="stat-label">Total Earned</div></div>
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon orange"><i class="fa-solid fa-hourglass-half"></i></div></div><div class="stat-value">₹<?= number_format($pending, 2) ?></div><div class="stat-label">Pending</div></div>
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-star"></i></div></div><div class="stat-value"><?= number_format($teacher['rating'] ?? 0, 1) ?>/5</div><div class="stat-label">My Rating</div></div>
</div>

<div class="charts-grid">
    <div class="table-card">
        <div class="table-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
            <div>
                <h3 style="margin:0;">Salary History (Quick Brief)</h3>
                <small style="color:var(--text-secondary);">Latest credits across your batches</small>
            </div>
            <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <a href="salary-history.php?download=csv" class="btn btn-outline btn-sm"><i class="fa-solid fa-file-csv"></i> Export CSV</a>
                <a href="salary-history.php" class="btn btn-primary btn-sm"><i class="fa-solid fa-arrow-up-right-from-square"></i> View More (<?= $total_salary_rows ?>)</a>
            </div>
        </div>
        <div class="table-responsive">
            <table>
                <thead><tr><th>Period / Date</th><th>Batch & Student</th><th>Amount</th><th>Status</th></tr></thead>
                <tbody>
                    <?php if (!$salaries || $salaries->num_rows === 0): ?>
                    <tr><td colspan="4" style="text-align:center;padding:30px;color:var(--text-secondary);">No salary records yet.</td></tr>
                    <?php else: ?>
                    <?php while ($s = $salaries->fetch_assoc()): ?>
                    <tr>
                        <td>
                            <strong><?= htmlspecialchars(($s['month'] ?? '') . ' ' . ($s['year'] ?? '')) ?></strong>
                            <div style="font-size:12px;color:var(--text-secondary);"><?= !empty($s['paid_date']) ? date('M d, Y', strtotime($s['paid_date'])) : '—' ?></div>
                        </td>
                        <td>
                            <div style="font-weight:600;font-size:13px;"><?= htmlspecialchars(!empty($s['batch_name']) ? $s['batch_name'] : 'General / Direct Credit') ?></div>
                            <div style="font-size:12px;color:var(--text-secondary);">
                                <?= !empty($s['student_name']) ? ('Student: ' . htmlspecialchars($s['student_name'])) : htmlspecialchars(!empty($s['remarks']) ? $s['remarks'] : 'Monthly salary credit') ?>
                            </div>
                        </td>
                        <td><strong style="color:var(--success,#16a34a);">₹<?= number_format($s['amount'], 2) ?></strong></td>
                        <td><span class="badge-pill <?= $s['status'] === 'paid' ? 'badge-success' : 'badge-warning' ?>"><?= $s['status'] === 'paid' ? 'Salary Credited' : ucfirst($s['status']) ?></span></td>
                    </tr>
                    <?php endwhile; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if ($total_salary_rows > 0): ?>
        <div style="padding:12px 18px;border-top:1px solid var(--border-color,#e2e8f0);display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;background:var(--bg-secondary,#f8fafc);">
            <span style="font-size:12px;color:var(--text-secondary);">Showing up to 5 recent entries out of <?= $total_salary_rows ?> total</span>
            <a href="salary-history.php" style="font-size:13px;font-weight:600;color:var(--primary);text-decoration:none;">View full batch & student details <i class="fa-solid fa-chevron-right" style="font-size:11px;"></i></a>
        </div>
        <?php endif; ?>
    </div>

    <div class="form-card">
        <div style="font-weight:700;font-size:1rem;margin-bottom:18px;">Request Payout</div>
        <form method="POST">
            <input type="hidden" name="action" value="request_payout">
            <div class="form-group" style="margin-bottom:15px;"><label>Amount (₹) *</label><input name="amount" type="number" class="form-control" required placeholder="e.g. 15000"></div>
            <div class="form-group" style="margin-bottom:15px;"><label>Bank/UPI Details *</label><textarea name="bank_details" class="form-control" rows="3" required placeholder="Account no, IFSC, UPI ID..."></textarea></div>
            <button type="submit" class="btn btn-primary" style="width:100%;"><i class="fa-solid fa-paper-plane"></i> Submit Request</button>
        </form>

        <div style="margin-top:20px;border-top:1px solid var(--shadow-dark);padding-top:16px;font-weight:600;margin-bottom:10px;">Payout History</div>
        <?php if ($payouts->num_rows === 0): ?>
        <p class="empty-msg">No payout requests yet.</p>
        <?php else: ?>
        <?php while ($p = $payouts->fetch_assoc()):
            $pc = ['pending'=>'badge-warning','approved'=>'badge-info','paid'=>'badge-success','rejected'=>'badge-danger'][$p['status']] ?? 'badge-info';
        ?>
        <div style="padding:10px 0;border-bottom:1px solid var(--shadow-dark);font-size:0.85rem;">
            <div style="display:flex;justify-content:space-between;">
                <strong>₹<?= number_format($p['amount'], 2) ?></strong>
                <span class="badge-pill <?= $pc ?>"><?= ucfirst($p['status']) ?></span>
            </div>
            <small style="color:var(--text-secondary);"><?= date('M d, Y', strtotime($p['requested_at'])) ?></small>
        </div>
        <?php endwhile; ?>
        <?php endif; ?>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>
