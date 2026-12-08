<?php
if (!headers_sent()) ob_start();
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/db.php';
requireLogin();

// Fetch notification count
$notif_count = 0;
$conn->query("CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    title VARCHAR(200),
    message TEXT,
    type VARCHAR(50) DEFAULT 'info',
    is_read TINYINT(1) DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX(user_id)
) ENGINE=InnoDB");
require_once __DIR__ . '/notification_helper.php';
if (($_SESSION['role'] ?? '') === 'teacher') {
    syncPendingBatchRequestNotificationsForTeacher($conn, (int)$_SESSION['user_id']);
    syncPendingPtmNotificationsForTeacher($conn, (int)$_SESSION['user_id']);
}
$nsql = $conn->prepare("SELECT COUNT(*) as cnt FROM notifications WHERE user_id = ? AND is_read = 0");
if ($nsql) { $nsql->bind_param('i', $_SESSION['user_id']); $nsql->execute(); $nr = $nsql->get_result(); if ($nr) $notif_count = (int)$nr->fetch_assoc()['cnt']; }

$role = $_SESSION['role'];
$name = $_SESSION['name'];
$avatar = $_SESSION['avatar'] ?? '';
$current_page = basename($_SERVER['PHP_SELF'], '.php');
$headerChildId = ($role === 'parent') ? (int)($_GET['child'] ?? $_SESSION['active_child'] ?? 0) : 0;
$sidebarCounts = getSidebarMenuCounts($conn, $role, (int)$_SESSION['user_id'], $headerChildId);
function renderNavBadge(array $counts, string $key): string {
    $val = (int)($counts[$key] ?? 0);
    $style = $val > 0 ? '' : 'display:none;';
    $display = $val > 99 ? '99+' : (string)$val;
    return '<span class="nav-badge" data-nav-badge="' . htmlspecialchars($key, ENT_QUOTES, 'UTF-8') . '" style="' . $style . '">' . $display . '</span>';
}

if ($role === 'teacher' && $current_page !== 'verify' && $current_page !== 'logout') {
    $res = $conn->query("SELECT verification_status FROM teachers WHERE user_id = {$_SESSION['user_id']}");
    if ($res) {
        $t_check = $res->fetch_assoc();
        if ($t_check && $t_check['verification_status'] !== 'verified') {
            header("Location: " . BASE_URL . "teacher/verify.php");
            exit;
        }
    }
}

