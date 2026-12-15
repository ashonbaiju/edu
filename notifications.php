<?php
/**
 * All Notifications — Detailed History & Read/Unread Manager (All Roles)
 */
require_once __DIR__ . '/includes/auth.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/notification_helper.php';
requireLogin();
ensureNotificationsTable($conn);

$uid  = (int)$_SESSION['user_id'];
$role = (string)($_SESSION['role'] ?? 'student');

// Handle single read / mark all read / clear read actions before header output
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['notif_page_action'])) {
    $act = $_POST['notif_page_action'];
    if ($act === 'mark_one') {
        $nid = (int)($_POST['notif_id'] ?? 0);
        if ($nid > 0) {
            $stmt = $conn->prepare("UPDATE communications SET is_read=1 WHERE id=? AND channel_type='notification' AND target_id=?");
            if ($stmt) {
                $stmt->bind_param('ii', $nid, $uid);
                $stmt->execute();
                $stmt->close();
            }
        }
        $redir = trim((string)($_POST['redirect_to'] ?? ''));
        if ($redir !== '' && strpos($redir, BASE_URL) === 0) {
            header('Location: ' . $redir);
            exit;
        }
        header('Location: notifications.php?' . http_build_query(['status' => $_GET['status'] ?? 'all', 'type' => $_GET['type'] ?? 'all', 'q' => $_GET['q'] ?? '']));
        exit;
    } elseif ($act === 'mark_all') {
        $conn->query("UPDATE communications SET is_read=1 WHERE channel_type='notification' AND target_id=$uid");
        header('Location: notifications.php?msg=marked_all');
        exit;
    } elseif ($act === 'delete_read') {
        $conn->query("DELETE FROM communications WHERE channel_type='notification' AND target_id=$uid AND is_read=1");
        header('Location: notifications.php?msg=cleared_read');
        exit;
    }
}

require_once __DIR__ . '/includes/header.php';

$statusFilter = in_array($_GET['status'] ?? 'all', ['all', 'unread', 'read'], true) ? ($_GET['status'] ?? 'all') : 'all';
$typeFilter   = trim((string)($_GET['type'] ?? 'all'));
$search       = trim((string)($_GET['q'] ?? ''));

$totalAll    = safeCountQuery($conn, "SELECT COUNT(*) FROM communications WHERE channel_type='notification' AND target_id=$uid");
$totalUnread = safeCountQuery($conn, "SELECT COUNT(*) FROM communications WHERE channel_type='notification' AND target_id=$uid AND is_read=0");
$totalRead   = max(0, $totalAll - $totalUnread);

$where = ["channel_type = 'notification'", "target_id = $uid"];
if ($statusFilter === 'unread') {
    $where[] = "is_read = 0";
} elseif ($statusFilter === 'read') {
    $where[] = "is_read = 1";
}
if ($typeFilter !== '' && $typeFilter !== 'all') {
    $where[] = "sub_type = '" . $conn->real_escape_string($typeFilter) . "'";
}
$whereSql = implode(' AND ', $where);

$allNotifs = [];
$res = $conn->query("SELECT id, target_id AS user_id, title, body AS message, COALESCE(sub_type, 'info') AS type, is_read, created_at FROM communications WHERE $whereSql ORDER BY is_read ASC, id DESC LIMIT 200");
if ($res) {
    while ($row = $res->fetch_assoc()) {
        if ($search !== '') {
            $hay = strtolower(($row['title'] ?? '') . ' ' . ($row['message'] ?? '') . ' ' . ($row['type'] ?? ''));
            if (strpos($hay, strtolower($search)) === false) continue;
        }
        $allNotifs[] = $row;
    }
}

