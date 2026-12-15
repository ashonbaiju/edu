<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/fee_revenue_helper.php';
requireRole('admin');
ensureFeeBillingSchema($conn);
syncAllOverdueFeeStatuses($conn);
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
        } elseif ($action === 'toggle_monthly_switch') {
            $cur = getFeeSettings($conn);
            $nextState = $cur['auto_monthly_enabled'] ? 0 : 1;
            saveFeeSettings($conn, $nextState, $cur['default_monthly_amount'], $cur['due_day']);
            if ($nextState === 1) {
                ensureMonthlyFeeRequests($conn);
            }
            header("Location: fees.php?msg=switch_" . ($nextState ? 'on' : 'off'));
            exit;
        } elseif ($action === 'create_collection') {
            $title   = trim((string)($_POST['collection_title'] ?? ''));
            $amount  = floatval($_POST['collection_amount'] ?? 0);
            $dueRaw  = trim((string)($_POST['collection_due_date'] ?? ''));
            $dueDate = $dueRaw !== '' ? $dueRaw : null;
            $scope   = trim((string)($_POST['collection_scope'] ?? 'all_students'));
            $bidRaw  = (int)($_POST['collection_batch_id'] ?? 0);
            $batchId = $bidRaw > 0 ? $bidRaw : null;

            if ($amount <= 0) {
                $msg = '<div class="alert alert-danger">Please enter a valid positive fee amount.</div>';
            } elseif ($scope === 'single_batch' && !$batchId) {
                $msg = '<div class="alert alert-danger">Please select a batch when targeting a specific batch.</div>';
            } else {
                $res = createBulkFeeCollection($conn, $title, $amount, $dueDate, $scope, $batchId, (int)$_SESSION['user_id']);
                $cnt = (int)($res['created'] ?? 0);
                $cid = (int)($res['collection_id'] ?? 0);
                if ($cnt > 0) {
                    header("Location: fees.php?msg=collection_created&count=" . $cnt . "&collection_id=" . $cid);
                    exit;
                }
                $msg = '<div class="alert alert-warning">No students matched the selected collection target.</div>';
            }
        } elseif ($action === 'toggle_collection_status') {
            $cid = (int)($_POST['collection_id'] ?? 0);
            $newSt = ($_POST['new_status'] ?? 'closed') === 'active' ? 'active' : 'closed';
            toggleFeeCollectionStatus($conn, $cid, $newSt);
            header("Location: fees.php?msg=collection_toggled");
            exit;
        } elseif ($action === 'remind_collection') {
            $cid = (int)($_POST['collection_id'] ?? 0);
            $remCnt = remindUnpaidCollectionStudents($conn, $cid);
            header("Location: fees.php?msg=reminded&count=" . $remCnt . "&collection_id=" . $cid . "#feeRecordsSection");
            exit;
        } elseif ($action === 'generate_monthly') {
            $targetMonth = trim((string)($_POST['target_month'] ?? date('Y-m')));
            $createdCnt  = ensureMonthlyFeeRequests($conn, $targetMonth, true);
            header("Location: fees.php?msg=generated&count=" . $createdCnt . "&m=" . urlencode($targetMonth));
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
            $redirCid = (int)($_POST['redirect_collection_id'] ?? 0);
            header("Location: fees.php?msg=paid" . ($redirCid > 0 ? "&collection_id=" . $redirCid . "#feeRecordsSection" : ""));
            exit;
        } elseif ($action === 'undo_payment') {
            undoFeePaymentSplit($conn, $fee_id);
            $redirCid = (int)($_POST['redirect_collection_id'] ?? 0);
            header("Location: fees.php?msg=undone" . ($redirCid > 0 ? "&collection_id=" . $redirCid . "#feeRecordsSection" : ""));
            exit;
        }
    } catch (Throwable $e) {
        $msg = '<div class="alert alert-danger">Error processing fee request: ' . htmlspecialchars($e->getMessage()) . '</div>';
    }
}

require_once __DIR__ . '/../includes/header.php';

