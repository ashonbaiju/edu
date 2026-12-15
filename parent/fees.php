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
        SELECT f.id, f.user_id AS student_id
        FROM finance_ledger f
        JOIN parent_students ps ON ps.student_id = f.user_id AND ps.parent_id = ?
        WHERE f.id = ? AND f.entry_type = 'fee' AND f.status != 'paid'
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

$all_fees = $conn->query("
    SELECT *, title_desc as description FROM finance_ledger
    WHERE entry_type='fee' AND user_id=$sid
    ORDER BY
        CASE WHEN status != 'paid' THEN 0 ELSE 1 END ASC,
        CASE WHEN status != 'paid' THEN id END DESC,
        CASE WHEN status = 'paid' THEN COALESCE(paid_date, DATE(created_at)) END DESC,
        id DESC
");
$paid_total = $conn->query("SELECT COALESCE(SUM(amount),0) as t FROM finance_ledger WHERE entry_type='fee' AND user_id=$sid AND status='paid'")->fetch_assoc()['t'];
$due_total  = $conn->query("SELECT COALESCE(SUM(amount),0) as t FROM finance_ledger WHERE entry_type='fee' AND user_id=$sid AND status IN ('unpaid','overdue','partial')")->fetch_assoc()['t'];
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
            <?php else: while ($f = $all_fees->fetch_assoc()):
                $f_json = htmlspecialchars(json_encode($f), ENT_QUOTES, 'UTF-8');
            ?>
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
                <td style="display:flex;gap:8px;flex-wrap:wrap;">
                    <button type="button" class="btn btn-outline btn-sm" onclick='showParentFeeDetails(<?= $f_json ?>)'><i class="fa-solid fa-circle-info"></i> Details</button>
                    <?php if ($f['status'] !== 'paid'): ?>
                        <button type="button" class="btn btn-primary btn-sm" onclick="openParentPayModal(<?= (int)$f['id'] ?>, <?= (float)$f['amount'] ?>, '<?= htmlspecialchars(addslashes($f['description'] ?? 'Tuition Fee')) ?>')">
                            <i class="fa-solid fa-credit-card"></i> Pay Now
                        </button>
                    <?php else: ?>
                        <button type="button" class="btn btn-primary btn-sm" onclick='printFeeInvoice(<?= $f_json ?>)'>
                            <i class="fa-solid fa-file-invoice"></i> Invoice
                        </button>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endwhile; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Parent Fee Details Modal -->
<div class="modal-overlay" id="parentDetailsModal">
    <div class="modal">
        <div class="modal-header"><h3>Fee Details</h3><button class="modal-close" onclick="closeModal('parentDetailsModal')"><i class="fa-solid fa-times"></i></button></div>
        <div id="parent-fee-details-content" style="padding:20px;"></div>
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

<?php
require_once __DIR__ . '/../includes/fee_invoice_print.php';
renderFeeInvoicePrinter([
    'name'  => $child['child_name'] ?? 'Student',
    'roll'  => $child['roll_number'] ?? '-',
    'grade' => $child['grade'] ?? '-',
    'email' => $child['child_email'] ?? '-',
]);
?>

<script>
function openParentPayModal(id, amount, desc) {
    document.getElementById('parentPayFeeId').value = id;
    document.getElementById('parentPayFeeDesc').textContent = desc;
    document.getElementById('parentPayFeeAmt').textContent = fmtMoneyInr(amount);
    openModal('parentPayModal');
}

function showParentFeeDetails(fee) {
    window._parentFeeDetail = fee;
    const container = document.getElementById('parent-fee-details-content');
    const statusClass = ['paid','unpaid','overdue','partial'].includes(fee.status)
        ? 'badge-' + (fee.status === 'paid' ? 'success' : (fee.status === 'unpaid' ? 'warning' : 'danger'))
        : 'badge-info';

    let html = `
        <div style="display:flex;flex-direction:column;gap:15px;">
            <div style="display:flex;justify-content:space-between;border-bottom:1px solid var(--shadow-dark);padding-bottom:10px;">
                <span><strong>Description:</strong></span>
                <span>${escInvHtml(fee.description || 'Monthly Fee')}</span>
            </div>
            <div style="display:flex;justify-content:space-between;border-bottom:1px solid var(--shadow-dark);padding-bottom:10px;">
                <span><strong>Status:</strong></span>
                <span class="badge-pill ${statusClass}">${escInvHtml((fee.status || '').toUpperCase())}</span>
            </div>
            <div style="display:flex;justify-content:space-between;border-bottom:1px solid var(--shadow-dark);padding-bottom:10px;">
                <span><strong>Amount:</strong></span>
                <span style="color:var(--primary);font-weight:700;">${fmtMoneyInr(fee.amount)}</span>
            </div>
            <div style="display:flex;justify-content:space-between;border-bottom:1px solid var(--shadow-dark);padding-bottom:10px;">
                <span><strong>Due Date:</strong></span>
                <span>${escInvHtml(fee.due_date || 'N/A')}</span>
            </div>
    `;

    if (fee.status === 'paid') {
        html += `
            <div style="background:var(--bg-secondary);padding:15px;border-radius:12px;margin-top:10px;border:1px solid var(--border-color);">
                <p style="margin-bottom:8px;"><strong>Payment Info:</strong></p>
                <p style="font-size:0.85rem;margin-bottom:4px;">Date: ${escInvHtml(fee.paid_at || fee.paid_date || '-')}</p>
                <p style="font-size:0.85rem;margin-bottom:4px;">Method: ${escInvHtml(fee.payment_method || 'Online')}</p>
                <p style="font-size:0.85rem;margin-bottom:4px;">TXN ID: <code style="color:var(--secondary);">${escInvHtml(fee.transaction_id || '-')}</code></p>
            </div>
            <button class="btn btn-primary" style="width:100%;margin-top:15px;" onclick="printFeeInvoice(window._parentFeeDetail)"><i class="fa-solid fa-file-invoice"></i> Download Invoice (1-Page Bill)</button>
        `;
    } else {
        html += `
            <button class="btn btn-primary" style="width:100%;margin-top:15px;" onclick="closeModal('parentDetailsModal'); openParentPayModal(${parseInt(fee.id, 10)}, ${parseFloat(fee.amount) || 0}, ${JSON.stringify(fee.description || 'Tuition Fee').replace(/"/g, '&quot;')});"><i class="fa-solid fa-credit-card"></i> Pay Now</button>
        `;
    }

    html += `</div>`;
    container.innerHTML = html;
    openModal('parentDetailsModal');
}
</script>

<?php require_once '../includes/footer.php'; ?>