function getNotifTargetAndIcon(array $n, string $role): array
{
    $t = (string)($n['type'] ?? '');
    $title = (string)($n['title'] ?? '');
    $isMsg       = ($t === 'message') || (strpos($title, 'New Message') === 0);
    $isAssign    = ($t === 'assignment') || (strpos($title, 'Assignment') !== false);
    $isExam      = ($t === 'exam') || (strpos($title, 'New Exam') === 0) || (strpos($title, 'Exam Ready') === 0);
    $isResult    = ($t === 'result') || (strpos($title, 'Result Published') === 0);
    $isReq       = ($t === 'request') || (strpos($title, 'Batch Join Request') !== false);
    $isPtm       = ($t === 'ptm') || (strpos($title, 'PTM') !== false);
    $isPkg       = ($t === 'package') || (strpos($title, 'Package') !== false);
    $isLiveClass = ($t === 'live_class') || (strpos($title, 'Live Class') !== false);
    $isFee       = ($t === 'fee') || (strpos($title, 'Fee') !== false);
    $isSalary    = ($t === 'salary') || (strpos($title, 'Salary') !== false);

    $icon = $isMsg ? 'fa-comment-dots' : ($isAssign ? 'fa-pen-to-square' : ($isExam ? 'fa-file-pen' : ($isResult ? 'fa-trophy' : ($isReq ? 'fa-user-plus' : ($isPtm ? 'fa-handshake' : ($isPkg ? 'fa-box' : ($isLiveClass ? 'fa-video' : ($isFee ? 'fa-file-invoice-dollar' : ($isSalary ? 'fa-wallet' : 'fa-bell')))))))));
    $label = $isMsg ? 'Message' : ($isAssign ? 'Assignment' : ($isExam ? 'Exam' : ($isResult ? 'Result' : ($isReq ? 'Request' : ($isPtm ? 'PTM' : ($isPkg ? 'Package' : ($isLiveClass ? 'Live Class' : ($isFee ? 'Fee' : ($isSalary ? 'Salary' : 'General')))))))));

    $href = '';
    if ($isMsg) $href = BASE_URL . $role . '/messages.php';
    elseif ($isAssign) $href = BASE_URL . $role . '/assignments.php';
    elseif ($isExam) $href = BASE_URL . ($role === 'student' ? 'student/tests.php' : ($role === 'teacher' ? 'teacher/exams.php' : ($role === 'admin' ? 'admin/exams.php' : 'parent/results.php')));
    elseif ($isResult) $href = BASE_URL . ($role === 'student' ? 'student/results.php' : ($role === 'parent' ? 'parent/results.php' : ($role === 'teacher' ? 'teacher/exams.php?tab=results' : 'admin/exams.php?tab=results')));
    elseif ($isReq && $role === 'teacher') $href = BASE_URL . 'teacher/requests.php';
    elseif ($isPtm) $href = BASE_URL . ($role === 'teacher' ? 'teacher/ptm.php' : 'parent/ptm.php');
    elseif ($isPkg) $href = BASE_URL . ($role === 'parent' ? 'parent/packages.php' : 'student/classes.php?tab=packages');
    elseif ($isLiveClass) $href = BASE_URL . ($role === 'parent' ? 'parent/live-classes.php' : 'student/live-class.php');
    elseif ($isFee && ($role === 'parent' || $role === 'student')) $href = BASE_URL . $role . '/fees.php';
    elseif ($isSalary && $role === 'teacher') $href = BASE_URL . 'teacher/earnings.php';

    return ['icon' => $icon, 'label' => $label, 'href' => $href];
}

$msgBanner = '';
if (($_GET['msg'] ?? '') === 'marked_all') {
    $msgBanner = '<div class="alert alert-success"><i class="fa-solid fa-check-double"></i> All notifications marked as read.</div>';
} elseif (($_GET['msg'] ?? '') === 'cleared_read') {
    $msgBanner = '<div class="alert alert-info"><i class="fa-solid fa-broom"></i> Cleared already-read notifications.</div>';
}
?>
<div class="page-header">
    <div>
        <h1>All Notifications</h1>
        <p>Detailed history of unread and previously read alerts across your account</p>
    </div>
    <div class="page-actions" style="display:flex;gap:10px;flex-wrap:wrap;">
        <a href="<?= htmlspecialchars(BASE_URL . $role . '/dashboard.php') ?>" class="btn btn-outline"><i class="fa-solid fa-arrow-left"></i> Back to Dashboard</a>
        <?php if ($totalUnread > 0): ?>
        <form method="POST" style="display:inline-block;">
            <input type="hidden" name="notif_page_action" value="mark_all">
            <button type="submit" class="btn btn-primary"><i class="fa-solid fa-check-double"></i> Mark All Read (<?= $totalUnread ?>)</button>
        </form>
        <?php endif; ?>
        <?php if ($totalRead > 0): ?>
        <form method="POST" style="display:inline-block;" onsubmit="return confirm('Delete all already-read notifications?');">
            <input type="hidden" name="notif_page_action" value="delete_read">
            <button type="submit" class="btn btn-outline"><i class="fa-solid fa-trash-can"></i> Clear Read (<?= $totalRead ?>)</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<?= $msgBanner ?>

<div class="stats-grid stats-grid-3" style="margin-bottom:20px;">
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon blue"><i class="fa-solid fa-bell"></i></div></div>
        <div class="stat-value"><?= $totalAll ?></div>
        <div class="stat-label">Total Notifications</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon red"><i class="fa-solid fa-envelope-open-text"></i></div></div>
        <div class="stat-value"><?= $totalUnread ?></div>
        <div class="stat-label">Unread</div>
    </div>
    <div class="stat-card">
        <div class="stat-card-header"><div class="stat-icon green"><i class="fa-solid fa-check-circle"></i></div></div>
        <div class="stat-value"><?= $totalRead ?></div>
        <div class="stat-label">Already Read</div>
    </div>
</div>

