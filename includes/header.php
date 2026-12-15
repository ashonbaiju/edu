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
$studentFeeStatus = null;
if (($_SESSION['role'] ?? '') === 'teacher') {
    syncPendingBatchRequestNotificationsForTeacher($conn, (int)$_SESSION['user_id']);
    syncPendingPtmNotificationsForTeacher($conn, (int)$_SESSION['user_id']);
} elseif (($_SESSION['role'] ?? '') === 'student') {
    require_once __DIR__ . '/fee_revenue_helper.php';
    $studentFeeStatus = getStudentFeeRestrictionStatus($conn, (int)$_SESSION['user_id']);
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

    function _syncGroupBadges() {
        document.querySelectorAll('.nav-group').forEach(function(grp){
            var gBadge = grp.querySelector('.nav-group-badge');
            if (!gBadge) return;
            var total = 0;
            grp.querySelectorAll('.nav-group-inner .nav-badge[data-nav-badge]').forEach(function(b){
                if (b.style.display !== 'none') {
                    var txt = b.textContent.replace('+', '');
                    total += (parseInt(txt, 10) || 0);
                }
            });
            gBadge.textContent = total > 99 ? '99+' : String(total);
            gBadge.style.display = total > 0 ? 'inline-flex' : 'none';
        });
    }

    function _applySidebarCounts(sc) {
        if (!sc) return;
        document.querySelectorAll('.nav-badge[data-nav-badge]').forEach(function(el){
            var key = el.getAttribute('data-nav-badge');
            var v = parseInt(sc[key] || 0, 10) || 0;
            el.textContent = v > 99 ? '99+' : String(v);
            el.style.display = v > 0 ? 'inline-flex' : 'none';
        });
        _syncGroupBadges();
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
                    var isExam = (n.type === 'exam') || (n.title && (n.title.indexOf('New Exam') === 0 || n.title.indexOf('Exam Ready') === 0));
                    var isResult = (n.type === 'result') || (n.title && n.title.indexOf('Result Published') === 0);
                    var isReq = (n.type === 'request') || (n.title && n.title.indexOf('Batch Join Request') !== -1);
                    var isPtm = (n.type === 'ptm') || (n.title && n.title.indexOf('PTM') !== -1);
                    var isPkg = (n.type === 'package') || (n.title && n.title.indexOf('Package') !== -1);
                    var isLiveClass = (n.type === 'live_class') || (n.title && n.title.indexOf('Live Class') !== -1);
                    var isFee = (n.type === 'fee') || (n.title && n.title.indexOf('Fee') !== -1);
                    var isSalary = (n.type === 'salary') || (n.title && n.title.indexOf('Salary') !== -1);
                    var icon = isMsg ? 'fa-comment-dots' : (isAssign ? 'fa-pen-to-square' : (isExam ? 'fa-file-pen' : (isResult ? 'fa-trophy' : (isReq ? 'fa-user-plus' : (isPtm ? 'fa-handshake' : (isPkg ? 'fa-box' : (isLiveClass ? 'fa-video' : (isFee ? 'fa-file-invoice-dollar' : (isSalary ? 'fa-wallet' : 'fa-bell')))))))));
                    var targetHref = isMsg ? (_notifBase + _userRole + '/messages.php') : (isAssign ? (_notifBase + _userRole + '/assignments.php') : (isExam ? (_notifBase + (_userRole === 'student' ? 'student/tests.php' : (_userRole === 'teacher' ? 'teacher/exams.php' : (_userRole === 'admin' ? 'admin/exams.php' : 'parent/results.php')))) : (isResult ? (_notifBase + (_userRole === 'student' ? 'student/results.php' : (_userRole === 'parent' ? 'parent/results.php' : (_userRole === 'teacher' ? 'teacher/exams.php?tab=results' : 'admin/exams.php?tab=results')))) : (isReq && _userRole === 'teacher' ? (_notifBase + 'teacher/requests.php') : (isPtm ? (_notifBase + (_userRole === 'teacher' ? 'teacher/ptm.php' : 'parent/ptm.php')) : (isPkg ? (_notifBase + (_userRole === 'parent' ? 'parent/packages.php' : 'student/classes.php?tab=packages')) : (isLiveClass ? (_notifBase + (_userRole === 'parent' ? 'parent/live-classes.php' : 'student/live-class.php')) : (isFee && (_userRole === 'parent' || _userRole === 'student') ? (_notifBase + _userRole + '/fees.php') : (isSalary && _userRole === 'teacher' ? (_notifBase + 'teacher/earnings.php') : '')))))))));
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

            <nav class="sidebar-nav" id="sidebarNav">
                <?php
                $navConfig = [
                    'admin' => [
                        'dashboard' => ['admin/dashboard.php', 'fa-gauge-high', 'Dashboard'],
                        'groups' => [
                            ['key' => 'admin_management', 'label' => 'Management', 'icon' => 'fa-briefcase', 'items' => [
                                ['admin/students.php', 'fa-users', 'Students', ['students']],
                                ['admin/teachers.php', 'fa-chalkboard-user', 'Teachers', ['teachers'], 'teachers'],
                                ['admin/verify_teacher.php', 'fa-shield-halved', 'OCR Verification', ['verify_teacher']],
                                ['admin/batches.php', 'fa-layer-group', 'Batches', ['batches']],
                                ['admin/attendance.php', 'fa-calendar-check', 'Attendance', ['attendance']],
                                ['admin/fees.php', 'fa-file-invoice-dollar', 'Fees', ['fees'], 'fees'],
                                ['admin/salary.php', 'fa-money-bill-wave', 'Salary', ['salary'], 'salary'],
                                ['admin/exams.php', 'fa-file-alt', 'Exams', ['exams']],
                            ]],
                            ['key' => 'admin_analytics', 'label' => 'Analytics', 'icon' => 'fa-chart-pie', 'items' => [
                                ['admin/reports.php', 'fa-chart-bar', 'Reports', ['reports']],
                                ['admin/ai-predictions.php', 'fa-brain', 'AI Predictions', ['ai-predictions']],
                                ['admin/ai-assistant.php', 'fa-robot', 'AI Chatbot & APIs', ['ai-assistant']],
                                ['admin/live-class-reports.php', 'fa-video', 'Live Classes', ['live-class-reports']],
                            ]],
                            ['key' => 'admin_comm', 'label' => 'Communication', 'icon' => 'fa-comments', 'items' => [
                                ['admin/notices.php', 'fa-bullhorn', 'Notices', ['notices']],
                                ['admin/messages.php', 'fa-envelope', 'Messages', ['messages'], 'messages'],
                                ['admin/complaints.php', 'fa-triangle-exclamation', 'Complaints', ['complaints'], 'complaints'],
                                ['admin/feedback.php', 'fa-star-half-alt', 'Feedback', ['feedback']],
                                ['admin/requests.php', 'fa-user-plus', 'Admission Req.', ['requests'], 'requests'],
                                ['admin/helpdesk.php', 'fa-headset', 'Help Desk', ['helpdesk'], 'helpdesk'],
                            ]],
                        ],
                    ],
                    'teacher' => [
                        'dashboard' => ['teacher/dashboard.php', 'fa-gauge-high', 'Dashboard'],
                        'groups' => [
                            ['key' => 'teacher_teaching', 'label' => 'Teaching', 'icon' => 'fa-chalkboard', 'items' => [
                                ['teacher/schedule.php', 'fa-calendar-alt', 'Schedule', ['schedule']],
                                ['teacher/batches.php', 'fa-layer-group', 'My Batches', ['batches']],
                                ['teacher/live-class.php', 'fa-video', 'Live Class', ['live-class'], 'live-class'],
                                ['teacher/attendance.php', 'fa-calendar-check', 'Attendance', ['attendance']],
                                ['teacher/assignments.php', 'fa-pen-to-square', 'Assignments', ['assignments', 'assignment-submissions']],
                                ['teacher/exams.php', 'fa-file-alt', 'Exams', ['exams', 'manage-questions', 'review-exam']],
                                ['teacher/materials.php', 'fa-book-open', 'Materials', ['materials']],
                            ]],
                            ['key' => 'teacher_students', 'label' => 'Students', 'icon' => 'fa-user-graduate', 'items' => [
                                ['teacher/students.php', 'fa-users', 'Students', ['students']],
                                ['teacher/aptitude-reports.php', 'fa-brain', 'Aptitude & AI', ['aptitude-reports']],
                                ['teacher/requests.php', 'fa-user-plus', 'Enrollment Req.', ['requests'], 'requests'],
                                ['teacher/ptm.php', 'fa-handshake', 'PTM Meetings', ['ptm'], 'ptm'],
                                ['teacher/doubts.php', 'fa-question-circle', 'Doubt Tracker', ['doubts'], 'doubts'],
                                ['teacher/messages.php', 'fa-comment-dots', 'Messages', ['messages'], 'messages'],
                            ]],
                            ['key' => 'teacher_finance', 'label' => 'Finance', 'icon' => 'fa-wallet', 'items' => [
                                ['teacher/earnings.php', 'fa-wallet', 'Earnings', ['earnings']],
                                ['teacher/salary-requests.php', 'fa-hand-holding-dollar', 'Requests', ['salary-requests'], 'salary-requests'],
                                ['teacher/packages.php', 'fa-box', 'Packages', ['packages']],
                            ]],
                            ['key' => 'teacher_comm', 'label' => 'Communication', 'icon' => 'fa-bullhorn', 'items' => [
                                ['teacher/notices.php', 'fa-bullhorn', 'Notices', ['notices']],
                                ['teacher/complaints.php', 'fa-triangle-exclamation', 'Complaints', ['complaints']],
                                ['teacher/feedback.php', 'fa-star-half-alt', 'Feedback', ['feedback']],
                            ]],
                            ['key' => 'teacher_profile', 'label' => 'Profile', 'icon' => 'fa-user-gear', 'items' => [
                                ['teacher/profile.php', 'fa-user-circle', 'Profile', ['profile']],
                                ['teacher/sessions.php', 'fa-handshake', '1 To 1 Sessions', ['sessions']],
                                ['teacher/offline-setup.php', 'fa-map-location-dot', 'Offline Setup', ['offline-setup']],
                                ['teacher/settings.php', 'fa-gear', 'Settings', ['settings']],
                            ]],
                        ],
                    ],
                    'student' => [
                        'dashboard' => ['student/dashboard.php', 'fa-gauge-high', 'Dashboard'],
                        'groups' => [
                            ['key' => 'student_academics', 'label' => 'Academics', 'icon' => 'fa-graduation-cap', 'items' => [
                                ['student/live-class.php', 'fa-video', 'Live Classes', ['live-class'], 'live-class'],
                                ['student/classes.php', 'fa-layer-group', 'My Batches', ['classes']],
                                ['student/schedule.php', 'fa-calendar-alt', 'Schedule', ['schedule']],
                                ['student/attendance.php', 'fa-calendar-check', 'Attendance', ['attendance']],
                                ['student/assignments.php', 'fa-pen-to-square', 'Assignments', ['assignments'], 'assignments'],
                                ['student/results.php', 'fa-trophy', 'Results', ['results']],
                                ['student/materials.php', 'fa-book-open', 'Study Materials', ['materials']],
                                ['student/tests.php', 'fa-file-pen', 'Exams', ['tests']],
                            ]],
                            ['key' => 'student_connect', 'label' => 'Connect', 'icon' => 'fa-comments', 'items' => [
                                ['student/notices.php', 'fa-bullhorn', 'Notice Board', ['notices']],
                                ['student/messages.php', 'fa-comment-dots', 'Messages', ['messages'], 'messages'],
                                ['student/doubts.php', 'fa-question-circle', 'Ask Doubts', ['doubts']],
                                ['student/forum.php', 'fa-comments', 'Forum', ['forum']],
                            ]],
                            ['key' => 'student_account', 'label' => 'My Account', 'icon' => 'fa-user-circle', 'items' => [
                                ['student/fees.php', 'fa-file-invoice-dollar', 'Fees', ['fees'], 'fees'],
                                ['student/performance.php', 'fa-chart-line', 'Performance', ['performance']],
                                ['student/ai-prediction.php', 'fa-brain', 'AI Insights', ['ai-prediction']],
                                ['student/complaints.php', 'fa-triangle-exclamation', 'Complaints', ['complaints']],
                                ['student/feedback.php', 'fa-star', 'Feedback', ['feedback']],
                                ['student/helpdesk.php', 'fa-headset', 'Help Desk', ['helpdesk']],
                                ['student/profile.php', 'fa-user-circle', 'Profile', ['profile']],
                                ['student/book-session.php', 'fa-calendar-plus', '1 To 1 Sessions', ['book-session']],
                                ['student/tuition-finder.php', 'fa-map-marked-alt', 'Find Tuition', ['tuition-finder']],
                                ['student/aptitude-results.php', 'fa-brain', 'Aptitude Test', ['aptitude-results', 'aptitude-test']],
                            ]],
                        ],
                    ],
                    'parent' => [
                        'dashboard' => ['parent/dashboard.php', 'fa-gauge-high', 'Dashboard'],
                        'groups' => [
                            ['key' => 'parent_academics', 'label' => 'Academics', 'icon' => 'fa-graduation-cap', 'items' => [
                                ['parent/attendance.php', 'fa-calendar-check', 'Attendance', ['attendance']],
                                ['parent/results.php', 'fa-trophy', 'Exam Results', ['results']],
                                ['parent/aptitude.php', 'fa-brain', 'Aptitude Results', ['aptitude']],
                                ['parent/assignments.php', 'fa-pen-to-square', 'Assignments', ['assignments']],
                                ['parent/schedule.php', 'fa-calendar-alt', 'Schedule', ['schedule']],
                            ]],
                            ['key' => 'parent_monitoring', 'label' => 'Monitoring', 'icon' => 'fa-desktop', 'items' => [
                                ['parent/live-classes.php', 'fa-video', 'Live Classes', ['live-classes'], 'live-classes'],
                                ['parent/fees.php', 'fa-file-invoice-dollar', 'Fees', ['fees'], 'fees'],
                                ['parent/packages.php', 'fa-box', 'Packages', ['packages'], 'packages'],
                                ['parent/reports.php', 'fa-chart-line', 'Progress Reports', ['reports']],
                            ]],
                            ['key' => 'parent_comm', 'label' => 'Communication', 'icon' => 'fa-comments', 'items' => [
                                ['parent/messages.php', 'fa-comment-dots', 'Messages', ['messages'], 'messages'],
                                ['parent/ptm.php', 'fa-handshake', 'PTM Request', ['ptm'], 'ptm'],
                                ['parent/complaints.php', 'fa-triangle-exclamation', 'Complaints', ['complaints']],
                            ]],
                            ['key' => 'parent_account', 'label' => 'Account', 'icon' => 'fa-user-gear', 'items' => [
                                ['parent/child-profile.php', 'fa-child', 'Child Profile', ['child-profile']],
                                ['parent/settings.php', 'fa-gear', 'Settings', ['settings']],
                            ]],
                        ],
                    ],
                ];
                $roleNav = $navConfig[$role] ?? null;
                if ($roleNav):
                    $dash = $roleNav['dashboard'];
                ?>
                    <a href="<?= BASE_URL . $dash[0] ?>" class="nav-link <?= $current_page === 'dashboard' ? 'active' : '' ?>">
                        <i class="fa-solid <?= $dash[1] ?>"></i><span><?= htmlspecialchars($dash[2]) ?></span>
                    </a>
                    <?php foreach ($roleNav['groups'] as $grp):
                        $grpHasActive = false;
                        $grpTotalBadge = 0;
                        foreach ($grp['items'] as $it) {
                            if (in_array($current_page, $it[3], true)) $grpHasActive = true;
                            if (!empty($it[4])) $grpTotalBadge += (int)($sidebarCounts[$it[4]] ?? 0);
                        }
                        $grpBadgeDisplay = $grpTotalBadge > 99 ? '99+' : (string)$grpTotalBadge;
                    ?>
                        <div class="nav-group <?= $grpHasActive ? 'open has-active' : '' ?>" data-nav-group="<?= htmlspecialchars($grp['key']) ?>">
                            <button type="button" class="nav-group-toggle" aria-expanded="<?= $grpHasActive ? 'true' : 'false' ?>" onclick="window._toggleNavGroup(this)">
                                <i class="fa-solid <?= $grp['icon'] ?>"></i>
                                <span><?= htmlspecialchars($grp['label']) ?></span>
                                <span class="nav-badge nav-group-badge" style="<?= $grpTotalBadge > 0 ? '' : 'display:none;' ?>"><?= $grpBadgeDisplay ?></span>
                                <i class="fa-solid fa-chevron-down nav-group-chevron"></i>
                            </button>
                            <div class="nav-group-items">
                                <div class="nav-group-inner">
                                    <?php foreach ($grp['items'] as $it):
                                        $isItemActive = in_array($current_page, $it[3], true);
                                        $badgeKey = $it[4] ?? null;
                                    ?>
                                        <a href="<?= BASE_URL . $it[0] ?>" class="nav-link <?= $isItemActive ? 'active' : '' ?>">
                                            <i class="fa-solid <?= $it[1] ?>"></i><span><?= htmlspecialchars($it[2]) ?></span><?= $badgeKey ? renderNavBadge($sidebarCounts, $badgeKey) : '' ?>
                                        </a>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </nav>
            <script>
            (function(){
                var storageKey = 'edusys_open_nav_group_<?= htmlspecialchars($role, ENT_QUOTES, 'UTF-8') ?>';
                window._toggleNavGroup = function(btn) {
                    var grp = btn.closest('.nav-group');
                    if (!grp) return;
                    var wasOpen = grp.classList.contains('open');
                    // Accordion behavior: collapse other groups so one main menu stays expanded cleanly
                    document.querySelectorAll('#sidebarNav .nav-group.open').forEach(function(other){
                        if (other !== grp) {
                            other.classList.remove('open');
                            var ob = other.querySelector('.nav-group-toggle');
                            if (ob) ob.setAttribute('aria-expanded', 'false');
                        }
                    });
                    if (wasOpen) {
                        grp.classList.remove('open');
                        btn.setAttribute('aria-expanded', 'false');
                        try { localStorage.removeItem(storageKey); } catch (e) {}
                    } else {
                        grp.classList.add('open');
                        btn.setAttribute('aria-expanded', 'true');
                        try { localStorage.setItem(storageKey, grp.getAttribute('data-nav-group') || ''); } catch (e) {}
                    }
                };
                // Restore last opened group if no active item opened one automatically
                document.addEventListener('DOMContentLoaded', function(){
                    var activeGrp = document.querySelector('#sidebarNav .nav-group.has-active');
                    if (!activeGrp) {
                        try {
                            var saved = localStorage.getItem(storageKey);
                            if (saved) {
                                var target = document.querySelector('#sidebarNav .nav-group[data-nav-group="' + saved + '"]');
                                if (target) {
                                    target.classList.add('open');
                                    var tb = target.querySelector('.nav-group-toggle');
                                    if (tb) tb.setAttribute('aria-expanded', 'true');
                                }
                            }
                        } catch (e) {}
                    }
                });
            })();
            </script>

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