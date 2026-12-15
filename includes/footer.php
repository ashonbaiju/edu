</main><!-- /page-content -->
</div><!-- /main-layout -->
</div><!-- /app-wrapper -->

<!-- EduBot AI Assistant -->
<?php require_once __DIR__ . '/chatbot_widget.php'; echo $chatbotWidget; ?>

<?php
if (($role ?? '') === 'student' && isset($conn) && isset($_SESSION['user_id'])) {
    require_once __DIR__ . '/fee_revenue_helper.php';
    $feeSummary = getStudentPendingFeeSummary($conn, (int)$_SESSION['user_id']);
    if ($feeSummary['pending_count'] > 0 && !empty($feeSummary['latest'])) {
        $lf = $feeSummary['latest'];
        $isRestricted = !empty($feeSummary['is_restricted']);
        $inAlertWindow = !empty($feeSummary['in_alert_window']);
        $daysLeft = (int)($feeSummary['days_remaining'] ?? 10);
        $daysOverdue = (int)($lf['days_past_due'] ?? 0);
        $popupStateTag = $isRestricted ? 'restricted' : ($inAlertWindow ? ('alert_' . $daysLeft) : 'pending');
        $popupKey = 'edusys_fee_popup_' . (int)$feeSummary['student_id'] . '_' . (int)$feeSummary['max_id'] . '_' . (int)$feeSummary['pending_count'] . '_' . $popupStateTag;
        $isOverdue = $isRestricted || (($lf['status'] ?? '') === 'overdue') || $daysOverdue > 0;
        $dueStr = !empty($lf['due_date']) ? date('M d, Y', strtotime($lf['due_date'])) : 'Pay soon';
        $latestDesc = trim((string)($lf['description'] ?? 'Monthly Tuition Fee'));
        $latestId = (int)$lf['id'];
        $latestAmt = (float)$lf['amount'];
        $payHref = BASE_URL . 'student/fees.php?pay_fee_id=' . $latestId;
?>
<!-- Student Pending Fee Due Pop-up -->
<div id="studentFeeDuePopup" role="dialog" aria-label="Fee Due Reminder"
     style="display:none;position:fixed;bottom:98px;right:24px;z-index:99990;max-width:340px;width:calc(100vw - 32px);background:var(--surface,#ffffff);border:1px solid <?= $isOverdue ? '#ef4444' : '#f59e0b' ?>;border-left:5px solid <?= $isOverdue ? '#ef4444' : '#f59e0b' ?>;border-radius:14px;box-shadow:0 16px 38px rgba(15,23,42,0.18);padding:15px 16px;color:var(--text-primary,#1e293b);animation:feePopIn .25s ease-out;">
    <button type="button" onclick="dismissStudentFeePopup()" aria-label="Close"
            style="position:absolute;top:10px;right:10px;width:26px;height:26px;border:none;border-radius:50%;background:rgba(148,163,184,0.18);color:var(--text-secondary,#64748b);cursor:pointer;display:flex;align-items:center;justify-content:center;font-size:14px;line-height:1;">
        <i class="fa-solid fa-xmark"></i>
    </button>
    <div style="display:flex;align-items:flex-start;gap:12px;padding-right:24px;">
        <div style="width:38px;height:38px;border-radius:10px;flex-shrink:0;background:<?= $isOverdue ? 'rgba(239,68,68,0.12)' : 'rgba(245,158,11,0.14)' ?>;color:<?= $isOverdue ? '#ef4444' : '#d97706' ?>;display:flex;align-items:center;justify-content:center;font-size:1.05rem;">
            <i class="fa-solid <?= $isRestricted ? 'fa-lock' : 'fa-file-invoice-dollar' ?>"></i>
        </div>
        <div style="flex:1;min-width:0;">
            <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:3px;">
                <strong style="font-size:0.92rem;"><?= $isRestricted ? 'Access Restricted' : ($isOverdue ? 'Fee Overdue' : 'Fee Pending') ?></strong>
                <span style="font-size:0.72rem;font-weight:700;padding:2px 8px;border-radius:999px;background:<?= $isOverdue ? 'rgba(239,68,68,0.14)' : 'rgba(245,158,11,0.18)' ?>;color:<?= $isOverdue ? '#dc2626' : '#b45309' ?>;">
                    <?= (int)$feeSummary['pending_count'] ?> Due
                </span>
            </div>
            <div style="font-size:1.15rem;font-weight:800;color:var(--primary,#6c63ff);margin-bottom:2px;">
                ₹<?= number_format($latestAmt, 2) ?>
            </div>
            <div style="font-size:0.8rem;color:var(--text-secondary,#64748b);white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="<?= htmlspecialchars($latestDesc) ?>">
                <?= htmlspecialchars($latestDesc) ?>
            </div>
            <div style="font-size:0.75rem;color:var(--text-secondary,#64748b);margin-top:2px;">
                <i class="fa-regular fa-calendar"></i> Due: <?= htmlspecialchars($dueStr) ?>
            </div>
            <?php if ($isRestricted): ?>
            <div style="font-size:0.74rem;color:#dc2626;font-weight:600;margin-top:4px;">
                Overdue &gt;10 days — batch &amp; live class access locked until paid.
            </div>
            <?php elseif ($inAlertWindow): ?>
            <div style="font-size:0.74rem;color:#b45309;font-weight:600;margin-top:4px;">
                <?= $daysLeft === 0 ? 'Final day! Pay today to avoid class restriction.' : ($daysLeft . ' day(s) left before batch &amp; live class restriction.') ?>
            </div>
            <?php endif; ?>
            <?php if ((int)$feeSummary['pending_count'] > 1): ?>
            <div style="font-size:0.74rem;color:var(--text-secondary,#64748b);margin-top:4px;padding-top:4px;border-top:1px dashed var(--border-color,#e2e8f0);">
                All <?= (int)$feeSummary['pending_count'] ?> pending fees total: <strong>₹<?= number_format((float)$feeSummary['pending_total'], 2) ?></strong>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:12px;">
        <?php if ((int)$feeSummary['pending_count'] > 1): ?>
        <a href="<?= htmlspecialchars(BASE_URL . 'student/fees.php', ENT_QUOTES, 'UTF-8') ?>" class="btn btn-outline btn-sm" style="font-size:0.78rem;padding:6px 10px;">View All</a>
        <?php else: ?>
        <button type="button" onclick="dismissStudentFeePopup()" class="btn btn-outline btn-sm" style="font-size:0.78rem;padding:6px 12px;">Later</button>
        <?php endif; ?>
        <button type="button" onclick="triggerStudentFeePayNow(<?= $latestId ?>, <?= $latestAmt ?>, '<?= htmlspecialchars($payHref, ENT_QUOTES, 'UTF-8') ?>')" class="btn btn-primary btn-sm" style="font-size:0.8rem;padding:6px 14px;">
            <i class="fa-solid fa-credit-card"></i> Pay Now
        </button>
    </div>
</div>
<style>
@keyframes feePopIn { from { opacity: 0; transform: translateY(14px); } to { opacity: 1; transform: translateY(0); } }
</style>
<script>
(function () {
    var key = <?= json_encode($popupKey) ?>;
    var el = document.getElementById('studentFeeDuePopup');
    if (el && !sessionStorage.getItem(key)) {
        el.style.display = 'block';
    }
    window.dismissStudentFeePopup = function () {
        sessionStorage.setItem(key, '1');
        if (el) el.style.display = 'none';
    };
    window.triggerStudentFeePayNow = function (feeId, amt, fallbackHref) {
        if (typeof window.openPayModal === 'function') {
            if (el) el.style.display = 'none';
            window.openPayModal(feeId, amt);
        } else {
            window.location.href = fallbackHref;
        }
    };
})();
</script>
<?php
    }
}
?>

<script src="<?= BASE_URL ?>js/dashboard.js"></script>
<script>
// #region agent log
(function () {
    if (typeof window.openModal !== 'function') {
        window.openModal = function (id) {
            var el = document.getElementById(id);
            if (el) { el.classList.add('open'); document.body.style.overflow = 'hidden'; }
        };
    }
    if (typeof window.closeModal !== 'function') {
        window.closeModal = function (id) {
            var el = document.getElementById(id);
            if (el) { el.classList.remove('open'); document.body.style.overflow = ''; }
        };
    }
})();
// #endregion
</script>
</body>
</html>