<!-- Filters -->
<div class="card" style="padding:14px 18px;margin-bottom:20px;">
    <form method="GET" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;">
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <a href="notifications.php?status=all&type=<?= urlencode($typeFilter) ?>&q=<?= urlencode($search) ?>" class="btn btn-sm <?= $statusFilter === 'all' ? 'btn-primary' : 'btn-outline' ?>">All (<?= $totalAll ?>)</a>
            <a href="notifications.php?status=unread&type=<?= urlencode($typeFilter) ?>&q=<?= urlencode($search) ?>" class="btn btn-sm <?= $statusFilter === 'unread' ? 'btn-primary' : 'btn-outline' ?>">Unread (<?= $totalUnread ?>)</a>
            <a href="notifications.php?status=read&type=<?= urlencode($typeFilter) ?>&q=<?= urlencode($search) ?>" class="btn btn-sm <?= $statusFilter === 'read' ? 'btn-primary' : 'btn-outline' ?>">Read (<?= $totalRead ?>)</a>
        </div>
        <input type="hidden" name="status" value="<?= htmlspecialchars($statusFilter) ?>">
        <div style="min-width:170px;">
            <select name="type" class="form-control">
                <option value="all">All Categories</option>
                <?php
                $types = ['fee' => 'Fees', 'message' => 'Messages', 'live_class' => 'Live Classes', 'assignment' => 'Assignments', 'exam' => 'Exams', 'result' => 'Results', 'ptm' => 'PTM', 'salary' => 'Salary', 'package' => 'Packages', 'request' => 'Requests'];
                foreach ($types as $tv => $tl):
                ?>
                <option value="<?= $tv ?>" <?= $typeFilter === $tv ? 'selected' : '' ?>><?= $tl ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div style="flex:1;min-width:200px;">
            <input type="text" name="q" class="form-control" value="<?= htmlspecialchars($search) ?>" placeholder="Search notification title or message...">
        </div>
        <button type="submit" class="btn btn-primary btn-sm" style="height:38px;"><i class="fa-solid fa-filter"></i> Filter</button>
    </form>
</div>

<!-- Detailed Notification List -->
<div class="table-card" style="padding:18px 20px;">
    <?php if (empty($allNotifs)): ?>
        <p class="empty-msg" style="padding:32px 0;">No notifications found matching your filter.</p>
    <?php else: ?>
        <div style="display:flex;flex-direction:column;gap:12px;">
            <?php foreach ($allNotifs as $n):
                $isUnread = ((int)$n['is_read'] === 0);
                $meta = getNotifTargetAndIcon($n, $role);
            ?>
            <div class="notif-item <?= $isUnread ? 'unread' : 'is-read' ?>" style="margin:0;padding:15px 16px;border:1px solid var(--border-color);align-items:flex-start;justify-content:space-between;flex-wrap:wrap;gap:12px;cursor:default;">
                <div style="display:flex;gap:14px;flex:1;min-width:240px;">
                    <div class="notif-icon" style="width:42px;height:42px;font-size:0.95rem;"><i class="fa-solid <?= htmlspecialchars($meta['icon']) ?>"></i></div>
                    <div class="notif-text" style="flex:1;">
                        <div style="display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:4px;">
                            <h5 style="font-size:0.95rem;margin:0;"><?= htmlspecialchars($n['title'] ?? 'Notification') ?></h5>
                            <span class="badge-pill <?= $isUnread ? 'badge-danger' : 'badge-gray' ?>"><?= $isUnread ? 'Unread' : 'Read' ?></span>
                            <span class="badge-pill badge-info"><?= htmlspecialchars($meta['label']) ?></span>
                        </div>
                        <p style="font-size:0.86rem;line-height:1.45;margin:0 0 6px;"><?= htmlspecialchars($n['message'] ?? '') ?></p>
                        <small style="color:var(--text-secondary);font-size:0.75rem;">
                            <i class="fa-regular fa-clock"></i> <?= !empty($n['created_at']) ? date('M d, Y · h:i A', strtotime($n['created_at'])) : '-' ?>
                        </small>
                    </div>
                </div>
                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                    <?php if ($isUnread): ?>
                    <form method="POST" style="display:inline-block;">
                        <input type="hidden" name="notif_page_action" value="mark_one">
                        <input type="hidden" name="notif_id" value="<?= (int)$n['id'] ?>">
                        <button type="submit" class="btn btn-outline btn-sm"><i class="fa-solid fa-check"></i> Mark Read</button>
                    </form>
                    <?php endif; ?>
                    <?php if ($meta['href'] !== ''): ?>
                    <form method="POST" style="display:inline-block;">
                        <input type="hidden" name="notif_page_action" value="mark_one">
                        <input type="hidden" name="notif_id" value="<?= (int)$n['id'] ?>">
                        <input type="hidden" name="redirect_to" value="<?= htmlspecialchars($meta['href']) ?>">
                        <button type="submit" class="btn btn-primary btn-sm"><i class="fa-solid fa-arrow-up-right-from-square"></i> Open</button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
