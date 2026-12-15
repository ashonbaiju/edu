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

// Helper: student_id is users.id directly in consolidated schema
function getStudentId($conn, $uid) {
    return (int)$uid;
}

// Helper: teacher_id is users.id directly in consolidated schema
function getTeacherId($conn, $uid) {
    return (int)$uid;
}

// Validate class exists
function getClass($conn, $class_id) {
    $r = $conn->query("SELECT * FROM sessions WHERE id=$class_id AND session_type='live_class'");
    return $r ? $r->fetch_assoc() : null;
}

// Attention columns already exist on unified attendance table
function ensureLiveAttendanceAttentionColumns($conn) {
    return;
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
                $enrolled = $conn->query("SELECT id FROM batch_enrollments WHERE batch_id=$bid AND student_id=$sid AND status='approved'")->num_rows;
                if (!$enrolled) { echo json_encode(['success' => false, 'msg' => 'You are not enrolled in this class batch']); exit; }
            }

            // Ensure attention columns exist and mark live class attendance as Present automatically
            ensureLiveAttendanceAttentionColumns($conn);
            $nowIst = date('Y-m-d H:i:s');
            $today  = date('Y-m-d');
            $exists = $conn->query("SELECT id, join_time FROM attendance WHERE context_type='live_class' AND context_id=$class_id AND user_id=$sid LIMIT 1")->fetch_assoc();
            if (!$exists) {
                $stmtLa = $conn->prepare("INSERT INTO attendance (context_type, context_id, user_id, att_date, status, join_time, percentage, attention_state) VALUES ('live_class', ?, ?, ?, 'present', ?, 100, 'Present')");
                if ($stmtLa) {
                    $stmtLa->bind_param('iiss', $class_id, $sid, $today, $nowIst);
                    $stmtLa->execute();
                    $stmtLa->close();
                }
            } elseif (!$exists['join_time']) {
                $conn->query("UPDATE attendance SET join_time='$nowIst', status='present', percentage=IF(percentage IS NULL OR percentage=0, 100, percentage), attention_state=COALESCE(attention_state, 'Present') WHERE id={$exists['id']}");
            }

            // Also automatically mark today's daily batch attendance as Present if not already marked
            if ($bid > 0) {
                $attChk = $conn->query("SELECT id FROM attendance WHERE context_type='batch_daily' AND context_id=$bid AND user_id=$sid AND att_date='$today' LIMIT 1");
                if ($attChk && $attChk->num_rows === 0) {
                    $autoRemark = 'Auto-marked from Live Class: ' . (string)($lc['title'] ?? 'Live Class');
                    $stmtAtt = $conn->prepare("INSERT INTO attendance (context_type, context_id, user_id, att_date, status, marked_by, remarks) VALUES ('batch_daily', ?, ?, ?, 'present', ?, ?)");
                    if ($stmtAtt) {
                        $stmtAtt->bind_param('iisis', $bid, $sid, $today, $uid, $autoRemark);
                        $stmtAtt->execute();
                        $stmtAtt->close();
                    }
                }
            }
            // Mark live_class notifications as read once student enters the classroom
            $conn->query("UPDATE communications SET is_read = 1 WHERE channel_type='notification' AND target_id = $uid AND sub_type = 'live_class' AND is_read = 0");
        }

        // Mark class as live if teacher starts it and notify students + parents
        if ($role === 'teacher') {
            $tid = getTeacherId($conn, $uid);
            if ($lc['teacher_id'] == $tid) {
                $wasNotLive = (($lc['status'] ?? '') !== 'live');
                $nowIst = date('Y-m-d H:i:s');
                $conn->query("UPDATE sessions SET status='live', start_time=IFNULL(start_time,'$nowIst') WHERE id=$class_id");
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
        $conn->query("DELETE FROM webrtc_signals WHERE session_id=$class_id AND signal_type='peer_ping' AND from_user=$uid");
        
        if ($role === 'student') {
            $sid = getStudentId($conn, $uid);
            if ($sid) {
                $lc = getClass($conn, $class_id);
                if ($lc) {
                    // Calculate duration and percentage
                    $attn = $conn->query("SELECT * FROM attendance WHERE context_type='live_class' AND context_id=$class_id AND user_id=$sid LIMIT 1")->fetch_assoc();
                    if ($attn && $attn['join_time'] && !$attn['leave_time']) {
                        $nowIst = date('Y-m-d H:i:s');
                        $duration_secs = max(0, time() - strtotime($attn['join_time']));
                        $class_duration_secs = $lc['duration_minutes'] * 60;
                        $pct = $class_duration_secs > 0 ? round(min(100, ($duration_secs / $class_duration_secs) * 100), 2) : 0;
                        $conn->query("UPDATE attendance SET leave_time='$nowIst', duration=$duration_secs, percentage=$pct WHERE id={$attn['id']}");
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
        $conn->query("DELETE FROM webrtc_signals WHERE session_id=$class_id");

        $tid = getTeacherId($conn, $uid);
        $lc = getClass($conn, $class_id);
        if ($lc && $lc['teacher_id'] == $tid) {
            $nowIst = date('Y-m-d H:i:s');
            $conn->query("UPDATE sessions SET status='ended', end_time='$nowIst' WHERE id=$class_id AND session_type='live_class'");
            // Finalize attendance for any students still in class
            $remaining = $conn->query("SELECT * FROM attendance WHERE context_type='live_class' AND context_id=$class_id AND leave_time IS NULL AND join_time IS NOT NULL");
            $class_duration_secs = $lc['duration_minutes'] * 60;
            while ($a = $remaining->fetch_assoc()) {
                $dur = max(0, time() - strtotime($a['join_time']));
                $pct = $class_duration_secs > 0 ? round(min(100, ($dur / $class_duration_secs) * 100), 2) : 100;
                $conn->query("UPDATE attendance SET leave_time='$nowIst', duration=$dur, percentage=$pct WHERE id={$a['id']}");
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
        $stmt = $conn->prepare("INSERT INTO communications (channel_type, target_id, sender_id, body) VALUES ('session_chat', ?, ?, ?)");
        $insId = 0;
        if ($stmt) {
            $stmt->bind_param('iis', $class_id, $uid, $message);
            $stmt->execute();
            $insId = (int)$conn->insert_id;
            $stmt->close();
        }
        echo json_encode(['success' => true, 'id' => $insId]);
        break;

    // ----------------------------------------------------------------
    // GET CHAT MESSAGES (polling)
    // ----------------------------------------------------------------
    case 'get_chat':
        $since_id = (int)($_POST['since_id'] ?? $_GET['since_id'] ?? 0);
        $msgs = $conn->query("
            SELECT lm.id, lm.body AS message, lm.created_at, u.name, u.role
            FROM communications lm
            JOIN users u ON lm.sender_id=u.id
            WHERE lm.channel_type='session_chat' AND lm.target_id=$class_id AND lm.id > $since_id
            ORDER BY lm.id ASC
            LIMIT 50
        ");
        $data = [];
        if ($msgs) {
            while ($m = $msgs->fetch_assoc()) $data[] = $m;
        }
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
            SELECT la.user_id, la.attention_score, la.attention_state, la.drowsy_alerts, la.absent_alerts
            FROM attendance la
            WHERE la.context_type='live_class' AND la.context_id = $class_id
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

        // Use WebRTC peer pings in webrtc_signals for real-time accurate participant list
        $parts = $conn->query("
            SELECT wp.from_user AS user_id, wp.signal_data
            FROM webrtc_signals wp
            WHERE wp.session_id=$class_id AND wp.signal_type='peer_ping'
            ORDER BY wp.last_ping ASC
        ");
        $data = [];
        $seen = [];
        if ($parts) {
            while ($p = $parts->fetch_assoc()) {
                $pUid = (int)$p['user_id'];
                if (isset($seen[$pUid])) continue;
                $seen[$pUid] = true;
                $meta = json_decode($p['signal_data'] ?? '', true) ?: [];
                $item = ['user_id' => $pUid, 'name' => $meta['user_name'] ?? 'User', 'role' => $meta['user_role'] ?? 'student'];
                if (isset($attnMap[$pUid])) {
                    $item = array_merge($item, $attnMap[$pUid]);
                }
                $data[] = $item;
            }
        }
        // Fallback: if no WebRTC peers, get from attendance table
        if (empty($data)) {
            $parts = $conn->query("
                SELECT u.id AS user_id, u.name, u.role
                FROM attendance la
                JOIN users u ON la.user_id=u.id
                WHERE la.context_type='live_class' AND la.context_id=$class_id AND la.leave_time IS NULL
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
            $tc = $conn->query("SELECT u.id AS user_id, u.name FROM sessions lc JOIN users u ON lc.teacher_id=u.id WHERE lc.id=$class_id");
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

        $chk = $conn->query("SELECT id FROM attendance WHERE context_type='live_class' AND context_id=$class_id AND user_id=$sid LIMIT 1");
        if (!$chk || $chk->num_rows === 0) {
            $today = date('Y-m-d');
            $conn->query("INSERT INTO attendance (context_type, context_id, user_id, att_date, status, join_time) VALUES ('live_class', $class_id, $sid, '$today', 'present', NOW())");
        }
        $stmt = $conn->prepare("UPDATE attendance SET attention_score=?, attention_state=?, drowsy_alerts=?, absent_alerts=?, attention_updated_at=NOW() WHERE context_type='live_class' AND context_id=? AND user_id=?");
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

            $curRow = $conn->query("SELECT recording_url, recordings_json FROM sessions WHERE id=$class_id")->fetch_assoc();
            $recs = (!empty($curRow['recordings_json'])) ? (json_decode($curRow['recordings_json'], true) ?: []) : [];

            // If this is Part 1 of a new recording session, clean up previous recordings from older runs
            if ($part_number === 1) {
                foreach ($recs as $old) {
                    if (!empty($old['file_path']) && $old['file_path'] !== $db_path) {
                        $oldFile = __DIR__ . '/../' . $old['file_path'];
                        if (file_exists($oldFile)) @unlink($oldFile);
                    }
                }
                if (!empty($curRow['recording_url']) && $curRow['recording_url'] !== $db_path) {
                    $oldPrimary = __DIR__ . '/../' . $curRow['recording_url'];
                    if (file_exists($oldPrimary)) @unlink($oldPrimary);
                }
                $recs = [];
            }

            $recs[] = [
                'id'         => count($recs) + 1,
                'file_path'  => $db_path,
                'file_size'  => (int)$size,
                'created_at' => date('Y-m-d H:i:s'),
            ];
            $recsJson = json_encode($recs);
            $newPrimary = ($part_number === 1) ? $db_path : (string)($curRow['recording_url'] ?: $db_path);
            $stmtRec = $conn->prepare("UPDATE sessions SET recordings_json=?, recording_url=? WHERE id=?");
            if ($stmtRec) {
                $stmtRec->bind_param('ssi', $recsJson, $newPrimary, $class_id);
                $stmtRec->execute();
                $stmtRec->close();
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

            $curRow = $conn->query("SELECT recordings_json FROM sessions WHERE id=$class_id")->fetch_assoc();
            $recs = (!empty($curRow['recordings_json'])) ? (json_decode($curRow['recordings_json'], true) ?: []) : [];
            $recs[] = [
                'id'         => count($recs) + 1,
                'file_path'  => $db_path,
                'file_size'  => (int)$size,
                'created_at' => date('Y-m-d H:i:s'),
            ];
            $recsJson = json_encode($recs);
            $stmtRec = $conn->prepare("UPDATE sessions SET recordings_json=?, recording_url=? WHERE id=?");
            if ($stmtRec) {
                $stmtRec->bind_param('ssi', $recsJson, $db_path, $class_id);
                $stmtRec->execute();
                $stmtRec->close();
            }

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
        $question = trim($_POST['question'] ?? '');
        if (!$question || !$sid) { echo json_encode(['success' => false, 'msg' => 'Question required']); exit; }
        $stmt = $conn->prepare("INSERT INTO communications (channel_type, target_id, parent_id, sender_id, body) VALUES ('live_doubt', ?, 0, ?, ?)");
        $insId = 0;
        if ($stmt) {
            $stmt->bind_param('iis', $class_id, $sid, $question);
            $stmt->execute();
            $insId = (int)$conn->insert_id;
            $stmt->close();
        }
        echo json_encode(['success' => true, 'id' => $insId]);
        break;

    // ----------------------------------------------------------------
    // GET DOUBTS for a class
    // ----------------------------------------------------------------
    case 'get_doubts':
        $doubts = $conn->query("
            SELECT ld.id, ld.body AS question, ld.created_at, u.name as student_name
            FROM communications ld
            JOIN users u ON ld.sender_id=u.id
            WHERE ld.channel_type='live_doubt' AND ld.target_id=$class_id AND (ld.parent_id IS NULL OR ld.parent_id=0)
            ORDER BY ld.created_at DESC
        ");
        $data = [];
        if ($doubts) {
            while ($d = $doubts->fetch_assoc()) {
                // Get replies
                $replies = $conn->query("SELECT ldr.body AS reply, ldr.created_at, u.name FROM communications ldr JOIN users u ON ldr.sender_id=u.id WHERE ldr.channel_type='live_doubt' AND ldr.parent_id={$d['id']} ORDER BY ldr.created_at ASC");
                $d['replies'] = [];
                if ($replies) {
                    while ($r = $replies->fetch_assoc()) $d['replies'][] = $r;
                }
                $data[] = $d;
            }
        }
        echo json_encode(['success' => true, 'doubts' => $data]);
        break;

    // ----------------------------------------------------------------
    // REPLY TO DOUBT (teacher only)
    // ----------------------------------------------------------------
    case 'reply_doubt':
        $doubt_id = (int)($_POST['doubt_id'] ?? 0);
        $reply    = trim($_POST['reply'] ?? '');
        if (!$doubt_id || !$reply) { echo json_encode(['success' => false]); exit; }
        $stmt = $conn->prepare("INSERT INTO communications (channel_type, target_id, parent_id, sender_id, body) VALUES ('live_doubt', ?, ?, ?, ?)");
        if ($stmt) {
            $stmt->bind_param('iiis', $class_id, $doubt_id, $uid, $reply);
            $stmt->execute();
            $stmt->close();
        }
        echo json_encode(['success' => true]);
        break;

    // ----------------------------------------------------------------
    // WebRTC: PING & REGISTER PEER
    // ----------------------------------------------------------------
    case 'webrtc_ping':
        if (!$class_id) { echo json_encode(['success' => false, 'msg' => 'Class ID required']); exit; }
        
        $peerKey  = $class_id . '_' . $uid;
        $peerJson = json_encode(['user_name' => $_SESSION['name'] ?? 'User', 'user_role' => $_SESSION['role'] ?? 'student']);
        
        // Register/update active presence
        $stmt = $conn->prepare("
            INSERT INTO webrtc_signals (session_id, from_user, to_user, signal_type, peer_key, signal_data, last_ping)
            VALUES (?, ?, 0, 'peer_ping', ?, ?, NOW())
            ON DUPLICATE KEY UPDATE last_ping=NOW(), signal_data=VALUES(signal_data)
        ");
        if ($stmt) {
            $stmt->bind_param('iiss', $class_id, $uid, $peerKey, $peerJson);
            $stmt->execute();
            $stmt->close();
        }
        
        // Prune stale peers (no ping in last 12 seconds)
        $conn->query("DELETE FROM webrtc_signals WHERE signal_type='peer_ping' AND last_ping < DATE_SUB(NOW(), INTERVAL 12 SECOND)");
        
        // Fetch all other active peers in this room
        $peers_res = $conn->query("
            SELECT from_user AS user_id, signal_data
            FROM webrtc_signals
            WHERE session_id=$class_id AND signal_type='peer_ping' AND from_user != $uid
        ");
        
        $active_peers = [];
        if ($peers_res) {
            while ($row = $peers_res->fetch_assoc()) {
                $meta = json_decode($row['signal_data'] ?? '', true) ?: [];
                $active_peers[] = [
                    'user_id'   => (int)$row['user_id'],
                    'user_name' => $meta['user_name'] ?? 'User',
                    'user_role' => $meta['user_role'] ?? 'student'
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
        
        $stmt = $conn->prepare("
            INSERT INTO webrtc_signals (session_id, from_user, to_user, signal_type, peer_key, signal_data, is_read)
            VALUES (?, ?, ?, ?, NULL, ?, 0)
        ");
        if ($stmt) {
            $stmt->bind_param('iiiss', $class_id, $uid, $to_user, $signal_type, $signal_data);
            $stmt->execute();
            $stmt->close();
        }
        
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
            WHERE session_id=$class_id AND to_user=$uid AND signal_type != 'peer_ping' AND is_read=0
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
            $conn->query("DELETE FROM webrtc_signals WHERE signal_type != 'peer_ping' AND created_at < DATE_SUB(NOW(), INTERVAL 30 MINUTE)");
        }
        
        echo json_encode(['success' => true, 'signals' => $signals]);
        break;

    default:
        echo json_encode(['success' => false, 'msg' => 'Unknown action']);
}
