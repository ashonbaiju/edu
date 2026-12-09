<?php
/**
 * Notification Helper - EduSys
 * Centralized helpers for creating and clearing user notifications (DMs & Batch Group messages).
 */

function ensureNotificationsTable(mysqli $conn): void {
    $conn->query("CREATE TABLE IF NOT EXISTS `notifications` (
        `id` INT AUTO_INCREMENT PRIMARY KEY,
        `user_id` INT NOT NULL,
        `title` VARCHAR(200) DEFAULT NULL,
        `message` TEXT DEFAULT NULL,
        `type` VARCHAR(50) DEFAULT 'info',
        `is_read` TINYINT(1) DEFAULT 0,
        `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (`user_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

/**
 * Notify recipient(s) of a newly sent direct or batch group message.
 */
function notifyNewMessage(mysqli $conn, int $senderId, string $senderName, int $receiverId, int $batchId, string $text): void {
    ensureNotificationsTable($conn);

    $cleanText = trim($text);
    $preview = mb_strlen($cleanText) > 50 ? mb_substr($cleanText, 0, 50) . '...' : $cleanText;
    $notifMessage = $senderName . ': ' . $preview;

    $recipientUserIds = [];
    $title = 'New Message';

    if ($batchId > 0) {
        $bRow = $conn->query("SELECT b.name, t.user_id AS teacher_uid FROM batches b LEFT JOIN teachers t ON b.teacher_id = t.id WHERE b.id = $batchId")->fetch_assoc();
        if ($bRow) {
            $title = 'New Message (' . $bRow['name'] . ')';
            if (!empty($bRow['teacher_uid'])) {
                $recipientUserIds[] = (int)$bRow['teacher_uid'];
            }
        }
        $sRes = $conn->query("SELECT s.user_id FROM batch_students bs JOIN students s ON bs.student_id = s.id WHERE bs.batch_id = $batchId");
        if ($sRes) {
            while ($r = $sRes->fetch_assoc()) {
                $recipientUserIds[] = (int)$r['user_id'];
            }
        }
    } elseif ($receiverId > 0) {
        $recipientUserIds[] = $receiverId;
    }

    $recipientUserIds = array_values(array_unique(array_filter($recipientUserIds, fn($id) => $id > 0 && $id !== $senderId)));
    if (empty($recipientUserIds)) {
        return;
    }

    $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'message')");
    if (!$stmt) {
        return;
    }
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
    ensureNotificationsTable($conn);
    if ($withUid > 0) {
        $uRow = $conn->query("SELECT name FROM users WHERE id = $withUid")->fetch_assoc();
        if ($uRow && !empty($uRow['name'])) {
            $prefix = $uRow['name'] . ':%';
            $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0 AND title = 'New Message' AND message LIKE ?");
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
            $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0 AND title = ?");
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
    ensureNotificationsTable($conn);
    if ($batchId <= 0) return;

    $bStudents = $conn->query("SELECT s.user_id FROM batch_students bs JOIN students s ON bs.student_id = s.id WHERE bs.batch_id = $batchId");
    if (!$bStudents) return;

    $nTitle = 'New Assignment: ' . $title;
    $nMsg   = 'Due date: ' . (!empty($dueDate) && $dueDate !== '0000-00-00 00:00:00' ? date('M d, Y', strtotime($dueDate)) : 'N/A');
    $nStmt  = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'assignment')");
    if (!$nStmt) return;

    while ($st = $bStudents->fetch_assoc()) {
        $stUid = (int)$st['user_id'];
        if ($stUid > 0) {
            $nStmt->bind_param('iss', $stUid, $nTitle, $nMsg);
            $nStmt->execute();
        }
    }
    $nStmt->close();
}

/**
 * Ensure exam, question, attempt evaluation, and result publication columns exist (idempotent per request).
 */
function ensureExamSchema(mysqli $conn): void {
    static $checked = false;
    if ($checked) return;
    $checked = true;

    $tqCol = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_questions' AND COLUMN_NAME = 'type'");
    if ($tqCol && $tqCol->num_rows === 0) {
        $conn->query("ALTER TABLE test_questions ADD COLUMN type ENUM('mcq','text') NOT NULL DEFAULT 'mcq' AFTER exam_id");
    }

    $exCol = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'exams' AND COLUMN_NAME = 'is_published'");
    if ($exCol && $exCol->num_rows === 0) {
        if ($conn->query("ALTER TABLE exams ADD COLUMN is_published TINYINT(1) NOT NULL DEFAULT 0 AFTER exam_type")) {
            // Preserve attemptability for pre-existing exams that already had questions
            $conn->query("UPDATE exams e SET e.is_published = 1 WHERE EXISTS (SELECT 1 FROM test_questions tq WHERE tq.exam_id = e.id)");
        }
    }

    $resCol = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'results' AND COLUMN_NAME = 'is_published'");
    if ($resCol && $resCol->num_rows === 0) {
        $conn->query("ALTER TABLE results ADD COLUMN is_published TINYINT(1) NOT NULL DEFAULT 1 AFTER remarks");
    }

    $taCol = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'test_attempts' AND COLUMN_NAME = 'is_evaluated'");
    if ($taCol && $taCol->num_rows === 0) {
        $conn->query("ALTER TABLE test_attempts ADD COLUMN is_evaluated TINYINT(1) NOT NULL DEFAULT 0 AFTER total_questions, ADD COLUMN question_marks TEXT DEFAULT NULL AFTER is_evaluated, ADD COLUMN teacher_remarks TEXT DEFAULT NULL AFTER question_marks, ADD COLUMN evaluated_at DATETIME DEFAULT NULL AFTER teacher_remarks");
        // MCQ-only attempts are already auto-evaluated
        $conn->query("UPDATE test_attempts ta SET ta.is_evaluated = 1 WHERE NOT EXISTS (SELECT 1 FROM test_questions tq WHERE tq.exam_id = ta.exam_id AND tq.type = 'text')");
        // Hide premature 0-mark unreviewed results for text-question attempts until teacher evaluates & publishes
        $conn->query("
            UPDATE results r
            JOIN test_attempts ta ON ta.exam_id = r.exam_id AND ta.student_id = r.student_id
            SET r.is_published = 0
            WHERE ta.is_evaluated = 0 AND r.marks_obtained = 0 AND r.remarks IS NULL
              AND EXISTS (SELECT 1 FROM test_questions tq WHERE tq.exam_id = r.exam_id AND tq.type = 'text')
        ");
    }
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
        SELECT e.id, e.title, e.subject_id, e.batch_id, e.exam_date, e.exam_type, e.created_by,
               sub.name AS subject_name,
               b.name AS batch_name, b.subject_id AS batch_subject_id,
               bsub.name AS batch_subject_name
        FROM exams e
        LEFT JOIN subjects sub ON e.subject_id = sub.id
        LEFT JOIN batches b ON e.batch_id = b.id
        LEFT JOIN subjects bsub ON b.subject_id = bsub.id
        WHERE e.id = $examId
        LIMIT 1
    ");
    $exam = $examRes ? $examRes->fetch_assoc() : null;
    if (!$exam) return null;

    $subId     = (int)($exam['subject_id'] ?? 0);
    $batchId   = (int)($exam['batch_id'] ?? 0);
    $createdBy = (int)($exam['created_by'] ?? 0);
    $uids      = [];

    // 1. All students enrolled in the exam's subject (active batches + approved offline batches)
    if ($subId > 0) {
        $sRes = $conn->query("
            SELECT DISTINCT s.user_id
            FROM batch_students bs
            JOIN batches b ON bs.batch_id = b.id
            JOIN students s ON bs.student_id = s.id
            WHERE b.subject_id = $subId AND (b.status IS NULL OR b.status = 'active')
        ");
        if ($sRes) {
            while ($r = $sRes->fetch_assoc()) {
                $uids[] = (int)$r['user_id'];
            }
        }

        $obCheck  = $conn->query("SHOW TABLES LIKE 'offline_batches'");
        $obrCheck = $conn->query("SHOW TABLES LIKE 'offline_batch_requests'");
        if ($obCheck && $obCheck->num_rows > 0 && $obrCheck && $obrCheck->num_rows > 0) {
            $oRes = $conn->query("
                SELECT DISTINCT s.user_id
                FROM offline_batch_requests obr
                JOIN offline_batches ob ON obr.batch_id = ob.id
                JOIN students s ON obr.student_id = s.id
                WHERE ob.subject_id = $subId AND obr.status = 'approved' AND (ob.status IS NULL OR ob.status = 'active')
            ");
            if ($oRes) {
                while ($r = $oRes->fetch_assoc()) {
                    $uids[] = (int)$r['user_id'];
                }
            }
        }
    }

    // 2. Also include students enrolled in the specific batch if selected
    if ($batchId > 0) {
        $bRes = $conn->query("
            SELECT DISTINCT s.user_id
            FROM batch_students bs
            JOIN students s ON bs.student_id = s.id
            WHERE bs.batch_id = $batchId
        ");
        if ($bRes) {
            while ($r = $bRes->fetch_assoc()) {
                $uids[] = (int)$r['user_id'];
            }
        }
    }

    // 3. Fallback when neither subject nor batch was chosen: notify students in this teacher's active batches
    if ($subId <= 0 && $batchId <= 0 && $createdBy > 0) {
        $tRes = $conn->query("
            SELECT DISTINCT s.user_id
            FROM batch_students bs
            JOIN batches b ON bs.batch_id = b.id
            JOIN teachers t ON b.teacher_id = t.id
            JOIN students s ON bs.student_id = s.id
            WHERE t.user_id = $createdBy AND (b.status IS NULL OR b.status = 'active')
        ");
        if ($tRes) {
            while ($r = $tRes->fetch_assoc()) {
                $uids[] = (int)$r['user_id'];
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

/**
 * Insert a notification for each user ID in the list and return count sent.
 */
function dispatchNotificationToUsers(mysqli $conn, array $userIds, string $title, string $message, string $type): int {
    if (empty($userIds)) return 0;
    ensureNotificationsTable($conn);

    $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, ?)");
    if (!$stmt) return 0;

    $sent = 0;
    foreach ($userIds as $uid) {
        $uid = (int)$uid;
        if ($uid <= 0) continue;
        $stmt->bind_param('isss', $uid, $title, $message, $type);
        if ($stmt->execute()) {
            $sent++;
        }
    }
    $stmt->close();
    return $sent;
}

/**
 * Notify all students enrolled in the subject (and/or batch) when a teacher creates a new exam.
 */
function notifyExamCreated(mysqli $conn, int $examId): int {
    $ctx = getExamNotificationContext($conn, $examId);
    if (!$ctx || empty($ctx['uids'])) return 0;

    $parts = [];
    if ($ctx['subject_label'] !== '') {
        $parts[] = 'Subject: ' . $ctx['subject_label'];
    }
    $parts[] = $ctx['type_label'];
    $parts[] = 'Date: ' . $ctx['date_label'];

    $nTitle = 'New Exam: ' . $ctx['exam']['title'];
    $nMsg   = implode(' · ', $parts);

    return dispatchNotificationToUsers($conn, $ctx['uids'], $nTitle, $nMsg, 'exam');
}

/**
 * Notify all enrolled students when all questions are uploaded and the exam is ready to attempt.
 */
function notifyExamReady(mysqli $conn, int $examId): int {
    $ctx = getExamNotificationContext($conn, $examId);
    if (!$ctx || empty($ctx['uids'])) return 0;

    $nTitle = 'Exam Ready: ' . $ctx['exam']['title'];
    $msg = 'All questions have been uploaded'
        . ($ctx['subject_label'] !== '' ? ' for ' . $ctx['subject_label'] : '')
        . ' (' . $ctx['type_label'] . '). Ready to attempt now!';
    if ($ctx['date_label'] !== 'TBD') {
        $msg .= ' · Date: ' . $ctx['date_label'];
    }

    return dispatchNotificationToUsers($conn, $ctx['uids'], $nTitle, $msg, 'exam');
}

/**
 * Notify a student when their reviewed exam result is published by the teacher.
 */
function notifyExamResultPublished(mysqli $conn, int $examId, int $studentId, float $marksObtained, float $totalMarks, string $gradeLetter): bool {
    if ($examId <= 0 || $studentId <= 0) return false;

    $rowRes = $conn->query("
        SELECT s.user_id AS student_uid, e.title AS exam_title, sub.name AS subject_name
        FROM students s
        JOIN exams e ON e.id = $examId
        LEFT JOIN subjects sub ON e.subject_id = sub.id
        WHERE s.id = $studentId
        LIMIT 1
    ");
    $row = $rowRes ? $rowRes->fetch_assoc() : null;
    if (!$row || empty($row['student_uid'])) return false;

    $marksFmt = rtrim(rtrim(number_format($marksObtained, 2, '.', ''), '0'), '.');
    $totalFmt = rtrim(rtrim(number_format($totalMarks, 2, '.', ''), '0'), '.');
    $subPart  = !empty($row['subject_name']) ? ' (' . $row['subject_name'] . ')' : '';

    $title = 'Result Published: ' . $row['exam_title'];
    $msg   = 'Your answers for ' . $row['exam_title'] . $subPart . ' have been evaluated. Score: ' . $marksFmt . '/' . $totalFmt . ' · Grade: ' . $gradeLetter;

    return dispatchNotificationToUsers($conn, [(int)$row['student_uid']], $title, $msg, 'result') > 0;
}

/**
 * Notify the teacher when a student submits an assignment.
 */
function notifyAssignmentSubmitted(mysqli $conn, int $assignmentId, string $studentName): void {
    ensureNotificationsTable($conn);
    $row = $conn->query("
        SELECT a.title, a.created_by, t.user_id AS teacher_uid
        FROM assignments a
        LEFT JOIN batches b ON a.batch_id = b.id
        LEFT JOIN teachers t ON b.teacher_id = t.id
        WHERE a.id = $assignmentId
    ")->fetch_assoc();
    if (!$row) return;

    $targetUid = (int)($row['teacher_uid'] ?: $row['created_by'] ?: 0);
    if ($targetUid <= 0) return;

    $nTitle = 'Assignment Submitted: ' . $row['title'];
    $nMsg   = $studentName . ' submitted this assignment.';
    $stmt   = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'assignment')");
    if ($stmt) {
        $stmt->bind_param('iss', $targetUid, $nTitle, $nMsg);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Notify the student when a teacher grades an assignment submission.
 */
function notifyAssignmentGraded(mysqli $conn, int $submissionId, string $marks, string $feedback = ''): void {
    ensureNotificationsTable($conn);
    $row = $conn->query("
        SELECT s.user_id AS student_uid, a.title
        FROM submissions sub
        JOIN students s ON sub.student_id = s.id
        JOIN assignments a ON sub.assignment_id = a.id
        WHERE sub.id = $submissionId
    ")->fetch_assoc();
    if (!$row || empty($row['student_uid'])) return;

    $targetUid = (int)$row['student_uid'];
    $nTitle = 'Assignment Graded: ' . $row['title'];
    $nMsg   = 'Marks: ' . $marks . (trim($feedback) !== '' ? ' — ' . mb_substr(trim($feedback), 0, 60) : '');
    $stmt   = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'assignment')");
    if ($stmt) {
        $stmt->bind_param('iss', $targetUid, $nTitle, $nMsg);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Notify the batch teacher when a student submits an enrollment request.
 */
function notifyBatchRequestCreated(mysqli $conn, int $batchId, string $studentName): void {
    ensureNotificationsTable($conn);
    if ($batchId <= 0) return;

    $row = $conn->query("
        SELECT b.name AS batch_name, t.user_id AS teacher_uid
        FROM batches b
        JOIN teachers t ON b.teacher_id = t.id
        WHERE b.id = $batchId
        LIMIT 1
    ")->fetch_assoc();
    if (!$row || empty($row['teacher_uid'])) return;

    $teacherUid = (int)$row['teacher_uid'];
    $title = 'New Batch Join Request';
    $msg   = trim($studentName) . ' requested to join ' . $row['batch_name'] . '.';
    $stmt  = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'request')");
    if ($stmt) {
        $stmt->bind_param('iss', $teacherUid, $title, $msg);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Ensure any pending batch join requests already in DB appear as notifications for the teacher.
 */
function syncPendingBatchRequestNotificationsForTeacher(mysqli $conn, int $teacherUid): void {
    if ($teacherUid <= 0) return;
    ensureNotificationsTable($conn);

    $res = $conn->query("
        SELECT ar.id, b.name AS batch_name, u.name AS student_name
        FROM admission_requests ar
        JOIN batches b ON ar.batch_id = b.id
        JOIN teachers t ON b.teacher_id = t.id
        JOIN students s ON ar.student_id = s.id
        JOIN users u ON s.user_id = u.id
        WHERE t.user_id = $teacherUid AND ar.status = 'pending'
    ");
    if (!$res || $res->num_rows === 0) return;

    $chkStmt = $conn->prepare("SELECT id FROM notifications WHERE user_id = ? AND type = 'request' AND message = ? LIMIT 1");
    $insStmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, 'New Batch Join Request', ?, 'request')");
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

/**
 * Mark batch join request notifications as read once no pending requests remain (or after action).
 */
function markBatchRequestNotificationsRead(mysqli $conn, int $teacherUid): void {
    if ($teacherUid <= 0) return;
    ensureNotificationsTable($conn);
    $pending = $conn->query("
        SELECT COUNT(*) AS c
        FROM admission_requests ar
        JOIN batches b ON ar.batch_id = b.id
        JOIN teachers t ON b.teacher_id = t.id
        WHERE t.user_id = $teacherUid AND ar.status = 'pending'
    ")->fetch_assoc()['c'] ?? 0;

    if ((int)$pending === 0) {
        $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND type = 'request' AND is_read = 0");
        if ($stmt) {
            $stmt->bind_param('i', $teacherUid);
            $stmt->execute();
            $stmt->close();
        }
    }
}

/**
 * Notify the teacher when a parent submits a PTM (Parent-Teacher Meeting) request.
 */
function notifyPtmRequestCreated(mysqli $conn, int $teacherId, string $parentName, int $studentId, string $date): void {
    ensureNotificationsTable($conn);
    if ($teacherId <= 0) return;

    $tRow = $conn->query("SELECT user_id FROM teachers WHERE id=$teacherId LIMIT 1")->fetch_assoc();
    if (!$tRow || empty($tRow['user_id'])) return;
    $teacherUid = (int)$tRow['user_id'];

    $sRow = $conn->query("SELECT u.name FROM students s JOIN users u ON s.user_id=u.id WHERE s.id=$studentId LIMIT 1")->fetch_assoc();
    $childName = $sRow['name'] ?? 'Student';

    $title = 'New PTM Request';
    $msg   = trim($parentName) . ' requested a PTM for ' . $childName . ' on ' . date('M d, Y', strtotime($date)) . '.';
    $stmt  = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'ptm')");
    if ($stmt) {
        $stmt->bind_param('iss', $teacherUid, $title, $msg);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Backfill notifications for any existing pending PTM requests so the teacher sees them immediately.
 */
function syncPendingPtmNotificationsForTeacher(mysqli $conn, int $teacherUid): void {
    if ($teacherUid <= 0) return;
    ensureNotificationsTable($conn);

    $chkTbl = $conn->query("SHOW TABLES LIKE 'ptm_requests'");
    if (!$chkTbl || $chkTbl->num_rows === 0) return;

    $res = $conn->query("
        SELECT ptm.requested_date, pu.name AS parent_name, su.name AS student_name
        FROM ptm_requests ptm
        JOIN teachers t ON ptm.teacher_id = t.id
        JOIN users pu ON ptm.parent_id = pu.id
        JOIN students s ON ptm.student_id = s.id
        JOIN users su ON s.user_id = su.id
        WHERE t.user_id = $teacherUid AND ptm.status = 'pending'
    ");
    if (!$res || $res->num_rows === 0) return;

    $chkStmt = $conn->prepare("SELECT id FROM notifications WHERE user_id = ? AND type = 'ptm' AND message = ? LIMIT 1");
    $insStmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, 'New PTM Request', ?, 'ptm')");
    if (!$chkStmt || !$insStmt) return;

    while ($row = $res->fetch_assoc()) {
        $msg = trim($row['parent_name']) . ' requested a PTM for ' . $row['student_name'] . ' on ' . date('M d, Y', strtotime($row['requested_date'])) . '.';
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

/**
 * Notify parent when teacher approves, rejects, or starts a PTM video call.
 */
function notifyPtmStatusUpdated(mysqli $conn, int $parentUid, string $teacherName, string $status, string $remarks = ''): void {
    ensureNotificationsTable($conn);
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
    $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'ptm')");
    if ($stmt) {
        $stmt->bind_param('iss', $parentUid, $title, $msg);
        $stmt->execute();
        $stmt->close();
    }
}

/**
 * Mark teacher's unread PTM notifications as read when no pending PTM requests remain.
 */
function markPtmNotificationsRead(mysqli $conn, int $teacherUid): void {
    if ($teacherUid <= 0) return;
    ensureNotificationsTable($conn);
    $pending = $conn->query("
        SELECT COUNT(*) AS c
        FROM ptm_requests ptm
        JOIN teachers t ON ptm.teacher_id = t.id
        WHERE t.user_id = $teacherUid AND ptm.status = 'pending'
    ")->fetch_assoc()['c'] ?? 0;

    if ((int)$pending === 0) {
        $stmt = $conn->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND type = 'ptm' AND is_read = 0");
        if ($stmt) {
            $stmt->bind_param('i', $teacherUid);
            $stmt->execute();
            $stmt->close();
        }
    }
}

/**
 * Notify parents and enrolled students when a teacher creates a new learning package.
 */
function notifyPackageCreated(mysqli $conn, string $packageName, float $price, int $teacherId): void {
    ensureNotificationsTable($conn);
    $tRow = $conn->query("SELECT u.name FROM teachers t JOIN users u ON t.user_id=u.id WHERE t.id=$teacherId LIMIT 1")->fetch_assoc();
    $teacherName = $tRow['name'] ?? 'Teacher';

    $title = 'New Learning Package: ' . $packageName;
    $msg   = $teacherName . ' added a new package (₹' . number_format($price, 2) . '). View in Packages.';

    // Notify all active parents and enrolled students of this teacher
    $uids = [];
    $pRes = $conn->query("SELECT id FROM users WHERE role = 'parent' AND status = 'active'");
    if ($pRes) {
        while ($r = $pRes->fetch_assoc()) $uids[] = (int)$r['id'];
    }
    $sRes = $conn->query("
        SELECT DISTINCT s.user_id
        FROM batch_students bs
        JOIN batches b ON bs.batch_id = b.id
        JOIN students s ON bs.student_id = s.id
        WHERE b.teacher_id = $teacherId
    ");
    if ($sRes) {
        while ($r = $sRes->fetch_assoc()) $uids[] = (int)$r['user_id'];
    }
    $uids = array_values(array_unique(array_filter($uids, fn($id) => $id > 0)));
    if (empty($uids)) return;

    $stmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'package')");
    if (!$stmt) return;
    foreach ($uids as $targetUid) {
        $stmt->bind_param('iss', $targetUid, $title, $msg);
        $stmt->execute();
    }
    $stmt->close();
}

/**
 * Notify enrolled students and linked parents when a live class is started or scheduled.
 * Deduplicates recent identical notifications within 15 minutes so Start + Room Join never double-notifies.
 */
function notifyLiveClassEvent(mysqli $conn, int $classId, string $mode = 'live'): void {
    ensureNotificationsTable($conn);
    if ($classId <= 0) return;

    $lc = $conn->query("
        SELECT lc.id, lc.title, lc.batch_id, lc.teacher_id, lc.scheduled_at,
               b.name AS batch_name, u.name AS teacher_name
        FROM live_classes lc
        LEFT JOIN batches b ON lc.batch_id = b.id
        LEFT JOIN teachers t ON lc.teacher_id = t.id
        LEFT JOIN users u ON t.user_id = u.id
        WHERE lc.id = $classId
        LIMIT 1
    ")->fetch_assoc();
    if (!$lc) return;

    $bid = (int)($lc['batch_id'] ?? 0);
    $tid = (int)($lc['teacher_id'] ?? 0);
    $studentIds = [];
    $uids = [];

    if ($bid > 0) {
        $sRes = $conn->query("SELECT s.id AS sid, s.user_id FROM batch_students bs JOIN students s ON bs.student_id = s.id WHERE bs.batch_id = $bid");
    } else {
        $sRes = $conn->query("SELECT DISTINCT s.id AS sid, s.user_id FROM batch_students bs JOIN batches b ON bs.batch_id = b.id JOIN students s ON bs.student_id = s.id WHERE b.teacher_id = $tid");
    }
    if ($sRes) {
        while ($r = $sRes->fetch_assoc()) {
            $studentIds[] = (int)$r['sid'];
            $uids[] = (int)$r['user_id'];
        }
    }

    if (!empty($studentIds)) {
        $psCheck = $conn->query("SHOW TABLES LIKE 'parent_students'");
        if ($psCheck && $psCheck->num_rows > 0) {
            $sidIn = implode(',', array_unique($studentIds));
            $pRes = $conn->query("SELECT DISTINCT parent_id FROM parent_students WHERE student_id IN ($sidIn)");
            if ($pRes) {
                while ($pr = $pRes->fetch_assoc()) {
                    $uids[] = (int)$pr['parent_id'];
                }
            }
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

    $chkStmt = $conn->prepare("SELECT id FROM notifications WHERE user_id = ? AND type = 'live_class' AND title = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) LIMIT 1");
    $insStmt = $conn->prepare("INSERT INTO notifications (user_id, title, message, type) VALUES (?, ?, ?, 'live_class')");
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

    // Unread direct messages + unread batch group message notifications across all roles
    $dmUnread = safeCountQuery($conn, "SELECT COUNT(*) FROM messages WHERE receiver_id = $uid AND is_read = 0");
    $grpUnread = safeCountQuery($conn, "SELECT COUNT(*) FROM notifications WHERE user_id = $uid AND is_read = 0 AND type = 'message' AND title LIKE 'New Message (%'");
    $counts['messages'] = $dmUnread + $grpUnread;

    if ($role === 'admin') {
        $counts['fees']       = safeCountQuery($conn, "SELECT COUNT(*) FROM fees WHERE status IN ('unpaid','overdue','partial')");
        $counts['salary']     = safeCountQuery($conn, "SELECT COUNT(*) FROM salary_requests WHERE status = 'pending'")
                              + safeCountQuery($conn, "SELECT COUNT(*) FROM payout_requests WHERE status = 'pending'");
        $counts['complaints'] = safeCountQuery($conn, "SELECT COUNT(*) FROM complaints WHERE status IN ('open','pending','in_progress')");
        $counts['requests']   = safeCountQuery($conn, "SELECT COUNT(*) FROM admission_requests WHERE status = 'pending'");
        $counts['teachers']   = safeCountQuery($conn, "SELECT COUNT(*) FROM teachers WHERE verification_status = 'submitted' OR approval_status = 'pending'");
        $counts['helpdesk']   = safeCountQuery($conn, "SELECT COUNT(*) FROM helpdesk_tickets WHERE status = 'open'");
    } elseif ($role === 'teacher') {
        $tid = safeCountQuery($conn, "SELECT id FROM teachers WHERE user_id = $uid LIMIT 1");
        if ($tid > 0) {
            $counts['live-class']      = safeCountQuery($conn, "SELECT COUNT(*) FROM live_classes WHERE teacher_id = $tid AND status = 'live'");
            $counts['requests']        = safeCountQuery($conn, "SELECT COUNT(*) FROM admission_requests ar JOIN batches b ON ar.batch_id = b.id WHERE b.teacher_id = $tid AND ar.status = 'pending'");
            $counts['ptm']             = safeCountQuery($conn, "SELECT COUNT(*) FROM ptm_requests WHERE teacher_id = $tid AND status = 'pending'");
            $counts['doubts']          = safeCountQuery($conn, "SELECT COUNT(DISTINCT d.id) FROM doubts d JOIN batch_students bs ON d.student_id = bs.student_id JOIN batches b ON bs.batch_id = b.id WHERE b.teacher_id = $tid AND d.status = 'open'");
            $counts['salary-requests'] = safeCountQuery($conn, "SELECT COUNT(*) FROM salary_requests WHERE teacher_id = $tid AND status = 'pending'");
        }
    } elseif ($role === 'student') {
        $sid = safeCountQuery($conn, "SELECT id FROM students WHERE user_id = $uid LIMIT 1");
        if ($sid > 0) {
            $counts['fees']        = safeCountQuery($conn, "SELECT COUNT(*) FROM fees WHERE student_id = $sid AND status IN ('unpaid','overdue','partial')");
            $counts['assignments'] = safeCountQuery($conn, "SELECT COUNT(*) FROM assignments a JOIN batch_students bs ON a.batch_id = bs.batch_id WHERE bs.student_id = $sid AND a.id NOT IN (SELECT assignment_id FROM submissions WHERE student_id = $sid)");
            $counts['live-class']  = safeCountQuery($conn, "SELECT COUNT(DISTINCT lc.id) FROM live_classes lc JOIN batch_students bs ON lc.batch_id = bs.batch_id WHERE bs.student_id = $sid AND lc.status = 'live'");
        }
    } elseif ($role === 'parent') {
        $sid = $activeStudentId > 0
            ? safeCountQuery($conn, "SELECT student_id FROM parent_students WHERE parent_id = $uid AND student_id = $activeStudentId LIMIT 1")
            : 0;
        if ($sid <= 0) {
            $sid = safeCountQuery($conn, "SELECT student_id FROM parent_students WHERE parent_id = $uid ORDER BY is_primary DESC, id ASC LIMIT 1");
        }
        if ($sid > 0) {
            $counts['fees']         = safeCountQuery($conn, "SELECT COUNT(*) FROM fees WHERE student_id = $sid AND status IN ('unpaid','overdue','partial')");
            $counts['live-classes'] = safeCountQuery($conn, "SELECT COUNT(DISTINCT lc.id) FROM live_classes lc JOIN batch_students bs ON lc.batch_id = bs.batch_id WHERE bs.student_id = $sid AND lc.status = 'live'");
        }
        $counts['ptm']      = safeCountQuery($conn, "SELECT COUNT(*) FROM notifications WHERE user_id = $uid AND is_read = 0 AND type = 'ptm'");
        $counts['packages'] = safeCountQuery($conn, "SELECT COUNT(*) FROM notifications WHERE user_id = $uid AND is_read = 0 AND type = 'package'");
    }

    return $counts;
}
