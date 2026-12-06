<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/fee_revenue_helper.php';
requireRole('admin');
ensureFeeBillingSchema($conn);
$msg = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    $fee_id = (int)($_POST['fee_id'] ?? 0);

    try {
        if ($action === 'save_fee_settings') {
            $autoEnabled = isset($_POST['auto_monthly_enabled']) ? 1 : 0;
            $defAmount   = (float)($_POST['default_monthly_amount'] ?? 3500);
            $dueDay      = (int)($_POST['due_day'] ?? 10);
            saveFeeSettings($conn, $autoEnabled, $defAmount, $dueDay);
            if ($autoEnabled === 1) {
                ensureMonthlyFeeRequests($conn);
            }
            header("Location: fees.php?msg=settings");
            exit;
        } elseif ($action === 'generate_monthly') {
            $targetMonth = trim((string)($_POST['target_month'] ?? date('Y-m')));
            $createdCnt  = ensureMonthlyFeeRequests($conn, $targetMonth, true);
            header("Location: fees.php?msg=generated&count=" . $createdCnt);
            exit;
        } elseif ($action === 'add') {
            $sid     = (int)($_POST['student_id'] ?? 0);
            $bidRaw  = (int)($_POST['batch_id'] ?? 0);
            $batchId = $bidRaw > 0 ? $bidRaw : null;
            $amount  = floatval($_POST['amount'] ?? 0);
            $desc    = trim((string)($_POST['description'] ?? ''));
            $dueRaw  = trim((string)($_POST['due_date'] ?? ''));
            $due     = $dueRaw !== '' ? $dueRaw : null;
            $status  = in_array($_POST['status'] ?? 'unpaid', ['unpaid', 'overdue', 'partial', 'paid'], true) ? $_POST['status'] : 'unpaid';

            if ($sid <= 0 || $amount <= 0) {
                $msg = '<div class="alert alert-danger">Please select a valid student and positive amount.</div>';
            } else {
                if ($desc === '') {
                    $desc = 'Monthly Fee - ' . date('M Y');
                }
                $tIds = resolveFeeTeacherIds($conn, $sid, $batchId, null);
                $resolvedTid = !empty($tIds) ? (int)$tIds[0] : null;
                $createRes = createFeeRecord($conn, $sid, $batchId, $resolvedTid, $amount, $desc, $due, $status, (int)$_SESSION['user_id']);
                if (!empty($createRes['success'])) {
                    header("Location: fees.php?msg=added");
                    exit;
                }
                $msg = '<div class="alert alert-danger">Could not add fee record: ' . htmlspecialchars($createRes['msg'] ?? $conn->error) . '</div>';
            }
        } elseif ($action === 'mark_paid') {
            processFeePaymentSplit($conn, $fee_id, (int)$_SESSION['user_id'], 'Admin Marked Paid');
            header("Location: fees.php?msg=paid");
            exit;
        } elseif ($action === 'undo_payment') {
            undoFeePaymentSplit($conn, $fee_id);
            header("Location: fees.php?msg=undone");
            exit;
        }
    } catch (Throwable $e) {
        $msg = '<div class="alert alert-danger">Error processing fee request: ' . htmlspecialchars($e->getMessage()) . '</div>';
    }
}

require_once __DIR__ . '/../includes/header.php';

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'added') $msg = '<div class="alert alert-success">Fee record added successfully!</div>';
    elseif ($_GET['msg'] === 'paid') $msg = '<div class="alert alert-success"><i class="fa-solid fa-check"></i> Fee marked as paid and 70% teacher / 30% admin revenue split processed!</div>';
    elseif ($_GET['msg'] === 'undone') $msg = '<div class="alert alert-warning"><i class="fa-solid fa-rotate-left"></i> Payment undone and credited teacher share reversed.</div>';
    elseif ($_GET['msg'] === 'settings') $msg = '<div class="alert alert-success"><i class="fa-solid fa-sliders"></i> Monthly fee collection settings saved!</div>';
    elseif ($_GET['msg'] === 'generated') {
        $cnt = (int)($_GET['count'] ?? 0);
        $msg = '<div class="alert alert-success"><i class="fa-solid fa-calendar-check"></i> Generated ' . $cnt . ' monthly fee request(s) for active enrolled students.</div>';
    }
}

