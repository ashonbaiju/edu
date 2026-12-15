<?php
session_start();

// Load config first to get the correct BASE_URL definition
require_once __DIR__ . '/../config/db.php';

// Ensure BASE_URL is defined (fallback just in case)
if (!defined('BASE_URL')) {
    define('BASE_URL', '/project/');
}

// ── Self-contained EduBot AI API (bypasses InfinityFree standalone endpoint blocking) ──
if (isset($_POST['action']) && $_POST['action'] === 'edubot_chat') {
    require_once __DIR__ . '/ai_engine.php';
    header('Content-Type: application/json; charset=UTF-8');
    header('Access-Control-Allow-Origin: *');

    $message = trim($_POST['message'] ?? '');
    $rawContext = $_POST['context'] ?? null;
    if (!empty($_POST['context_b64'])) {
        $decoded = @base64_decode($_POST['context_b64']);
        if ($decoded) {
            $rawContext = json_decode($decoded, true) ?: $rawContext;
        }
    }
    if (is_string($rawContext)) {
        $rawContext = json_decode($rawContext, true) ?: [];
    }
    $context = is_array($rawContext) ? $rawContext : [];

    if ($message === '') {
        echo json_encode(['success' => false, 'msg' => 'Message is required.']);
        exit;
    }

    $userId = (int)($_SESSION['user_id'] ?? 0);
    $userRole = $_SESSION['role'] ?? 'guest';
    $userName = $_SESSION['name'] ?? 'Guest';

    $response = executeAiChat($message, $context, $userRole, $userName, $conn ?? null, $userId);
    echo json_encode($response);
    exit;
}

// ── Self-contained Global Search API (POST to active page bypasses InfinityFree proxy blocks) ──
if (isset($_POST['action']) && $_POST['action'] === 'global_search') {
    header('Content-Type: application/json; charset=UTF-8');
    if (!isset($_SESSION['user_id']) || !$conn || $conn->connect_error) {
        echo json_encode([]);
        exit;
    }
    require_once __DIR__ . '/search_helper.php';
    $q = (string)($_POST['q'] ?? '');
    echo json_encode(performGlobalSearch($conn, $q, (string)($_SESSION['role'] ?? ''), (int)$_SESSION['user_id']));
    exit;
}

// ── Self-contained Notification API (POST to active page bypasses InfinityFree proxy blocks) ──
if (isset($_POST['action']) && in_array($_POST['action'], ['notif_count', 'notif_list', 'notif_mark_read', 'notif_mark_one'], true)) {
    header('Content-Type: application/json; charset=UTF-8');
    if (!isset($_SESSION['user_id']) || !$conn || $conn->connect_error) {
        echo json_encode($_POST['action'] === 'notif_list' ? [] : ['count' => 0, 'success' => false]);
        exit;
    }
    require_once __DIR__ . '/notification_helper.php';
    ensureNotificationsTable($conn);
    $nUid = (int)$_SESSION['user_id'];
    $nRole = (string)($_SESSION['role'] ?? '');
    $nChild = (int)($_SESSION['active_child'] ?? 0);

    if ($_POST['action'] === 'notif_count') {
        $r = $conn->query("SELECT COUNT(*) as c FROM communications WHERE channel_type='notification' AND target_id=$nUid AND is_read=0");
        $sidebarCounts = getSidebarMenuCounts($conn, $nRole, $nUid, $nChild);
        echo json_encode([
            'count' => $r ? (int)$r->fetch_assoc()['c'] : 0,
            'sidebar_counts' => $sidebarCounts,
        ]);
    } elseif ($_POST['action'] === 'notif_list') {
        $data = [];
        $r = $conn->query("SELECT id, target_id AS user_id, title, body AS message, sub_type AS type, is_read, created_at FROM communications WHERE channel_type='notification' AND target_id=$nUid AND is_read=0 ORDER BY id DESC LIMIT 20");
        if ($r) {
            while ($row = $r->fetch_assoc()) $data[] = $row;
        }
        echo json_encode($data);
    } elseif ($_POST['action'] === 'notif_mark_one') {
        $nid = (int)($_POST['notif_id'] ?? 0);
        if ($nid > 0) {
            $stmt = $conn->prepare("UPDATE communications SET is_read=1 WHERE id=? AND channel_type='notification' AND target_id=?");
            if ($stmt) {
                $stmt->bind_param('ii', $nid, $nUid);
                $stmt->execute();
                $stmt->close();
            }
        }
        $r = $conn->query("SELECT COUNT(*) as c FROM communications WHERE channel_type='notification' AND target_id=$nUid AND is_read=0");
        $sidebarCounts = getSidebarMenuCounts($conn, $nRole, $nUid, $nChild);
        echo json_encode([
            'success' => true,
            'count' => $r ? (int)$r->fetch_assoc()['c'] : 0,
            'sidebar_counts' => $sidebarCounts,
        ]);
    } else {
        $conn->query("UPDATE communications SET is_read=1 WHERE channel_type='notification' AND target_id=$nUid");
        $sidebarCounts = getSidebarMenuCounts($conn, $nRole, $nUid, $nChild);
        echo json_encode([
            'success' => true,
            'count' => 0,
            'sidebar_counts' => $sidebarCounts,
        ]);
    }
    exit;
}

