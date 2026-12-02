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
