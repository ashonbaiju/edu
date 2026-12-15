<?php
/**
 * chat.php - Unified Messaging API (POST only)
 * POST action=send → sends message
 * POST action=fetch → fetches messages
 * Uses POST only to avoid InfinityFree blocking GET with query params.
 */
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

if (!isLoggedIn()) {
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'error' => 'not_logged_in']);
    exit;
}

$me = $_SESSION['user_id'];

function jsonOut($data) { header('Content-Type: application/json'); echo json_encode($data); exit; }
function errorOut($msg) { header('Content-Type: application/json'); echo json_encode(['success' => false, 'error' => $msg]); exit; }

$action = $_POST['action'] ?? '';

// ── FETCH MESSAGES ──
if ($action === 'fetch') {
    $with = (int)($_POST['with'] ?? 0);
    $batch_id = (int)($_POST['batch_id'] ?? 0);
    
    if (!$with && !$batch_id) {
        jsonOut(['error' => 'missing_recipient_or_batch']);
    }
    
    if ($with) {
        $conn->query("UPDATE communications SET is_read = 1 WHERE channel_type = 'dm' AND sender_id = $with AND target_id = $me");
        $sql = "SELECT m.*, m.target_id AS receiver_id, m.body AS message, m.created_at AS sent_at, u.name as sender_name 
                FROM communications m JOIN users u ON m.sender_id = u.id 
                WHERE m.channel_type = 'dm' AND ((m.sender_id = $me AND m.target_id = $with) 
                   OR (m.sender_id = $with AND m.target_id = $me)) 
                ORDER BY m.created_at ASC";
    } else {
        $sql = "SELECT m.*, m.target_id AS batch_id, m.body AS message, m.created_at AS sent_at, u.name as sender_name 
                FROM communications m JOIN users u ON m.sender_id = u.id 
                WHERE m.channel_type = 'batch_chat' AND m.target_id = $batch_id ORDER BY m.created_at ASC";
    }
    
    $res = $conn->query($sql);
    $chat_data = [];
    if ($res) {
        while ($row = $res->fetch_assoc()) {
            $chat_data[] = [
                'id' => $row['id'],
                'sender_id' => $row['sender_id'],
                'sender_name' => $row['sender_name'],
                'message' => $row['message'],
                'sent_at' => date('h:i A', strtotime($row['sent_at'])),
                'is_me' => ($row['sender_id'] == $me)
            ];
        }
    }
    jsonOut($chat_data);
}

// ── SEND MESSAGE ──
$receiver = (int)($_POST['receiver_id'] ?? 0);
$batch_id = (int)($_POST['batch_id'] ?? 0);
$text     = trim($_POST['message'] ?? '');

if (($receiver || $batch_id) && !empty($text)) {
    if ($batch_id) {
        $stmt = $conn->prepare("INSERT INTO communications (channel_type, sender_id, target_id, body) VALUES ('batch_chat', ?, ?, ?)");
        if (!$stmt) { errorOut('Prepare failed: ' . $conn->error); }
        $stmt->bind_param('iis', $me, $batch_id, $text);
    } else {
        $stmt = $conn->prepare("INSERT INTO communications (channel_type, sender_id, target_id, body) VALUES ('dm', ?, ?, ?)");
        if (!$stmt) { errorOut('Prepare failed: ' . $conn->error); }
        $stmt->bind_param('iis', $me, $receiver, $text);
    }
    
    if ($stmt->execute()) {
        require_once __DIR__ . '/includes/notification_helper.php';
        notifyNewMessage($conn, (int)$me, (string)($_SESSION['name'] ?? 'User'), $receiver, $batch_id, $text);
        jsonOut(['success' => true]);
    } else {
        jsonOut(['success' => false, 'error' => $stmt->error]);
    }
}

jsonOut(['success' => false, 'error' => 'invalid_request']);
