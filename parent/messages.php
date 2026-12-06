<?php
/** Parent — Messages (Live Two-Pane Chat UI matching Teacher & Student portals) */
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/auth.php';
requireRole('parent');

// Ensure messages table schema supports group/DM nullable receiver_id cleanly
$colCheck = $conn->query("SELECT COLUMN_NAME, IS_NULLABLE FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'messages' AND COLUMN_NAME IN ('batch_id', 'receiver_id')");
$hasBatchId = false;
$receiverNullable = false;
if ($colCheck) {
    while ($col = $colCheck->fetch_assoc()) {
        if ($col['COLUMN_NAME'] === 'batch_id') $hasBatchId = true;
        if ($col['COLUMN_NAME'] === 'receiver_id' && strtoupper($col['IS_NULLABLE']) === 'YES') $receiverNullable = true;
    }
}
if (!$hasBatchId) {
    $conn->query("ALTER TABLE messages ADD COLUMN batch_id INT(11) DEFAULT NULL AFTER receiver_id");
}
if (!$receiverNullable) {
    $conn->query("ALTER TABLE messages MODIFY COLUMN receiver_id INT(11) DEFAULT NULL");
}

// ── Self-contained Chat API (InfinityFree-compatible) ──
$action = $_POST['action'] ?? '';
if ($action === 'fetch' || $action === 'send') {
    $me = (int)$_SESSION['user_id'];
    header('Content-Type: application/json');
    require_once __DIR__ . '/../includes/notification_helper.php';

    if ($action === 'fetch') {
        $with = (int)($_POST['with'] ?? 0);
        if (!$with) { echo json_encode(['error' => 'missing']); exit; }

        $conn->query("UPDATE messages SET is_read = 1 WHERE sender_id = $with AND receiver_id = $me");
        markMessageNotificationsRead($conn, $me, $with, 0);

        $stmt = $conn->prepare("
            SELECT m.id, m.sender_id, u.name AS sender_name, m.message, m.sent_at
            FROM messages m
            JOIN users u ON m.sender_id = u.id
            WHERE (m.sender_id = ? AND m.receiver_id = ?) OR (m.sender_id = ? AND m.receiver_id = ?)
            ORDER BY m.sent_at ASC, m.id ASC
        ");
        $data = [];
        if ($stmt && $stmt->bind_param('iiii', $me, $with, $with, $me) && $stmt->execute()) {
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $data[] = [
                    'id'          => (int)$row['id'],
                    'sender_id'   => (int)$row['sender_id'],
                    'sender_name' => $row['sender_name'],
                    'message'     => $row['message'],
                    'sent_at'     => date('h:i A', strtotime($row['sent_at'])),
                    'is_me'       => ((int)$row['sender_id'] === $me),
                ];
            }
            $stmt->close();
        }
        echo json_encode($data);
        exit;
    }

    if ($action === 'send') {
        $receiver = (int)($_POST['receiver_id'] ?? 0);
        $text = trim((string)($_POST['message'] ?? ''));
        if ($receiver > 0 && $text !== '') {
            $stmt = $conn->prepare("INSERT INTO messages (sender_id, receiver_id, message) VALUES (?, ?, ?)");
            if ($stmt && $stmt->bind_param('iis', $me, $receiver, $text) && $stmt->execute()) {
                notifyNewMessage($conn, $me, (string)($_SESSION['name'] ?? 'Parent'), $receiver, 0, $text);
                $stmt->close();
                echo json_encode(['success' => true]);
                exit;
            }
            if ($stmt) $stmt->close();
        }
        echo json_encode(['success' => false, 'error' => 'failed']);
        exit;
    }
}

require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/_parent_helper.php';

$me   = (int)$_SESSION['user_id'];
$with = (int)($_GET['with'] ?? 0);

