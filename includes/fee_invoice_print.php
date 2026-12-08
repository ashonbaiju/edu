<?php
/**
 * Shared Single-Page Fee Invoice / Bill Printer — EduSys
 * Renders #invoicePrintSheet, A4 single-page print styles, and printFeeInvoice(fee) JS.
 */
function renderFeeInvoicePrinter(array $studentMeta): void
{
    $metaJson = json_encode([
        'name'  => $studentMeta['name'] ?? 'Student',
        'roll'  => $studentMeta['roll'] ?? '-',
        'grade' => $studentMeta['grade'] ?? '-',
        'email' => $studentMeta['email'] ?? '-',
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!-- Single-Page Printable Invoice Sheet (Only shown during print / Save as PDF) -->
<div id="invoicePrintSheet" style="display:none;"></div>
<style>
@page {
    size: A4 portrait;
    margin: 12mm;
}
@media print {
    html, body.printing-invoice {
        background: #ffffff !important;
        color: #111827 !important;
        margin: 0 !important;
        padding: 0 !important;
        height: auto !important;
        overflow: visible !important;
        -webkit-print-color-adjust: exact !important;
        print-color-adjust: exact !important;
    }
    body.printing-invoice > *:not(#invoicePrintSheet) {
        display: none !important;
    }
    body.printing-invoice > #invoicePrintSheet {
        display: block !important;
        visibility: visible !important;
        position: static !important;
        width: 100% !important;
        max-width: 186mm !important;
        margin: 0 auto !important;
        background: #ffffff !important;
        color: #000000 !important;
        font-family: 'Inter', Arial, Helvetica, sans-serif !important;
        page-break-inside: avoid !important;
        break-inside: avoid !important;
    }
    body.printing-invoice > #invoicePrintSheet * {
        visibility: visible !important;
    }
}
</style>
<script>
const INV_STUDENT = <?= $metaJson ?>;

function escInvHtml(v) {
    const d = document.createElement('div');
    d.textContent = v == null ? '' : String(v);
    return d.innerHTML;
}

function fmtMoneyInr(val) {
    return '₹' + (parseFloat(val) || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
}

document.addEventListener('DOMContentLoaded', function () {
    const sheet = document.getElementById('invoicePrintSheet');
    if (sheet && sheet.parentElement !== document.body) {
        document.body.appendChild(sheet);
    }
});

function printFeeInvoice(fee) {
    if (!fee) return;
    let sheet = document.getElementById('invoicePrintSheet');
    if (!sheet) {
        sheet = document.createElement('div');
        sheet.id = 'invoicePrintSheet';
        sheet.style.display = 'none';
    }
    // Always mount directly on <body> so hiding .app-wrapper during @media print never hides the invoice
    if (sheet.parentElement !== document.body) {
        document.body.appendChild(sheet);
    }

    const invNo = 'INV-' + String(fee.id || '0').padStart(5, '0');
    const paidWhen = fee.paid_at ? fee.paid_at : (fee.paid_date || new Date().toISOString().slice(0, 10));
    const amtFmt = fmtMoneyInr(fee.amount);
    const zeroFmt = fmtMoneyInr(0);

    sheet.innerHTML = `
        <div style="padding:10px 6px;background:#ffffff;color:#111111;font-family:'Inter',Arial,Helvetica,sans-serif;font-size:12.5px;line-height:1.5;">
            <!-- Top Standard Header -->
            <div style="display:flex;justify-content:space-between;align-items:flex-start;padding-bottom:20px;border-bottom:2px solid #111111;margin-bottom:24px;">
                <div>
                    <div style="font-size:20px;font-weight:800;letter-spacing:-0.01em;color:#000000;">EduSys Tuition System</div>
                    <div style="font-size:11.5px;color:#444444;margin-top:4px;">Academic Management &amp; Tuition Portal</div>
                    <div style="font-size:11.5px;color:#444444;">Digital Accounts Department</div>
                </div>
                <div style="text-align:right;">
                    <div style="font-size:28px;font-weight:800;letter-spacing:0.06em;color:#000000;line-height:1;">INVOICE</div>
                    <div style="margin-top:8px;font-size:12px;color:#222222;"><strong>Invoice #:</strong> ${escInvHtml(invNo)}</div>
                    <div style="font-size:12px;color:#444444;"><strong>Date Issued:</strong> ${escInvHtml(paidWhen)}</div>
                </div>
            </div>

            <!-- Billing & Invoice Metadata Row -->
            <div style="display:flex;justify-content:space-between;gap:36px;margin-bottom:26px;">
                <div style="flex:1;">
                    <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:0.1em;color:#555555;margin-bottom:6px;">Bill To</div>
                    <div style="font-size:14.5px;font-weight:700;color:#000000;">${escInvHtml(INV_STUDENT.name)}</div>
                    <div style="font-size:12px;color:#333333;margin-top:3px;">Roll Number: ${escInvHtml(INV_STUDENT.roll)}</div>
                    <div style="font-size:12px;color:#333333;">Grade / Class: ${escInvHtml(INV_STUDENT.grade)}</div>
                    <div style="font-size:12px;color:#333333;">Email: ${escInvHtml(INV_STUDENT.email)}</div>
                </div>
                <div style="width:270px;">
                    <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:0.1em;color:#555555;margin-bottom:6px;">Payment Summary</div>
                    <table style="width:100%;border-collapse:collapse;font-size:12px;">
                        <tr>
                            <td style="padding:3px 0;color:#444444;">Status</td>
                            <td style="padding:3px 0;text-align:right;font-weight:700;color:#000000;">PAID</td>
                        </tr>
                        <tr>
                            <td style="padding:3px 0;color:#444444;">Payment Method</td>
                            <td style="padding:3px 0;text-align:right;font-weight:600;color:#000000;">${escInvHtml(fee.payment_method || 'Online')}</td>
                        </tr>
                        <tr>
                            <td style="padding:3px 0;color:#444444;">Transaction ID</td>
                            <td style="padding:3px 0;text-align:right;font-weight:600;color:#000000;">${escInvHtml(fee.transaction_id || 'N/A')}</td>
                        </tr>
                        <tr>
                            <td style="padding:3px 0;color:#444444;">Due Date</td>
                            <td style="padding:3px 0;text-align:right;color:#000000;">${escInvHtml(fee.due_date || '-')}</td>
                        </tr>
                    </table>
                </div>
            </div>

            <!-- Standard Line-Items Table -->
            <table style="width:100%;border-collapse:collapse;margin-bottom:24px;">
                <thead>
                    <tr style="border-top:1.5px solid #111111;border-bottom:1.5px solid #111111;background:#f5f5f5;">
                        <th style="padding:10px 8px;text-align:left;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:#000000;width:36px;">#</th>
                        <th style="padding:10px 8px;text-align:left;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:#000000;">Description</th>
                        <th style="padding:10px 8px;text-align:center;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:#000000;width:60px;">Qty</th>
                        <th style="padding:10px 8px;text-align:right;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:#000000;width:110px;">Unit Price</th>
                        <th style="padding:10px 8px;text-align:right;font-size:10.5px;font-weight:700;text-transform:uppercase;letter-spacing:0.06em;color:#000000;width:120px;">Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <tr style="border-bottom:1px solid #d4d4d4;">
                        <td style="padding:14px 8px;vertical-align:top;color:#333333;">1</td>
                        <td style="padding:14px 8px;vertical-align:top;">
                            <div style="font-weight:700;color:#000000;">${escInvHtml(fee.description || 'Monthly Tuition Fee')}</div>
                            <div style="font-size:11px;color:#555555;margin-top:2px;">Tuition Fee Billing &middot; Paid on ${escInvHtml(paidWhen)}</div>
                        </td>
                        <td style="padding:14px 8px;vertical-align:top;text-align:center;color:#111111;">1</td>
                        <td style="padding:14px 8px;vertical-align:top;text-align:right;color:#111111;">${amtFmt}</td>
                        <td style="padding:14px 8px;vertical-align:top;text-align:right;font-weight:700;color:#000000;">${amtFmt}</td>
                    </tr>
                </tbody>
            </table>

            <!-- Notes + Totals Section -->
            <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:32px;margin-bottom:36px;">
                <div style="flex:1;padding-top:4px;">
                    <div style="font-size:10px;font-weight:700;text-transform:uppercase;letter-spacing:0.08em;color:#555555;margin-bottom:6px;">Terms &amp; Notes</div>
                    <p style="margin:0;font-size:11.5px;color:#444444;line-height:1.55;">
                        Thank you for your payment. Payment has been received in full and recorded in the EduSys Tuition System.
                        Please keep this invoice for your academic and fee records.
                    </p>
                </div>
                <div style="width:270px;">
                    <table style="width:100%;border-collapse:collapse;font-size:12.5px;">
                        <tr>
                            <td style="padding:5px 0;color:#444444;">Subtotal</td>
                            <td style="padding:5px 0;text-align:right;color:#111111;">${amtFmt}</td>
                        </tr>
                        <tr>
                            <td style="padding:5px 0 8px;color:#444444;">Tax / Discount</td>
                            <td style="padding:5px 0 8px;text-align:right;color:#111111;">${zeroFmt}</td>
                        </tr>
                        <tr style="border-top:1.5px solid #111111;">
                            <td style="padding:9px 0 5px;font-weight:800;font-size:14px;color:#000000;">Invoice Total</td>
                            <td style="padding:9px 0 5px;text-align:right;font-weight:800;font-size:14px;color:#000000;">${amtFmt}</td>
                        </tr>
                        <tr>
                            <td style="padding:4px 0;color:#444444;">Amount Paid</td>
                            <td style="padding:4px 0;text-align:right;font-weight:700;color:#000000;">${amtFmt}</td>
                        </tr>
                        <tr style="border-top:1px solid #d4d4d4;">
                            <td style="padding:7px 0 0;font-weight:700;color:#000000;">Balance Due</td>
                            <td style="padding:7px 0 0;text-align:right;font-weight:700;color:#000000;">${zeroFmt}</td>
                        </tr>
                    </table>
                </div>
            </div>

            <!-- Standard Footer -->
            <div style="border-top:1px solid #d4d4d4;padding-top:14px;display:flex;justify-content:space-between;align-items:flex-end;font-size:11px;color:#555555;">
                <div>
                    <div>Computer-generated invoice &middot; No signature required.</div>
                </div>
                <div style="text-align:right;">
                    <div style="font-weight:700;color:#000000;">EduSys Accounts</div>
                    <div>Verified Payment Receipt</div>
                </div>
            </div>
        </div>
    `;

    document.body.classList.add('printing-invoice');
    const cleanup = () => {
        document.body.classList.remove('printing-invoice');
        window.removeEventListener('afterprint', cleanup);
        window.removeEventListener('focus', cleanupOnFocus);
    };
    const cleanupOnFocus = () => setTimeout(cleanup, 300);
    window.addEventListener('afterprint', cleanup);
    setTimeout(() => {
        window.addEventListener('focus', cleanupOnFocus, { once: true });
        window.print();
    }, 80);
}
</script>
<?php
}
