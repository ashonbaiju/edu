<?php
/**
 * Live Class API - Handles all AJAX requests for live class system
 * Actions: join, leave, send_chat, get_chat, save_recording, end_class, get_participants, ask_doubt, get_doubts, reply_doubt
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
requireLogin();

header('Content-Type: application/json');

// Check for oversized payload dropped by server hosting limits (e.g. InfinityFree 10MB limit)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    echo json_encode([
        'success' => false,
        'msg' => 'Upload exceeded server size limit (10MB on InfinityFree). Recording is automatically split into smaller parts.'
    ]);
    exit;
}

$action    = $_POST['action'] ?? $_GET['action'] ?? '';
$class_id  = (int)($_POST['class_id'] ?? $_GET['class_id'] ?? 0);
$uid       = $_SESSION['user_id'];
$role      = $_SESSION['role'];

// Enforce 10-day fee overdue access restriction across all student live-class API calls
if ($role === 'student' && $action !== 'leave') {
    require_once __DIR__ . '/../includes/fee_revenue_helper.php';
    $feeStatus = getStudentFeeRestrictionStatus($conn, (int)$uid);
    if (!empty($feeStatus['is_restricted'])) {
        echo json_encode([
            'success'    => false,
            'restricted' => true,
            'msg'        => 'Access restricted: unpaid fee overdue by more than 10 days. Please pay your pending fee to restore live class access.'
        ]);
        exit;
    }
}

// Helper: get student_id from user_id
function getStudentId($conn, $uid) {
    $r = $conn->query("SELECT id FROM students WHERE user_id=$uid");
    return $r ? ($r->fetch_assoc()['id'] ?? 0) : 0;
}

// Helper: get teacher_id from user_id
function getTeacherId($conn, $uid) {
    $r = $conn->query("SELECT id FROM teachers WHERE user_id=$uid");
    return $r ? ($r->fetch_assoc()['id'] ?? 0) : 0;
}

// Validate class exists
function getClass($conn, $class_id) {
    $r = $conn->query("SELECT * FROM live_classes WHERE id=$class_id");
    return $r ? $r->fetch_assoc() : null;
}

// Auto-migrate attention telemetry columns onto live_attendance
function ensureLiveAttendanceAttentionColumns($conn) {
    static $checked = false;
    if ($checked) return;
    $checked = true;
    $col = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_attendance' AND COLUMN_NAME = 'attention_score'");
    if ($col && $col->num_rows === 0) {
        $conn->query("ALTER TABLE live_attendance ADD COLUMN attention_score DECIMAL(5,2) NULL DEFAULT NULL AFTER percentage, ADD COLUMN attention_state VARCHAR(50) NULL DEFAULT NULL AFTER attention_score, ADD COLUMN drowsy_alerts INT NOT NULL DEFAULT 0 AFTER attention_state, ADD COLUMN absent_alerts INT NOT NULL DEFAULT 0 AFTER drowsy_alerts, ADD COLUMN attention_updated_at TIMESTAMP NULL DEFAULT NULL AFTER absent_alerts");
    }
}

switch ($action) {

    // ----------------------------------------------------------------
    // JOIN CLASS (student or teacher enters room)
    // ----------------------------------------------------------------
    case 'join':
        $lc = getClass($conn, $class_id);
        if (!$lc) { echo json_encode(['success' => false, 'msg' => 'Class not found']); exit; }

        if ($role === 'student') {
            $sid = getStudentId($conn, $uid);
            if (!$sid) { echo json_encode(['success' => false, 'msg' => 'Student profile missing']); exit; }

            // Verify student is enrolled in this batch (if it is a batch class)
            $bid = (int)($lc['batch_id'] ?? 0);
            if ($bid > 0) {
                $enrolled = $conn->query("SELECT id FROM batch_students WHERE batch_id=$bid AND student_id=$sid")->num_rows;
                if (!$enrolled) { echo json_encode(['success' => false, 'msg' => 'You are not enrolled in this class batch']); exit; }
            }

            // Ensure attention columns exist and mark live class attendance as Present automatically
            ensureLiveAttendanceAttentionColumns($conn);
            $nowIst = date('Y-m-d H:i:s');
            $exists = $conn->query("SELECT id, join_time FROM live_attendance WHERE class_id=$class_id AND student_id=$sid")->fetch_assoc();
            if (!$exists) {
                $stmtLa = $conn->prepare("INSERT INTO live_attendance (class_id, student_id, join_time, percentage, attention_state) VALUES (?, ?, ?, 100, 'Present')");
                if ($stmtLa) {
                    $stmtLa->bind_param('iis', $class_id, $sid, $nowIst);
                    $stmtLa->execute();
                    $stmtLa->close();
                }
            } elseif (!$exists['join_time']) {
                $conn->query("UPDATE live_attendance SET join_time='$nowIst', percentage=IF(percentage IS NULL OR percentage=0, 100, percentage), attention_state=COALESCE(attention_state, 'Present') WHERE class_id=$class_id AND student_id=$sid");
            }

            // Also automatically mark today's daily batch attendance as Present if not already marked
            if ($bid > 0) {
                $today = date('Y-m-d');
                $attChk = $conn->query("SELECT id FROM attendance WHERE student_id=$sid AND batch_id=$bid AND date='$today' LIMIT 1");
                if ($attChk && $attChk->num_rows === 0) {
                    $autoRemark = 'Auto-marked from Live Class: ' . (string)($lc['title'] ?? 'Live Class');
                    $stmtAtt = $conn->prepare("INSERT INTO attendance (student_id, batch_id, date, status, marked_by, remarks) VALUES (?, ?, ?, 'present', ?, ?)");
                    if ($stmtAtt) {
                        $stmtAtt->bind_param('iisis', $sid, $bid, $today, $uid, $autoRemark);
                        $stmtAtt->execute();
                        $stmtAtt->close();
                    }
                }
            }
            // Mark live_class notifications as read once student enters the classroom
            $conn->query("UPDATE notifications SET is_read = 1 WHERE user_id = $uid AND type = 'live_class' AND is_read = 0");
        }

        // Mark class as live if teacher starts it and notify students + parents
        if ($role === 'teacher') {
            $tid = getTeacherId($conn, $uid);
            if ($lc['teacher_id'] == $tid) {
                $wasNotLive = (($lc['status'] ?? '') !== 'live');
                $nowIst = date('Y-m-d H:i:s');
                $conn->query("UPDATE live_classes SET status='live', start_time=IFNULL(start_time,'$nowIst') WHERE id=$class_id");
                if ($wasNotLive) {
                    require_once __DIR__ . '/../includes/notification_helper.php';
                    notifyLiveClassEvent($conn, $class_id, 'live');
                }
            }
        }

        echo json_encode(['success' => true, 'class' => $lc]);
        break;

    // ----------------------------------------------------------------
    // LEAVE CLASS (student)
    // ----------------------------------------------------------------
    case 'leave':
        // Delete from WebRTC peers list immediately
        $conn->query("DELETE FROM webrtc_peers WHERE class_id=$class_id AND user_id=$uid");
        
        if ($role === 'student') {
            $sid = getStudentId($conn, $uid);
            if ($sid) {
                $lc = getClass($conn, $class_id);
                if ($lc) {
                    // Calculate duration and percentage
                    $attn = $conn->query("SELECT * FROM live_attendance WHERE class_id=$class_id AND student_id=$sid")->fetch_assoc();
                    if ($attn && $attn['join_time'] && !$attn['leave_time']) {
                        $nowIst = date('Y-m-d H:i:s');
                        $duration_secs = max(0, time() - strtotime($attn['join_time']));
                        $class_duration_secs = $lc['duration_minutes'] * 60;
                        $pct = $class_duration_secs > 0 ? round(min(100, ($duration_secs / $class_duration_secs) * 100), 2) : 0;
                        $conn->query("UPDATE live_attendance SET leave_time='$nowIst', duration=$duration_secs, percentage=$pct WHERE class_id=$class_id AND student_id=$sid");
                    }
                }
            }
        }
        echo json_encode(['success' => true]);
        break;

    // ----------------------------------------------------------------
    // END CLASS (teacher only)
    // ----------------------------------------------------------------
    case 'end_class':
        // Clean up WebRTC records instantly
        $conn->query("DELETE FROM webrtc_peers WHERE class_id=$class_id");
        $conn->query("DELETE FROM webrtc_signals WHERE class_id=$class_id");

        $tid = getTeacherId($conn, $uid);
        $lc = getClass($conn, $class_id);
        if ($lc && $lc['teacher_id'] == $tid) {
            $nowIst = date('Y-m-d H:i:s');
            $conn->query("UPDATE live_classes SET status='ended', end_time='$nowIst' WHERE id=$class_id");
            // Finalize attendance for any students still in class
            $remaining = $conn->query("SELECT * FROM live_attendance WHERE class_id=$class_id AND leave_time IS NULL AND join_time IS NOT NULL");
            $class_duration_secs = $lc['duration_minutes'] * 60;
            while ($a = $remaining->fetch_assoc()) {
                $dur = max(0, time() - strtotime($a['join_time']));
                $pct = $class_duration_secs > 0 ? round(min(100, ($dur / $class_duration_secs) * 100), 2) : 100;
                $conn->query("UPDATE live_attendance SET leave_time='$nowIst', duration=$dur, percentage=$pct WHERE id={$a['id']}");
            }
            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'Unauthorized']);
        }
        break;

    // ----------------------------------------------------------------
    // SEND CHAT MESSAGE
    // ----------------------------------------------------------------
    case 'send_chat':
        $message = trim($_POST['message'] ?? '');
        if (!$message || !$class_id) { echo json_encode(['success' => false]); exit; }
        $message = $conn->real_escape_string($message);
        $conn->query("INSERT INTO live_messages (class_id, user_id, message) VALUES ($class_id, $uid, '$message')");
        echo json_encode(['success' => true, 'id' => $conn->insert_id]);
        break;

    // ----------------------------------------------------------------
    // GET CHAT MESSAGES (polling)
    // ----------------------------------------------------------------
    case 'get_chat':
        $since_id = (int)($_POST['since_id'] ?? $_GET['since_id'] ?? 0);
        $msgs = $conn->query("
            SELECT lm.id, lm.message, lm.created_at, u.name, u.role
            FROM live_messages lm
            JOIN users u ON lm.user_id=u.id
            WHERE lm.class_id=$class_id AND lm.id > $since_id
            ORDER BY lm.id ASC
            LIMIT 50
        ");
        $data = [];
        while ($m = $msgs->fetch_assoc()) $data[] = $m;
        echo json_encode(['success' => true, 'messages' => $data]);
        break;

    // ----------------------------------------------------------------
    // GET PARTICIPANTS
    // ----------------------------------------------------------------
    case 'get_participants':
        ensureLiveAttendanceAttentionColumns($conn);
        // Fetch latest live attention scores per student user_id for this class
        $attnMap = [];
        $attnRes = $conn->query("
            SELECT s.user_id, la.attention_score, la.attention_state, la.drowsy_alerts, la.absent_alerts
            FROM live_attendance la
            JOIN students s ON la.student_id = s.id
            WHERE la.class_id = $class_id
        ");
        if ($attnRes) {
            while ($ar = $attnRes->fetch_assoc()) {
                $attnMap[(int)$ar['user_id']] = [
                    'attention_score' => $ar['attention_score'] !== null ? (float)$ar['attention_score'] : null,
                    'attention_state' => $ar['attention_state'],
                    'drowsy_alerts'   => (int)$ar['drowsy_alerts'],
                    'absent_alerts'   => (int)$ar['absent_alerts'],
                ];
            }
        }

        // Use WebRTC peers table for real-time accurate participant list
        $parts = $conn->query("
            SELECT DISTINCT wp.user_id, wp.user_name AS name, wp.user_role AS role
            FROM webrtc_peers wp
            WHERE wp.class_id=$class_id
            ORDER BY wp.last_ping ASC
        ");
        $data = [];
        if ($parts) {
            while ($p = $parts->fetch_assoc()) {
                $pUid = (int)$p['user_id'];
                $item = ['user_id' => $pUid, 'name' => $p['name'], 'role' => $p['role']];
                if (isset($attnMap[$pUid])) {
                    $item = array_merge($item, $attnMap[$pUid]);
                }
                $data[] = $item;
            }
        }
        // Fallback: if no WebRTC peers, get from attendance table
        if (empty($data)) {
            $parts = $conn->query("
                SELECT s.user_id, u.name, u.role
                FROM live_attendance la
                JOIN students s ON la.student_id=s.id
                JOIN users u ON s.user_id=u.id
                WHERE la.class_id=$class_id AND la.leave_time IS NULL
                ORDER BY la.join_time ASC
            ");
            if ($parts) {
                while ($p = $parts->fetch_assoc()) {
                    $pUid = (int)$p['user_id'];
                    $item = ['user_id' => $pUid, 'name' => $p['name'], 'role' => $p['role']];
                    if (isset($attnMap[$pUid])) {
                        $item = array_merge($item, $attnMap[$pUid]);
                    }
                    $data[] = $item;
                }
            }
            // Also add teacher
            $tc = $conn->query("SELECT t.user_id, u.name FROM live_classes lc JOIN teachers t ON lc.teacher_id=t.id JOIN users u ON t.user_id=u.id WHERE lc.id=$class_id");
            if ($tc && $tcp = $tc->fetch_assoc()) {
                array_unshift($data, ['user_id' => (int)$tcp['user_id'], 'name' => $tcp['name'], 'role' => 'teacher']);
            }
        }
        echo json_encode(['success' => true, 'participants' => $data]);
        break;

    // ----------------------------------------------------------------
    // UPDATE STUDENT ATTENTION TELEMETRY (from driver-monitor face detection)
    // ----------------------------------------------------------------
    case 'update_attention':
        if ($role !== 'student' || !$class_id) {
            echo json_encode(['success' => false, 'msg' => 'Student role and class_id required']);
            exit;
        }
        $sid = getStudentId($conn, $uid);
        if (!$sid) {
            echo json_encode(['success' => false, 'msg' => 'Student profile not found']);
            exit;
        }
        ensureLiveAttendanceAttentionColumns($conn);
        $attScore = max(0.0, min(100.0, round((float)($_POST['attention_score'] ?? 100.0), 2)));
        $attState = substr(trim((string)($_POST['attention_state'] ?? 'Focused')), 0, 50);
        $drowsy   = max(0, (int)($_POST['drowsy_alerts'] ?? 0));
        $absent   = max(0, (int)($_POST['absent_alerts'] ?? 0));

        $chk = $conn->query("SELECT id FROM live_attendance WHERE class_id=$class_id AND student_id=$sid LIMIT 1");
        if (!$chk || $chk->num_rows === 0) {
            $conn->query("INSERT INTO live_attendance (class_id, student_id, join_time) VALUES ($class_id, $sid, NOW())");
        }
        $stmt = $conn->prepare("UPDATE live_attendance SET attention_score=?, attention_state=?, drowsy_alerts=?, absent_alerts=?, attention_updated_at=NOW() WHERE class_id=? AND student_id=?");
        if ($stmt && $stmt->bind_param('dsiiii', $attScore, $attState, $drowsy, $absent, $class_id, $sid) && $stmt->execute()) {
            echo json_encode(['success' => true, 'attention_score' => $attScore, 'attention_state' => $attState]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'Failed to save attention telemetry']);
        }
        break;

    // ----------------------------------------------------------------
    // SAVE RECORDING (Supports segmented parts < 10MB for InfinityFree)
    // ----------------------------------------------------------------
    case 'save_recording':
        // Accepts a file upload from MediaRecorder (webm blob)
        if (!isset($_FILES['recording'])) {
            echo json_encode(['success' => false, 'msg' => 'No file uploaded or size exceeded server 10MB limit']);
            exit;
        }

        $upload_dir = __DIR__ . '/../uploads/recordings/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);

        $part_number = max(1, (int)($_POST['part_number'] ?? 1));
        $is_final    = (int)($_POST['is_final'] ?? 1);

        // Use client-provided filename if available, otherwise generate one
        $clientFilename = basename($_FILES['recording']['name'] ?? '');
        $filename = $clientFilename ? $clientFilename : ('class_' . $class_id . '_' . time() . ($part_number > 1 ? ('_part' . $part_number) : '') . '.webm');

        // Ensure .webm extension
        if (pathinfo($filename, PATHINFO_EXTENSION) !== 'webm') {
            $filename = pathinfo($filename, PATHINFO_FILENAME) . '.webm';
        }

        $filepath = $upload_dir . $filename;
        $db_path  = 'uploads/recordings/' . $filename;

        if (move_uploaded_file($_FILES['recording']['tmp_name'], $filepath)) {
            $size = filesize($filepath);

            // If this is Part 1 of a new recording session, clean up previous recordings from older runs
            if ($part_number === 1) {
                $oldRecs = $conn->query("SELECT id, file_path FROM recordings WHERE class_id=$class_id");
                if ($oldRecs && $oldRecs->num_rows > 0) {
                    while ($old = $oldRecs->fetch_assoc()) {
                        if ($old['file_path'] !== $db_path) {
                            $oldFile = __DIR__ . '/../' . $old['file_path'];
                            if (file_exists($oldFile)) {
                                @unlink($oldFile);
                            }
                        }
                    }
                    $conn->query("DELETE FROM recordings WHERE class_id=$class_id");
                }
            }

            $conn->query("INSERT INTO recordings (class_id, file_path, file_size) VALUES ($class_id, '$db_path', $size)");

            // Update primary recording_url in live_classes (points to Part 1)
            if ($part_number === 1) {
                $conn->query("UPDATE live_classes SET recording_url='$db_path' WHERE id=$class_id");
            }

            echo json_encode([
                'success'     => true,
                'path'        => $db_path,
                'part_number' => $part_number,
                'is_final'    => $is_final,
                'size'        => $size
            ]);
        } else {
            echo json_encode(['success' => false, 'msg' => 'Upload failed to write to disk']);
        }
        break;

    // ----------------------------------------------------------------
    // CHUNKED UPLOAD (For ultra-resilient upload on InfinityFree)
    // ----------------------------------------------------------------
    case 'upload_recording_chunk':
        $upload_id    = preg_replace('/[^a-zA-Z0-9_-]/', '', $_POST['upload_id'] ?? '');
        $chunk_index  = (int)($_POST['chunk_index'] ?? 0);
        $total_chunks = max(1, (int)($_POST['total_chunks'] ?? 1));
        $filename     = preg_replace('/[^a-zA-Z0-9_.-]/', '', $_POST['filename'] ?? ('class_' . $class_id . '.webm'));

        if (!$upload_id || !isset($_FILES['chunk'])) {
            echo json_encode(['success' => false, 'msg' => 'Invalid chunk upload request']);
            exit;
        }

        $temp_dir = __DIR__ . '/../uploads/recordings_temp/';
        if (!is_dir($temp_dir)) mkdir($temp_dir, 0755, true);

        $temp_path = $temp_dir . $upload_id . '.part';
        $chunk_data = file_get_contents($_FILES['chunk']['tmp_name']);
        file_put_contents($temp_path, $chunk_data, $chunk_index === 0 ? 0 : FILE_APPEND);

        if ($chunk_index === $total_chunks - 1) {
            $upload_dir = __DIR__ . '/../uploads/recordings/';
            if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);

            $final_path = $upload_dir . $filename;
            $db_path    = 'uploads/recordings/' . $filename;
            rename($temp_path, $final_path);
            $size = filesize($final_path);

            $conn->query("INSERT INTO recordings (class_id, file_path, file_size) VALUES ($class_id, '$db_path', $size)");
            $conn->query("UPDATE live_classes SET recording_url='$db_path' WHERE id=$class_id");

            echo json_encode(['success' => true, 'completed' => true, 'path' => $db_path]);
        } else {
            echo json_encode(['success' => true, 'completed' => false, 'chunk' => $chunk_index]);
        }
        break;

    // ----------------------------------------------------------------
    // ASK DOUBT (post-class, student only)
    // ----------------------------------------------------------------
    case 'ask_doubt':
        if ($role !== 'student') { echo json_encode(['success' => false]); exit; }
        $sid = getStudentId($conn, $uid);
        $question = $conn->real_escape_string(trim($_POST['question'] ?? ''));
        if (!$question || !$sid) { echo json_encode(['success' => false, 'msg' => 'Question required']); exit; }
        $conn->query("INSERT INTO live_doubts (class_id, student_id, question) VALUES ($class_id, $sid, '$question')");
        echo json_encode(['success' => true, 'id' => $conn->insert_id]);
        break;

    // ----------------------------------------------------------------
    // GET DOUBTS for a class
    // ----------------------------------------------------------------
    case 'get_doubts':
        $doubts = $conn->query("
            SELECT ld.id, ld.question, ld.created_at, u.name as student_name
            FROM live_doubts ld
            JOIN students s ON ld.student_id=s.id
            JOIN users u ON s.user_id=u.id
            WHERE ld.class_id=$class_id
            ORDER BY ld.created_at DESC
        ");
        $data = [];
        while ($d = $doubts->fetch_assoc()) {
            // Get replies
            $replies = $conn->query("SELECT ldr.reply, ldr.created_at, u.name FROM live_doubt_replies ldr JOIN users u ON ldr.user_id=u.id WHERE ldr.doubt_id={$d['id']} ORDER BY ldr.created_at ASC");
            $d['replies'] = [];
            while ($r = $replies->fetch_assoc()) $d['replies'][] = $r;
            $data[] = $d;
        }
        echo json_encode(['success' => true, 'doubts' => $data]);
        break;

    // ----------------------------------------------------------------
    // REPLY TO DOUBT (teacher only)
    // ----------------------------------------------------------------
    case 'reply_doubt':
        $doubt_id = (int)($_POST['doubt_id'] ?? 0);
        $reply    = $conn->real_escape_string(trim($_POST['reply'] ?? ''));
        if (!$doubt_id || !$reply) { echo json_encode(['success' => false]); exit; }
        $conn->query("INSERT INTO live_doubt_replies (doubt_id, user_id, reply) VALUES ($doubt_id, $uid, '$reply')");
        echo json_encode(['success' => true]);
        break;

    // ----------------------------------------------------------------
    // WebRTC: PING & REGISTER PEER
    // ----------------------------------------------------------------
    case 'webrtc_ping':
        if (!$class_id) { echo json_encode(['success' => false, 'msg' => 'Class ID required']); exit; }
        
        $name = $conn->real_escape_string($_SESSION['name'] ?? 'User');
        $role = $conn->real_escape_string($_SESSION['role'] ?? 'student');
        
        // Register/update active presence
        $conn->query("
            INSERT INTO webrtc_peers (class_id, user_id, user_name, user_role, last_ping)
            VALUES ($class_id, $uid, '$name', '$role', NOW())
            ON DUPLICATE KEY UPDATE last_ping=NOW(), user_name='$name', user_role='$role'
        ");
        
        // Prune stale peers (no ping in last 12 seconds)
        $conn->query("DELETE FROM webrtc_peers WHERE last_ping < DATE_SUB(NOW(), INTERVAL 12 SECOND)");
        
        // Fetch all other active peers in this room
        $peers_res = $conn->query("
            SELECT user_id, user_name, user_role
            FROM webrtc_peers
            WHERE class_id=$class_id AND user_id != $uid
        ");
        
        $active_peers = [];
        if ($peers_res) {
            while ($row = $peers_res->fetch_assoc()) {
                $active_peers[] = [
                    'user_id' => (int)$row['user_id'],
                    'user_name' => $row['user_name'],
                    'user_role' => $row['user_role']
                ];
            }
        }
        
        echo json_encode(['success' => true, 'peers' => $active_peers]);
        break;

    // ----------------------------------------------------------------
    // WebRTC: SEND SIGNAL (Offer, Answer, ICE Candidate)
    // ----------------------------------------------------------------
    case 'webrtc_send_signal':
        $to_user = (int)($_POST['to_user'] ?? 0);
        $signal_type = trim($_POST['signal_type'] ?? '');
        $signal_data = trim($_POST['signal_data'] ?? '');
        
        if (!$class_id || !$to_user || !$signal_type || !$signal_data) {
            echo json_encode(['success' => false, 'msg' => 'Invalid signaling parameters']);
            exit;
        }
        
        $signal_type = $conn->real_escape_string($signal_type);
        $signal_data = $conn->real_escape_string($signal_data);
        
        $conn->query("
            INSERT INTO webrtc_signals (class_id, from_user, to_user, signal_type, signal_data, is_read)
            VALUES ($class_id, $uid, $to_user, '$signal_type', '$signal_data', 0)
        ");
        
        echo json_encode(['success' => true]);
        break;

    // ----------------------------------------------------------------
    // WebRTC: GET SIGNALS (Polling incoming signals)
    // ----------------------------------------------------------------
    case 'webrtc_get_signals':
        if (!$class_id) { echo json_encode(['success' => false, 'msg' => 'Class ID required']); exit; }
        
        // Fetch unread signals for current user
        $signals_res = $conn->query("
            SELECT id, from_user, signal_type, signal_data, created_at
            FROM webrtc_signals
            WHERE class_id=$class_id AND to_user=$uid AND is_read=0
            ORDER BY id ASC
        ");
        
        $signals = [];
        $ids = [];
        if ($signals_res) {
            while ($row = $signals_res->fetch_assoc()) {
                $signals[] = [
                    'id' => (int)$row['id'],
                    'from_user' => (int)$row['from_user'],
                    'signal_type' => $row['signal_type'],
                    'signal_data' => $row['signal_data'],
                    'created_at' => $row['created_at']
                ];
                $ids[] = (int)$row['id'];
            }
        }
        
        // Mark as read
        if (!empty($ids)) {
            $ids_str = implode(',', $ids);
            $conn->query("UPDATE webrtc_signals SET is_read=1 WHERE id IN ($ids_str)");
        }
        
        // Perform occasional signal cleanup (older than 30 mins)
        if (rand(1, 100) === 50) {
            $conn->query("DELETE FROM webrtc_signals WHERE created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)");
        }
        
        echo json_encode(['success' => true, 'signals' => $signals]);
        break;

    default:
        echo json_encode(['success' => false, 'msg' => 'Unknown action']);
}
