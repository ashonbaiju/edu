<?php
/**
 * Teacher — Detailed Salary & Transaction History
 * Shows batch, student, credited amount, student profile access, and full CSV export.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/fee_revenue_helper.php';
requireRole('teacher');
ensureFeeBillingSchema($conn);

$teacher = $conn->query("SELECT t.* FROM teachers t WHERE t.user_id=" . (int)$_SESSION['user_id'] . " LIMIT 1")->fetch_assoc();
$tid     = (int)($teacher['id'] ?? 0);

$search      = trim((string)($_GET['q'] ?? ''));
$batchFilter = (int)($_GET['batch_id'] ?? 0);

$hasSalaryFeeId = false;
$sfChk = $conn->query("SHOW COLUMNS FROM `salary` LIKE 'fee_id'");
if ($sfChk && $sfChk->num_rows > 0) $hasSalaryFeeId = true;

$rows = [];
if ($tid > 0) {
    if ($hasSalaryFeeId) {
        $sql = "
            SELECT s.*,
                   f.student_id, f.batch_id AS fee_batch_id, f.description AS fee_desc,
                   f.payment_method, f.transaction_id, f.paid_date AS fee_paid_date,
                   st.roll_number, st.grade, st.phone AS student_phone,
                   su.name AS student_name, su.email AS student_email,
                   COALESCE(
                       b.name,
                       (SELECT GROUP_CONCAT(b2.name SEPARATOR ', ')
                        FROM batch_students bs2
                        JOIN batches b2 ON bs2.batch_id = b2.id
                        WHERE bs2.student_id = f.student_id AND b2.teacher_id = $tid)
                   ) AS batch_name,
                   COALESCE(
                       sub.name,
                       (SELECT GROUP_CONCAT(DISTINCT sub2.name SEPARATOR ', ')
                        FROM batch_students bs2
                        JOIN batches b2 ON bs2.batch_id = b2.id
                        LEFT JOIN subjects sub2 ON b2.subject_id = sub2.id
                        WHERE bs2.student_id = f.student_id AND b2.teacher_id = $tid)
                   ) AS subject_name,
                   (SELECT COUNT(*)
                    FROM batch_students bs3
                    JOIN batches b3 ON bs3.batch_id = b3.id
                    WHERE bs3.student_id = f.student_id AND b3.teacher_id = $tid) AS is_my_student
            FROM salary s
            LEFT JOIN fees f ON s.fee_id = f.id
            LEFT JOIN students st ON f.student_id = st.id
            LEFT JOIN users su ON st.user_id = su.id
            LEFT JOIN batches b ON f.batch_id = b.id
            LEFT JOIN subjects sub ON b.subject_id = sub.id
            WHERE s.teacher_id = $tid
        ";
        if ($batchFilter > 0) {
            $sql .= " AND (f.batch_id = $batchFilter OR EXISTS (SELECT 1 FROM batch_students bs4 WHERE bs4.student_id = f.student_id AND bs4.batch_id = $batchFilter)) ";
        }
        $sql .= " ORDER BY COALESCE(s.paid_date, DATE(s.created_at)) DESC, s.id DESC ";
    } else {
        $sql = "SELECT s.*, NULL AS student_id, NULL AS fee_batch_id, NULL AS fee_desc, NULL AS payment_method, NULL AS transaction_id, NULL AS roll_number, NULL AS grade, NULL AS student_phone, NULL AS student_name, NULL AS student_email, NULL AS batch_name, NULL AS subject_name, 0 AS is_my_student FROM salary s WHERE s.teacher_id = $tid ORDER BY s.year DESC, s.id DESC";
    }

    $res = $conn->query($sql);
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            if ($search !== '') {
                $haystack = strtolower(
                    ($r['student_name'] ?? '') . ' ' .
                    ($r['roll_number'] ?? '') . ' ' .
                    ($r['batch_name'] ?? '') . ' ' .
                    ($r['subject_name'] ?? '') . ' ' .
                    ($r['fee_desc'] ?? '') . ' ' .
                    ($r['remarks'] ?? '') . ' ' .
                    ($r['transaction_id'] ?? '') . ' ' .
                    ($r['month'] ?? '') . ' ' .
                    ($r['year'] ?? '')
                );
                if (strpos($haystack, strtolower($search)) === false) {
                    continue;
                }
            }
            $rows[] = $r;
        }
    }
}

// Download Full Transaction History as CSV (Excel-compatible UTF-8 BOM)
if (($_GET['download'] ?? '') === 'csv') {
    $filename = 'teacher_transaction_history_' . date('Y-m-d') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [
        'Salary ID',
        'Paid Date',
        'Month',
        'Year',
        'Batch',
        'Subject',
        'Student Name',
        'Roll Number',
        'Description / Details',
        'Payment Method',
        'Transaction Ref',
        'Credited Amount (INR)',
        'Status',
    ]);

    foreach ($rows as $r) {
        $statusLabel = ($r['status'] ?? '') === 'paid' ? 'Salary Credited' : ucfirst((string)($r['status'] ?? 'pending'));
        $descText = !empty($r['fee_desc']) ? $r['fee_desc'] : (!empty($r['remarks']) ? $r['remarks'] : 'Salary Credit');
        fputcsv($out, [
            (int)$r['id'],
            !empty($r['paid_date']) ? $r['paid_date'] : substr((string)($r['created_at'] ?? ''), 0, 10),
            (string)($r['month'] ?? ''),
            (string)($r['year'] ?? ''),
            !empty($r['batch_name']) ? $r['batch_name'] : 'Direct Salary',
            !empty($r['subject_name']) ? $r['subject_name'] : '-',
            !empty($r['student_name']) ? $r['student_name'] : '-',
            !empty($r['roll_number']) ? $r['roll_number'] : '-',
            $descText,
            !empty($r['payment_method']) ? $r['payment_method'] : '-',
            !empty($r['transaction_id']) ? $r['transaction_id'] : '-',
            number_format((float)$r['amount'], 2, '.', ''),
            $statusLabel,
        ]);
    }
    fclose($out);
    exit;
}

require_once __DIR__ . '/../includes/header.php';

$myBatches = $conn->query("SELECT id, name FROM batches WHERE teacher_id = $tid ORDER BY name ASC");
$totalCredited = 0.0;
$thisMonthCredited = 0.0;
$curMonthName = date('F');
$curYear = (int)date('Y');
foreach ($rows as $r) {
    if (($r['status'] ?? '') === 'paid') {
        $amt = (float)$r['amount'];
        $totalCredited += $amt;
        if (strcasecmp((string)($r['month'] ?? ''), $curMonthName) === 0 && (int)($r['year'] ?? 0) === $curYear) {
            $thisMonthCredited += $amt;
        }
    }
}
$csvUrl = 'salary-history.php?download=csv'
    . ($batchFilter > 0 ? '&batch_id=' . $batchFilter : '')
    . ($search !== '' ? '&q=' . urlencode($search) : '');
?>
<div class="page-header">
    <div>
        <h1>Detailed Salary &amp; Transaction History</h1>
        <p>Complete breakdown by batch, student, and credited salary transactions</p>
    </div>
    <div class="page-actions" style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="earnings.php" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> Back to Earnings</a>
        <a href="<?= htmlspecialchars($csvUrl) ?>" class="btn btn-primary"><i class="fa-solid fa-file-excel"></i> Download Transaction History</a>
    </div>
</div>

<div class="stats-grid stats-grid-3" style="margin-bottom:20px;">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-wallet"></i></div></div>
        <div class="stat-value">₹<?= number_format($totalCredited, 2) ?></div>
        <div class="stat-label">Credited Total (Filtered)</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-calendar-check"></i></div></div>
        <div class="stat-value">₹<?= number_format($thisMonthCredited, 2) ?></div>
        <div class="stat-label"><?= htmlspecialchars($curMonthName . ' ' . $curYear) ?> Credited</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon purple"><i class="fa-solid fa-receipt"></i></div></div>
        <div class="stat-value"><?= count($rows) ?></div>
        <div class="stat-label">Total Transactions</div>
    </div>
</div>

<!-- Filters -->
<div class="card" style="padding:14px 18px;margin-bottom:18px;">
    <form method="GET" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;">
        <div style="flex:1;min-width:210px;">
            <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Search Student, Batch, or TXN</label>
            <input type="text" name="q" class="form-control" value="<?= htmlspecialchars($search) ?>" placeholder="Student name, roll no, batch, TXN ID...">
        </div>
        <div style="min-width:210px;">
            <label style="display:block;font-size:12px;color:var(--text-secondary);margin-bottom:4px;">Filter by Batch</label>
            <select name="batch_id" class="form-control">
                <option value="0">All Batches</option>
                <?php if ($myBatches): while ($b = $myBatches->fetch_assoc()): ?>
                    <option value="<?= (int)$b['id'] ?>" <?= $batchFilter === (int)$b['id'] ? 'selected' : '' ?>><?= htmlspecialchars($b['name']) ?></option>
                <?php endwhile; endif; ?>
            </select>
        </div>
        <button type="submit" class="btn btn-primary btn-sm" style="height:38px;"><i class="fa-solid fa-filter"></i> Apply</button>
        <?php if ($search !== '' || $batchFilter > 0): ?>
            <a href="salary-history.php" class="btn btn-outline btn-sm" style="height:38px;display:inline-flex;align-items:center;">Reset</a>
        <?php endif; ?>
    </form>
</div>

<div class="table-card">
    <div class="table-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <h3 style="margin:0;">All Salary Transactions</h3>
        <a href="salary-history.php?download=csv" class="btn btn-outline btn-sm"><i class="fa-solid fa-download"></i> Full History CSV</a>
    </div>
    <div class="table-responsive">
        <table>
            <thead>
                <tr>
                    <th>Paid Date / Period</th>
                    <th>Batch &amp; Subject</th>
                    <th>Student</th>
                    <th>Details &amp; TXN</th>
                    <th>Credited Amount</th>
                    <th>Status</th>
                    <th>Student Profile</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($rows)): ?>
                <tr><td colspan="7" style="text-align:center;padding:34px;color:var(--text-secondary);">No salary transactions match your filters.</td></tr>
                <?php else: foreach ($rows as $r):
                    $sid = (int)($r['student_id'] ?? 0);
                    $isMyStudent = (int)($r['is_my_student'] ?? 0) > 0;
                    $descText = !empty($r['fee_desc']) ? $r['fee_desc'] : (!empty($r['remarks']) ? $r['remarks'] : 'Monthly salary credit');
                    $stuInfoJson = htmlspecialchars(json_encode([
                        'name'  => $r['student_name'] ?? 'Student',
                        'roll'  => $r['roll_number'] ?? '-',
                        'grade' => $r['grade'] ?? '-',
                        'email' => $r['student_email'] ?? '-',
                        'phone' => $r['student_phone'] ?? '-',
                        'batch' => !empty($r['batch_name']) ? $r['batch_name'] : 'Direct Assignment',
                    ]), ENT_QUOTES, 'UTF-8');
                ?>
                <tr>
                    <td>
                        <strong><?= !empty($r['paid_date']) ? date('M d, Y', strtotime($r['paid_date'])) : date('M d, Y', strtotime((string)$r['created_at'])) ?></strong>
                        <div style="font-size:12px;color:var(--text-secondary);"><?= htmlspecialchars(($r['month'] ?? '') . ' ' . ($r['year'] ?? '')) ?></div>
                    </td>
                    <td>
                        <div style="font-weight:600;"><?= htmlspecialchars(!empty($r['batch_name']) ? $r['batch_name'] : 'Direct / General') ?></div>
                        <?php if (!empty($r['subject_name'])): ?>
                            <div style="font-size:12px;color:var(--text-secondary);"><?= htmlspecialchars($r['subject_name']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if ($sid > 0 && !empty($r['student_name'])): ?>
                            <strong><?= htmlspecialchars($r['student_name']) ?></strong>
                            <div style="font-size:12px;color:var(--text-secondary);">
                                <?= htmlspecialchars($r['roll_number'] ?? '') ?>
                                <?= !empty($r['grade']) ? (' · ' . htmlspecialchars($r['grade'])) : '' ?>
                            </div>
                        <?php else: ?>
                            <span style="color:var(--text-secondary);">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div style="font-size:13px;"><?= htmlspecialchars($descText) ?></div>
                        <?php if (!empty($r['transaction_id']) || !empty($r['payment_method'])): ?>
                            <div style="font-size:11px;color:var(--text-secondary);margin-top:2px;">
                                <?= !empty($r['payment_method']) ? htmlspecialchars($r['payment_method']) . ' · ' : '' ?>
                                <?php if (!empty($r['transaction_id'])): ?><code><?= htmlspecialchars($r['transaction_id']) ?></code><?php endif; ?>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td><strong style="color:var(--success,#16a34a);">₹<?= number_format((float)$r['amount'], 2) ?></strong></td>
                    <td><span class="badge-pill <?= ($r['status'] ?? '') === 'paid' ? 'badge-success' : 'badge-warning' ?>"><?= ($r['status'] ?? '') === 'paid' ? 'Salary Credited' : ucfirst((string)$r['status']) ?></span></td>
                    <td>
                        <?php if ($sid > 0): ?>
                            <?php if ($isMyStudent): ?>
                                <a href="student-profile.php?id=<?= $sid ?>" class="btn btn-outline btn-sm"><i class="fa-solid fa-user"></i> View Profile</a>
                            <?php else: ?>
                                <button type="button" class="btn btn-outline btn-sm" onclick="openQuickStudentProfile(<?= $stuInfoJson ?>)"><i class="fa-solid fa-user"></i> View Profile</button>
                            <?php endif; ?>
                        <?php else: ?>
                            <span style="color:var(--text-secondary);font-size:12px;">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Quick Student Profile Modal (for students not currently in teacher's batch filter) -->
<div class="modal-overlay" id="quickStudentModal">
    <div class="modal" style="max-width:440px;">
        <div class="modal-header">
            <h3><i class="fa-solid fa-user-graduate" style="color:var(--primary);"></i> Student Profile</h3>
            <button class="modal-close" onclick="closeModal('quickStudentModal')"><i class="fa-solid fa-times"></i></button>
        </div>
        <div id="quickStudentBody" style="padding:18px 20px;"></div>
        <div class="modal-footer">
            <button type="button" class="btn btn-outline" onclick="closeModal('quickStudentModal')">Close</button>
        </div>
    </div>
</div>

<script>
function escStu(v) {
    var d = document.createElement('div');
    d.textContent = v == null ? '' : String(v);
    return d.innerHTML;
}
function openQuickStudentProfile(info) {
    var body = document.getElementById('quickStudentBody');
    body.innerHTML =
        '<div style="display:flex;flex-direction:column;gap:10px;font-size:14px;">' +
            '<div><strong>Name:</strong> ' + escStu(info.name) + '</div>' +
            '<div><strong>Roll No:</strong> ' + escStu(info.roll) + '</div>' +
            '<div><strong>Grade:</strong> ' + escStu(info.grade) + '</div>' +
            '<div><strong>Batch:</strong> ' + escStu(info.batch) + '</div>' +
            '<div><strong>Email:</strong> ' + escStu(info.email) + '</div>' +
            '<div><strong>Phone:</strong> ' + escStu(info.phone) + '</div>' +
        '</div>';
    openModal('quickStudentModal');
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
