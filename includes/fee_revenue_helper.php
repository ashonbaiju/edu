<?php
/**
 * Fee Collection & 70/30 Revenue Split Helper - EduSys (Consolidated 15-Table Edition)
 */

require_once __DIR__ . '/notification_helper.php';

function ensureFeeBillingSchema(mysqli $conn): void
{
    // Consolidated `finance_ledger` and `app_settings` tables already have all required columns
}

function createFeeRecord(mysqli $conn, int $studentUid, ?int $batchId, ?int $teacherUid, float $amount, string $desc, ?string $dueDate, string $status = 'unpaid', int $actorUid = 0, ?int $collectionId = null): array
{
    $billingMonth = $dueDate ? date('Y-m', strtotime($dueDate)) : null;
    $newFeeId = 0;

    $stmt = $conn->prepare("INSERT INTO finance_ledger (entry_type, parent_id, user_id, counterparty_id, batch_id, title_desc, amount, due_date, billing_month, status) VALUES ('fee', ?, ?, ?, ?, ?, ?, ?, ?, 'unpaid')");
    if ($stmt && $stmt->bind_param('iiiisdss', $collectionId, $studentUid, $teacherUid, $batchId, $desc, $amount, $dueDate, $billingMonth) && $stmt->execute()) {
        $newFeeId = (int)$conn->insert_id;
    }
    if ($stmt) $stmt->close();

    if ($newFeeId <= 0) {
        return ['success' => false, 'msg' => $conn->error ?: 'Database insert failed'];
    }

    if ($status === 'paid') {
        processFeePaymentSplit($conn, $newFeeId, $actorUid, 'Manual Entry');
    } else {
        if ($status !== 'unpaid') {
            $stEsc = $conn->real_escape_string($status);
            $conn->query("UPDATE finance_ledger SET status = '$stEsc' WHERE id = $newFeeId");
        }
        notifyFeeRequestRecipients($conn, $studentUid, $amount, $desc, $dueDate);
    }

    return ['success' => true, 'fee_id' => $newFeeId];
}