?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>EduSys | <?= ucfirst($role) ?> Portal</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>css/dashboard.css">
    <link rel="stylesheet" href="<?= BASE_URL ?>css/responsive.css">
    <script>var BASE_URL = '<?= BASE_URL ?>';</script>
    <script>
        function _syncThemeCookie(theme) {
            document.cookie = 'edusys-theme=' + (theme || 'light') + ';path=/;max-age=31536000';
        }
        function _updateThemeIcon(theme) {
            const icon = document.querySelector('#themeToggleBtn i');
            if (icon) icon.className = (theme === 'dark' ? 'fa-solid fa-sun' : 'fa-solid fa-moon');
        }
        function setTheme(theme) {
            const t = theme === 'dark' ? 'dark' : 'light';
            document.documentElement.setAttribute('data-theme', t);
            localStorage.setItem('edusys-theme', t);
            _syncThemeCookie(t);
            _updateThemeIcon(t);
        }
        function toggleTheme() {
            const current = document.documentElement.getAttribute('data-theme') || 'light';
            const next = current === 'dark' ? 'light' : 'dark';
            setTheme(next);
        }
        (function () {
            const m = document.cookie.match(/(?:^|;\s*)edusys-theme=(dark|light)/);
            const t = localStorage.getItem('edusys-theme') || (m ? m[1] : 'light');
            document.documentElement.setAttribute('data-theme', t);
            localStorage.setItem('edusys-theme', t);
            _syncThemeCookie(t);
            document.addEventListener('DOMContentLoaded', function () { _updateThemeIcon(t); });
        })();
    </script>
    <script>
    // Notification polling (self-contained POST to current page + endpoint fallback for InfinityFree)
    function escHtml(t) { var d=document.createElement('div'); d.appendChild(document.createTextNode(t)); return d.innerHTML; }
    var _notifBase = BASE_URL;
    var _userRole = '<?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?>';
    var _lastN = -1, _notifList = null;

    function _notifPost(selfAction, fallbackEndpoint, extraParams) {
        var fd = new URLSearchParams();
        fd.append('action', selfAction);
        if (extraParams) {
            Object.keys(extraParams).forEach(function(k) { fd.append(k, extraParams[k]); });
        }
        return fetch(window.location.href.split('#')[0], {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: fd.toString()
        }).then(function(r) {
            if (!r.ok) throw new Error('HTTP ' + r.status);
            return r.json();
        }).catch(function() {
            var fbBody = new URLSearchParams();
            if (extraParams) {
                Object.keys(extraParams).forEach(function(k) { fbBody.append(k, extraParams[k]); });
            }
            return fetch(_notifBase + fallbackEndpoint, {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: fbBody.toString()
            }).then(function(r) { return r.json(); });
        });
    }

    function _syncBellBadge(countVal) {
        var btn = document.querySelector('#notifDropdown .icon-btn');
        var badge = btn ? btn.querySelector('.badge') : null;
        if (countVal > 0) {
            if (badge) { badge.textContent = countVal; }
            else if (btn) {
                var b = document.createElement('span');
                b.className = 'badge';
                b.textContent = countVal;
                btn.appendChild(b);
            }
        } else if (badge) {
            badge.remove();
        }
        _lastN = countVal;
    }

    function _applySidebarCounts(sc) {
        if (!sc) return;
        document.querySelectorAll('.nav-badge[data-nav-badge]').forEach(function(el){
            var key = el.getAttribute('data-nav-badge');
            var v = parseInt(sc[key] || 0, 10) || 0;
            el.textContent = v > 99 ? '99+' : String(v);
            el.style.display = v > 0 ? 'inline-flex' : 'none';
        });
    }

    function _pollNotif() {
        _notifPost('notif_count', 'notif-count.php')
            .then(function(d){
                var c = d.count || 0;
                var prev = _lastN;
                _syncBellBadge(c);
                if (c > 0 && prev >= 0 && c > prev && _notifList) {
                    _loadNotifs();
                    var tc = document.getElementById('toastContainer') || (function(){
                        var t = document.createElement('div'); t.id = 'toastContainer';
                        t.style.cssText = 'position:fixed;top:20px;right:20px;z-index:9999;display:flex;flex-direction:column;gap:8px;';
                        document.body.appendChild(t); return t;
                    })();
                    var t = document.createElement('div');
                    t.style.cssText = 'padding:12px 20px;border-radius:12px;background:#6c63ff;color:#fff;box-shadow:0 4px 15px rgba(0,0,0,.2);font-size:0.85rem;font-weight:600;display:flex;align-items:center;gap:10px;cursor:pointer;animation:slideIn .3s ease-out;';
                    t.innerHTML = '<i class="fa-solid fa-bell"></i> ' + (c-prev) + ' new notification' + (c-prev>1?'s':'');
                    t.onclick = function(){ var dd=document.getElementById('notifDropdown'); if(dd)dd.querySelector('.dropdown-menu')?.classList.add('open'); this.remove(); };
                    tc.appendChild(t);
                    setTimeout(function(){ t.style.opacity='0'; t.style.transform='translateX(100%)'; setTimeout(function(){t.remove();},300); },5000);
                }
                if (d && d.sidebar_counts) _applySidebarCounts(d.sidebar_counts);
            })
            .catch(function(){});
    }

    window._markNotifRead = function(notifId, el, targetHref) {
        if (el) {
            el.classList.remove('unread');
            el.classList.add('is-read');
        }
        var curBadge = document.querySelector('#notifDropdown .icon-btn .badge');
        var curCnt = curBadge ? (parseInt(curBadge.textContent, 10) || 0) : (_lastN > 0 ? _lastN : 0);
        if (curCnt > 0) _syncBellBadge(curCnt - 1);

        var req = _notifPost('notif_mark_one', 'mark-notifs-read.php', { notif_id: notifId })
            .then(function(d){
                if (d && typeof d.count !== 'undefined') _syncBellBadge(d.count);
                if (d && d.sidebar_counts) _applySidebarCounts(d.sidebar_counts);
            })
            .catch(function(){});

        if (targetHref) {
            Promise.race([req, new Promise(function(res){ setTimeout(res, 180); })]).then(function(){
                window.location.href = targetHref;
            });
        } else if (el) {
            setTimeout(function(){
                el.style.opacity = '0';
                setTimeout(function(){
                    if (el.parentNode) el.parentNode.removeChild(el);
                    if (_notifList && _notifList.querySelectorAll('.notif-item').length === 0) {
                        _notifList.innerHTML = '<p class="empty-msg">No new notifications</p>';
                    }
                }, 220);
            }, 250);
        }
    };

    function _loadNotifs() {
        if (!_notifList) return;
        _notifPost('notif_list', 'get-notifs.php')
            .then(function(data){
                if (!data || data.length === 0) { _notifList.innerHTML = '<p class="empty-msg">No new notifications</p>'; return; }
                _notifList.innerHTML = data.map(function(n){
                    var isMsg = (n.type === 'message') || (n.title && n.title.indexOf('New Message') === 0);
                    var isAssign = (n.type === 'assignment') || (n.title && n.title.indexOf('Assignment') !== -1);
                    var isReq = (n.type === 'request') || (n.title && n.title.indexOf('Batch Join Request') !== -1);
                    var isPtm = (n.type === 'ptm') || (n.title && n.title.indexOf('PTM') !== -1);
                    var isPkg = (n.type === 'package') || (n.title && n.title.indexOf('Package') !== -1);
                    var isLiveClass = (n.type === 'live_class') || (n.title && n.title.indexOf('Live Class') !== -1);
                    var isFee = (n.type === 'fee') || (n.title && n.title.indexOf('Fee') !== -1);
                    var isSalary = (n.type === 'salary') || (n.title && n.title.indexOf('Salary') !== -1);
                    var icon = isMsg ? 'fa-comment-dots' : (isAssign ? 'fa-pen-to-square' : (isReq ? 'fa-user-plus' : (isPtm ? 'fa-handshake' : (isPkg ? 'fa-box' : (isLiveClass ? 'fa-video' : (isFee ? 'fa-file-invoice-dollar' : (isSalary ? 'fa-wallet' : 'fa-bell')))))));
                    var targetHref = isMsg ? (_notifBase + _userRole + '/messages.php') : (isAssign ? (_notifBase + _userRole + '/assignments.php') : (isReq && _userRole === 'teacher' ? (_notifBase + 'teacher/requests.php') : (isPtm ? (_notifBase + (_userRole === 'teacher' ? 'teacher/ptm.php' : 'parent/ptm.php')) : (isPkg ? (_notifBase + (_userRole === 'parent' ? 'parent/packages.php' : 'student/classes.php?tab=packages')) : (isLiveClass ? (_notifBase + (_userRole === 'parent' ? 'parent/live-classes.php' : 'student/live-class.php')) : (isFee && (_userRole === 'parent' || _userRole === 'student') ? (_notifBase + _userRole + '/fees.php') : (isSalary && _userRole === 'teacher' ? (_notifBase + 'teacher/earnings.php') : '')))))));
                    var nid = parseInt(n.id, 10) || 0;
                    var hrefJs = targetHref ? JSON.stringify(targetHref).replace(/"/g, '&quot;') : '\'\'';
                    return '<div class="notif-item'+(n.is_read==0?' unread':' is-read')+'" onclick="window._markNotifRead('+nid+', this, '+hrefJs+')"><div class="notif-icon"><i class="fa-solid '+icon+'"></i></div><div class="notif-text"><h5>'+escHtml(n.title)+'</h5><p>'+escHtml(n.message)+'</p></div></div>';
                }).join('');
            })
            .catch(function(){ if(_notifList) _notifList.innerHTML = '<p class="empty-msg">Could not load notifications</p>'; });
    }
    window._loadNotifs = _loadNotifs;
    // Mark all read listener (delegated, works immediately)
    document.addEventListener('click', function(e){
        if (e.target.textContent.trim() === 'Mark all read') {
            e.preventDefault();
            _notifPost('notif_mark_read', 'mark-notifs-read.php')
                .then(function(d){
                    if(d.success){
                        _syncBellBadge(0);
                        if (d.sidebar_counts) _applySidebarCounts(d.sidebar_counts);
                        if(_notifList) {
                            _notifList.querySelectorAll('.notif-item').forEach(function(el){
                                el.classList.remove('unread');
                                el.classList.add('is-read');
                            });
                            setTimeout(function(){
                                _notifList.innerHTML = '<p class="empty-msg">No new notifications</p>';
                            }, 250);
                        }
                    }
                });
        }
    });
    // Wait for DOM before attaching to #notif-list
    document.addEventListener('DOMContentLoaded', function(){
        _notifList = document.getElementById('notif-list');
        _loadNotifs();
        _pollNotif();
        setInterval(_pollNotif, 10000);
        setInterval(_loadNotifs, 20000);
    });
    </script>
</head>

<body>
    <div class="app-wrapper">

        <!-- Sidebar Overlay for Mobile -->
        <div class="sidebar-overlay" id="sidebarOverlay"></div>

        <!-- Sidebar -->
        <aside class="sidebar" id="sidebar">
            <div class="sidebar-brand">
                <i class="fa-solid fa-graduation-cap"></i>
                <span class="brand-name">EduSys</span>
            </div>

            <nav class="sidebar-nav">
                <?php if ($role === 'admin'): ?>
                    <div class="nav-section-label">Main</div>
                    <a href="<?= BASE_URL ?>admin/dashboard.php"
                        class="nav-link <?= $current_page === 'dashboard' ? 'active' : '' ?>"><i
                            class="fa-solid fa-gauge-high"></i><span>Dashboard</span></a>
                    <div class="nav-section-label">Management</div>
                    <a href="<?= BASE_URL ?>admin/students.php"
                        class="nav-link <?= $current_page === 'students' ? 'active' : '' ?>"><i
                            class="fa-solid fa-users"></i><span>Students</span></a>
                    <a href="<?= BASE_URL ?>admin/teachers.php"
                        class="nav-link <?= $current_page === 'teachers' ? 'active' : '' ?>"><i
                            class="fa-solid fa-chalkboard-user"></i><span>Teachers</span><?= renderNavBadge($sidebarCounts, 'teachers') ?></a>
                    <a href="<?= BASE_URL ?>admin/batches.php"
                        class="nav-link <?= $current_page === 'batches' ? 'active' : '' ?>"><i
                            class="fa-solid fa-layer-group"></i><span>Batches</span></a>
                    <a href="<?= BASE_URL ?>admin/attendance.php"
                        class="nav-link <?= $current_page === 'attendance' ? 'active' : '' ?>"><i
                            class="fa-solid fa-calendar-check"></i><span>Attendance</span></a>
                    <a href="<?= BASE_URL ?>admin/fees.php"
                        class="nav-link <?= $current_page === 'fees' ? 'active' : '' ?>"><i
                            class="fa-solid fa-file-invoice-dollar"></i><span>Fees</span><?= renderNavBadge($sidebarCounts, 'fees') ?></a>
                    <a href="<?= BASE_URL ?>admin/salary.php"
                        class="nav-link <?= $current_page === 'salary' ? 'active' : '' ?>"><i
                            class="fa-solid fa-money-bill-wave"></i><span>Salary</span><?= renderNavBadge($sidebarCounts, 'salary') ?></a>
                    <a href="<?= BASE_URL ?>admin/exams.php"
                        class="nav-link <?= $current_page === 'exams' ? 'active' : '' ?>"><i
                            class="fa-solid fa-file-alt"></i><span>Exams</span></a>
                    <div class="nav-section-label">Analytics</div>
                    <a href="<?= BASE_URL ?>admin/reports.php"
                        class="nav-link <?= $current_page === 'reports' ? 'active' : '' ?>"><i
                            class="fa-solid fa-chart-bar"></i><span>Reports</span></a>
                    <a href="<?= BASE_URL ?>admin/ai-predictions.php"
                        class="nav-link <?= $current_page === 'ai-predictions' ? 'active' : '' ?>"><i
                            class="fa-solid fa-brain"></i><span>AI Predictions</span></a>
                    <a href="<?= BASE_URL ?>admin/ai-assistant.php"
                        class="nav-link <?= $current_page === 'ai-assistant' ? 'active' : '' ?>"><i
                            class="fa-solid fa-robot"></i><span>AI Chatbot & APIs</span></a>
                    <a href="<?= BASE_URL ?>admin/live-class-reports.php"
                        class="nav-link <?= $current_page === 'live-class-reports' ? 'active' : '' ?>"><i
                            class="fa-solid fa-video"></i><span>Live Classes</span></a>
                    <div class="nav-section-label">Communication</div>
                    <a href="<?= BASE_URL ?>admin/notices.php"
                        class="nav-link <?= $current_page === 'notices' ? 'active' : '' ?>"><i
                            class="fa-solid fa-bullhorn"></i><span>Notices</span></a>
                    <a href="<?= BASE_URL ?>admin/messages.php"
                        class="nav-link <?= $current_page === 'messages' ? 'active' : '' ?>"><i
                            class="fa-solid fa-envelope"></i><span>Messages</span><?= renderNavBadge($sidebarCounts, 'messages') ?></a>
                    <a href="<?= BASE_URL ?>admin/complaints.php"
                        class="nav-link <?= $current_page === 'complaints' ? 'active' : '' ?>"><i
                            class="fa-solid fa-triangle-exclamation"></i><span>Complaints</span><?= renderNavBadge($sidebarCounts, 'complaints') ?></a>
                    <a href="<?= BASE_URL ?>admin/feedback.php"
                        class="nav-link <?= $current_page === 'feedback' ? 'active' : '' ?>"><i
                            class="fa-solid fa-star-half-alt"></i><span>Feedback</span></a>
                    <a href="<?= BASE_URL ?>admin/requests.php"
                        class="nav-link <?= $current_page === 'requests' ? 'active' : '' ?>"><i
                            class="fa-solid fa-user-plus"></i><span>Admission Req.</span><?= renderNavBadge($sidebarCounts, 'requests') ?></a>
                    <a href="<?= BASE_URL ?>admin/helpdesk.php"
                        class="nav-link <?= $current_page === 'helpdesk' ? 'active' : '' ?>"><i
                            class="fa-solid fa-headset"></i><span>Help Desk</span><?= renderNavBadge($sidebarCounts, 'helpdesk') ?></a>

                <?php elseif ($role === 'teacher'): ?>
                    <div class="nav-section-label">Main</div>
                    <a href="<?= BASE_URL ?>teacher/dashboard.php"
                        class="nav-link <?= $current_page === 'dashboard' ? 'active' : '' ?>"><i
                            class="fa-solid fa-gauge-high"></i><span>Dashboard</span></a>
                    <div class="nav-section-label">Teaching</div>
                    <a href="<?= BASE_URL ?>teacher/schedule.php"
                        class="nav-link <?= $current_page === 'schedule' ? 'active' : '' ?>"><i
                            class="fa-solid fa-calendar-alt"></i><span>Schedule</span></a>
                    <a href="<?= BASE_URL ?>teacher/batches.php"
                        class="nav-link <?= $current_page === 'batches' ? 'active' : '' ?>"><i
                            class="fa-solid fa-layer-group"></i><span>My Batches</span></a>
                    <a href="<?= BASE_URL ?>teacher/live-class.php"
                        class="nav-link <?= $current_page === 'live-class' ? 'active' : '' ?>"><i
                            class="fa-solid fa-video"></i><span>Live Class</span><?= renderNavBadge($sidebarCounts, 'live-class') ?></a>
                    <a href="<?= BASE_URL ?>teacher/attendance.php"
                        class="nav-link <?= $current_page === 'attendance' ? 'active' : '' ?>"><i
                            class="fa-solid fa-calendar-check"></i><span>Attendance</span></a>
                    <a href="<?= BASE_URL ?>teacher/assignments.php"
                        class="nav-link <?= $current_page === 'assignments' ? 'active' : '' ?>"><i
                            class="fa-solid fa-pen-to-square"></i><span>Assignments</span></a>
                    <a href="<?= BASE_URL ?>teacher/exams.php"
                        class="nav-link <?= $current_page === 'exams' ? 'active' : '' ?>"><i
                            class="fa-solid fa-file-alt"></i><span>Exams</span></a>
                    <a href="<?= BASE_URL ?>teacher/materials.php"
                        class="nav-link <?= $current_page === 'materials' ? 'active' : '' ?>"><i
                            class="fa-solid fa-book-open"></i><span>Materials</span></a>
                    <div class="nav-section-label">Students</div>
                    <a href="<?= BASE_URL ?>teacher/students.php"
                        class="nav-link <?= $current_page === 'students' ? 'active' : '' ?>"><i
                            class="fa-solid fa-users"></i><span>Students</span></a>
                    <a href="<?= BASE_URL ?>teacher/aptitude-reports.php"
                        class="nav-link <?= $current_page === 'aptitude-reports' ? 'active' : '' ?>"><i
                            class="fa-solid fa-brain"></i><span>Aptitude & AI</span></a>
                    <a href="<?= BASE_URL ?>teacher/requests.php"
                        class="nav-link <?= $current_page === 'requests' ? 'active' : '' ?>"><i
                            class="fa-solid fa-user-plus"></i><span>Enrollment Req.</span><?= renderNavBadge($sidebarCounts, 'requests') ?></a>
                    <a href="<?= BASE_URL ?>teacher/ptm.php"
                        class="nav-link <?= $current_page === 'ptm' ? 'active' : '' ?>"><i
                            class="fa-solid fa-handshake"></i><span>PTM Meetings</span><?= renderNavBadge($sidebarCounts, 'ptm') ?></a>
                    <a href="<?= BASE_URL ?>teacher/doubts.php"
                        class="nav-link <?= $current_page === 'doubts' ? 'active' : '' ?>"><i
                            class="fa-solid fa-question-circle"></i><span>Doubt Tracker</span><?= renderNavBadge($sidebarCounts, 'doubts') ?></a>
                    <a href="<?= BASE_URL ?>teacher/messages.php"
                        class="nav-link <?= $current_page === 'messages' ? 'active' : '' ?>"><i
                            class="fa-solid fa-comment-dots"></i><span>Messages</span><?= renderNavBadge($sidebarCounts, 'messages') ?></a>
                    <div class="nav-section-label">Finance</div>
                    <a href="<?= BASE_URL ?>teacher/earnings.php"
                        class="nav-link <?= $current_page === 'earnings' ? 'active' : '' ?>"><i
                            class="fa-solid fa-wallet"></i><span>Earnings</span></a>
                    <a href="<?= BASE_URL ?>teacher/salary-requests.php"
                        class="nav-link <?= $current_page === 'salary-requests' ? 'active' : '' ?>"><i
                            class="fa-solid fa-hand-holding-dollar"></i><span>Requests</span><?= renderNavBadge($sidebarCounts, 'salary-requests') ?></a>
                    <a href="<?= BASE_URL ?>teacher/packages.php"
                        class="nav-link <?= $current_page === 'packages' ? 'active' : '' ?>"><i
                            class="fa-solid fa-box"></i><span>Packages</span></a>
                    <div class="nav-section-label">Communication</div>
                    <a href="<?= BASE_URL ?>teacher/notices.php"
                        class="nav-link <?= $current_page === 'notices' ? 'active' : '' ?>"><i
                            class="fa-solid fa-bullhorn"></i><span>Notices</span></a>
                    <a href="<?= BASE_URL ?>teacher/complaints.php"
                        class="nav-link <?= $current_page === 'complaints' ? 'active' : '' ?>"><i
                            class="fa-solid fa-triangle-exclamation"></i><span>Complaints</span></a>
                    <a href="<?= BASE_URL ?>teacher/feedback.php"
                        class="nav-link <?= $current_page === 'feedback' ? 'active' : '' ?>"><i
                            class="fa-solid fa-star-half-alt"></i><span>Feedback</span></a>
                    <div class="nav-section-label">Profile</div>
                    <a href="<?= BASE_URL ?>teacher/profile.php"
                        class="nav-link <?= $current_page === 'profile' ? 'active' : '' ?>"><i
                            class="fa-solid fa-user-circle"></i><span>Profile</span></a>
                    <a href="<?= BASE_URL ?>teacher/sessions.php"
                        class="nav-link <?= $current_page === 'sessions' ? 'active' : '' ?>"><i
                            class="fa-solid fa-handshake"></i><span>1 To 1 Sessions</span></a>
                    <a href="<?= BASE_URL ?>teacher/offline-setup.php"
                        class="nav-link <?= $current_page === 'offline-setup' ? 'active' : '' ?>"><i
                            class="fa-solid fa-map-location-dot"></i><span>Offline Setup</span></a>
                    <a href="<?= BASE_URL ?>teacher/settings.php"
                        class="nav-link <?= $current_page === 'settings' ? 'active' : '' ?>"><i
                            class="fa-solid fa-gear"></i><span>Settings</span></a>

                <?php elseif ($role === 'student'): ?>
                    <div class="nav-section-label">Main</div>
                    <a href="<?= BASE_URL ?>student/dashboard.php"
                        class="nav-link <?= $current_page === 'dashboard' ? 'active' : '' ?>"><i
                            class="fa-solid fa-gauge-high"></i><span>Dashboard</span></a>
                    <div class="nav-section-label">Academics</div>
                    <a href="<?= BASE_URL ?>student/live-class.php"
                        class="nav-link <?= $current_page === 'live-class' ? 'active' : '' ?>"><i
                            class="fa-solid fa-video"></i><span>Live Classes</span><?= renderNavBadge($sidebarCounts, 'live-class') ?></a>
                    <a href="<?= BASE_URL ?>student/classes.php"
                        class="nav-link <?= $current_page === 'classes' ? 'active' : '' ?>"><i
                            class="fa-solid fa-layer-group"></i><span>My Batches</span></a>
                    <a href="<?= BASE_URL ?>student/schedule.php"
                        class="nav-link <?= $current_page === 'schedule' ? 'active' : '' ?>"><i
                            class="fa-solid fa-calendar-alt"></i><span>Schedule</span></a>
                    <a href="<?= BASE_URL ?>student/attendance.php"
                        class="nav-link <?= $current_page === 'attendance' ? 'active' : '' ?>"><i
                            class="fa-solid fa-calendar-check"></i><span>Attendance</span></a>
                    <a href="<?= BASE_URL ?>student/assignments.php"
                        class="nav-link <?= $current_page === 'assignments' ? 'active' : '' ?>"><i
                            class="fa-solid fa-pen-to-square"></i><span>Assignments</span><?= renderNavBadge($sidebarCounts, 'assignments') ?></a>
                    <a href="<?= BASE_URL ?>student/results.php"
                        class="nav-link <?= $current_page === 'results' ? 'active' : '' ?>"><i
                            class="fa-solid fa-trophy"></i><span>Results</span></a>
                    <a href="<?= BASE_URL ?>student/materials.php"
                        class="nav-link <?= $current_page === 'materials' ? 'active' : '' ?>"><i
                            class="fa-solid fa-book-open"></i><span>Study Materials</span></a>
                    <a href="<?= BASE_URL ?>student/tests.php"
                        class="nav-link <?= $current_page === 'tests' ? 'active' : '' ?>"><i
                            class="fa-solid fa-file-pen"></i><span>Exams</span></a>
                    <div class="nav-section-label">Connect</div>
                    <a href="<?= BASE_URL ?>student/notices.php"
                        class="nav-link <?= $current_page === 'notices' ? 'active' : '' ?>"><i
                            class="fa-solid fa-bullhorn"></i><span>Notice Board</span></a>
                    <a href="<?= BASE_URL ?>student/messages.php"
                        class="nav-link <?= $current_page === 'messages' ? 'active' : '' ?>"><i
                            class="fa-solid fa-comment-dots"></i><span>Messages</span><?= renderNavBadge($sidebarCounts, 'messages') ?></a>
                    <a href="<?= BASE_URL ?>student/doubts.php"
                        class="nav-link <?= $current_page === 'doubts' ? 'active' : '' ?>"><i
                            class="fa-solid fa-question-circle"></i><span>Ask Doubts</span></a>
                    <a href="<?= BASE_URL ?>student/forum.php"
                        class="nav-link <?= $current_page === 'forum' ? 'active' : '' ?>"><i
                            class="fa-solid fa-comments"></i><span>Forum</span></a>
                    <div class="nav-section-label">My Account</div>
                    <a href="<?= BASE_URL ?>student/fees.php"
                        class="nav-link <?= $current_page === 'fees' ? 'active' : '' ?>"><i
                            class="fa-solid fa-file-invoice-dollar"></i><span>Fees</span><?= renderNavBadge($sidebarCounts, 'fees') ?></a>
                    <a href="<?= BASE_URL ?>student/performance.php"
                        class="nav-link <?= $current_page === 'performance' ? 'active' : '' ?>"><i
                            class="fa-solid fa-chart-line"></i><span>Performance</span></a>
                    <a href="<?= BASE_URL ?>student/ai-prediction.php"
                        class="nav-link <?= $current_page === 'ai-prediction' ? 'active' : '' ?>"><i
                            class="fa-solid fa-brain"></i><span>AI Insights</span></a>
                    <a href="<?= BASE_URL ?>student/complaints.php"
                        class="nav-link <?= $current_page === 'complaints' ? 'active' : '' ?>"><i
                            class="fa-solid fa-triangle-exclamation"></i><span>Complaints</span></a>
                    <a href="<?= BASE_URL ?>student/feedback.php"
                        class="nav-link <?= $current_page === 'feedback' ? 'active' : '' ?>"><i
                            class="fa-solid fa-star"></i><span>Feedback</span></a>
                    <a href="<?= BASE_URL ?>student/helpdesk.php"
                        class="nav-link <?= $current_page === 'helpdesk' ? 'active' : '' ?>"><i
                            class="fa-solid fa-headset"></i><span>Help Desk</span></a>
                    <a href="<?= BASE_URL ?>student/profile.php"
                        class="nav-link <?= $current_page === 'profile' ? 'active' : '' ?>"><i
                            class="fa-solid fa-user-circle"></i><span>Profile</span></a>
                    <a href="<?= BASE_URL ?>student/book-session.php"
                        class="nav-link <?= $current_page === 'book-session' ? 'active' : '' ?>"><i
                            class="fa-solid fa-calendar-plus"></i><span>1 To 1 Sessions</span></a>
                    <a href="<?= BASE_URL ?>student/tuition-finder.php"
                        class="nav-link <?= $current_page === 'tuition-finder' ? 'active' : '' ?>"><i
                            class="fa-solid fa-map-marked-alt"></i><span>Find Tuition</span></a>
                    <a href="<?= BASE_URL ?>student/aptitude-results.php"
                        class="nav-link <?= $current_page === 'aptitude-results' || $current_page === 'aptitude-test' ? 'active' : '' ?>"><i
                            class="fa-solid fa-brain"></i><span>Aptitude Test</span></a>

                <?php elseif ($role === 'parent'): ?>
                    <div class="nav-section-label">Main</div>
                    <a href="<?= BASE_URL ?>parent/dashboard.php"
                        class="nav-link <?= $current_page === 'dashboard' ? 'active' : '' ?>"><i
                            class="fa-solid fa-gauge-high"></i><span>Dashboard</span></a>
                    <a href="<?= BASE_URL ?>parent/child-profile.php"
                        class="nav-link <?= $current_page === 'child-profile' ? 'active' : '' ?>"><i
                            class="fa-solid fa-child"></i><span>Child Profile</span></a>
                    <div class="nav-section-label">Academics</div>
                    <a href="<?= BASE_URL ?>parent/attendance.php"
                        class="nav-link <?= $current_page === 'attendance' ? 'active' : '' ?>"><i
                            class="fa-solid fa-calendar-check"></i><span>Attendance</span></a>
                    <a href="<?= BASE_URL ?>parent/results.php"
                        class="nav-link <?= $current_page === 'results' ? 'active' : '' ?>"><i
                            class="fa-solid fa-trophy"></i><span>Exam Results</span></a>
                    <a href="<?= BASE_URL ?>parent/aptitude.php"
                        class="nav-link <?= $current_page === 'aptitude' ? 'active' : '' ?>"><i
                            class="fa-solid fa-brain"></i><span>Aptitude Results</span></a>
                    <a href="<?= BASE_URL ?>parent/assignments.php"
                        class="nav-link <?= $current_page === 'assignments' ? 'active' : '' ?>"><i
                            class="fa-solid fa-pen-to-square"></i><span>Assignments</span></a>
                    <a href="<?= BASE_URL ?>parent/schedule.php"
                        class="nav-link <?= $current_page === 'schedule' ? 'active' : '' ?>"><i
                            class="fa-solid fa-calendar-alt"></i><span>Schedule</span></a>
                    <div class="nav-section-label">Monitoring</div>
                    <a href="<?= BASE_URL ?>parent/live-classes.php"
                        class="nav-link <?= $current_page === 'live-classes' ? 'active' : '' ?>"><i
                            class="fa-solid fa-video"></i><span>Live Classes</span><?= renderNavBadge($sidebarCounts, 'live-classes') ?></a>
                    <a href="<?= BASE_URL ?>parent/fees.php"
                        class="nav-link <?= $current_page === 'fees' ? 'active' : '' ?>"><i
                            class="fa-solid fa-file-invoice-dollar"></i><span>Fees</span><?= renderNavBadge($sidebarCounts, 'fees') ?></a>
                    <a href="<?= BASE_URL ?>parent/packages.php"
                        class="nav-link <?= $current_page === 'packages' ? 'active' : '' ?>"><i
                            class="fa-solid fa-box"></i><span>Packages</span><?= renderNavBadge($sidebarCounts, 'packages') ?></a>
                    <a href="<?= BASE_URL ?>parent/reports.php"
                        class="nav-link <?= $current_page === 'reports' ? 'active' : '' ?>"><i
                            class="fa-solid fa-chart-line"></i><span>Progress Reports</span></a>
                    <div class="nav-section-label">Communication</div>
                    <a href="<?= BASE_URL ?>parent/messages.php"
                        class="nav-link <?= $current_page === 'messages' ? 'active' : '' ?>"><i
                            class="fa-solid fa-comment-dots"></i><span>Messages</span><?= renderNavBadge($sidebarCounts, 'messages') ?></a>
                    <a href="<?= BASE_URL ?>parent/ptm.php"
                        class="nav-link <?= $current_page === 'ptm' ? 'active' : '' ?>"><i
                            class="fa-solid fa-handshake"></i><span>PTM Request</span><?= renderNavBadge($sidebarCounts, 'ptm') ?></a>
                    <a href="<?= BASE_URL ?>parent/complaints.php"
                        class="nav-link <?= $current_page === 'complaints' ? 'active' : '' ?>"><i
                            class="fa-solid fa-triangle-exclamation"></i><span>Complaints</span></a>
                    <div class="nav-section-label">Account</div>
                    <a href="<?= BASE_URL ?>parent/settings.php"
                        class="nav-link <?= $current_page === 'settings' ? 'active' : '' ?>"><i
                            class="fa-solid fa-gear"></i><span>Settings</span></a>
                <?php endif; ?>
            </nav>

            <div class="sidebar-footer">
                <a href="<?= BASE_URL ?>php/logout.php" class="nav-link logout-link"><i
                        class="fa-solid fa-right-from-bracket"></i><span>Logout</span></a>
            </div>
        </aside>

        <!-- Main Layout -->
        <div class="main-layout">

            <!-- Top Navbar -->
            <header class="topnav">
                <button class="sidebar-toggle" id="sidebarToggle"><i class="fa-solid fa-bars"></i></button>
                <div class="topnav-search">
                    <i class="fa-solid fa-magnifying-glass"></i>
                    <input type="text" id="universal-search-input" placeholder="<?= $role === 'student' ? 'Search teachers, subjects, classes, materials...' : 'Search students, teachers, subjects, batches...' ?>"
                        autocomplete="off">
                    <div id="universal-search-results"></div>
                </div>
                <script>
                    document.addEventListener('DOMContentLoaded', () => {
                        const searchInput = document.getElementById('universal-search-input');
                        const searchResults = document.getElementById('universal-search-results');
                        const baseUrl = '<?= BASE_URL ?>';
                        let searchTimeout = null;

                        if (!searchInput || !searchResults) return;

                        const escapeSearchHtml = (str) => String(str ?? '')
                            .replace(/&/g, '&amp;')
                            .replace(/</g, '&lt;')
                            .replace(/>/g, '&gt;')
                            .replace(/"/g, '&quot;');

                        const typeMeta = {
                            teacher:    { label: 'Teachers',        icon: 'fa-user-tie' },
                            subject:    { label: 'Subjects',        icon: 'fa-book' },
                            batch:      { label: 'Classes & Batches', icon: 'fa-layer-group' },
                            live_class: { label: 'Live Classes',    icon: 'fa-video' },
                            material:   { label: 'Study Materials', icon: 'fa-file-invoice' },
                            student:    { label: 'Students',        icon: 'fa-user-graduate' }
                        };

                        async function runGlobalSearch(query) {
                            const formData = new URLSearchParams();
                            formData.append('action', 'global_search');
                            formData.append('q', query);

                            const endpoints = [
                                window.location.href.split('#')[0],
                                baseUrl + 'php/search.php'
                            ];

                            for (const ep of endpoints) {
                                try {
                                    const res = await fetch(ep, {
                                        method: 'POST',
                                        credentials: 'same-origin',
                                        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                                        body: formData.toString()
                                    });
                                    if (!res.ok) continue;
                                    const data = await res.json();
                                    if (Array.isArray(data)) return data;
                                } catch (e) {
                                    // Try fallback endpoint
                                }
                            }
                            return [];
                        }

                        searchInput.addEventListener('input', (e) => {
                            clearTimeout(searchTimeout);
                            const query = e.target.value.trim();
                            if (query.length < 1) {
                                searchResults.classList.remove('active');
                                return;
                            }
                            searchTimeout = setTimeout(async () => {
                                try {
                                    const data = await runGlobalSearch(query);
                                    if (data && data.length > 0) {
                                        let html = '';
                                        const grouped = data.reduce((acc, obj) => {
                                            (acc[obj.type] = acc[obj.type] || []).push(obj);
                                            return acc;
                                        }, {});

                                        for (const type in grouped) {
                                            const meta = typeMeta[type] || { label: type.charAt(0).toUpperCase() + type.slice(1) + 's', icon: 'fa-search' };
                                            html += `<div class="search-section-title">${escapeSearchHtml(meta.label)}</div>`;
                                            grouped[type].forEach(item => {
                                                const role = '<?= $_SESSION['role'] ?>';
                                                const fallbackSlug = type === 'material' ? 'materials.php' : (type === 'teacher' || type === 'student' ? type + 's.php' : (role === 'student' ? 'classes.php' : 'batches.php'));
                                                const url = item.url ? (baseUrl + item.url) : (baseUrl + role + '/' + fallbackSlug + '?q=' + encodeURIComponent(item.name));

                                                html += `
                                                <a href="${escapeSearchHtml(url)}" class="search-result-item">
                                                    <div class="search-result-icon"><i class="fa-solid ${meta.icon}"></i></div>
                                                    <div class="search-result-info">
                                                        <span class="search-result-name">${escapeSearchHtml(item.name)}</span>
                                                        <span class="search-result-meta">${escapeSearchHtml(item.email || item.extra || '')}</span>
                                                    </div>
                                                </a>`;
                                            });
                                        }
                                        searchResults.innerHTML = html;
                                        searchResults.classList.add('active');
                                    } else {
                                        searchResults.innerHTML = `<div class="empty-msg">No results found for "${escapeSearchHtml(query)}"</div>`;
                                        searchResults.classList.add('active');
                                    }
                                } catch (err) {
                                    console.error('Search failed:', err);
                                }
                            }, 300);
                        });

                        document.addEventListener('click', (e) => {
                            if (!searchInput.contains(e.target) && !searchResults.contains(e.target)) {
                                searchResults.classList.remove('active');
                            }
                        });
                    });
                </script>
                <div class="topnav-right">
                    <!-- Theme Toggle -->
                    <button class="icon-btn" id="themeToggleBtn" onclick="toggleTheme()" title="Toggle Theme">
                        <i class="fa-solid fa-moon"></i>
                    </button>
                    <!-- Notifications -->
                    <div class="dropdown" id="notifDropdown">
                        <button class="icon-btn neumorphic" onclick="toggleDropdown('notifDropdown'); if (window._loadNotifs) _loadNotifs();">
                            <i class="fa-regular fa-bell"></i>
                            <?php if ($notif_count > 0): ?>
                                <span class="badge"><?= $notif_count ?></span>
                            <?php endif; ?>
                        </button>
                        <div class="dropdown-menu notif-menu">
                            <div class="dropdown-header">
                                <h4>Notifications</h4> <a href="#">Mark all read</a>
                            </div>
                            <div id="notif-list">
                                <p class="empty-msg">Loading...</p>
                            </div>
                            <div class="notif-footer">
                                <a href="<?= BASE_URL ?>notifications.php"><i class="fa-solid fa-list-check"></i> View All Notifications</a>
                            </div>
                        </div>
                    </div>
                    <!-- Profile -->
                    <div class="dropdown" id="profileDropdown">
                        <button class="profile-btn" onclick="toggleDropdown('profileDropdown')">
                            <?= renderAvatar($avatar, $name, 36) ?>
                            <div class="profile-info">
                                <span class="profile-name"><?= htmlspecialchars($name) ?></span>
                                <span class="profile-role"><?= ucfirst($role) ?></span>
                            </div>
                            <i class="fa-solid fa-chevron-down"></i>
                        </button>
                        <div class="dropdown-menu">
                            <a href="<?= BASE_URL ?><?= $role ?>/profile.php"><i class="fa-solid fa-user"></i> My
                                Profile</a>
                            <a href="<?= BASE_URL ?><?= $role ?>/settings.php"><i class="fa-solid fa-gear"></i>
                                Settings</a>
                            <hr>
                            <a href="<?= BASE_URL ?>php/logout.php" class="danger"><i
                                    class="fa-solid fa-right-from-bracket"></i> Logout</a>
                        </div>
                    </div>
                </div>
            </header>

            <!-- Page Content -->
            <main class="page-content">