<?php
/** Parent — Fees Management */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/fee_revenue_helper.php';
require_once __DIR__ . '/../includes/ensure_parent_tables.php';
requireRole('parent');
ensureParentSchema($conn);
ensureMonthlyFeeRequests($conn);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'pay') {
    $pid = (int)$_SESSION['user_id'];
    $fid = (int)($_POST['fee_id'] ?? 0);
    $reqChild = (int)($_GET['child'] ?? $_POST['student_id'] ?? $_SESSION['active_child'] ?? 0);
    $pay_method = trim($_POST['payment_method'] ?? 'Online');
    $txn = 'TXN' . strtoupper(substr(uniqid(), -8));

    $chk = $conn->prepare("
        SELECT f.id, f.student_id
        FROM fees f
        JOIN parent_students ps ON ps.student_id = f.student_id AND ps.parent_id = ?
        WHERE f.id = ? AND f.status != 'paid'
        LIMIT 1
    ");
    $chk->bind_param('ii', $pid, $fid);
    $chk->execute();
    $ownedRow = $chk->get_result()->fetch_assoc();
    $chk->close();

    if ($ownedRow) {
        $childSid = (int)$ownedRow['student_id'];
        $res = processFeePaymentSplit($conn, $fid, $pid, $pay_method, $txn);
        if (!empty($res['success'])) {
            header("Location: fees.php?child=" . $childSid . "&paid_txn=" . urlencode($res['txn_id'] ?? $txn));
            exit;
        }
        header("Location: fees.php?child=" . $childSid);
        exit;
    }
    header("Location: fees.php" . ($reqChild > 0 ? "?child=" . $reqChild : ""));
    exit;
}

require_once '../includes/header.php';
require_once '_parent_helper.php';

$msg = '';
if (isset($_GET['paid_txn'])) {
    $msg = '<div class="alert alert-success"><i class="fa-solid fa-check-circle"></i> Payment successful! TXN ID: <strong>' . htmlspecialchars($_GET['paid_txn']) . '</strong></div>';
}

$all_fees = $conn->query("SELECT * FROM fees WHERE student_id=$sid ORDER BY FIELD(status,'overdue','unpaid','partial','paid'), due_date ASC");
$paid_total = $conn->query("SELECT COALESCE(SUM(amount),0) as t FROM fees WHERE student_id=$sid AND status='paid'")->fetch_assoc()['t'];
$due_total  = $conn->query("SELECT COALESCE(SUM(amount),0) as t FROM fees WHERE student_id=$sid AND status IN ('unpaid','overdue','partial')")->fetch_assoc()['t'];
?>
<div class="page-header"><div><h1>Fees</h1><p>View and pay <?= htmlspecialchars($child_name) ?>'s fees</p></div></div>
<?= $msg ?>

<div class="stats-grid" style="margin-bottom:20px;">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon red"><i class="fa-solid fa-exclamation-triangle"></i></div></div>
        <div class="stat-value">₹<?= number_format($due_total, 2) ?></div><div class="stat-label">Total Due</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-check-circle"></i></div></div>
        <div class="stat-value">₹<?= number_format($paid_total, 2) ?></div><div class="stat-label">Total Paid</div>
    </div>
</div>

<div class="table-card">
    <div class="table-header"><h3>Fee Records</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Description</th><th>Amount</th><th>Due Date</th><th>Paid Date</th><th>Method / TXN</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
            <?php if ($all_fees->num_rows === 0): ?>
            <tr><td colspan="7" style="text-align:center;padding:30px;color:var(--text-secondary);">No fee records found.</td></tr>
            <?php else: while ($f = $all_fees->fetch_assoc()): ?>
            <tr>
                <td><strong><?= htmlspecialchars($f['description'] ?? 'Tuition Fee') ?></strong></td>
                <td style="font-weight:700;">₹<?= number_format($f['amount'], 2) ?></td>
                <td><?= $f['due_date'] ? date('M d, Y', strtotime($f['due_date'])) : '-' ?></td>
                <td><?= $f['paid_date'] ? date('M d, Y', strtotime($f['paid_date'])) : '-' ?></td>
                <td>
                    <?= $f['payment_method'] ? htmlspecialchars($f['payment_method']) : '-' ?>
                    <?php if (!empty($f['transaction_id'])): ?>
                        <div style="font-size:11px;color:var(--text-secondary);"><code><?= htmlspecialchars($f['transaction_id']) ?></code></div>
                    <?php endif; ?>
                </td>
                <td><span class="badge-pill <?= $f['status']==='paid'?'badge-success':($f['status']==='overdue'?'badge-danger':'badge-warning') ?>"><?= ucfirst($f['status']) ?></span></td>
                <td>
                    <?php if ($f['status'] !== 'paid'): ?>
                        <button type="button" class="btn btn-primary btn-sm" onclick="openParentPayModal(<?= (int)$f['id'] ?>, <?= (float)$f['amount'] ?>, '<?= htmlspecialchars(addslashes($f['description'] ?? 'Tuition Fee')) ?>')">
                            <i class="fa-solid fa-credit-card"></i> Pay Now
                        </button>
                    <?php else: ?>
                        <span style="font-size:12px;color:var(--success,#16a34a);font-weight:600;"><i class="fa-solid fa-check-circle"></i> Paid</span>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Parent Pay Fee Modal -->
<div class="modal-overlay" id="parentPayModal">
    <div class="modal" style="max-width:420px;">
        <div class="modal-header">
            <h3><i class="fa-solid fa-credit-card" style="color:var(--primary);"></i> Pay Fee</h3>
            <button class="modal-close" onclick="closeModal('parentPayModal')"><i class="fa-solid fa-times"></i></button>
        </div>
        <form method="POST" action="fees.php?child=<?= (int)$sid ?>">
            <input type="hidden" name="action" value="pay">
            <input type="hidden" name="fee_id" id="parentPayFeeId">
            <div style="background:var(--bg-secondary,#f8fafc);padding:14px;border-radius:8px;margin-bottom:16px;text-align:center;">
                <p id="parentPayFeeDesc" style="margin:0 0 4px;font-size:13px;color:var(--text-secondary);"></p>
                <div style="font-size:26px;font-weight:800;color:var(--primary);" id="parentPayFeeAmt">₹0</div>
            </div>
            <div class="form-group">
                <label>Payment Method *</label>
                <select name="payment_method" class="form-control" required>
                    <option value="UPI">UPI (GPay / PhonePe / Paytm)</option>
                    <option value="Credit / Debit Card">Credit / Debit Card</option>
                    <option value="Net Banking">Net Banking</option>
                    <option value="Wallet">Digital Wallet</option>
                </select>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeModal('parentPayModal')">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fa-solid fa-lock"></i> Confirm Payment</button>
            </div>
        </form>
    </div>
</div>

<script>
function openParentPayModal(id, amount, desc) {
    document.getElementById('parentPayFeeId').value = id;
    document.getElementById('parentPayFeeDesc').textContent = desc;
    document.getElementById('parentPayFeeAmt').textContent = '₹' + Number(amount).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    openModal('parentPayModal');
}
</script>

<?php require_once '../includes/footer.php'; ?>