function isLoggedIn() {
    return isset($_SESSION['user_id']);
}

function requireLogin() {
    if (!isLoggedIn()) {
        header('Location: ' . BASE_URL . 'login.php');
        exit;
    }
}

function requireRole($role) {
    requireLogin();
    if ($_SESSION['role'] !== $role) {
        header('Location: ' . BASE_URL . 'unauthorized.php');
        exit;
    }
}

function isAdmin() { return isset($_SESSION['role']) && $_SESSION['role'] === 'admin'; }
function isTeacher() { return isset($_SESSION['role']) && $_SESSION['role'] === 'teacher'; }
function isStudent() { return isset($_SESSION['role']) && $_SESSION['role'] === 'student'; }
function isParent() { return isset($_SESSION['role']) && $_SESSION['role'] === 'parent'; }

function redirectByRole() {
    if (!isset($_SESSION['role'])) {
        header('Location: ' . BASE_URL . 'login.php');
        exit;
    }
    switch ($_SESSION['role']) {
        case 'admin':
            header('Location: ' . BASE_URL . 'admin/dashboard.php');
            break;
        case 'teacher':
            header('Location: ' . BASE_URL . 'teacher/dashboard.php');
            break;
        case 'student':
            header('Location: ' . BASE_URL . 'student/dashboard.php');
            break;
        case 'parent':
            header('Location: ' . BASE_URL . 'parent/dashboard.php');
            break;
        default:
            header('Location: ' . BASE_URL . 'login.php');
            break;
    }
    exit;
}

/**
 * Render an uploaded user avatar or a clean initial-based placeholder (never external random photos).
 */
function renderAvatar($avatar, $name = '', $size = 36, $extraClass = '', $extraStyle = '') {
    $size = (int)$size;
    $hasFile = !empty($avatar) && is_file(__DIR__ . '/../uploads/avatars/' . $avatar);
    $clsAttr = $extraClass ? ' class="' . htmlspecialchars($extraClass, ENT_QUOTES, 'UTF-8') . '"' : '';
    $altName = htmlspecialchars($name ?: 'User', ENT_QUOTES, 'UTF-8');

    if ($hasFile) {
        $src = htmlspecialchars(BASE_URL . 'uploads/avatars/' . $avatar, ENT_QUOTES, 'UTF-8');
        $style = "width:{$size}px;height:{$size}px;border-radius:50%;object-fit:cover;flex-shrink:0;{$extraStyle}";
        return "<img src=\"{$src}\" alt=\"{$altName}\"{$clsAttr} style=\"{$style}\">";
    }

    $trimmed = trim((string)$name);
    $initial = $trimmed !== '' ? strtoupper(mb_substr($trimmed, 0, 1)) : 'U';
    $fontSize = max(11, (int)round($size * 0.42));
    $initCls = trim('avatar-initial ' . $extraClass);
    $style = "width:{$size}px;height:{$size}px;font-size:{$fontSize}px;{$extraStyle}";
    return "<span class=\"" . htmlspecialchars($initCls, ENT_QUOTES, 'UTF-8') . "\" style=\"{$style}\" aria-label=\"{$altName}\">" . htmlspecialchars($initial, ENT_QUOTES, 'UTF-8') . "</span>";
}