// Auto-generate monthly fee requests when 1-month default automation is active
ensureMonthlyFeeRequests($conn);
$feeSettings = getFeeSettings($conn);
$feeCols = getFeeTableColumns($conn);
$hasSplitCols = in_array('batch_id', $feeCols, true) && in_array('teacher_id', $feeCols, true) && in_array('admin_share', $feeCols, true) && in_array('teacher_share', $feeCols, true) && in_array('split_processed', $feeCols, true);

if ($hasSplitCols) {
    $fees = $conn->query("
        SELECT f.*, u.name AS student_name, s.roll_number,
               b.name AS batch_name, tu.name AS teacher_name
        FROM fees f
        JOIN students s ON f.student_id = s.id
        JOIN users u ON s.user_id = u.id
        LEFT JOIN batches b ON f.batch_id = b.id
        LEFT JOIN teachers t ON COALESCE(f.teacher_id, b.teacher_id) = t.id
        LEFT JOIN users tu ON t.user_id = tu.id
        ORDER BY f.id DESC LIMIT 250
    ");
} else {
    $fees = $conn->query("
        SELECT f.*, u.name AS student_name, s.roll_number,
               NULL AS batch_name, NULL AS teacher_name,
               0 AS admin_share, 0 AS teacher_share, 0 AS split_processed
        FROM fees f
        JOIN students s ON f.student_id = s.id
        JOIN users u ON s.user_id = u.id
        ORDER BY f.id DESC LIMIT 250
    ");
}
$students_list = $conn->query("SELECT s.id, u.name, s.roll_number FROM students s JOIN users u ON s.user_id=u.id ORDER BY u.name");
$batches_list  = $conn->query("SELECT b.id, b.name, tu.name AS teacher_name FROM batches b LEFT JOIN teachers t ON b.teacher_id=t.id LEFT JOIN users tu ON t.user_id=tu.id WHERE b.status='active' ORDER BY b.name");

$total_collected  = $conn->query("SELECT COALESCE(SUM(amount),0) as total FROM fees WHERE status='paid'")->fetch_assoc()['total'] ?? 0;
$admin_revenue    = $hasSplitCols ? ($conn->query("SELECT COALESCE(SUM(admin_share),0) as total FROM fees WHERE status='paid'")->fetch_assoc()['total'] ?? 0) : 0;
$teacher_credited = $hasSplitCols ? ($conn->query("SELECT COALESCE(SUM(teacher_share),0) as total FROM fees WHERE status='paid'")->fetch_assoc()['total'] ?? 0) : 0;
$total_pending    = $conn->query("SELECT COALESCE(SUM(amount),0) as total FROM fees WHERE status IN ('unpaid','overdue','partial')")->fetch_assoc()['total'] ?? 0;
?>
<div class="page-header">
    <div><h1>Fees & Revenue Sharing</h1><p>Automatic monthly fee requests & manual billing (70% teacher / 30% admin split on payment)</p></div>
    <div class="page-actions" style="display:flex;gap:10px;flex-wrap:wrap;">
        <form method="POST" style="display:inline-block;">
            <input type="hidden" name="action" value="generate_monthly">
            <input type="hidden" name="target_month" value="<?= date('Y-m') ?>">
            <button type="submit" class="btn btn-outline"><i class="fa-solid fa-calendar-plus"></i> Generate <?= date('M Y') ?> Fees</button>
        </form>
        <button class="btn btn-primary" onclick="openModal('addFeeModal')"><i class="fa-solid fa-plus"></i> Add Manual Fee</button>
    </div>
</div>
<?= $msg ?>

<!-- Monthly Auto Collection Settings Card -->
<div class="card" style="margin-bottom:20px;padding:18px 20px;">
    <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
        <div>
            <h3 style="margin:0;font-size:16px;"><i class="fa-solid fa-rotate" style="color:var(--primary);"></i> Monthly Fee Collection Schedule (1-Month Cycle)</h3>
            <p style="margin:4px 0 0;font-size:13px;color:var(--text-secondary);">Auto-generates monthly fee requests by default for enrolled students. Paid fees automatically share <strong>70% to teacher</strong> &amp; <strong>30% to admin</strong>.</p>
        </div>
        <span class="badge-pill <?= $feeSettings['auto_monthly_enabled'] ? 'badge-success' : 'badge-warning' ?>">
            <?= $feeSettings['auto_monthly_enabled'] ? 'Auto Monthly: ON' : 'Auto Monthly: OFF (Manual Only)' ?>
        </span>
    </div>
    <div style="display:flex;gap:20px;flex-wrap:wrap;align-items:flex-end;justify-content:space-between;">
        <form method="POST" style="display:flex;gap:14px;flex-wrap:wrap;align-items:flex-end;">
            <input type="hidden" name="action" value="save_fee_settings">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;padding:8px 12px;background:var(--bg-secondary,#f8fafc);border-radius:8px;border:1px solid var(--border-color,#e2e8f0);">
                <input type="checkbox" name="auto_monthly_enabled" value="1" <?= $feeSettings['auto_monthly_enabled'] ? 'checked' : '' ?>>
                <span style="font-size:13px;font-weight:600;">Auto Every 1 Month</span>
            </label>
            <div>
                <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Default Monthly Fee (₹)</label>
                <input type="number" step="0.01" min="1" name="default_monthly_amount" class="form-control" style="width:150px;" value="<?= htmlspecialchars((string)$feeSettings['default_monthly_amount']) ?>" required>
            </div>
            <div>
                <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Due Day of Month</label>
                <input type="number" min="1" max="28" name="due_day" class="form-control" style="width:110px;" value="<?= (int)$feeSettings['due_day'] ?>" required>
            </div>
            <button type="submit" class="btn btn-primary btn-sm" style="height:38px;"><i class="fa-solid fa-save"></i> Save Schedule</button>
        </form>
        <form method="POST" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;">
            <input type="hidden" name="action" value="generate_monthly">
            <div>
                <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Manual Month Run</label>
                <input type="month" name="target_month" class="form-control" value="<?= date('Y-m') ?>" required>
            </div>
            <button type="submit" class="btn btn-outline btn-sm" style="height:38px;"><i class="fa-solid fa-bolt"></i> Generate for Month</button>
        </form>
    </div>
    <?php if (!empty($feeSettings['last_generated_month'])): ?>
        <div style="margin-top:10px;font-size:12px;color:var(--text-secondary);">Last monthly cycle processed: <strong><?= htmlspecialchars($feeSettings['last_generated_month']) ?></strong></div>
    <?php endif; ?>
</div>

<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr));margin-bottom:20px;">
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-check-circle"></i></div></div><div class="stat-value">₹<?= number_format($total_collected, 2) ?></div><div class="stat-label">Total Collected</div></div>
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-building-columns"></i></div></div><div class="stat-value">₹<?= number_format($admin_revenue, 2) ?></div><div class="stat-label">Admin Share (30%)</div></div>
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-chalkboard-user"></i></div></div><div class="stat-value">₹<?= number_format($teacher_credited, 2) ?></div><div class="stat-label">Teacher Credited (70%)</div></div>
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon orange"><i class="fa-solid fa-hourglass-half"></i></div></div><div class="stat-value">₹<?= number_format($total_pending, 2) ?></div><div class="stat-label">Pending Collection</div></div>
</div>

<div class="table-card">
    <div class="table-header"><h3>Fee Records</h3></div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Student</th><th>Batch / Teacher</th><th>Amount</th><th>Description</th><th>Due / Paid</th><th>Revenue Split (Admin 30% / Teacher 70%)</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
                <?php if ($fees->num_rows === 0): ?><tr><td colspan="8" style="text-align:center;padding:30px;color:var(--text-secondary);">No fee records.</td></tr><?php else: ?>
                <?php while ($f = $fees->fetch_assoc()): ?>
                <tr>
                    <td><strong><?= htmlspecialchars($f['student_name']) ?></strong><div style="font-size:12px;color:var(--text-secondary);"><?= htmlspecialchars($f['roll_number']) ?></div></td>
                    <td>
                        <?php if (!empty($f['batch_name'])): ?>
                            <div style="font-weight:600;font-size:13px;"><?= htmlspecialchars($f['batch_name']) ?></div>
                        <?php endif; ?>
                        <div style="font-size:12px;color:var(--text-secondary);"><?= !empty($f['teacher_name']) ? htmlspecialchars($f['teacher_name']) : 'Batch / Auto-assigned' ?></div>
                    </td>
                    <td><strong>₹<?= number_format($f['amount'], 2) ?></strong></td>
                    <td><?= htmlspecialchars($f['description'] ?? '-') ?></td>
                    <td>
                        <div style="font-size:12px;">Due: <?= $f['due_date'] ? date('M d, Y', strtotime($f['due_date'])) : '-' ?></div>
                        <?php if ($f['paid_date']): ?><div style="font-size:12px;color:var(--success,#16a34a);">Paid: <?= date('M d, Y', strtotime($f['paid_date'])) ?></div><?php endif; ?>
                    </td>
                    <td>
                        <?php if ($f['status'] === 'paid' && (int)$f['split_processed'] === 1): ?>
                            <div style="font-size:12px;line-height:1.5;">
                                <span style="color:var(--primary);font-weight:600;">Admin: ₹<?= number_format($f['admin_share'], 2) ?></span><br>
                                <span style="color:var(--success,#16a34a);font-weight:600;">Teacher: ₹<?= number_format($f['teacher_share'], 2) ?></span>
                            </div>
                        <?php elseif ($f['status'] === 'paid'): ?>
                            <span style="font-size:12px;color:var(--text-secondary);">Legacy paid</span>
                        <?php else: ?>
                            <span style="font-size:12px;color:var(--text-secondary);">Auto-splits on payment</span>
                        <?php endif; ?>
                    </td>
                    <td><span class="badge-pill <?= $f['status']==='paid'?'badge-success':($f['status']==='overdue'?'badge-danger':'badge-warning') ?>"><?= ucfirst($f['status']) ?></span></td>
                    <td>
                        <?php if ($f['status'] !== 'paid'): ?>
                            <form method="POST" style="display:inline-block;"><input type="hidden" name="action" value="mark_paid"><input type="hidden" name="fee_id" value="<?= $f['id'] ?>"><button class="btn btn-primary btn-sm"><i class="fa-solid fa-check"></i> Mark Paid</button></form>
                        <?php else: ?>
                            <form method="POST" style="display:inline-block;" onsubmit="return confirm('Undo payment and reverse credited teacher salary?');"><input type="hidden" name="action" value="undo_payment"><input type="hidden" name="fee_id" value="<?= $f['id'] ?>"><button class="btn btn-warning btn-sm"><i class="fa-solid fa-rotate-left"></i> Undo</button></form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endwhile; ?><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
<div class="modal-overlay" id="addFeeModal">
    <div class="modal">
        <div class="modal-header"><h3>Add Manual Fee Record</h3><button class="modal-close" onclick="closeModal('addFeeModal')"><i class="fa-solid fa-times"></i></button></div>
        <form method="POST"><input type="hidden" name="action" value="add">
            <div class="form-grid">
                <div class="form-group"><label>Student *</label><select name="student_id" class="form-control" required><option value="">-- Select Student --</option><?php while ($s = $students_list->fetch_assoc()): ?><option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?> (<?= $s['roll_number'] ?>)</option><?php endwhile; ?></select></div>
                <div class="form-group"><label>Batch (for Teacher Share)</label><select name="batch_id" class="form-control"><option value="">-- Auto-detect Enrolled Batch Teacher --</option><?php if ($batches_list): while ($b = $batches_list->fetch_assoc()): ?><option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['name']) ?><?= !empty($b['teacher_name']) ? ' — ' . htmlspecialchars($b['teacher_name']) : '' ?></option><?php endwhile; endif; ?></select></div>
                <div class="form-group"><label>Amount (₹) *</label><input name="amount" type="number" step="0.01" min="1" class="form-control" placeholder="e.g. 1000" value="<?= htmlspecialchars((string)$feeSettings['default_monthly_amount']) ?>" required></div>
                <div class="form-group"><label>Description</label><input name="description" class="form-control" placeholder="e.g. Monthly fee - <?= date('M Y') ?>" required></div>
                <div class="form-group"><label>Due Date</label><input name="due_date" type="date" class="form-control" value="<?= date('Y-m-') . str_pad((string)$feeSettings['due_day'], 2, '0', STR_PAD_LEFT) ?>"></div>
                <div class="form-group"><label>Status</label>
                    <select name="status" class="form-control">
                        <option value="unpaid" selected>Unpaid</option>
                        <option value="overdue">Overdue</option>
                        <option value="partial">Partial</option>
                        <option value="paid">Paid (Auto-Splits 70/30 Now)</option>
                    </select>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-outline" onclick="closeModal('addFeeModal')">Cancel</button><button type="submit" class="btn btn-primary">Save Record</button></div>
        </form>
    </div>
</div>
<?php require_once '../includes/footer.php'; ?>