if (isset($_GET['msg'])) {
    if ($_GET['msg'] === 'added') $msg = '<div class="alert alert-success">Fee record added and student notified!</div>';
    elseif ($_GET['msg'] === 'paid') $msg = '<div class="alert alert-success"><i class="fa-solid fa-check"></i> Fee marked as paid and 70% teacher / 30% admin revenue split processed!</div>';
    elseif ($_GET['msg'] === 'undone') $msg = '<div class="alert alert-warning"><i class="fa-solid fa-rotate-left"></i> Payment undone and credited teacher share reversed.</div>';
    elseif ($_GET['msg'] === 'settings') $msg = '<div class="alert alert-success"><i class="fa-solid fa-sliders"></i> Monthly fee collection settings saved!</div>';
    elseif ($_GET['msg'] === 'switch_on') $msg = '<div class="alert alert-success"><i class="fa-solid fa-toggle-on"></i> Automatic monthly fee collection switch is now <strong>ON</strong>.</div>';
    elseif ($_GET['msg'] === 'switch_off') $msg = '<div class="alert alert-warning"><i class="fa-solid fa-toggle-off"></i> Automatic monthly fee collection switch is now <strong>OFF</strong> (manual mode).</div>';
    elseif ($_GET['msg'] === 'collection_toggled') $msg = '<div class="alert alert-info"><i class="fa-solid fa-toggle-on"></i> Collection campaign status updated.</div>';
    elseif ($_GET['msg'] === 'reminded') {
        $cnt = (int)($_GET['count'] ?? 0);
        $msg = '<div class="alert alert-success"><i class="fa-solid fa-bell"></i> Sent reminder notification to ' . $cnt . ' unpaid student(s) &amp; linked parents.</div>';
    } elseif ($_GET['msg'] === 'collection_created') {
        $cnt = (int)($_GET['count'] ?? 0);
        $msg = '<div class="alert alert-success"><i class="fa-solid fa-paper-plane"></i> Sent new fee collection request to <strong>' . $cnt . ' student(s)</strong>! Notifications and student due pop-ups are now live.</div>';
    } elseif ($_GET['msg'] === 'generated') {
        $cnt = (int)($_GET['count'] ?? 0);
        $mLbl = !empty($_GET['m']) ? date('M Y', strtotime($_GET['m'] . '-01')) : date('M Y');
        if ($cnt > 0) {
            $msg = '<div class="alert alert-success"><i class="fa-solid fa-calendar-check"></i> Generated ' . $cnt . ' monthly fee request(s) for ' . htmlspecialchars($mLbl) . '.</div>';
        } else {
            $msg = '<div class="alert alert-info"><i class="fa-solid fa-circle-info"></i> Monthly cycle (' . htmlspecialchars($mLbl) . ') was already generated for enrolled batch students. Use <strong>Collect Fee from All Students</strong> below to issue a new fee request to all students now.</div>';
        }
    }
}

// Auto-generate monthly fee requests when 1-month default automation is active
ensureMonthlyFeeRequests($conn);
$feeSettings = getFeeSettings($conn);
$campaigns   = getFeeCollectionsProgress($conn);
$feeCols     = getFeeTableColumns($conn);
$hasSplitCols = in_array('batch_id', $feeCols, true) && in_array('teacher_id', $feeCols, true) && in_array('admin_share', $feeCols, true) && in_array('teacher_share', $feeCols, true) && in_array('split_processed', $feeCols, true);
$hasColId     = in_array('collection_id', $feeCols, true);

$filterCollectionId = ($hasColId && isset($_GET['collection_id'])) ? (int)$_GET['collection_id'] : 0;
$filterStatus       = in_array($_GET['status'] ?? 'all', ['all', 'paid', 'unpaid'], true) ? ($_GET['status'] ?? 'all') : 'all';