// Fetch Teachers of the active child's batches + Admins + anyone who has chatted with this parent
$contacts = $conn->query("
    SELECT DISTINCT u.id, u.name, u.role, u.avatar,
           (SELECT COUNT(*) FROM messages WHERE sender_id = u.id AND receiver_id = $me AND is_read = 0) AS unread
    FROM users u
    WHERE u.id != $me AND u.status = 'active'
      AND (
          u.role = 'admin'
          OR u.id IN (
              SELECT t.user_id
              FROM batch_students bs
              JOIN batches b ON bs.batch_id = b.id
              JOIN teachers t ON b.teacher_id = t.id
              WHERE bs.student_id = $sid
          )
          OR u.id IN (SELECT sender_id FROM messages WHERE receiver_id = $me AND sender_id IS NOT NULL)
          OR u.id IN (SELECT receiver_id FROM messages WHERE sender_id = $me AND receiver_id IS NOT NULL)
      )
    ORDER BY (unread > 0) DESC, FIELD(u.role, 'teacher', 'admin', 'student', 'parent'), u.name ASC
");

$chat_user     = null;
$chat_title    = 'Select a Chat';
$chat_subtitle = 'Chat with Teachers or Admin';

if ($with > 0) {
    $chat_user = $conn->query("SELECT id, name, role, avatar FROM users WHERE id = $with LIMIT 1")->fetch_assoc();
    if ($chat_user) {
        $chat_title    = $chat_user['name'];
        $chat_subtitle = ucfirst($chat_user['role']);
    } else {
        $with = 0;
    }
}
?>
<style>
@media (max-width: 768px) {
    .chat-container { grid-template-columns: 1fr !important; }
    .contact-list { display: <?= $with ? 'none' : 'block' ?> !important; }
    .chat-area { display: <?= $with ? 'flex' : 'none' ?> !important; }
}
.chat-msg {
    max-width: 72%;
    padding: 10px 14px;
    border-radius: 18px;
    font-size: 0.88rem;
    box-shadow: var(--neu-sm);
    margin-bottom: 2px;
    word-break: break-word;
}
.chat-msg.me {
    align-self: flex-end;
    background: var(--primary);
    color: #fff;
    border-bottom-right-radius: 4px;
}
.chat-msg.them {
    align-self: flex-start;
    background: var(--background);
    color: var(--text-primary);
    border-bottom-left-radius: 4px;
}
.chat-time { font-size: 0.65rem; opacity: 0.65; margin-top: 4px; text-align: right; }
.sidebar-chat-item { display:flex;align-items:center;gap:12px;padding:12px 16px;border-bottom:1px solid var(--shadow-dark);text-decoration:none;transition:background 0.2s; }
.sidebar-chat-item:hover { background:rgba(108,99,255,0.04); }
.active-chat { background:rgba(108,99,255,0.08) !important; border-left:4px solid var(--primary); }
</style>

<div class="page-header">
    <div>
        <h1>Messages</h1>
        <p>Chat directly with <?= htmlspecialchars($child_name) ?>'s teachers and school administration</p>
    </div>
</div>

<div class="chat-container" style="display:grid;grid-template-columns:300px 1fr;gap:20px;min-height:550px;">
    <!-- Contact List -->
    <div class="contact-list form-card" style="padding:0;overflow:hidden;display:flex;flex-direction:column;">
        <div style="flex:1;overflow-y:auto;">
            <div style="padding:14px 16px;background:rgba(0,0,0,0.02);font-size:0.75rem;font-weight:800;text-transform:uppercase;letter-spacing:1px;color:var(--text-secondary);">Teachers &amp; Admin</div>
            <?php if (!$contacts || $contacts->num_rows === 0): ?>
            <p class="empty-msg" style="padding:20px;">No teachers or contacts found.</p>
            <?php else: while ($c = $contacts->fetch_assoc()): ?>
            <a href="?with=<?= (int)$c['id'] ?>" class="sidebar-chat-item <?= $with === (int)$c['id'] ? 'active-chat' : '' ?>">
                <?= renderAvatar($c['avatar'] ?? '', $c['name'], 40) ?>
                <div style="flex:1;">
                    <strong style="font-size:0.88rem;color:var(--text-primary);"><?= htmlspecialchars($c['name']) ?></strong><br>
                    <small style="color:var(--text-secondary);"><?= ucfirst($c['role']) ?></small>
                </div>
                <?php if ((int)$c['unread'] > 0): ?>
                <span class="badge" style="background:var(--primary);color:#fff;font-size:0.72rem;"><?= (int)$c['unread'] ?></span>
                <?php endif; ?>
            </a>
            <?php endwhile; endif; ?>
        </div>
    </div>

    <!-- Chat Thread -->
    <div class="chat-area form-card" style="padding:0;display:flex;flex-direction:column;">
        <?php if ($with > 0): ?>
        <div style="padding:16px;border-bottom:1px solid var(--shadow-dark);display:flex;align-items:center;gap:12px;background:rgba(0,0,0,0.01);">
            <a href="messages.php" style="color:var(--text-secondary);"><i class="fa-solid fa-arrow-left"></i></a>
            <?= renderAvatar($chat_user['avatar'] ?? '', $chat_title, 40) ?>
            <div>
                <strong style="font-size:1rem;color:var(--text-primary);"><?= htmlspecialchars($chat_title) ?></strong><br>
                <small style="color:var(--text-secondary);"><?= htmlspecialchars($chat_subtitle) ?></small>
            </div>
        </div>

        <div id="chat-messages" style="flex:1;overflow-y:auto;padding:20px;display:flex;flex-direction:column;gap:14px;min-height:400px;max-height:500px;background:rgba(0,0,0,0.01);">
            <p class="empty-msg">Loading chat history...</p>
        </div>

        <form id="chat-form" style="padding:16px;border-top:1px solid var(--shadow-dark);display:flex;gap:10px;background:var(--background);">
            <input type="hidden" name="receiver_id" value="<?= $with ?>">
            <input type="text" name="message" id="message-input" class="form-control" placeholder="Type a message..." required style="flex:1;border-radius:25px;padding-left:20px;" autocomplete="off" autofocus>
            <button type="submit" class="btn btn-primary" style="width:45px;height:45px;border-radius:50%;padding:0;display:flex;align-items:center;justify-content:center;"><i class="fa-solid fa-paper-plane"></i></button>
        </form>

        <?php else: ?>
        <div style="display:flex;align-items:center;justify-content:center;flex:1;color:var(--text-secondary);flex-direction:column;gap:15px;min-height:450px;">
            <div style="width:100px;height:100px;border-radius:50%;background:rgba(108,99,255,0.05);display:flex;align-items:center;justify-content:center;margin-bottom:10px;">
                <i class="fa-solid fa-comments" style="font-size:3rem;color:var(--secondary);opacity:0.25;"></i>
            </div>
            <h3 style="color:var(--text-primary);">Your Messages</h3>
            <p style="max-width:300px;text-align:center;">Select a teacher or administrator from the list to view and reply to messages.</p>
        </div>
        <?php endif; ?>
    </div>
</div>

<script>
const chatId = "<?= $with ?>";
const chatBox = document.getElementById('chat-messages');

if (chatId && chatId !== "0") {
    fetchChat();
    setInterval(fetchChat, 3000);

    const chatForm = document.getElementById('chat-form');
    if (chatForm) {
        chatForm.onsubmit = function(e) {
            e.preventDefault();
            const msgInput = document.getElementById('message-input');
            const text = msgInput.value.trim();
            if (!text) return;

            const formData = new FormData(this);
            formData.append('action', 'send');
            fetch(window.location.href, { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    if (data.success) {
                        msgInput.value = '';
                        fetchChat();
                    }
                });
        };
    }
}

function fetchChat() {
    if (!chatId || chatId === "0" || !chatBox) return;
    fetch(window.location.href, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `action=fetch&with=${chatId}`
    })
    .then(res => res.json())
    .then(data => {
        if (!Array.isArray(data)) return;
        const isAtBottom = chatBox.scrollHeight - chatBox.scrollTop <= chatBox.clientHeight + 100;

        let html = '';
        if (data.length === 0) {
            html = '<p class="empty-msg">No messages here yet. Say hello!</p>';
        } else {
            data.forEach(m => {
                html += `
                <div style="display:flex;flex-direction:column;align-items:${m.is_me ? 'flex-end' : 'flex-start'}">
                    <div class="chat-msg ${m.is_me ? 'me' : 'them'}">
                        ${escapeHtml(m.message)}
                        <div class="chat-time">${escapeHtml(m.sent_at)}</div>
                    </div>
                </div>`;
            });
        }

        if (chatBox.innerHTML !== html) {
            chatBox.innerHTML = html;
            if (isAtBottom) chatBox.scrollTop = chatBox.scrollHeight;
        }
    });
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML.replace(/\n/g, '<br>');
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>