/**
 * Process optional avatar upload and persist filename on users table.
 */
function handleAvatarUpload($conn, $uid) {
    if (empty($_FILES['avatar']['name'])) {
        return null;
    }
    $ext = strtolower(pathinfo($_FILES['avatar']['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'])) {
        return null;
    }
    $dir = __DIR__ . '/../uploads/avatars';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $fname = 'avatar_' . (int)$uid . '.' . $ext;
    if (move_uploaded_file($_FILES['avatar']['tmp_name'], $dir . '/' . $fname)) {
        $safeName = $conn->real_escape_string($fname);
        $conn->query("UPDATE users SET avatar='$safeName' WHERE id=" . (int)$uid);
        $_SESSION['avatar'] = $fname;
        return $fname;
    }
    return null;
}

/**
 * Render editable profile avatar picker (uploaded image or initial placeholder, with live upload preview).
 */
function renderProfileAvatarPicker($avatar, $name = '', $size = 88) {
    $size = (int)$size;
    $hasFile = !empty($avatar) && is_file(__DIR__ . '/../uploads/avatars/' . $avatar);
    $src = $hasFile ? htmlspecialchars(BASE_URL . 'uploads/avatars/' . $avatar, ENT_QUOTES, 'UTF-8') : '';
    $trimmed = trim((string)$name);
    $initial = htmlspecialchars($trimmed !== '' ? strtoupper(mb_substr($trimmed, 0, 1)) : 'U', ENT_QUOTES, 'UTF-8');
    $fontSize = max(16, (int)round($size * 0.4));
    $imgDisplay = $hasFile ? 'block' : 'none';
    $phDisplay = $hasFile ? 'none' : 'inline-flex';

    return '<div style="position:relative;">'
        . '<img src="' . $src . '" id="avatar-preview" alt="' . htmlspecialchars($name ?: 'Avatar', ENT_QUOTES, 'UTF-8') . '" '
        . 'style="width:' . $size . 'px;height:' . $size . 'px;border-radius:50%;object-fit:cover;box-shadow:var(--neu-md);display:' . $imgDisplay . ';">'
        . '<span id="avatar-placeholder" class="avatar-initial" style="width:' . $size . 'px;height:' . $size . 'px;font-size:' . $fontSize . 'px;box-shadow:var(--neu-md);display:' . $phDisplay . ';">' . $initial . '</span>'
        . '<label for="avatar-input" style="position:absolute;bottom:0;right:0;width:28px;height:28px;border-radius:50%;background:var(--primary);color:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;font-size:0.75rem;box-shadow:2px 2px 6px rgba(0,0,0,0.2);">'
        . '<i class="fa-solid fa-camera"></i></label>'
        . '<input type="file" id="avatar-input" name="avatar" accept="image/*" style="display:none;" onchange="previewAvatar(this)">'
        . '</div>'
        . '<script>function previewAvatar(input){if(input.files&&input.files[0]){const r=new FileReader();r.onload=e=>{const img=document.getElementById("avatar-preview");img.src=e.target.result;img.style.display="block";const ph=document.getElementById("avatar-placeholder");if(ph)ph.style.display="none";};r.readAsDataURL(input.files[0]);}}</script>';
}
?>