$whereParts = [];
if ($filterCollectionId > 0 && $hasColId) {
    $whereParts[] = "f.collection_id = $filterCollectionId";
}
if ($filterStatus === 'paid') {
    $whereParts[] = "f.status = 'paid'";
} elseif ($filterStatus === 'unpaid') {
    $whereParts[] = "f.status IN ('unpaid','overdue','partial')";
}
$whereSql = !empty($whereParts) ? ('WHERE ' . implode(' AND ', $whereParts)) : '';

if ($hasSplitCols) {
    $fees = $conn->query("
        SELECT f.*, u.name AS student_name, s.roll_number,
               b.name AS batch_name, tu.name AS teacher_name,
               (SELECT t.created_at FROM transactions t WHERE t.type='fee_payment' AND t.reference_id=f.id ORDER BY t.id DESC LIMIT 1) AS paid_txn_at
        FROM fees f
        JOIN students s ON f.student_id = s.id
        JOIN users u ON s.user_id = u.id
        LEFT JOIN batches b ON f.batch_id = b.id
        LEFT JOIN teachers t ON COALESCE(f.teacher_id, b.teacher_id) = t.id
        LEFT JOIN users tu ON t.user_id = tu.id
        $whereSql
        ORDER BY f.id DESC LIMIT 250
    ");
} else {
    $fees = $conn->query("
        SELECT f.*, u.name AS student_name, s.roll_number,
               NULL AS batch_name, NULL AS teacher_name,
               NULL AS paid_at,
               (SELECT t.created_at FROM transactions t WHERE t.type='fee_payment' AND t.reference_id=f.id ORDER BY t.id DESC LIMIT 1) AS paid_txn_at,
               0 AS admin_share, 0 AS teacher_share, 0 AS split_processed
        FROM fees f
        JOIN students s ON f.student_id = s.id
        JOIN users u ON s.user_id = u.id
        $whereSql
        ORDER BY f.id DESC LIMIT 250
    ");
}

$activeCampaignMeta = null;
if ($filterCollectionId > 0) {
    foreach ($campaigns as $cm) {
        if ((int)$cm['id'] === $filterCollectionId) {
            $activeCampaignMeta = $cm;
            break;
        }
    }
}

$totalStudentsCount = (int)($conn->query("SELECT COUNT(*) as c FROM students")->fetch_assoc()['c'] ?? 0);
$students_list = $conn->query("SELECT s.id, u.name, s.roll_number FROM students s JOIN users u ON s.user_id=u.id ORDER BY u.name");
$batches_list  = $conn->query("SELECT b.id, b.name, tu.name AS teacher_name FROM batches b LEFT JOIN teachers t ON b.teacher_id=t.id LEFT JOIN users tu ON t.user_id=tu.id WHERE b.status='active' ORDER BY b.name");
$batches_bulk  = $conn->query("SELECT b.id, b.name FROM batches b WHERE b.status='active' ORDER BY b.name");

$total_collected  = $conn->query("SELECT COALESCE(SUM(amount),0) as total FROM fees WHERE status='paid'")->fetch_assoc()['total'] ?? 0;
$admin_revenue    = $hasSplitCols ? ($conn->query("SELECT COALESCE(SUM(admin_share),0) as total FROM fees WHERE status='paid'")->fetch_assoc()['total'] ?? 0) : 0;
$teacher_credited = $hasSplitCols ? ($conn->query("SELECT COALESCE(SUM(teacher_share),0) as total FROM fees WHERE status='paid'")->fetch_assoc()['total'] ?? 0) : 0;
$total_pending    = $conn->query("SELECT COALESCE(SUM(amount),0) as total FROM fees WHERE status IN ('unpaid','overdue','partial')")->fetch_assoc()['total'] ?? 0;

$defaultDueYmd = date('Y-m-') . str_pad((string)$feeSettings['due_day'], 2, '0', STR_PAD_LEFT);
if (strtotime($defaultDueYmd) < strtotime(date('Y-m-d'))) {
    $defaultDueYmd = date('Y-m-d', strtotime('+7 days'));
}
?>
<div class="page-header">
    <div>
        <h1>Fees &amp; Revenue Sharing</h1>
        <p>One-switch bulk fee collection for all students, monthly automation, and payment progress tracking (70% teacher / 30% admin split)</p>
    </div>
    <div class="page-actions" style="display:flex;gap:10px;flex-wrap:wrap;">
        <button class="btn btn-primary" onclick="document.getElementById('bulkCollectionCard').scrollIntoView({behavior:'smooth'});"><i class="fa-solid fa-bullhorn"></i> Collect from All Students</button>
        <button class="btn btn-outline" onclick="openModal('addFeeModal')"><i class="fa-solid fa-plus"></i> Add Single Student Fee</button>
    </div>
</div>
<?= $msg ?>

<!-- Top Control Grid: Bulk Collection Switch + Auto Monthly Schedule -->
<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(330px,1fr));gap:20px;margin-bottom:22px;">

    <!-- Card 1: One-Switch Collect Fee from All Students -->
    <div class="card" id="bulkCollectionCard" style="padding:20px;">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:10px;margin-bottom:14px;">
            <div>
                <h3 style="margin:0;font-size:1rem;"><i class="fa-solid fa-paper-plane" style="color:var(--primary);"></i> Collect Fee from All Students</h3>
                <p style="margin:4px 0 0;font-size:0.8rem;color:var(--text-secondary);">Send a fee collection request to all <strong><?= $totalStudentsCount ?></strong> students at once, notify parents &amp; students, and track progress below.</p>
            </div>
            <span class="badge-pill badge-info"><?= $totalStudentsCount ?> Students</span>
        </div>

        <form method="POST" style="display:flex;flex-direction:column;gap:12px;">
            <input type="hidden" name="action" value="create_collection">
            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;">
                <div>
                    <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Collection Title *</label>
                    <input type="text" name="collection_title" class="form-control" value="<?= htmlspecialchars('Tuition Fee - ' . date('M Y')) ?>" placeholder="e.g. Monthly Fee - Dec 2026" required>
                </div>
                <div>
                    <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Target Scope</label>
                    <select name="collection_scope" id="collectionScopeSelect" class="form-control" onchange="toggleCollectionBatchWrap(this.value)">
                        <option value="all_students" selected>All Students (1 Fee Each)</option>
                        <option value="by_batch">Per Active Enrolled Batch</option>
                        <option value="single_batch">Specific Batch Only</option>
                    </select>
                </div>
            </div>

            <div id="collectionBatchWrap" style="display:none;">
                <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Select Batch *</label>
                <select name="collection_batch_id" class="form-control">
                    <option value="">-- Choose Batch --</option>
                    <?php if ($batches_bulk): while ($bb = $batches_bulk->fetch_assoc()): ?>
                        <option value="<?= (int)$bb['id'] ?>"><?= htmlspecialchars($bb['name']) ?></option>
                    <?php endwhile; endif; ?>
                </select>
            </div>

            <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px;align-items:end;">
                <div>
                    <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Amount (₹) *</label>
                    <input type="number" step="0.01" min="1" name="collection_amount" class="form-control" value="<?= htmlspecialchars((string)$feeSettings['default_monthly_amount']) ?>" required>
                </div>
                <div>
                    <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Due Date</label>
                    <input type="date" name="collection_due_date" class="form-control" value="<?= htmlspecialchars($defaultDueYmd) ?>">
                </div>
                <button type="submit" class="btn btn-primary" style="height:40px;justify-content:center;">
                    <i class="fa-solid fa-bolt"></i> Send to All Students
                </button>
            </div>
        </form>
    </div>

    <!-- Card 2: Monthly Auto-Collection Switch (Every 1 Month) -->
    <div class="card" style="padding:20px;">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;margin-bottom:14px;">
            <div>
                <h3 style="margin:0;font-size:1rem;"><i class="fa-solid fa-rotate" style="color:var(--secondary);"></i> Auto Monthly Switch (1-Month Cycle)</h3>
                <p style="margin:4px 0 0;font-size:0.8rem;color:var(--text-secondary);">Automatically generates monthly batch fees when enabled.</p>
            </div>
            <form method="POST" style="display:inline-block;">
                <input type="hidden" name="action" value="toggle_monthly_switch">
                <button type="submit" class="btn btn-sm <?= $feeSettings['auto_monthly_enabled'] ? 'btn-primary' : 'btn-outline' ?>" style="border-radius:999px;">
                    <i class="fa-solid <?= $feeSettings['auto_monthly_enabled'] ? 'fa-toggle-on' : 'fa-toggle-off' ?>"></i>
                    <?= $feeSettings['auto_monthly_enabled'] ? 'Auto Monthly: ON' : 'Auto Monthly: OFF' ?>
                </button>
            </form>
        </div>

        <form method="POST" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-bottom:12px;">
            <input type="hidden" name="action" value="save_fee_settings">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;padding:8px 12px;background:var(--bg-secondary);border-radius:10px;border:1px solid var(--border-color);">
                <input type="checkbox" name="auto_monthly_enabled" value="1" <?= $feeSettings['auto_monthly_enabled'] ? 'checked' : '' ?>>
                <span style="font-size:13px;font-weight:600;">Auto Every 1 Month</span>
            </label>
            <div>
                <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Default Amount (₹)</label>
                <input type="number" step="0.01" min="1" name="default_monthly_amount" class="form-control" style="width:135px;" value="<?= htmlspecialchars((string)$feeSettings['default_monthly_amount']) ?>" required>
            </div>
            <div>
                <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Due Day</label>
                <input type="number" min="1" max="28" name="due_day" class="form-control" style="width:85px;" value="<?= (int)$feeSettings['due_day'] ?>" required>
            </div>
            <button type="submit" class="btn btn-outline btn-sm" style="height:38px;"><i class="fa-solid fa-save"></i> Save</button>
        </form>

        <form method="POST" style="display:flex;gap:10px;align-items:flex-end;flex-wrap:wrap;padding-top:10px;border-top:1px solid var(--border-color);">
            <input type="hidden" name="action" value="generate_monthly">
            <div>
                <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Run Auto-Monthly for Specific Month</label>
                <input type="month" name="target_month" class="form-control" value="<?= date('Y-m') ?>" required>
            </div>
            <button type="submit" class="btn btn-outline btn-sm" style="height:38px;"><i class="fa-solid fa-calendar-plus"></i> Generate Month Batch Fees</button>
            <?php if (!empty($feeSettings['last_generated_month'])): ?>
                <span style="font-size:12px;color:var(--text-secondary);margin-left:auto;">Last cycle: <strong><?= htmlspecialchars($feeSettings['last_generated_month']) ?></strong></span>
            <?php endif; ?>
        </form>
    </div>
</div>

<!-- Stats Overview -->
<div class="stats-grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr));margin-bottom:22px;">
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-check-circle"></i></div></div><div class="stat-value">₹<?= number_format($total_collected, 2) ?></div><div class="stat-label">Total Collected</div></div>
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-building-columns"></i></div></div><div class="stat-value">₹<?= number_format($admin_revenue, 2) ?></div><div class="stat-label">Admin Share (30%)</div></div>
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-chalkboard-user"></i></div></div><div class="stat-value">₹<?= number_format($teacher_credited, 2) ?></div><div class="stat-label">Teacher Credited (70%)</div></div>
    <div class="stat-card"><div class="stat-card-header"><div class="stat-icon orange"><i class="fa-solid fa-hourglass-half"></i></div></div><div class="stat-value">₹<?= number_format($total_pending, 2) ?></div><div class="stat-label">Pending Collection</div></div>
</div>

<!-- Fee Collection Campaigns & Student Progress Tracker -->
<div class="table-card" style="margin-bottom:22px;">
    <div class="table-header">
        <div>
            <h3 style="margin:0;">Collection Requests &amp; Student Progress</h3>
            <small style="color:var(--text-secondary);">Track how many students have paid vs pending for each bulk or monthly fee request</small>
        </div>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Campaign / Title</th>
                    <th>Target</th>
                    <th>Students Progress</th>
                    <th>Collected vs Target</th>
                    <th>Switch Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($campaigns)): ?>
                <tr><td colspan="6" style="text-align:center;padding:28px;color:var(--text-secondary);">No collection campaigns yet. Use <strong>Collect Fee from All Students</strong> above to launch one.</td></tr>
                <?php else: foreach ($campaigns as $c):
                    $cid = (int)$c['id'];
                    $totReq = (int)$c['total_requests'];
                    $paidCnt = (int)$c['paid_count'];
                    $pendCnt = (int)$c['pending_count'];
                    $tgtAmt = (float)$c['target_amount'];
                    $colAmt = (float)$c['collected_amount'];
                    $pct = $totReq > 0 ? round(($paidCnt / $totReq) * 100) : 0;
                    $scopeLbl = $c['scope'] === 'all_students'
                        ? 'All Students'
                        : ($c['scope'] === 'single_batch'
                            ? ('Batch: ' . ($c['scope_batch_name'] ?? 'Selected'))
                            : 'Per Enrolled Batch');
                    $isActive = ($c['status'] ?? 'active') === 'active';
                ?>
                <tr>
                    <td>
                        <strong><?= htmlspecialchars($c['title']) ?></strong>
                        <div style="font-size:12px;color:var(--text-secondary);">
                            <?= !empty($c['due_date']) ? ('Due: ' . date('M d, Y', strtotime($c['due_date']))) : 'No due date' ?>
                            &middot; ₹<?= number_format((float)$c['amount'], 2) ?> each
                        </div>
                    </td>
                    <td><span class="badge-pill badge-info"><?= htmlspecialchars($scopeLbl) ?></span></td>
                    <td style="min-width:190px;">
                        <div style="display:flex;justify-content:space-between;font-size:12px;margin-bottom:4px;">
                            <span><strong><?= $paidCnt ?></strong> / <?= $totReq ?> Paid</span>
                            <span style="color:var(--text-secondary);"><?= $pendCnt ?> Pending (<?= $pct ?>%)</span>
                        </div>
                        <div class="progress-bar-wrap">
                            <div class="progress-bar <?= $pct >= 100 ? 'success' : ($pct >= 50 ? 'secondary' : 'primary') ?>" style="width:<?= $pct ?>%;"></div>
                        </div>
                    </td>
                    <td>
                        <strong style="color:var(--success,#16a34a);">₹<?= number_format($colAmt, 2) ?></strong>
                        <div style="font-size:12px;color:var(--text-secondary);">of ₹<?= number_format($tgtAmt, 2) ?></div>
                    </td>
                    <td>
                        <form method="POST" style="display:inline-block;">
                            <input type="hidden" name="action" value="toggle_collection_status">
                            <input type="hidden" name="collection_id" value="<?= $cid ?>">
                            <input type="hidden" name="new_status" value="<?= $isActive ? 'closed' : 'active' ?>">
                            <button type="submit" class="btn btn-sm <?= $isActive ? 'btn-primary' : 'btn-outline' ?>" style="border-radius:999px;" title="Toggle collection status">
                                <i class="fa-solid <?= $isActive ? 'fa-toggle-on' : 'fa-toggle-off' ?>"></i>
                                <?= $isActive ? 'Active' : 'Closed' ?>
                            </button>
                        </form>
                    </td>
                    <td style="display:flex;gap:6px;flex-wrap:wrap;">
                        <a href="fees.php?collection_id=<?= $cid ?>#feeRecordsSection" class="btn btn-outline btn-sm"><i class="fa-solid fa-users"></i> Track Students</a>
                        <?php if ($pendCnt > 0 && $isActive): ?>
                        <form method="POST" style="display:inline-block;">
                            <input type="hidden" name="action" value="remind_collection">
                            <input type="hidden" name="collection_id" value="<?= $cid ?>">
                            <button type="submit" class="btn btn-outline btn-sm" title="Re-send notification to unpaid students"><i class="fa-solid fa-bell"></i> Remind (<?= $pendCnt ?>)</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Fee Records (Individual Student Breakdown) -->
