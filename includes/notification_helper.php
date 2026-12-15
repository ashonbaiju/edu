<?php
/**
 * Notification Helper - EduSys (Consolidated 15-Table Edition)
 */

function ensureNotificationsTable(mysqli $conn): void {
    // Table `communications` is created by schema/01_edusys_15_tables.sql
}

/**
 * Notify recipient(s) of a newly sent direct or batch group message.
 */
function notifyNewMessage(mysqli $conn, int $senderId, string $senderName, int $receiverId, int $batchId, string $text): void {
    $cleanText = trim($text);
    $preview = mb_strlen($cleanText) > 50 ? mb_substr($cleanText, 0, 50) . '...' : $cleanText;
    $notifMessage = $senderName . ': ' . $preview;

    $recipientUserIds = [];
    $title = 'New Message';

    if ($batchId > 0) {
        $bRow = $conn->query("SELECT name, teacher_id FROM batches WHERE id = $batchId")->fetch_assoc();
        if ($bRow) {
            $title = 'New Message (' . $bRow['name'] . ')';
            if (!empty($bRow['teacher_id'])) {
                $recipientUserIds[] = (int)$bRow['teacher_id'];
            }
        }
        $sRes = $conn->query("SELECT student_id FROM batch_enrollments WHERE batch_id = $batchId AND status = 'approved'");
        if ($sRes) {
            while ($r = $sRes->fetch_assoc()) {
                $recipientUserIds[] = (int)$r['student_id'];
            }
        }
    } elseif ($receiverId > 0) {
        $recipientUserIds[] = $receiverId;
    }

    $recipientUserIds = array_values(array_unique(array_filter($recipientUserIds, fn($id) => $id > 0 && $id !== $senderId)));
    if (empty($recipientUserIds)) return;

    $stmt = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', 'message', ?, ?, ?)");
    if (!$stmt) return;
    foreach ($recipientUserIds as $uid) {
        $stmt->bind_param('iss', $uid, $title, $notifMessage);
        $stmt->execute();
    }
    $stmt->close();
}

/**
 * Mark unread message notifications as read when viewing a DM or batch chat.
 */
function markMessageNotificationsRead(mysqli $conn, int $viewerUid, int $withUid = 0, int $batchId = 0): void {
    if ($withUid > 0) {
        $uRow = $conn->query("SELECT name FROM users WHERE id = $withUid")->fetch_assoc();
        if ($uRow && !empty($uRow['name'])) {
            $prefix = $uRow['name'] . ':%';
            $stmt = $conn->prepare("UPDATE communications SET is_read = 1 WHERE channel_type = 'notification' AND target_id = ? AND is_read = 0 AND title = 'New Message' AND body LIKE ?");
            if ($stmt) {
                $stmt->bind_param('is', $viewerUid, $prefix);
                $stmt->execute();
                $stmt->close();
            }
        }
    } elseif ($batchId > 0) {
        $bRow = $conn->query("SELECT name FROM batches WHERE id = $batchId")->fetch_assoc();
        if ($bRow && !empty($bRow['name'])) {
            $title = 'New Message (' . $bRow['name'] . ')';
            $stmt = $conn->prepare("UPDATE communications SET is_read = 1 WHERE channel_type = 'notification' AND target_id = ? AND is_read = 0 AND title = ?");
            if ($stmt) {
                $stmt->bind_param('is', $viewerUid, $title);
                $stmt->execute();
                $stmt->close();
            }
        }
    }
}

/**
 * Notify all enrolled students in a batch when a teacher creates a new assignment.
 */
function notifyAssignmentCreated(mysqli $conn, int $batchId, string $title, ?string $dueDate = null): void {
    if ($batchId <= 0) return;

    $bStudents = $conn->query("SELECT student_id FROM batch_enrollments WHERE batch_id = $batchId AND status = 'approved'");
    if (!$bStudents) return;

    $nTitle = 'New Assignment: ' . $title;
    $nMsg   = 'Due date: ' . (!empty($dueDate) && $dueDate !== '0000-00-00 00:00:00' ? date('M d, Y', strtotime($dueDate)) : 'N/A');
    $nStmt  = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', 'assignment', ?, ?, ?)");
    if (!$nStmt) return;

    while ($st = $bStudents->fetch_assoc()) {
        $stUid = (int)$st['student_id'];
        if ($stUid > 0) {
            $nStmt->bind_param('iss', $stUid, $nTitle, $nMsg);
            $nStmt->execute();
        }
    }
    $nStmt->close();
}

