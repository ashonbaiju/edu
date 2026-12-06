<?php
/**
 * Fee Collection & 70/30 Revenue Split Helper - EduSys
 *
 * - Supports automatic monthly fee request generation (enabled every 1 month by default)
 *   as well as manual fee creation by Admin.
 * - When a fee is paid by student/parent or marked paid by Admin, automatically allocates
 *   30% to Admin revenue and credits 70% directly to the teacher's `salary` record.
 */

require_once __DIR__ . '/notification_helper.php';

function getFeeTableColumns(mysqli $conn): array
{
    static $cols = null;
    if ($cols !== null) return $cols;
    $cols = [];
    try {
        $res = $conn->query("SHOW COLUMNS FROM `fees`");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $cols[] = strtolower((string)$r['Field']);
            }
        }
    } catch (Throwable $e) {
    }
    return $cols;
}

function ensureFeeBillingSchema(mysqli $conn): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        // 1. Ensure fees table defaults status='unpaid' and has batch/teacher/split columns
        $fColRes = $conn->query("SHOW COLUMNS FROM `fees` LIKE 'status'");
        $fCol = $fColRes ? $fColRes->fetch_assoc() : null;
        if ($fCol && strtolower((string)($fCol['Default'] ?? '')) !== 'unpaid') {
            $conn->query("ALTER TABLE `fees` MODIFY COLUMN `status` ENUM('paid','unpaid','partial','overdue') NOT NULL DEFAULT 'unpaid'");
        }
    } catch (Throwable $e) {
    }

    $neededFeesCols = [
        'batch_id'        => "ADD COLUMN `batch_id` INT NULL DEFAULT NULL",
        'teacher_id'      => "ADD COLUMN `teacher_id` INT NULL DEFAULT NULL",
        'billing_month'   => "ADD COLUMN `billing_month` VARCHAR(7) NULL DEFAULT NULL",
        'admin_share'     => "ADD COLUMN `admin_share` DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        'teacher_share'   => "ADD COLUMN `teacher_share` DECIMAL(10,2) NOT NULL DEFAULT 0.00",
        'split_processed' => "ADD COLUMN `split_processed` TINYINT(1) NOT NULL DEFAULT 0",
    ];
    foreach ($neededFeesCols as $col => $alterSql) {
        try {
            $chk = $conn->query("SHOW COLUMNS FROM `fees` LIKE '$col'");
            if ($chk && $chk->num_rows === 0) {
                $conn->query("ALTER TABLE `fees` $alterSql");
            }
        } catch (Throwable $e) {
        }
    }

    try {
        // 2. Ensure salary table has fee_id column so auto-credited fee shares link cleanly
        $salFeeChk = $conn->query("SHOW COLUMNS FROM `salary` LIKE 'fee_id'");
        if ($salFeeChk && $salFeeChk->num_rows === 0) {
            $conn->query("ALTER TABLE `salary` ADD COLUMN `fee_id` INT NULL DEFAULT NULL, ADD KEY `idx_salary_fee` (`fee_id`)");
        }
    } catch (Throwable $e) {
    }

    try {
        // 3. Ensure fee_settings table exists (default: automatic monthly fee collection ON)
        $conn->query("
            CREATE TABLE IF NOT EXISTS `fee_settings` (
                `id` INT PRIMARY KEY,
                `auto_monthly_enabled` TINYINT(1) NOT NULL DEFAULT 1,
                `default_monthly_amount` DECIMAL(10,2) NOT NULL DEFAULT 3500.00,
                `due_day` INT NOT NULL DEFAULT 10,
                `last_generated_month` VARCHAR(7) NULL DEFAULT NULL,
                `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $conn->query("INSERT IGNORE INTO `fee_settings` (id, auto_monthly_enabled, default_monthly_amount, due_day) VALUES (1, 1, 3500.00, 10)");
    } catch (Throwable $e) {
    }
}

/**
 * Safely creates a fee record for a student (adapts cleanly even if optional columns are missing),
 * sends notification to the student/parents, or processes 70/30 split when status is already paid.
 */
function createFeeRecord(mysqli $conn, int $studentId, ?int $batchId, ?int $teacherId, float $amount, string $desc, ?string $dueDate, string $status = 'unpaid', int $actorUid = 0): array
{
    ensureFeeBillingSchema($conn);
    $cols = getFeeTableColumns($conn);
    $hasExtended = in_array('batch_id', $cols, true) && in_array('teacher_id', $cols, true) && in_array('billing_month', $cols, true);

    $billingMonth = $dueDate ? date('Y-m', strtotime($dueDate)) : null;
    $newFeeId = 0;

    if ($hasExtended) {
        $stmt = $conn->prepare("INSERT INTO fees (student_id, batch_id, teacher_id, amount, description, due_date, billing_month, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'unpaid')");
        if ($stmt && $stmt->bind_param('iiidsss', $studentId, $batchId, $teacherId, $amount, $desc, $dueDate, $billingMonth) && $stmt->execute()) {
            $newFeeId = (int)$conn->insert_id;
        }
        if ($stmt) $stmt->close();
    } else {
        $stmt = $conn->prepare("INSERT INTO fees (student_id, amount, description, due_date, status) VALUES (?, ?, ?, ?, 'unpaid')");
        if ($stmt && $stmt->bind_param('idss', $studentId, $amount, $desc, $dueDate) && $stmt->execute()) {
            $newFeeId = (int)$conn->insert_id;
        }
        if ($stmt) $stmt->close();
    }

    if ($newFeeId <= 0) {
        return ['success' => false, 'msg' => $conn->error ?: 'Database insert failed'];
    }

    if ($status === 'paid') {
        processFeePaymentSplit($conn, $newFeeId, $actorUid, 'Manual Entry');
    } else {
        if ($status !== 'unpaid') {
            $stEsc = $conn->real_escape_string($status);
            $conn->query("UPDATE fees SET status = '$stEsc' WHERE id = $newFeeId");
        }
        notifyFeeRequestRecipients($conn, $studentId, $amount, $desc, $dueDate);
    }

    return ['success' => true, 'fee_id' => $newFeeId];
}

/**
 * Returns pending/due fee summary for the logged-in student (used for popup reminders).
 */
function getStudentPendingFeeSummary(mysqli $conn, int $studentUserId): array
{
    $empty = ['student_id' => 0, 'pending_count' => 0, 'pending_total' => 0.0, 'max_id' => 0, 'latest' => null];
    if ($studentUserId <= 0) return $empty;

    try {
        $sRow = $conn->query("SELECT id FROM students WHERE user_id = $studentUserId LIMIT 1")->fetch_assoc();
        if (!$sRow) return $empty;
        $sid = (int)$sRow['id'];

        $agg = $conn->query("
            SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total, COALESCE(MAX(id), 0) AS max_id
            FROM fees
            WHERE student_id = $sid AND status IN ('unpaid', 'overdue', 'partial')
        ")->fetch_assoc();

        $cnt = (int)($agg['cnt'] ?? 0);
        if ($cnt <= 0) {
            return ['student_id' => $sid, 'pending_count' => 0, 'pending_total' => 0.0, 'max_id' => 0, 'latest' => null];
        }

        $latest = $conn->query("
            SELECT id, amount, description, due_date, status
            FROM fees
            WHERE student_id = $sid AND status IN ('unpaid', 'overdue', 'partial')
            ORDER BY FIELD(status, 'overdue', 'unpaid', 'partial'), id DESC
            LIMIT 1
        ")->fetch_assoc();

        return [
            'student_id'    => $sid,
            'pending_count' => $cnt,
            'pending_total' => (float)($agg['total'] ?? 0),
            'max_id'        => (int)($agg['max_id'] ?? 0),
            'latest'        => $latest,
        ];
    } catch (Throwable $e) {
        return $empty;
    }
}

function getFeeSettings(mysqli $conn): array
{
    ensureFeeBillingSchema($conn);
    try {
        $res = $conn->query("SELECT * FROM fee_settings WHERE id = 1 LIMIT 1");
        $row = $res ? $res->fetch_assoc() : null;
    } catch (Throwable $e) {
        $row = null;
    }
    return [
        'auto_monthly_enabled'   => (int)($row['auto_monthly_enabled'] ?? 1),
        'default_monthly_amount' => (float)($row['default_monthly_amount'] ?? 3500.00),
        'due_day'                => max(1, min(28, (int)($row['due_day'] ?? 10))),
        'last_generated_month'   => $row['last_generated_month'] ?? null,
    ];
}

function saveFeeSettings(mysqli $conn, int $autoEnabled, float $defaultAmount, int $dueDay): bool
{
    ensureFeeBillingSchema($conn);
    $autoEnabled = $autoEnabled ? 1 : 0;
    $defaultAmount = max(1.0, round($defaultAmount, 2));
    $dueDay = max(1, min(28, $dueDay));
    $stmt = $conn->prepare("UPDATE fee_settings SET auto_monthly_enabled = ?, default_monthly_amount = ?, due_day = ? WHERE id = 1");
    if (!$stmt) return false;
    $stmt->bind_param('idi', $autoEnabled, $defaultAmount, $dueDay);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

/**
 * Resolves the batch teacher(s) responsible for a fee so 70% goes to the right teacher(s).
 */
function resolveFeeTeacherIds(mysqli $conn, int $studentId, ?int $batchId = null, ?int $explicitTeacherId = null): array
{
    if ($explicitTeacherId && $explicitTeacherId > 0) {
        return [$explicitTeacherId];
    }
    if ($batchId && $batchId > 0) {
        $bRow = $conn->query("SELECT teacher_id FROM batches WHERE id = $batchId AND teacher_id IS NOT NULL LIMIT 1")->fetch_assoc();
        if ($bRow && (int)$bRow['teacher_id'] > 0) {
            return [(int)$bRow['teacher_id']];
        }
    }
    $tIds = [];
    $res = $conn->query("
        SELECT DISTINCT b.teacher_id
        FROM batch_students bs
        JOIN batches b ON bs.batch_id = b.id
        WHERE bs.student_id = $studentId AND b.teacher_id IS NOT NULL AND b.status = 'active'
    ");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            if ((int)$r['teacher_id'] > 0) $tIds[] = (int)$r['teacher_id'];
        }
    }
    return array_values(array_unique($tIds));
}

/**
 * Notifies student and linked parents when a fee request is issued.
 */
function notifyFeeRequestRecipients(mysqli $conn, int $studentId, float $amount, string $desc, ?string $dueDate): void
{
    try {
        ensureNotificationsTable($conn);
        $uids = [];
        $sRow = $conn->query("SELECT user_id FROM students WHERE id = $studentId LIMIT 1")->fetch_assoc();
        if ($sRow && (int)$sRow['user_id'] > 0) $uids[] = (int)$sRow['user_id'];

        $psChk = $conn->query("SHOW TABLES LIKE 'parent_students'");
        if ($psChk && $psChk->num_rows > 0) {
            $pRes = $conn->query("SELECT DISTINCT parent_id FROM parent_students WHERE student_id = $studentId");
            if ($pRes) {
                while ($pr = $pRes->fetch_assoc()) $uids[] = (int)$pr['parent_id'];
            }
        }
        $uids = array_values(array_unique(array_filter($uids, function ($id) { return $id > 0; })));
        if (empty($uids)) return;

        $title = 'New Fee Request: ₹' . number_format($amount, 2);
        $dueText = $dueDate ? (' · Due: ' . date('M d, Y', strtotime($dueDate))) : '';
        $msg = ($desc !== '' ? $desc : 'Monthly Tuition Fee') . $dueText;

        $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'fee')");
        if (!$stmt) return;
        foreach ($uids as $uid) {
            $stmt->bind_param('iss', $uid, $title, $msg);
            $stmt->execute();
        }
        $stmt->close();
    } catch (Throwable $e) {
        // Non-fatal: notification errors must never block fee creation
    }
}

/**
 * Generates monthly fee collection requests once per month for active enrolled students.
 * Runs automatically when `auto_monthly_enabled = 1`, or when triggered manually by Admin (`$force = true`).
 */
function ensureMonthlyFeeRequests(mysqli $conn, ?string $targetMonth = null, bool $force = false): int
{
    try {
        ensureFeeBillingSchema($conn);
        $cols = getFeeTableColumns($conn);
        if (!in_array('batch_id', $cols, true) || !in_array('teacher_id', $cols, true) || !in_array('billing_month', $cols, true)) {
            return 0;
        }
        $settings = getFeeSettings($conn);

        if (!$force && !$settings['auto_monthly_enabled']) {
            return 0;
        }

        $monthYm = $targetMonth ?: date('Y-m');
        if (!preg_match('/^\d{4}-\d{2}$/', $monthYm)) {
            $monthYm = date('Y-m');
        }

        if (!$force && $settings['last_generated_month'] === $monthYm) {
            return 0;
        }

        $dueDate = $monthYm . '-' . str_pad((string)$settings['due_day'], 2, '0', STR_PAD_LEFT);
        $monthLabel = date('M Y', strtotime($monthYm . '-01'));
        $defaultAmount = $settings['default_monthly_amount'];

        $enrRes = $conn->query("
            SELECT bs.student_id, bs.batch_id, b.teacher_id, b.name AS batch_name
            FROM batch_students bs
            JOIN batches b ON bs.batch_id = b.id
            JOIN students s ON bs.student_id = s.id
            WHERE b.status = 'active'
            ORDER BY bs.student_id ASC, bs.batch_id ASC
        ");
        if (!$enrRes) return 0;

        $chkStmt = $conn->prepare("SELECT id FROM fees WHERE student_id = ? AND batch_id = ? AND billing_month = ? LIMIT 1");
        $insStmt = $conn->prepare("INSERT INTO fees (student_id, batch_id, teacher_id, amount, description, due_date, billing_month, status) VALUES (?, ?, ?, ?, ?, ?, ?, 'unpaid')");
        if (!$chkStmt || !$insStmt) return 0;

        $created = 0;
        while ($row = $enrRes->fetch_assoc()) {
            $sid = (int)$row['student_id'];
            $bid = (int)$row['batch_id'];
            $tid = !empty($row['teacher_id']) ? (int)$row['teacher_id'] : null;

            $chkStmt->bind_param('iis', $sid, $bid, $monthYm);
            $chkStmt->execute();
            if ($chkStmt->get_result()->num_rows > 0) {
                continue;
            }

            $desc = 'Monthly Fee - ' . $row['batch_name'] . ' (' . $monthLabel . ')';
            $insStmt->bind_param('iiidsss', $sid, $bid, $tid, $defaultAmount, $desc, $dueDate, $monthYm);
            if ($insStmt->execute()) {
                notifyFeeRequestRecipients($conn, $sid, $defaultAmount, $desc, $dueDate);
                $created++;
            }
        }
        $chkStmt->close();
        $insStmt->close();

        $upd = $conn->prepare("UPDATE fee_settings SET last_generated_month = ? WHERE id = 1");
        if ($upd) {
            $upd->bind_param('s', $monthYm);
            $upd->execute();
            $upd->close();
        }

        return $created;
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Credits 70% of a paid fee to the teacher(s) in `salary` (cleanly labeled as salary credited,
 * without mentioning 70%) and allocates 30% to Admin. Idempotent via `split_processed`.
 */
function processFeePaymentSplit(mysqli $conn, int $feeId, int $payerUid = 0, string $payMethod = 'Online', ?string $txnId = null): array
{
    ensureFeeBillingSchema($conn);
    ensureNotificationsTable($conn);

    $fee = $conn->query("
        SELECT f.*, u.name AS student_name, s.user_id AS student_uid
        FROM fees f
        JOIN students s ON f.student_id = s.id
        JOIN users u ON s.user_id = u.id
        WHERE f.id = $feeId
        LIMIT 1
    ")->fetch_assoc();

    if (!$fee) {
        return ['success' => false, 'msg' => 'Fee record not found'];
    }
    $cols = getFeeTableColumns($conn);
    $hasSplitCols = in_array('admin_share', $cols, true) && in_array('teacher_share', $cols, true) && in_array('split_processed', $cols, true);
    if (($hasSplitCols && (int)($fee['split_processed'] ?? 0) === 1 && $fee['status'] === 'paid') || (!$hasSplitCols && $fee['status'] === 'paid')) {
        return ['success' => true, 'already_processed' => true, 'txn_id' => $fee['transaction_id']];
    }

    $amount = round((float)$fee['amount'], 2);
    $sid    = (int)$fee['student_id'];
    $bid    = !empty($fee['batch_id']) ? (int)$fee['batch_id'] : null;
    $expTid = !empty($fee['teacher_id']) ? (int)$fee['teacher_id'] : null;
    $teacherIds = resolveFeeTeacherIds($conn, $sid, $bid, $expTid);

    if (!empty($teacherIds)) {
        $teacherShareTotal = round($amount * 0.70, 2);
        $adminShare        = round($amount - $teacherShareTotal, 2);
    } else {
        $teacherShareTotal = 0.00;
        $adminShare        = $amount;
    }

    $finalTxn = $txnId ?: (!empty($fee['transaction_id']) ? $fee['transaction_id'] : ('TXN' . strtoupper(substr(uniqid('', true), -8))));
    $method   = trim($payMethod) !== '' ? trim($payMethod) : 'Online';

    if ($hasSplitCols) {
        $upd = $conn->prepare("
            UPDATE fees
            SET status = 'paid',
                paid_date = CURDATE(),
                payment_method = ?,
                transaction_id = ?,
                admin_share = ?,
                teacher_share = ?,
                split_processed = 1
            WHERE id = ? AND split_processed = 0
        ");
        if (!$upd) {
            return ['success' => false, 'msg' => 'Failed to prepare split update'];
        }
        $upd->bind_param('ssddi', $method, $finalTxn, $adminShare, $teacherShareTotal, $feeId);
    } else {
        $upd = $conn->prepare("UPDATE fees SET status = 'paid', paid_date = CURDATE(), payment_method = ?, transaction_id = ? WHERE id = ? AND status != 'paid'");
        if (!$upd) {
            return ['success' => false, 'msg' => 'Failed to prepare payment update'];
        }
        $upd->bind_param('ssi', $method, $finalTxn, $feeId);
    }
    $upd->execute();
    $affected = $upd->affected_rows;
    $upd->close();

    if ($affected <= 0) {
        return ['success' => true, 'already_processed' => true, 'txn_id' => $finalTxn];
    }

    // Record student/parent fee_payment transaction if not already recorded
    $txUid = $payerUid > 0 ? $payerUid : (int)$fee['student_uid'];
    $txChk = $conn->query("SELECT id FROM transactions WHERE type = 'fee_payment' AND reference_id = $feeId LIMIT 1");
    if (!$txChk || $txChk->num_rows === 0) {
        $txDesc = (string)($fee['description'] ?: 'Fee Payment');
        $txStmt = $conn->prepare("INSERT INTO transactions (user_id, amount, type, description, reference_id, status) VALUES (?, ?, 'fee_payment', ?, ?, 'success')");
        if ($txStmt) {
            $txStmt->bind_param('idsi', $txUid, $amount, $txDesc, $feeId);
            $txStmt->execute();
            $txStmt->close();
        }
    }

    // Credit teacher salary automatically (no mention of 70% percentage on Teacher side)
    if (!empty($teacherIds) && $teacherShareTotal > 0) {
        $countT = count($teacherIds);
        $basePerTeacher = round($teacherShareTotal / $countT, 2);
        $remainder = round($teacherShareTotal - ($basePerTeacher * $countT), 2);
        $curMonth = date('F');
        $curYear  = (int)date('Y');
        $feeDesc  = trim((string)($fee['description'] ?? 'Monthly Fee'));
        $stuName  = trim((string)($fee['student_name'] ?? 'Student'));

        $salStmt = $conn->prepare("INSERT INTO salary (teacher_id, amount, month, year, paid_date, status, remarks, fee_id) VALUES (?, ?, ?, ?, CURDATE(), 'paid', ?, ?)");
        $notStmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, 'Salary Credited', ?, 'salary')");

        foreach ($teacherIds as $idx => $tid) {
            $creditAmt = $idx === 0 ? round($basePerTeacher + $remainder, 2) : $basePerTeacher;
            $salRemark = 'Salary credited — ' . $stuName . ' (' . $feeDesc . ')';
            if ($salStmt) {
                $salStmt->bind_param('idsisi', $tid, $creditAmt, $curMonth, $curYear, $salRemark, $feeId);
                $salStmt->execute();
            }
            $tUserRow = $conn->query("SELECT user_id FROM teachers WHERE id = $tid LIMIT 1")->fetch_assoc();
            if ($tUserRow && !empty($tUserRow['user_id']) && $notStmt) {
                $tUid = (int)$tUserRow['user_id'];
                $nMsg = '₹' . number_format($creditAmt, 2) . ' salary credited (' . $stuName . ').';
                $notStmt->bind_param('is', $tUid, $nMsg);
                $notStmt->execute();
            }
        }
        if ($salStmt) $salStmt->close();
        if ($notStmt) $notStmt->close();
    }

    return [
        'success'       => true,
        'txn_id'        => $finalTxn,
        'amount'        => $amount,
        'admin_share'   => $adminShare,
        'teacher_share' => $teacherShareTotal,
    ];
}

/**
 * Reverses auto-credited teacher salary rows when Admin undoes a fee payment.
 */
function undoFeePaymentSplit(mysqli $conn, int $feeId): bool
{
    ensureFeeBillingSchema($conn);
    $conn->query("DELETE FROM salary WHERE fee_id = $feeId");
    $conn->query("DELETE FROM transactions WHERE type = 'fee_payment' AND reference_id = $feeId");
    $stmt = $conn->prepare("UPDATE fees SET status = 'unpaid', paid_date = NULL, payment_method = NULL, transaction_id = NULL, admin_share = 0.00, teacher_share = 0.00, split_processed = 0 WHERE id = ?");
    if (!$stmt) return false;
    $stmt->bind_param('i', $feeId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}