<div class="table-card" id="feeRecordsSection">
    <div class="table-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <div>
            <h3 style="margin:0;">
                Fee Records
                <?php if ($activeCampaignMeta): ?>
                    <span class="badge-pill badge-purple" style="margin-left:8px;">Campaign: <?= htmlspecialchars($activeCampaignMeta['title']) ?></span>
                <?php endif; ?>
            </h3>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
            <?php
            $baseQ = $filterCollectionId > 0 ? ('collection_id=' . $filterCollectionId . '&') : '';
            ?>
            <a href="fees.php?<?= $baseQ ?>status=all#feeRecordsSection" class="btn btn-sm <?= $filterStatus === 'all' ? 'btn-primary' : 'btn-outline' ?>">All</a>
            <a href="fees.php?<?= $baseQ ?>status=paid#feeRecordsSection" class="btn btn-sm <?= $filterStatus === 'paid' ? 'btn-primary' : 'btn-outline' ?>">Paid</a>
            <a href="fees.php?<?= $baseQ ?>status=unpaid#feeRecordsSection" class="btn btn-sm <?= $filterStatus === 'unpaid' ? 'btn-primary' : 'btn-outline' ?>">Pending</a>
            <?php if ($filterCollectionId > 0): ?>
                <a href="fees.php#feeRecordsSection" class="btn btn-sm btn-outline"><i class="fa-solid fa-xmark"></i> Show All Campaigns</a>
            <?php endif; ?>
        </div>
    </div>
    <div class="table-responsive">
        <table>
            <thead><tr><th>Student</th><th>Batch / Teacher</th><th>Amount</th><th>Description</th><th>Due / Payment Date, Time &amp; Method</th><th>Revenue Split (Admin 30% / Teacher 70%)</th><th>Status</th><th>Action</th></tr></thead>
            <tbody>
                <?php if (!$fees || $fees->num_rows === 0): ?><tr><td colspan="8" style="text-align:center;padding:30px;color:var(--text-secondary);">No fee records found.</td></tr><?php else: ?>
                <?php while ($f = $fees->fetch_assoc()):
                    $paidStamp = !empty($f['paid_at']) ? $f['paid_at'] : (!empty($f['paid_txn_at']) ? $f['paid_txn_at'] : (!empty($f['paid_date']) ? $f['paid_date'] : ''));
                    $hasPaidTime = !empty($f['paid_at']) || !empty($f['paid_txn_at']);
                ?>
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
                        <?php if ($paidStamp !== ''): ?>
                            <div style="font-size:12px;color:var(--success,#16a34a);font-weight:600;">
                                Paid: <?= $hasPaidTime ? date('M d, Y · h:i A', strtotime($paidStamp)) : date('M d, Y', strtotime($paidStamp)) ?>
                            </div>
                        <?php endif; ?>
                        <?php if ($f['status'] === 'paid' && (!empty($f['payment_method']) || !empty($f['transaction_id']))): ?>
                            <div style="font-size:11px;color:var(--text-secondary);margin-top:2px;">
                                <?= !empty($f['payment_method']) ? htmlspecialchars($f['payment_method']) : 'Online' ?>
                                <?php if (!empty($f['transaction_id'])): ?> · <code><?= htmlspecialchars($f['transaction_id']) ?></code><?php endif; ?>
                            </div>
                        <?php endif; ?>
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
                    <td>
                        <?php
                        $fAnchor = !empty($f['due_date']) ? $f['due_date'] : (!empty($f['created_at']) ? date('Y-m-d', strtotime($f['created_at'])) : null);
                        $fDaysOver = ($f['status'] !== 'paid' && $fAnchor) ? (int)floor((strtotime(date('Y-m-d')) - strtotime($fAnchor)) / 86400) : 0;
                        ?>
                        <span class="badge-pill <?= $f['status']==='paid'?'badge-success':($f['status']==='overdue'?'badge-danger':'badge-warning') ?>"><?= ucfirst($f['status']) ?></span>
                        <?php if ($f['status'] !== 'paid' && $fDaysOver > 10): ?>
                            <div style="margin-top:4px;font-size:11px;font-weight:700;color:#dc2626;"><i class="fa-solid fa-lock"></i> Access Cut (<?= $fDaysOver ?>d)</div>
                        <?php elseif ($f['status'] !== 'paid' && $fDaysOver >= 0): ?>
                            <div style="margin-top:4px;font-size:11px;font-weight:600;color:#b45309;"><i class="fa-solid fa-triangle-exclamation"></i> <?= max(0, 10 - $fDaysOver) ?>d left</div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($f['status'] !== 'paid'): ?>
                            <form method="POST" style="display:inline-block;">
                                <input type="hidden" name="action" value="mark_paid">
                                <input type="hidden" name="fee_id" value="<?= $f['id'] ?>">
                                <input type="hidden" name="redirect_collection_id" value="<?= $filterCollectionId ?>">
                                <button class="btn btn-primary btn-sm"><i class="fa-solid fa-check"></i> Mark Paid</button>
                            </form>
                        <?php else: ?>
                            <form method="POST" style="display:inline-block;" onsubmit="return confirm('Undo payment and reverse credited teacher salary?');">
                                <input type="hidden" name="action" value="undo_payment">
                                <input type="hidden" name="fee_id" value="<?= $f['id'] ?>">
                                <input type="hidden" name="redirect_collection_id" value="<?= $filterCollectionId ?>">
                                <button class="btn btn-warning btn-sm"><i class="fa-solid fa-rotate-left"></i> Undo</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endwhile; ?><?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Add Single Student Fee Modal -->