function ensureExamSchema(mysqli $conn): void {
    // Consolidated schema already includes is_published, is_evaluated, questions_json, etc.
}

/**
 * Shared grade letter calculation from percentage (0-100).
 */
function calculateExamGrade(float $pct): string {
    if ($pct >= 90) return 'A+';
    if ($pct >= 80) return 'A';
    if ($pct >= 70) return 'B+';
    if ($pct >= 60) return 'B';
    if ($pct >= 50) return 'C';
    if ($pct >= 40) return 'D';
    return 'F';
}

/**
 * Resolve exam metadata and all target student user IDs enrolled in the exam's subject/batch.
 */
function getExamNotificationContext(mysqli $conn, int $examId): ?array {
    if ($examId <= 0) return null;

    $examRes = $conn->query("
        SELECT e.id, e.title, e.subject_id, e.batch_id, e.exam_date, e.assessment_type AS exam_type, e.created_by,
               sub.setting_value AS subject_name,
               b.name AS batch_name, b.subject_id AS batch_subject_id,
               bsub.setting_value AS batch_subject_name
        FROM assessments e
        LEFT JOIN app_settings sub ON e.subject_id = sub.id AND sub.setting_group = 'subject'
        LEFT JOIN batches b ON e.batch_id = b.id
        LEFT JOIN app_settings bsub ON b.subject_id = bsub.id AND bsub.setting_group = 'subject'
        WHERE e.id = $examId
        LIMIT 1
    ");
    $exam = $examRes ? $examRes->fetch_assoc() : null;
    if (!$exam) return null;

    $subId     = (int)($exam['subject_id'] ?? 0);
    $batchId   = (int)($exam['batch_id'] ?? 0);
    $createdBy = (int)($exam['created_by'] ?? 0);
    $uids      = [];

    if ($subId > 0) {
        $sRes = $conn->query("
            SELECT DISTINCT be.student_id
            FROM batch_enrollments be
            JOIN batches b ON be.batch_id = b.id
            WHERE b.subject_id = $subId AND be.status = 'approved' AND (b.status IS NULL OR b.status = 'active')
        ");
        if ($sRes) {
            while ($r = $sRes->fetch_assoc()) {
                $uids[] = (int)$r['student_id'];
            }
        }
    }

    if ($batchId > 0) {
        $bRes = $conn->query("SELECT DISTINCT student_id FROM batch_enrollments WHERE batch_id = $batchId AND status = 'approved'");
        if ($bRes) {
            while ($r = $bRes->fetch_assoc()) {
                $uids[] = (int)$r['student_id'];
            }
        }
    }

    if ($subId <= 0 && $batchId <= 0 && $createdBy > 0) {
        $tRes = $conn->query("
            SELECT DISTINCT be.student_id
            FROM batch_enrollments be
            JOIN batches b ON be.batch_id = b.id
            WHERE b.teacher_id = $createdBy AND be.status = 'approved' AND (b.status IS NULL OR b.status = 'active')
        ");
        if ($tRes) {
            while ($r = $tRes->fetch_assoc()) {
                $uids[] = (int)$r['student_id'];
            }
        }
    }

    $uids = array_values(array_unique(array_filter($uids, fn($id) => $id > 0 && $id !== $createdBy)));

    $subjectLabel = $exam['subject_name'] ?: ($exam['batch_subject_name'] ?: '');
    $typeLabel    = ucwords(str_replace('_', ' ', (string)($exam['exam_type'] ?? 'unit_test')));
    $dateLabel    = !empty($exam['exam_date']) && $exam['exam_date'] !== '0000-00-00'
        ? date('M d, Y', strtotime($exam['exam_date']))
        : 'TBD';

    return [
        'exam'          => $exam,
        'uids'          => $uids,
        'subject_label' => $subjectLabel,
        'type_label'    => $typeLabel,
        'date_label'    => $dateLabel,
    ];
}

function dispatchNotificationToUsers(mysqli $conn, array $userIds, string $title, string $message, string $type): int {
    if (empty($userIds)) return 0;

    $stmt = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', ?, ?, ?, ?)");
    if (!$stmt) return 0;

    $sent = 0;
    foreach ($userIds as $uid) {
        $uid = (int)$uid;
        if ($uid <= 0) continue;
        $stmt->bind_param('siss', $type, $uid, $title, $message);
        if ($stmt->execute()) $sent++;
    }
    $stmt->close();
    return $sent;
}

function notifyExamCreated(mysqli $conn, int $examId): int {
    $ctx = getExamNotificationContext($conn, $examId);
    if (!$ctx || empty($ctx['uids'])) return 0;

    $parts = [];
    if ($ctx['subject_label'] !== '') $parts[] = 'Subject: ' . $ctx['subject_label'];
    $parts[] = $ctx['type_label'];
    $parts[] = 'Date: ' . $ctx['date_label'];

    return dispatchNotificationToUsers($conn, $ctx['uids'], 'New Exam: ' . $ctx['exam']['title'], implode(' · ', $parts), 'exam');
}

function notifyExamReady(mysqli $conn, int $examId): int {
    $ctx = getExamNotificationContext($conn, $examId);
    if (!$ctx || empty($ctx['uids'])) return 0;

    $msg = 'All questions have been uploaded'
        . ($ctx['subject_label'] !== '' ? ' for ' . $ctx['subject_label'] : '')
        . ' (' . $ctx['type_label'] . '). Ready to attempt now!';
    if ($ctx['date_label'] !== 'TBD') $msg .= ' · Date: ' . $ctx['date_label'];

    return dispatchNotificationToUsers($conn, $ctx['uids'], 'Exam Ready: ' . $ctx['exam']['title'], $msg, 'exam');
}

function notifyExamResultPublished(mysqli $conn, int $examId, int $studentUid, float $marksObtained, float $totalMarks, string $gradeLetter): bool {
    if ($examId <= 0 || $studentUid <= 0) return false;

    $rowRes = $conn->query("
        SELECT e.title AS exam_title, sub.setting_value AS subject_name
        FROM assessments e
        LEFT JOIN app_settings sub ON e.subject_id = sub.id AND sub.setting_group = 'subject'
        WHERE e.id = $examId
        LIMIT 1
    ");
    $row = $rowRes ? $rowRes->fetch_assoc() : null;
    if (!$row) return false;

    $marksFmt = rtrim(rtrim(number_format($marksObtained, 2, '.', ''), '0'), '.');
    $totalFmt = rtrim(rtrim(number_format($totalMarks, 2, '.', ''), '0'), '.');
    $subPart  = !empty($row['subject_name']) ? ' (' . $row['subject_name'] . ')' : '';

    $title = 'Result Published: ' . $row['exam_title'];
    $msg   = 'Your answers for ' . $row['exam_title'] . $subPart . ' have been evaluated. Score: ' . $marksFmt . '/' . $totalFmt . ' · Grade: ' . $gradeLetter;

    return dispatchNotificationToUsers($conn, [$studentUid], $title, $msg, 'result') > 0;
}

function notifyAssignmentSubmitted(mysqli $conn, int $assignmentId, string $studentName): void {
    $row = $conn->query("
        SELECT lr.title, lr.uploaded_by, b.teacher_id
        FROM learning_resources lr
        LEFT JOIN batches b ON lr.batch_id = b.id
        WHERE lr.id = $assignmentId
    ")->fetch_assoc();
    if (!$row) return;

    $targetUid = (int)($row['teacher_id'] ?: $row['uploaded_by'] ?: 0);
    if ($targetUid <= 0) return;

    $nTitle = 'Assignment Submitted: ' . $row['title'];
    $nMsg   = $studentName . ' submitted this assignment.';
    dispatchNotificationToUsers($conn, [$targetUid], $nTitle, $nMsg, 'assignment');
}

function notifyAssignmentGraded(mysqli $conn, int $submissionId, string $marks, string $feedback = ''): void {
    $row = $conn->query("
        SELECT sub.student_id AS student_uid, lr.title
        FROM submissions sub
        JOIN learning_resources lr ON sub.assignment_id = lr.id
        WHERE sub.id = $submissionId
    ")->fetch_assoc();
    if (!$row || empty($row['student_uid'])) return;

    $nTitle = 'Assignment Graded: ' . $row['title'];
    $nMsg   = 'Marks: ' . $marks . (trim($feedback) !== '' ? ' — ' . mb_substr(trim($feedback), 0, 60) : '');
    dispatchNotificationToUsers($conn, [(int)$row['student_uid']], $nTitle, $nMsg, 'assignment');
}

function notifyBatchRequestCreated(mysqli $conn, int $batchId, string $studentName): void {
    if ($batchId <= 0) return;
    $row = $conn->query("SELECT name AS batch_name, teacher_id FROM batches WHERE id = $batchId LIMIT 1")->fetch_assoc();
    if (!$row || empty($row['teacher_id'])) return;

    $msg = trim($studentName) . ' requested to join ' . $row['batch_name'] . '.';
    dispatchNotificationToUsers($conn, [(int)$row['teacher_id']], 'New Batch Join Request', $msg, 'request');
}

function syncPendingBatchRequestNotificationsForTeacher(mysqli $conn, int $teacherUid): void {
    if ($teacherUid <= 0) return;

    $res = $conn->query("
        SELECT be.id, b.name AS batch_name, u.name AS student_name
        FROM batch_enrollments be
        JOIN batches b ON be.batch_id = b.id
        JOIN users u ON be.student_id = u.id
        WHERE b.teacher_id = $teacherUid AND be.status = 'pending'
    ");
    if (!$res || $res->num_rows === 0) return;

    $chkStmt = $conn->prepare("SELECT id FROM communications WHERE channel_type = 'notification' AND target_id = ? AND sub_type = 'request' AND body = ? LIMIT 1");
    $insStmt = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', 'request', ?, 'New Batch Join Request', ?)");
    if (!$chkStmt || !$insStmt) return;

    while ($row = $res->fetch_assoc()) {
        $msg = trim($row['student_name']) . ' requested to join ' . $row['batch_name'] . '.';
        $chkStmt->bind_param('is', $teacherUid, $msg);
        $chkStmt->execute();
        if ($chkStmt->get_result()->num_rows === 0) {
            $insStmt->bind_param('is', $teacherUid, $msg);
            $insStmt->execute();
        }
    }
    $chkStmt->close();
    $insStmt->close();
}

function markBatchRequestNotificationsRead(mysqli $conn, int $teacherUid): void {
    if ($teacherUid <= 0) return;
    $pending = $conn->query("
        SELECT COUNT(*) AS c
        FROM batch_enrollments be
        JOIN batches b ON be.batch_id = b.id
        WHERE b.teacher_id = $teacherUid AND be.status = 'pending'
    ")->fetch_assoc()['c'] ?? 0;

    if ((int)$pending === 0) {
        $stmt = $conn->prepare("UPDATE communications SET is_read = 1 WHERE channel_type = 'notification' AND target_id = ? AND sub_type = 'request' AND is_read = 0");
        if ($stmt) {
            $stmt->bind_param('i', $teacherUid);
            $stmt->execute();
            $stmt->close();
        }
    }
}

function notifyPtmRequestCreated(mysqli $conn, int $teacherUid, string $parentName, int $studentUid, string $date): void {
    if ($teacherUid <= 0) return;

    $sRow = $conn->query("SELECT name FROM users WHERE id = $studentUid LIMIT 1")->fetch_assoc();
    $childName = $sRow['name'] ?? 'Student';

    $title = 'New PTM Request';
    $msg   = trim($parentName) . ' requested a PTM for ' . $childName . ' on ' . date('M d, Y', strtotime($date)) . '.';
    dispatchNotificationToUsers($conn, [$teacherUid], $title, $msg, 'ptm');
}

function syncPendingPtmNotificationsForTeacher(mysqli $conn, int $teacherUid): void {
    if ($teacherUid <= 0) return;

    $res = $conn->query("
        SELECT s.scheduled_at, pu.name AS parent_name, su.name AS student_name
        FROM sessions s
        JOIN users pu ON s.parent_id = pu.id
        JOIN users su ON s.student_id = su.id
        WHERE s.session_type = 'ptm' AND s.teacher_id = $teacherUid AND s.status = 'pending'
    ");
    if (!$res || $res->num_rows === 0) return;

    $chkStmt = $conn->prepare("SELECT id FROM communications WHERE channel_type = 'notification' AND target_id = ? AND sub_type = 'ptm' AND body = ? LIMIT 1");
    $insStmt = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', 'ptm', ?, 'New PTM Request', ?)");
    if (!$chkStmt || !$insStmt) return;

    while ($row = $res->fetch_assoc()) {
        $msg = trim($row['parent_name']) . ' requested a PTM for ' . $row['student_name'] . ' on ' . date('M d, Y', strtotime($row['scheduled_at'])) . '.';
        $chkStmt->bind_param('is', $teacherUid, $msg);
        $chkStmt->execute();
        if ($chkStmt->get_result()->num_rows === 0) {
            $insStmt->bind_param('is', $teacherUid, $msg);
            $insStmt->execute();
        }
    }
    $chkStmt->close();
    $insStmt->close();
}

function notifyPtmStatusUpdated(mysqli $conn, int $parentUid, string $teacherName, string $status, string $remarks = ''): void {
    if ($parentUid <= 0) return;

    if ($status === 'live') {
        $title = 'PTM Video Call Started';
        $msg   = $teacherName . ' started your Parent-Teacher video call. Click to join now!';
    } elseif ($status === 'approved') {
        $title = 'PTM Request Approved';
        $msg   = $teacherName . ' approved your PTM request.' . (trim($remarks) !== '' ? ' Note: ' . mb_substr(trim($remarks), 0, 60) : '');
    } else {
        $title = 'PTM Request Declined';
        $msg   = $teacherName . ' declined your PTM request.' . (trim($remarks) !== '' ? ' Reason: ' . mb_substr(trim($remarks), 0, 60) : '');
    }
    dispatchNotificationToUsers($conn, [$parentUid], $title, $msg, 'ptm');
}

function markPtmNotificationsRead(mysqli $conn, int $teacherUid): void {
    if ($teacherUid <= 0) return;
    $pending = $conn->query("SELECT COUNT(*) AS c FROM sessions WHERE session_type = 'ptm' AND teacher_id = $teacherUid AND status = 'pending'")->fetch_assoc()['c'] ?? 0;
    if ((int)$pending === 0) {
        $stmt = $conn->prepare("UPDATE communications SET is_read = 1 WHERE channel_type = 'notification' AND target_id = ? AND sub_type = 'ptm' AND is_read = 0");
        if ($stmt) {
            $stmt->bind_param('i', $teacherUid);
            $stmt->execute();
            $stmt->close();
        }
    }
}

function notifyPackageCreated(mysqli $conn, string $packageName, float $price, int $teacherUid): void {
    $tRow = $conn->query("SELECT name FROM users WHERE id = $teacherUid LIMIT 1")->fetch_assoc();
    $teacherName = $tRow['name'] ?? 'Teacher';

    $title = 'New Learning Package: ' . $packageName;
    $msg   = $teacherName . ' added a new package (₹' . number_format($price, 2) . '). View in Packages.';

    $uids = [];
    $pRes = $conn->query("SELECT id FROM users WHERE role = 'parent' AND status = 'active'");
    if ($pRes) while ($r = $pRes->fetch_assoc()) $uids[] = (int)$r['id'];

    $sRes = $conn->query("
        SELECT DISTINCT be.student_id
        FROM batch_enrollments be
        JOIN batches b ON be.batch_id = b.id
        WHERE b.teacher_id = $teacherUid AND be.status = 'approved'
    ");
    if ($sRes) while ($r = $sRes->fetch_assoc()) $uids[] = (int)$r['student_id'];

    $uids = array_values(array_unique(array_filter($uids, fn($id) => $id > 0)));
    dispatchNotificationToUsers($conn, $uids, $title, $msg, 'package');
}

function notifyLiveClassEvent(mysqli $conn, int $classId, string $mode = 'live'): void {
    if ($classId <= 0) return;

    $lc = $conn->query("
        SELECT s.id, s.title, s.batch_id, s.teacher_id, s.scheduled_at,
               b.name AS batch_name, u.name AS teacher_name
        FROM sessions s
        LEFT JOIN batches b ON s.batch_id = b.id
        LEFT JOIN users u ON s.teacher_id = u.id
        WHERE s.id = $classId AND s.session_type = 'live_class'
        LIMIT 1
    ")->fetch_assoc();
    if (!$lc) return;

    $bid = (int)($lc['batch_id'] ?? 0);
    $tid = (int)($lc['teacher_id'] ?? 0);
    $studentIds = [];
    $uids = [];

    if ($bid > 0) {
        $sRes = $conn->query("SELECT student_id FROM batch_enrollments WHERE batch_id = $bid AND status = 'approved'");
    } else {
        $sRes = $conn->query("SELECT DISTINCT be.student_id FROM batch_enrollments be JOIN batches b ON be.batch_id = b.id WHERE b.teacher_id = $tid AND be.status = 'approved'");
    }
    if ($sRes) {
        while ($r = $sRes->fetch_assoc()) {
            $studentIds[] = (int)$r['student_id'];
            $uids[] = (int)$r['student_id'];
        }
    }

    if (!empty($studentIds)) {
        $sidIn = implode(',', array_unique($studentIds));
        $pRes = $conn->query("SELECT DISTINCT parent_id FROM parent_students WHERE student_id IN ($sidIn)");
        if ($pRes) {
            while ($pr = $pRes->fetch_assoc()) $uids[] = (int)$pr['parent_id'];
        }
    }

    $uids = array_values(array_unique(array_filter($uids, fn($id) => $id > 0)));
    if (empty($uids)) return;

    $tName = $lc['teacher_name'] ?? 'Teacher';
    $bName = $lc['batch_name'] ? (' (' . $lc['batch_name'] . ')') : '';
    if ($mode === 'scheduled') {
        $title = 'Live Class Scheduled: ' . $lc['title'];
        $when  = !empty($lc['scheduled_at']) ? date('M d, h:i A', strtotime($lc['scheduled_at'])) : 'Soon';
        $msg   = $tName . ' scheduled a live class' . $bName . ' for ' . $when . '.';
    } else {
        $title = 'Live Class Started: ' . $lc['title'];
        $msg   = $tName . ' is now LIVE' . $bName . '. Click to join now!';
    }

    $chkStmt = $conn->prepare("SELECT id FROM communications WHERE channel_type = 'notification' AND target_id = ? AND sub_type = 'live_class' AND title = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) LIMIT 1");
    $insStmt = $conn->prepare("INSERT INTO communications (channel_type, sub_type, target_id, title, body) VALUES ('notification', 'live_class', ?, ?, ?)");
    if (!$chkStmt || !$insStmt) return;

    foreach ($uids as $targetUid) {
        $chkStmt->bind_param('is', $targetUid, $title);
        $chkStmt->execute();
        if ($chkStmt->get_result()->num_rows === 0) {
            $insStmt->bind_param('iss', $targetUid, $title, $msg);
            $insStmt->execute();
        }
    }
    $chkStmt->close();
    $insStmt->close();
}

function safeCountQuery(mysqli $conn, string $sql): int
{
    try {
        $res = $conn->query($sql);
        if ($res) {
            $row = $res->fetch_row();
            return (int)($row[0] ?? 0);
        }
    } catch (Throwable $e) {
    }
    return 0;
}

/**
 * Returns sidebar menu red-badge counts for Fees, Messages, Requests, etc. across all 4 panels.
 */
function getSidebarMenuCounts(mysqli $conn, string $role, int $uid, int $activeStudentId = 0): array
{
    $counts = [];
    if ($uid <= 0 || !$conn || $conn->connect_error) {
        return $counts;
    }

    $dmUnread = safeCountQuery($conn, "SELECT COUNT(*) FROM communications WHERE channel_type = 'dm' AND target_id = $uid AND is_read = 0");
    $grpUnread = safeCountQuery($conn, "SELECT COUNT(*) FROM communications WHERE channel_type = 'notification' AND target_id = $uid AND is_read = 0 AND sub_type = 'message' AND title LIKE 'New Message (%'");
    $counts['messages'] = $dmUnread + $grpUnread;

    if ($role === 'admin') {
        $counts['fees']       = safeCountQuery($conn, "SELECT COUNT(*) FROM finance_ledger WHERE entry_type = 'fee' AND status IN ('unpaid','overdue','partial')");
        $counts['salary']     = safeCountQuery($conn, "SELECT COUNT(*) FROM finance_ledger WHERE entry_type IN ('salary_request','payout_request') AND status = 'pending'");
        $counts['complaints'] = safeCountQuery($conn, "SELECT COUNT(*) FROM support_tickets WHERE entry_type = 'complaint' AND status IN ('open','in_review','in_progress')");
        $counts['requests']   = safeCountQuery($conn, "SELECT COUNT(*) FROM batch_enrollments be JOIN batches b ON be.batch_id = b.id WHERE b.batch_type = 'online_batch' AND be.status = 'pending'");
        $counts['teachers']   = safeCountQuery($conn, "SELECT COUNT(*) FROM users WHERE role = 'teacher' AND (verification_status = 'submitted' OR approval_status = 'pending')");
        $counts['helpdesk']   = safeCountQuery($conn, "SELECT COUNT(*) FROM support_tickets WHERE entry_type = 'ticket' AND status = 'open'");
    } elseif ($role === 'teacher') {
        $counts['live-class']      = safeCountQuery($conn, "SELECT COUNT(*) FROM sessions WHERE session_type = 'live_class' AND teacher_id = $uid AND status = 'live'");
        $counts['requests']        = safeCountQuery($conn, "SELECT COUNT(*) FROM batch_enrollments be JOIN batches b ON be.batch_id = b.id WHERE b.batch_type = 'online_batch' AND b.teacher_id = $uid AND be.status = 'pending'");
        $counts['ptm']             = safeCountQuery($conn, "SELECT COUNT(*) FROM sessions WHERE session_type = 'ptm' AND teacher_id = $uid AND status = 'pending'");
        $counts['doubts']          = safeCountQuery($conn, "SELECT COUNT(DISTINCT d.id) FROM communications d JOIN batch_enrollments be ON d.sender_id = be.student_id JOIN batches b ON be.batch_id = b.id WHERE d.channel_type = 'doubt' AND d.status = 'open' AND be.status = 'approved' AND b.teacher_id = $uid");
        $counts['salary-requests'] = safeCountQuery($conn, "SELECT COUNT(*) FROM finance_ledger WHERE entry_type = 'salary_request' AND user_id = $uid AND status = 'pending'");
    } elseif ($role === 'student') {
        $counts['fees']        = safeCountQuery($conn, "SELECT COUNT(*) FROM finance_ledger WHERE entry_type = 'fee' AND user_id = $uid AND status IN ('unpaid','overdue','partial')");
        $counts['assignments'] = safeCountQuery($conn, "SELECT COUNT(*) FROM learning_resources lr JOIN batch_enrollments be ON lr.batch_id = be.batch_id WHERE lr.resource_kind = 'assignment' AND be.student_id = $uid AND be.status = 'approved' AND lr.id NOT IN (SELECT assignment_id FROM submissions WHERE student_id = $uid)");
        $counts['live-class']  = safeCountQuery($conn, "SELECT COUNT(DISTINCT s.id) FROM sessions s JOIN batch_enrollments be ON s.batch_id = be.batch_id WHERE s.session_type = 'live_class' AND be.student_id = $uid AND be.status = 'approved' AND s.status = 'live'");
    } elseif ($role === 'parent') {
        $sid = $activeStudentId > 0
            ? safeCountQuery($conn, "SELECT student_id FROM parent_students WHERE parent_id = $uid AND student_id = $activeStudentId LIMIT 1")
            : 0;
        if ($sid <= 0) {
            $sid = safeCountQuery($conn, "SELECT student_id FROM parent_students WHERE parent_id = $uid ORDER BY is_primary DESC, id ASC LIMIT 1");
        }
        if ($sid > 0) {
            $counts['fees']         = safeCountQuery($conn, "SELECT COUNT(*) FROM finance_ledger WHERE entry_type = 'fee' AND user_id = $sid AND status IN ('unpaid','overdue','partial')");
            $counts['live-classes'] = safeCountQuery($conn, "SELECT COUNT(DISTINCT s.id) FROM sessions s JOIN batch_enrollments be ON s.batch_id = be.batch_id WHERE s.session_type = 'live_class' AND be.student_id = $sid AND be.status = 'approved' AND s.status = 'live'");
        }
        $counts['ptm']      = safeCountQuery($conn, "SELECT COUNT(*) FROM communications WHERE channel_type = 'notification' AND target_id = $uid AND is_read = 0 AND sub_type = 'ptm'");
        $counts['packages'] = safeCountQuery($conn, "SELECT COUNT(*) FROM communications WHERE channel_type = 'notification' AND target_id = $uid AND is_read = 0 AND sub_type = 'package'");
    }

    return $counts;
}