function getStudentPendingFeeSummary(mysqli $conn, int $studentUserId): array
{
    $empty = ['student_id' => 0, 'pending_count' => 0, 'pending_total' => 0.0, 'max_id' => 0, 'latest' => null];
    if ($studentUserId <= 0) return $empty;

    try {
        $agg = $conn->query("
            SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total, COALESCE(MAX(id), 0) AS max_id
            FROM finance_ledger
            WHERE entry_type = 'fee' AND user_id = $studentUserId AND status IN ('unpaid', 'overdue', 'partial')
        ")->fetch_assoc();

        $cnt = (int)($agg['cnt'] ?? 0);
        if ($cnt <= 0) {
            return ['student_id' => $studentUserId, 'pending_count' => 0, 'pending_total' => 0.0, 'max_id' => 0, 'latest' => null];
        }

        $latest = $conn->query("
            SELECT id, amount, title_desc AS description, due_date, status
            FROM finance_ledger
            WHERE entry_type = 'fee' AND user_id = $studentUserId AND status IN ('unpaid', 'overdue', 'partial')
            ORDER BY id DESC
            LIMIT 1
        ")->fetch_assoc();

        return [
            'student_id'    => $studentUserId,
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
    $map = [];
    try {
        $res = $conn->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_group = 'fee'");
        if ($res) {
            while ($r = $res->fetch_assoc()) $map[$r['setting_key']] = $r['setting_value'];
        }
    } catch (Throwable $e) {
    }
    return [
        'auto_monthly_enabled'   => (int)($map['auto_monthly_enabled'] ?? 1),
        'default_monthly_amount' => (float)($map['default_monthly_amount'] ?? 3500.00),
        'due_day'                => max(1, min(28, (int)($map['due_day'] ?? 10))),
        'last_generated_month'   => $map['last_generated_month'] ?? null,
    ];
}

function saveFeeSettings(mysqli $conn, int $autoEnabled, float $defaultAmount, int $dueDay): bool
{
    $autoEnabled   = $autoEnabled ? '1' : '0';
    $defaultAmount = (string)max(1.0, round($defaultAmount, 2));
    $dueDay        = (string)max(1, min(28, $dueDay));

    $stmt = $conn->prepare("INSERT INTO app_settings (setting_group, setting_key, setting_value) VALUES ('fee', ?, ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    if (!$stmt) return false;
    foreach ([
        'auto_monthly_enabled'   => $autoEnabled,
        'default_monthly_amount' => $defaultAmount,
        'due_day'                => $dueDay,
    ] as $k => $v) {
        $stmt->bind_param('ss', $k, $v);
        $stmt->execute();
    }
    $stmt->close();
    return true;
}

function resolveFeeTeacherIds(mysqli $conn, int $studentUid, ?int $batchId = null, ?int $explicitTeacherUid = null): array
{
    if ($explicitTeacherUid && $explicitTeacherUid > 0) {
        return [$explicitTeacherUid];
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
        FROM batch_enrollments be
        JOIN batches b ON be.batch_id = b.id
        WHERE be.student_id = $studentUid AND be.status = 'approved' AND b.teacher_id IS NOT NULL AND b.status = 'active'
    ");
    if ($res) {
        while ($r = $res->fetch_assoc()) {
            if ((int)$r['teacher_id'] > 0) $tIds[] = (int)$r['teacher_id'];
        }
    }
    return array_values(array_unique($tIds));
}

function notifyFeeRequestRecipients(mysqli $conn, int $studentUid, float $amount, string $desc, ?string $dueDate): void
{
    try {
        $uids = [$studentUid];
        $pRes = $conn->query("SELECT DISTINCT parent_id FROM parent_students WHERE student_id = $studentUid");
        if ($pRes) {
            while ($pr = $pRes->fetch_assoc()) $uids[] = (int)$pr['parent_id'];
        }
        $uids = array_values(array_unique(array_filter($uids, fn($id) => $id > 0)));
        if (empty($uids)) return;

        $title = 'New Fee Request: ₹' . number_format($amount, 2);
        $dueText = $dueDate ? (' · Due: ' . date('M d, Y', strtotime($dueDate))) : '';
        $msg = ($desc !== '' ? $desc : 'Monthly Tuition Fee') . $dueText;

        dispatchNotificationToUsers($conn, $uids, $title, $msg, 'fee');
    } catch (Throwable $e) {
    }
}

function ensureMonthlyFeeRequests(mysqli $conn, ?string $targetMonth = null, bool $force = false): int
{
    try {
        $settings = getFeeSettings($conn);
        if (!$force && !$settings['auto_monthly_enabled']) return 0;

        $monthYm = $targetMonth ?: date('Y-m');
        if (!preg_match('/^\d{4}-\d{2}$/', $monthYm)) $monthYm = date('Y-m');

        if (!$force && $settings['last_generated_month'] === $monthYm) return 0;

        $dueDate = $monthYm . '-' . str_pad((string)$settings['due_day'], 2, '0', STR_PAD_LEFT);
        $monthLabel = date('M Y', strtotime($monthYm . '-01'));
        $defaultAmount = $settings['default_monthly_amount'];

        $enrRes = $conn->query("
            SELECT be.student_id, be.batch_id, b.teacher_id, b.name AS batch_name
            FROM batch_enrollments be
            JOIN batches b ON be.batch_id = b.id
            JOIN users u ON be.student_id = u.id
            WHERE be.status = 'approved' AND b.batch_type = 'online_batch' AND b.status = 'active'
            ORDER BY be.student_id ASC, be.batch_id ASC
        ");
        if (!$enrRes) return 0;

        $chkStmt = $conn->prepare("SELECT id FROM finance_ledger WHERE entry_type = 'fee' AND user_id = ? AND batch_id = ? AND billing_month = ? LIMIT 1");
        $insStmt = $conn->prepare("INSERT INTO finance_ledger (entry_type, user_id, counterparty_id, batch_id, amount, title_desc, due_date, billing_month, status) VALUES ('fee', ?, ?, ?, ?, ?, ?, ?, 'unpaid')");
        if (!$chkStmt || !$insStmt) return 0;

        $createdIds = [];
        while ($row = $enrRes->fetch_assoc()) {
            $sid = (int)$row['student_id'];
            $bid = (int)$row['batch_id'];
            $tid = !empty($row['teacher_id']) ? (int)$row['teacher_id'] : null;

            $chkStmt->bind_param('iis', $sid, $bid, $monthYm);
            $chkStmt->execute();
            if ($chkStmt->get_result()->num_rows > 0) continue;

            $desc = 'Monthly Fee - ' . $row['batch_name'] . ' (' . $monthLabel . ')';
            $insStmt->bind_param('iiidsss', $sid, $tid, $bid, $defaultAmount, $desc, $dueDate, $monthYm);
            if ($insStmt->execute()) {
                $createdIds[] = (int)$conn->insert_id;
                notifyFeeRequestRecipients($conn, $sid, $defaultAmount, $desc, $dueDate);
            }
        }
        $chkStmt->close();
        $insStmt->close();
        $created = count($createdIds);

        if ($created > 0) {
            $campTitle = 'Monthly Auto Collection (' . $monthLabel . ')';
            $cStmt = $conn->prepare("INSERT INTO finance_ledger (entry_type, title_desc, billing_month, amount, due_date, scope, status) VALUES ('fee_campaign', ?, ?, ?, ?, 'by_batch', 'active')");
            if ($cStmt && $cStmt->bind_param('ssds', $campTitle, $monthYm, $defaultAmount, $dueDate) && $cStmt->execute()) {
                $cid = (int)$conn->insert_id;
                $cStmt->close();
                $idCsv = implode(',', array_map('intval', $createdIds));
                $conn->query("UPDATE finance_ledger SET parent_id = $cid WHERE id IN ($idCsv)");
            } elseif ($cStmt) {
                $cStmt->close();
            }
        }

        $upd = $conn->prepare("INSERT INTO app_settings (setting_group, setting_key, setting_value) VALUES ('fee', 'last_generated_month', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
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

function processFeePaymentSplit(mysqli $conn, int $feeId, int $payerUid = 0, string $payMethod = 'Online', ?string $txnId = null): array
{
    $fee = $conn->query("
        SELECT f.*, u.name AS student_name
        FROM finance_ledger f
        JOIN users u ON f.user_id = u.id
        WHERE f.id = $feeId AND f.entry_type = 'fee'
        LIMIT 1
    ")->fetch_assoc();

    if (!$fee) {
        return ['success' => false, 'msg' => 'Fee record not found'];
    }
    if ((int)($fee['split_processed'] ?? 0) === 1 && $fee['status'] === 'paid') {
        return ['success' => true, 'already_processed' => true, 'txn_id' => $fee['transaction_id']];
    }

    $amount     = round((float)$fee['amount'], 2);
    $sid        = (int)$fee['user_id'];
    $bid        = !empty($fee['batch_id']) ? (int)$fee['batch_id'] : null;
    $expTid     = !empty($fee['counterparty_id']) ? (int)$fee['counterparty_id'] : null;
    $teacherIds = resolveFeeTeacherIds($conn, $sid, $bid, $expTid);

    if (!empty($teacherIds)) {
        $teacherShareTotal = round($amount * 0.70, 2);
        $adminShare        = round($amount - $teacherShareTotal, 2);
    } else {
        $teacherShareTotal = 0.00;
        $adminShare        = $amount;
    }

    $finalTxn    = $txnId ?: (!empty($fee['transaction_id']) ? $fee['transaction_id'] : ('TXN' . strtoupper(substr(uniqid('', true), -8))));
    $method      = trim($payMethod) !== '' ? trim($payMethod) : 'Online';
    $paidDateIst = date('Y-m-d');
    $paidAtIst   = date('Y-m-d H:i:s');

    $upd = $conn->prepare("
        UPDATE finance_ledger
        SET status = 'paid',
            paid_date = ?,
            paid_at = ?,
            payment_method = ?,
            transaction_id = ?,
            admin_share = ?,
            teacher_share = ?,
            split_processed = 1
        WHERE id = ? AND entry_type = 'fee' AND split_processed = 0
    ");
    if (!$upd) {
        return ['success' => false, 'msg' => 'Failed to prepare split update'];
    }
    $upd->bind_param('ssssddi', $paidDateIst, $paidAtIst, $method, $finalTxn, $adminShare, $teacherShareTotal, $feeId);
    $upd->execute();
    $affected = $upd->affected_rows;
    $upd->close();

    if ($affected <= 0) {
        return ['success' => true, 'already_processed' => true, 'txn_id' => $finalTxn];
    }

    if (!empty($teacherIds) && $teacherShareTotal > 0) {
        $countT = count($teacherIds);
        $basePerTeacher = round($teacherShareTotal / $countT, 2);
        $remainder = round($teacherShareTotal - ($basePerTeacher * $countT), 2);
        $curMonth = date('F');
        $curYear  = (int)date('Y');
        $feeDesc  = trim((string)($fee['title_desc'] ?? 'Monthly Fee'));
        $stuName  = trim((string)($fee['student_name'] ?? 'Student'));

        $salStmt = $conn->prepare("INSERT INTO finance_ledger (entry_type, parent_id, user_id, amount, period_month, period_year, paid_date, status, details_text) VALUES ('salary', ?, ?, ?, ?, ?, ?, 'paid', ?)");
        $notStmt = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', 'salary', ?, 'Salary Credited', ?)");

        foreach ($teacherIds as $idx => $tid) {
            $creditAmt = $idx === 0 ? round($basePerTeacher + $remainder, 2) : $basePerTeacher;
            $salRemark = 'Salary credited — ' . $stuName . ' (' . $feeDesc . ')';
            if ($salStmt) {
                $salStmt->bind_param('iidsiss', $feeId, $tid, $creditAmt, $curMonth, $curYear, $paidDateIst, $salRemark);
                $salStmt->execute();
            }
            if ($notStmt) {
                $nMsg = '₹' . number_format($creditAmt, 2) . ' salary credited (' . $stuName . ').';
                $notStmt->bind_param('is', $tid, $nMsg);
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

function createBulkFeeCollection(mysqli $conn, string $title, float $amount, ?string $dueDate, string $scope = 'all_students', ?int $batchId = null, int $actorUid = 0): array
{
    $amount = round(max(1.0, $amount), 2);
    $cleanTitle = trim($title) !== '' ? trim($title) : ('Monthly Fee Collection - ' . date('M Y'));
    $validScope = in_array($scope, ['all_students', 'by_batch', 'single_batch'], true) ? $scope : 'all_students';
    $billingMonth = $dueDate ? date('Y-m', strtotime($dueDate)) : date('Y-m');
    $scopeBatchId = ($validScope === 'single_batch' && $batchId && $batchId > 0) ? $batchId : null;

    $collectionId = 0;
    $cStmt = $conn->prepare("INSERT INTO finance_ledger (entry_type, user_id, batch_id, title_desc, billing_month, amount, due_date, scope, status) VALUES ('fee_campaign', ?, ?, ?, ?, ?, ?, ?, 'active')");
    if ($cStmt && $cStmt->bind_param('iisdsss', $actorUid, $scopeBatchId, $cleanTitle, $billingMonth, $amount, $dueDate, $validScope) && $cStmt->execute()) {
        $collectionId = (int)$conn->insert_id;
    }
    if ($cStmt) $cStmt->close();

    $created = 0;
    if ($validScope === 'single_batch' && $scopeBatchId) {
        $bRow = $conn->query("SELECT id, name, teacher_id FROM batches WHERE id = $scopeBatchId LIMIT 1")->fetch_assoc();
        $bName = $bRow['name'] ?? 'Batch';
        $bTid = !empty($bRow['teacher_id']) ? (int)$bRow['teacher_id'] : null;
        $res = $conn->query("SELECT DISTINCT student_id FROM batch_enrollments WHERE batch_id = $scopeBatchId AND status = 'approved' ORDER BY student_id ASC");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $sid = (int)$r['student_id'];
                $desc = $cleanTitle . ' (' . $bName . ')';
                $cr = createFeeRecord($conn, $sid, $scopeBatchId, $bTid, $amount, $desc, $dueDate, 'unpaid', $actorUid, $collectionId ?: null);
                if (!empty($cr['success'])) $created++;
            }
        }
    } elseif ($validScope === 'by_batch') {
        $res = $conn->query("
            SELECT be.student_id, be.batch_id, b.teacher_id, b.name AS batch_name
            FROM batch_enrollments be
            JOIN batches b ON be.batch_id = b.id
            WHERE be.status = 'approved' AND b.batch_type = 'online_batch' AND b.status = 'active'
            ORDER BY be.student_id ASC, be.batch_id ASC
        ");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $sid = (int)$r['student_id'];
                $bid = (int)$r['batch_id'];
                $tid = !empty($r['teacher_id']) ? (int)$r['teacher_id'] : null;
                $desc = $cleanTitle . ' - ' . $r['batch_name'];
                $cr = createFeeRecord($conn, $sid, $bid, $tid, $amount, $desc, $dueDate, 'unpaid', $actorUid, $collectionId ?: null);
                if (!empty($cr['success'])) $created++;
            }
        }
    } else {
        $res = $conn->query("SELECT id AS student_id FROM users WHERE role = 'student' ORDER BY id ASC");
        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $sid = (int)$r['student_id'];
                $pRow = $conn->query("
                    SELECT be.batch_id, b.teacher_id
                    FROM batch_enrollments be
                    JOIN batches b ON be.batch_id = b.id
                    WHERE be.student_id = $sid AND be.status = 'approved' AND b.status = 'active'
                    ORDER BY be.id ASC LIMIT 1
                ")->fetch_assoc();
                $bid = !empty($pRow['batch_id']) ? (int)$pRow['batch_id'] : null;
                $tid = !empty($pRow['teacher_id']) ? (int)$pRow['teacher_id'] : null;
                if (!$tid) {
                    $tIds = resolveFeeTeacherIds($conn, $sid, $bid, null);
                    $tid = !empty($tIds) ? (int)$tIds[0] : null;
                }
                $cr = createFeeRecord($conn, $sid, $bid, $tid, $amount, $cleanTitle, $dueDate, 'unpaid', $actorUid, $collectionId ?: null);
                if (!empty($cr['success'])) $created++;
            }
        }
    }

    return [
        'success'       => $created > 0,
        'collection_id' => $collectionId,
        'created'       => $created,
        'title'         => $cleanTitle,
    ];
}

function remindUnpaidCollectionStudents(mysqli $conn, int $collectionId): int
{
    $reminded = 0;
    $res = $conn->query("SELECT user_id, amount, title_desc, due_date FROM finance_ledger WHERE entry_type = 'fee' AND parent_id = $collectionId AND status IN ('unpaid','overdue','partial')");
    if ($res) {
        while ($f = $res->fetch_assoc()) {
            notifyFeeRequestRecipients($conn, (int)$f['user_id'], (float)$f['amount'], (string)($f['title_desc'] ?? 'Fee Reminder'), $f['due_date'] ?? null);
            $reminded++;
        }
    }
    return $reminded;
}

function toggleFeeCollectionStatus(mysqli $conn, int $collectionId, string $status): bool
{
    $st = $status === 'closed' ? 'closed' : 'active';
    $stmt = $conn->prepare("UPDATE finance_ledger SET status = ? WHERE id = ? AND entry_type = 'fee_campaign'");
    if (!$stmt) return false;
    $stmt->bind_param('si', $st, $collectionId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

function getFeeCollectionsProgress(mysqli $conn): array
{
    $campaigns = [];
    try {
        $res = $conn->query("
            SELECT fc.id, fc.title_desc AS title, fc.billing_month, fc.amount, fc.due_date, fc.scope, fc.batch_id, fc.status, fc.user_id AS created_by, fc.created_at,
                   b.name AS scope_batch_name,
                   COUNT(f.id) AS total_requests,
                   SUM(CASE WHEN f.status = 'paid' THEN 1 ELSE 0 END) AS paid_count,
                   SUM(CASE WHEN f.status IN ('unpaid','overdue','partial') THEN 1 ELSE 0 END) AS pending_count,
                   COALESCE(SUM(f.amount), 0) AS target_amount,
                   COALESCE(SUM(CASE WHEN f.status = 'paid' THEN f.amount ELSE 0 END), 0) AS collected_amount,
                   COALESCE(SUM(CASE WHEN f.status IN ('unpaid','overdue','partial') THEN f.amount ELSE 0 END), 0) AS pending_amount
            FROM finance_ledger fc
            LEFT JOIN batches b ON fc.batch_id = b.id
            LEFT JOIN finance_ledger f ON f.parent_id = fc.id AND f.entry_type = 'fee'
            WHERE fc.entry_type = 'fee_campaign'
            GROUP BY fc.id
            ORDER BY fc.id DESC
            LIMIT 25
        ");
        if ($res) {
            while ($r = $res->fetch_assoc()) $campaigns[] = $r;
        }
    } catch (Throwable $e) {
    }
    return $campaigns;
}

function undoFeePaymentSplit(mysqli $conn, int $feeId): bool
{
    $conn->query("DELETE FROM finance_ledger WHERE entry_type = 'salary' AND parent_id = $feeId");
    $stmt = $conn->prepare("UPDATE finance_ledger SET status = 'unpaid', paid_date = NULL, paid_at = NULL, payment_method = NULL, transaction_id = NULL, admin_share = 0.00, teacher_share = 0.00, split_processed = 0 WHERE id = ? AND entry_type = 'fee'");
    if (!$stmt) return false;
    $stmt->bind_param('i', $feeId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}