<div class="modal-overlay" id="addFeeModal">
    <div class="modal">
        <div class="modal-header"><h3>Add Single Student Fee</h3><button class="modal-close" onclick="closeModal('addFeeModal')"><i class="fa-solid fa-times"></i></button></div>
        <form method="POST"><input type="hidden" name="action" value="add">
            <div class="form-grid">
                <div class="form-group"><label>Student *</label><select name="student_id" class="form-control" required><option value="">-- Select Student --</option><?php while ($s = $students_list->fetch_assoc()): ?><option value="<?= $s['id'] ?>"><?= htmlspecialchars($s['name']) ?> (<?= $s['roll_number'] ?>)</option><?php endwhile; ?></select></div>
                <div class="form-group"><label>Batch (for Teacher Share)</label><select name="batch_id" class="form-control"><option value="">-- Auto-detect Enrolled Batch Teacher --</option><?php if ($batches_list): while ($b = $batches_list->fetch_assoc()): ?><option value="<?= $b['id'] ?>"><?= htmlspecialchars($b['name']) ?><?= !empty($b['teacher_name']) ? ' — ' . htmlspecialchars($b['teacher_name']) : '' ?></option><?php endwhile; endif; ?></select></div>
                <div class="form-group"><label>Amount (₹) *</label><input name="amount" type="number" step="0.01" min="1" class="form-control" placeholder="e.g. 1000" value="<?= htmlspecialchars((string)$feeSettings['default_monthly_amount']) ?>" required></div>
                <div class="form-group"><label>Description</label><input name="description" class="form-control" placeholder="e.g. Monthly fee - <?= date('M Y') ?>" required></div>
                <div class="form-group"><label>Due Date</label><input name="due_date" type="date" class="form-control" value="<?= htmlspecialchars($defaultDueYmd) ?>"></div>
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

<script>
function toggleCollectionBatchWrap(scope) {
    var el = document.getElementById('collectionBatchWrap');
    if (el) el.style.display = (scope === 'single_batch') ? 'block' : 'none';
}
</script>
<?php require_once '../includes/footer.php'; ?>
