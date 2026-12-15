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

/**
 * Returns the grace period (in days) after fee due date before restricting batch & live class access.
 */
function getFeeGracePeriodDays(): int
{
    return 10;
}

/**
 * Syncs past-due unpaid fees to 'overdue' across all students.
 */
function syncAllOverdueFeeStatuses(mysqli $conn): void
{
    static $syncedAll = false;
    if ($syncedAll) return;
    $syncedAll = true;
    try {
        $conn->query("
            UPDATE finance_ledger
            SET status = 'overdue'
            WHERE entry_type = 'fee'
              AND status IN ('unpaid', 'partial')
              AND DATE(COALESCE(due_date, DATE(created_at))) < CURDATE()
        ");
    } catch (Throwable $e) {
    }
}

/**
 * Resolves user IDs to notify for a student's fee alert (student + linked parents).
 */
function getFeeRecipientUserIds(mysqli $conn, int $studentId, int $knownStudentUid = 0): array
{
    $uid = $knownStudentUid > 0 ? $knownStudentUid : $studentId;
    $uids = $uid > 0 ? [$uid] : [];
    try {
        $pRes = $conn->query("SELECT DISTINCT parent_id FROM parent_students WHERE student_id = $studentId");
        if ($pRes) {
            while ($pr = $pRes->fetch_assoc()) $uids[] = (int)$pr['parent_id'];
        }
    } catch (Throwable $e) {
    }
    return array_values(array_unique(array_filter($uids, fn($id) => $id > 0)));
}

/**
 * Inserts an idempotent fee alert notification once per fee milestone.
 */
function insertFeeMilestoneNotification(mysqli $conn, array $uids, string $title, string $message, string $dedupLikePattern): void
{
    if (empty($uids)) return;
    $chkStmt = $conn->prepare("SELECT id FROM communications WHERE channel_type = 'notification' AND target_id = ? AND sub_type = 'fee' AND body LIKE ? LIMIT 1");
    $insStmt = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', 'fee', ?, ?, ?)");
    if (!$chkStmt || !$insStmt) {
        if ($chkStmt) $chkStmt->close();
        if ($insStmt) $insStmt->close();
        return;
    }
    foreach ($uids as $uid) {
        $chkStmt->bind_param('is', $uid, $dedupLikePattern);
        $chkStmt->execute();
        $exists = $chkStmt->get_result()->num_rows > 0;
        if (!$exists) {
            $insStmt->bind_param('iss', $uid, $title, $message);
            $insStmt->execute();
        }
    }
    $chkStmt->close();
    $insStmt->close();
}

/**
 * Promotes overdue fees for a student and issues 10-day warning & >10-day access-restriction alerts.
 */
function syncStudentOverdueFeesAndAlerts(mysqli $conn, int $studentId, int $studentUid = 0): void
{
    static $syncedStudents = [];
    if ($studentId <= 0 || isset($syncedStudents[$studentId])) return;
    $syncedStudents[$studentId] = true;

    try {
        $conn->query("
            UPDATE finance_ledger
            SET status = 'overdue'
            WHERE entry_type = 'fee'
              AND user_id = $studentId
              AND status IN ('unpaid', 'partial')
              AND DATE(COALESCE(due_date, DATE(created_at))) < CURDATE()
        ");

        $graceDays = getFeeGracePeriodDays();
        $res = $conn->query("
            SELECT id, amount, title_desc AS description, due_date, created_at,
                   DATEDIFF(CURDATE(), DATE(COALESCE(due_date, DATE(created_at)))) AS days_past_due
            FROM finance_ledger
            WHERE entry_type = 'fee'
              AND user_id = $studentId
              AND status IN ('unpaid', 'overdue', 'partial')
              AND DATEDIFF(CURDATE(), DATE(COALESCE(due_date, DATE(created_at)))) >= 0
            ORDER BY id ASC
        ");
        if (!$res || $res->num_rows === 0) return;

        $uids = getFeeRecipientUserIds($conn, $studentId, $studentUid);
        if (empty($uids)) return;

        while ($f = $res->fetch_assoc()) {
            $fid         = (int)$f['id'];
            $daysPastDue = (int)$f['days_past_due'];
            $desc        = trim((string)($f['description'] ?? 'Monthly Tuition Fee'));
            $amtFmt      = '₹' . number_format((float)$f['amount'], 2);

            if ($daysPastDue > $graceDays) {
                $title = 'Fee Overdue: Access Restricted';
                $msg   = "Fee #{$fid} ({$desc}) - {$amtFmt} is {$daysPastDue} days overdue (>{$graceDays} days). Batch & live class access is restricted until paid.";
                insertFeeMilestoneNotification($conn, $uids, $title, $msg, "Fee #{$fid} (%restricted until paid%");
            } else {
                $daysLeft = max(0, $graceDays - $daysPastDue);
                $title = $daysLeft === 0
                    ? 'Urgent Fee Alert: Last Day Before Restriction'
                    : "Fee Due Alert: {$daysLeft} Day(s) Left";
                $msg   = "Fee #{$fid} ({$desc}) - {$amtFmt} is overdue by {$daysPastDue} day(s). Pay within {$daysLeft} day(s) (10-day limit) to keep batch & live class access.";
                insertFeeMilestoneNotification($conn, $uids, $title, $msg, "Fee #{$fid} (%10-day limit%");
            }
        }
    } catch (Throwable $e) {
    }
}

/**
 * Computes full pending/overdue/restriction status for a student.
 * Restricts batch & live class access once any unpaid fee exceeds 10 days past due.
 */
function getStudentFeeRestrictionStatus(mysqli $conn, int $studentUserId, ?int $batchId = null): array
{
    static $cache = [];
    $cacheKey = $studentUserId . ':' . ($batchId === null ? 'all' : (string)$batchId);
    if (isset($cache[$cacheKey])) return $cache[$cacheKey];

    $graceDays = getFeeGracePeriodDays();
    $status = [
        'student_id'           => 0,
        'grace_days'           => $graceDays,
        'has_pending'          => false,
        'in_alert_window'      => false,
        'is_restricted'        => false,
        'max_days_overdue'     => 0,
        'days_remaining'       => $graceDays,
        'pending_count'        => 0,
        'pending_total'        => 0.0,
        'overdue_count'        => 0,
        'overdue_total'        => 0.0,
        'blocking_count'       => 0,
        'blocking_total'       => 0.0,
        'blocking_fee'         => null,
        'alert_fee'            => null,
        'all_batches_blocked'  => false,
        'restricted_batch_ids' => [],
    ];
    if ($studentUserId <= 0) {
        $cache[$cacheKey] = $status;
        return $status;
    }

    try {
        $sRow = $conn->query("SELECT id FROM users WHERE id = $studentUserId AND role = 'student' LIMIT 1")->fetch_assoc();
        if (!$sRow) {
            $cache[$cacheKey] = $status;
            return $status;
        }
        $sid = (int)$sRow['id'];
        $status['student_id'] = $sid;

        syncStudentOverdueFeesAndAlerts($conn, $sid, $studentUserId);

        $res = $conn->query("
            SELECT id, batch_id, amount, title_desc AS description, due_date, created_at, status,
                   DATEDIFF(CURDATE(), DATE(COALESCE(due_date, DATE(created_at)))) AS days_past_due
            FROM finance_ledger
            WHERE entry_type = 'fee'
              AND user_id = $sid
              AND status IN ('unpaid', 'overdue', 'partial')
            ORDER BY DATEDIFF(CURDATE(), DATE(COALESCE(due_date, DATE(created_at)))) DESC, id ASC
        ");
        if (!$res) {
            $cache[$cacheKey] = $status;
            return $status;
        }

        while ($row = $res->fetch_assoc()) {
            $amt         = (float)$row['amount'];
            $daysPastDue = (int)$row['days_past_due'];
            $feeBid      = !empty($row['batch_id']) ? (int)$row['batch_id'] : 0;

            $status['pending_count']++;
            $status['pending_total'] += $amt;
            $status['has_pending'] = true;

            if ($daysPastDue >= 0) {
                $status['overdue_count']++;
                $status['overdue_total'] += $amt;
                if ($daysPastDue > $status['max_days_overdue']) {
                    $status['max_days_overdue'] = $daysPastDue;
                }
            }

            if ($daysPastDue > $graceDays) {
                $status['is_restricted'] = true;
                $status['blocking_count']++;
                $status['blocking_total'] += $amt;
                if ($feeBid > 0) {
                    $status['restricted_batch_ids'][] = $feeBid;
                } else {
                    $status['all_batches_blocked'] = true;
                }
                if ($status['blocking_fee'] === null) {
                    $status['blocking_fee'] = $row;
                }
            } elseif ($daysPastDue >= 0) {
                $status['in_alert_window'] = true;
                if ($status['alert_fee'] === null) {
                    $status['alert_fee'] = $row;
                }
            }
        }

        $status['restricted_batch_ids'] = array_values(array_unique($status['restricted_batch_ids']));
        $status['days_remaining'] = $status['in_alert_window']
            ? max(0, $graceDays - $status['max_days_overdue'])
            : ($status['is_restricted'] ? 0 : $graceDays);
    } catch (Throwable $e) {
    }

    $cache[$cacheKey] = $status;
    return $status;
}

/**
 * Renders the alert or full lock panel for a student based on their 10-day fee overdue status.
 */
function renderStudentFeeAccessBanner(array $feeStatus, bool $blockedMode = false): string
{
    if (empty($feeStatus['is_restricted']) && empty($feeStatus['in_alert_window'])) {
        return '';
    }

    $isRestricted = !empty($feeStatus['is_restricted']);
    $focusFee     = $isRestricted ? ($feeStatus['blocking_fee'] ?? null) : ($feeStatus['alert_fee'] ?? null);
    $feeId        = (int)($focusFee['id'] ?? 0);
    $desc         = htmlspecialchars((string)($focusFee['description'] ?? 'Monthly Tuition Fee'));
    $dueRaw       = $focusFee['due_date'] ?? ($focusFee['created_at'] ?? null);
    $dueLabel     = $dueRaw ? date('M d, Y', strtotime($dueRaw)) : 'Overdue';
    $daysOverdue  = (int)($focusFee['days_past_due'] ?? $feeStatus['max_days_overdue'] ?? 0);
    $daysLeft     = (int)($feeStatus['days_remaining'] ?? 0);
    $payAmt       = (float)($isRestricted ? ($feeStatus['blocking_total'] ?? 0) : ($focusFee['amount'] ?? $feeStatus['overdue_total'] ?? 0));
    $payHref      = BASE_URL . 'student/fees.php' . ($feeId > 0 ? ('?pay_fee_id=' . $feeId) : '');
    $allFeesHref  = BASE_URL . 'student/fees.php';

    if ($blockedMode && $isRestricted) {
        return '
        <div class="card" style="max-width:680px;margin:28px auto;padding:30px;text-align:center;border:1px solid rgba(239,68,68,0.45);border-top:5px solid #ef4444;background:var(--surface,#fff);box-shadow:var(--neu-md);">
            <div style="width:68px;height:68px;margin:0 auto 16px;border-radius:50%;background:rgba(239,68,68,0.12);color:#ef4444;display:flex;align-items:center;justify-content:center;font-size:1.9rem;">
                <i class="fa-solid fa-lock"></i>
            </div>
            <h2 style="margin:0 0 8px;color:#dc2626;font-size:1.35rem;">Batch &amp; Live Class Access Restricted</h2>
            <p style="margin:0 0 14px;color:var(--text-secondary);font-size:0.95rem;line-height:1.6;">
                Your pending fee <strong>' . $desc . '</strong> (due <strong>' . htmlspecialchars($dueLabel) . '</strong>) is <strong>' . $daysOverdue . ' days overdue</strong>, exceeding the 10-day grace period.
            </p>
            <div style="display:inline-flex;gap:18px;flex-wrap:wrap;justify-content:center;padding:12px 20px;border-radius:12px;background:rgba(239,68,68,0.06);border:1px dashed rgba(239,68,68,0.35);margin-bottom:20px;">
                <div><small style="display:block;color:var(--text-secondary);font-size:0.75rem;">Overdue Amount</small><strong style="font-size:1.15rem;color:#dc2626;">₹' . number_format($payAmt, 2) . '</strong></div>
                <div><small style="display:block;color:var(--text-secondary);font-size:0.75rem;">Grace Limit</small><strong style="font-size:1.15rem;">10 Days (Exceeded)</strong></div>
            </div>
            <p style="margin:0 0 20px;color:var(--text-secondary);font-size:0.86rem;">
                Access to enrolled batches, live classes, recordings, study materials, assignments, and exams will be restored immediately after payment.
            </p>
            <div style="display:flex;gap:12px;justify-content:center;flex-wrap:wrap;">
                <a href="' . htmlspecialchars($payHref, ENT_QUOTES, 'UTF-8') . '" class="btn btn-primary" style="padding:11px 22px;font-weight:700;">
                    <i class="fa-solid fa-credit-card"></i> Pay ₹' . number_format((float)($focusFee['amount'] ?? $payAmt), 2) . ' Now
                </a>
                <a href="' . htmlspecialchars($allFeesHref, ENT_QUOTES, 'UTF-8') . '" class="btn btn-outline">
                    <i class="fa-solid fa-file-invoice-dollar"></i> View All Fees
                </a>
            </div>
        </div>';
    }

    $accent  = $isRestricted ? '#ef4444' : '#f59e0b';
    $bg      = $isRestricted ? 'rgba(239,68,68,0.08)' : 'rgba(245,158,11,0.10)';
    $title   = $isRestricted
        ? 'Access Restricted: Fee Overdue (' . $daysOverdue . ' Days Past Due)'
        : ($daysLeft === 0 ? 'Final Day Fee Alert: Pay Today to Keep Class Access' : 'Fee Due Alert: ' . $daysLeft . ' Day(s) Left Before Access Restriction');
    $msgBody = $isRestricted
        ? 'Your fee <strong>' . $desc . '</strong> (₹' . number_format($payAmt, 2) . ', due ' . htmlspecialchars($dueLabel) . ') is unpaid for over 10 days. Batch &amp; live class access is cut off until paid.'
        : 'Your fee <strong>' . $desc . '</strong> (₹' . number_format($payAmt, 2) . ', due ' . htmlspecialchars($dueLabel) . ') is overdue by <strong>' . $daysOverdue . ' day(s)</strong>. Please pay within 10 days (' . $daysLeft . ' day(s) remaining) or batch &amp; live class access will be restricted.';

    return '
    <div style="display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;padding:14px 18px;margin-bottom:20px;border-radius:14px;background:' . $bg . ';border:1px solid ' . $accent . ';border-left:5px solid ' . $accent . ';">
        <div style="display:flex;align-items:flex-start;gap:12px;flex:1;min-width:240px;">
            <div style="width:38px;height:38px;border-radius:10px;background:' . ($isRestricted ? 'rgba(239,68,68,0.16)' : 'rgba(245,158,11,0.2)') . ';color:' . ($isRestricted ? '#dc2626' : '#b45309') . ';display:flex;align-items:center;justify-content:center;font-size:1.1rem;flex-shrink:0;">
                <i class="fa-solid ' . ($isRestricted ? 'fa-ban' : 'fa-triangle-exclamation') . '"></i>
            </div>
            <div>
                <div style="font-weight:800;font-size:0.95rem;color:' . ($isRestricted ? '#dc2626' : '#b45309') . ';margin-bottom:3px;">' . $title . '</div>
                <div style="font-size:0.84rem;color:var(--text-primary);line-height:1.45;">' . $msgBody . '</div>
            </div>
        </div>
        <a href="' . htmlspecialchars($payHref, ENT_QUOTES, 'UTF-8') . '" class="btn btn-primary btn-sm" style="font-weight:700;white-space:nowrap;">
            <i class="fa-solid fa-credit-card"></i> Pay Now
        </a>
    </div>';
}

/**
 * Guards a full student page when batch & live class access is restricted (>10 days overdue).
 */
function renderStudentFeeLockedPageAndExit(array $feeStatus, string $pageHeading = 'Access Restricted'): void
{
    echo '<div class="page-header"><div><h1>' . htmlspecialchars($pageHeading) . '</h1><p>Pending fee clearance required</p></div></div>';
    echo renderStudentFeeAccessBanner($feeStatus, true);
    require_once __DIR__ . '/footer.php';
    exit;
}

/**
 * Renders a self-contained HTML lock screen for standalone classroom/session entry points.
 */
function renderStandaloneFeeLockPageAndExit(array $feeStatus, string $title = 'Class Access Restricted', ?string $backHref = null): void
{
    $focusFee    = $feeStatus['blocking_fee'] ?? null;
    $feeId       = (int)($focusFee['id'] ?? 0);
    $desc        = htmlspecialchars((string)($focusFee['description'] ?? 'Monthly Tuition Fee'));
    $daysOverdue = (int)($focusFee['days_past_due'] ?? $feeStatus['max_days_overdue'] ?? 0);
    $payAmt      = (float)($feeStatus['blocking_total'] ?? 0);
    $payHref     = BASE_URL . 'student/fees.php' . ($feeId > 0 ? ('?pay_fee_id=' . $feeId) : '');
    $backUrl     = $backHref ?: (BASE_URL . 'student/live-class.php');
    $theme       = htmlspecialchars($_COOKIE['edusys-theme'] ?? 'light');

    echo '<!DOCTYPE html><html lang="en" data-theme="' . $theme . '"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1.0">';
    echo '<title>' . htmlspecialchars($title) . ' — EduSys</title>';
    echo '<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">';
    echo '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">';
    echo '<style>body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:24px;font-family:Inter,sans-serif;background:#eef0f5;color:#1e293b;}[data-theme="dark"] body{background:#111111;color:#f8fafc;}.lock-card{max-width:540px;width:100%;background:#ffffff;border-radius:18px;padding:34px 28px;text-align:center;box-shadow:0 20px 45px rgba(15,23,42,0.14);border-top:5px solid #ef4444;}[data-theme="dark"] .lock-card{background:#18181b;border:1px solid #2a2a30;border-top:5px solid #ef4444;}.lock-icon{width:68px;height:68px;margin:0 auto 16px;border-radius:50%;background:rgba(239,68,68,0.12);color:#ef4444;display:flex;align-items:center;justify-content:center;font-size:1.85rem;}.lock-amt{display:inline-block;padding:10px 18px;border-radius:12px;background:rgba(239,68,68,0.08);color:#dc2626;font-weight:800;font-size:1.15rem;margin:14px 0 18px;}.lock-actions{display:flex;gap:12px;justify-content:center;flex-wrap:wrap;}.btn{display:inline-flex;align-items:center;gap:8px;padding:11px 20px;border-radius:10px;font-weight:700;font-size:0.92rem;text-decoration:none;}.btn-pay{background:#6c63ff;color:#fff;}.btn-back{background:transparent;color:inherit;border:1px solid #cbd5e1;}</style></head><body>';
    echo '<div class="lock-card"><div class="lock-icon"><i class="fa-solid fa-lock"></i></div>';
    echo '<h2 style="margin:0 0 10px;color:#dc2626;">' . htmlspecialchars($title) . '</h2>';
    echo '<p style="margin:0;line-height:1.6;opacity:0.85;">Your fee <strong>' . $desc . '</strong> is <strong>' . $daysOverdue . ' days overdue</strong> (exceeds the 10-day grace limit).</p>';
    echo '<div class="lock-amt">Overdue Due: ₹' . number_format($payAmt, 2) . '</div>';
    echo '<p style="margin:0 0 22px;font-size:0.9rem;opacity:0.78;">Live class &amp; batch access will unlock automatically right after you clear the pending fee.</p>';
    echo '<div class="lock-actions"><a href="' . htmlspecialchars($payHref, ENT_QUOTES, 'UTF-8') . '" class="btn btn-pay"><i class="fa-solid fa-credit-card"></i> Pay Now</a>';
    echo '<a href="' . htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') . '" class="btn btn-back"><i class="fa-solid fa-arrow-left"></i> Go Back</a></div></div></body></html>';
    exit;
}

/**
 * Returns pending/due fee summary for the logged-in student (used for popup reminders).
 */
function getStudentPendingFeeSummary(mysqli $conn, int $studentUserId): array
{
    $status = getStudentFeeRestrictionStatus($conn, $studentUserId);
    $sid = (int)($status['student_id'] ?? 0);
    if ($sid <= 0 || empty($status['has_pending'])) {
        return ['student_id' => $sid, 'pending_count' => 0, 'pending_total' => 0.0, 'max_id' => 0, 'latest' => null];
    }

    try {
        $agg = $conn->query("
            SELECT COUNT(*) AS cnt, COALESCE(SUM(amount), 0) AS total, COALESCE(MAX(id), 0) AS max_id
            FROM finance_ledger
            WHERE entry_type = 'fee' AND user_id = $studentUserId AND status IN ('unpaid', 'overdue', 'partial')
        ")->fetch_assoc();

        $cnt = (int)($agg['cnt'] ?? 0);
        if ($cnt <= 0) {
            return ['student_id' => $sid, 'pending_count' => 0, 'pending_total' => 0.0, 'max_id' => 0, 'latest' => null];
        }

        $latest = $conn->query("
            SELECT id, amount, title_desc AS description, due_date, status,
                   DATEDIFF(CURDATE(), DATE(COALESCE(due_date, DATE(created_at)))) AS days_past_due
            FROM finance_ledger
            WHERE entry_type = 'fee' AND user_id = $studentUserId AND status IN ('unpaid', 'overdue', 'partial')
            ORDER BY DATEDIFF(CURDATE(), DATE(COALESCE(due_date, DATE(created_at)))) DESC, id DESC
            LIMIT 1
        ")->fetch_assoc();

        return [
            'student_id'      => $sid,
            'pending_count'   => $cnt,
            'pending_total'   => (float)($agg['total'] ?? 0),
            'max_id'          => (int)($agg['max_id'] ?? 0),
            'latest'          => $latest,
            'is_restricted'   => !empty($status['is_restricted']),
            'in_alert_window' => !empty($status['in_alert_window']),
            'days_remaining'  => (int)($status['days_remaining'] ?? 10),
        ];
    } catch (Throwable $e) {
        return ['student_id' => 0, 'pending_count' => 0, 'pending_total' => 0.0, 'max_id' => 0, 'latest' => null];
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

    // Clear unread fee alert notifications for this fee once paid
    try {
        $stUid = (int)($fee['user_id'] ?? $fee['student_uid'] ?? 0);
        if ($stUid > 0) {
            $likePat = 'Fee #' . $feeId . ' %';
            $clr = $conn->prepare("UPDATE communications SET is_read = 1 WHERE channel_type = 'notification' AND target_id = ? AND sub_type = 'fee' AND is_read = 0 AND body LIKE ?");
            if ($clr) {
                $clr->bind_param('is', $stUid, $likePat);
                $clr->execute();
                $clr->close();
            }
        }
    } catch (Throwable $e) {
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
