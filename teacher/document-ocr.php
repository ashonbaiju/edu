<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'ocr_ai_analyze') {
    require_once '../includes/auth.php';
    require_once '../config/db.php';
    require_once '../includes/ocr_helper.php';
    requireRole('teacher');
    handleOcrAiPostRequest($conn, 'teacher', $_SESSION['name'] ?? 'Teacher', $_SESSION['user_id'] ?? 0);
}
require_once '../includes/header.php';
requireRole('teacher');
?>

<div class="page-header">
    <div>
        <h1>Document OCR &amp; AI Analyzer</h1>
        <p>Scan uploaded images or PDFs accurately and analyze the extracted content directly inside the website.</p>
    </div>
</div>

<div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:20px; align-items:start;">
    <!-- Upload & Scan Card -->
    <div class="form-card">
        <h3><i class="fa-solid fa-file-arrow-up" style="color:var(--primary);"></i> Upload Document</h3>
        <div class="form-group">
            <label>Select Image or PDF Document *</label>
            <input type="file" id="docOcrFileInput" class="form-control" accept=".pdf,.jpg,.jpeg,.png,.webp" onchange="startTeacherDocumentOcr()">
            <small style="color:var(--text-secondary);">Supports printed documents, handwritten notes, certificates, question papers &amp; multi-page PDFs (up to 8 pages per scan).</small>
        </div>
        <div class="form-group" style="margin-top:12px;">
            <label>Document Label / Topic (Optional)</label>
            <input type="text" id="docOcrTitle" class="form-control" placeholder="e.g. Physics Unit 3 Worksheet">
        </div>
        <div class="form-group" style="margin-top:12px;">
            <label>Analysis Focus / Prompt (Optional)</label>
            <input type="text" id="docOcrPrompt" class="form-control" placeholder="e.g. Summarize key points, list formulas, or check mistakes">
        </div>
        <div style="display:flex; align-items:center; gap:10px; margin-top:12px; flex-wrap:wrap;">
            <label style="font-size:0.84rem; display:flex; align-items:center; gap:6px; cursor:pointer;">
                <input type="checkbox" id="docOcrDeepMode"> Deep Image OCR (Force raster OCR on PDFs &amp; low-contrast photos)
            </label>
        </div>
        <div style="display:flex; gap:10px; margin-top:16px; flex-wrap:wrap;">
            <button type="button" id="docScanBtn" class="btn btn-primary" onclick="startTeacherDocumentOcr()">
                <i class="fa-solid fa-magnifying-glass-chart"></i> Scan &amp; Analyze
            </button>
            <button type="button" id="docAiReanalyzeBtn" class="btn btn-outline" onclick="analyzeTeacherOcrText()" disabled>
                <i class="fa-solid fa-wand-magic-sparkles"></i> Re-Run AI Analysis
            </button>
        </div>

        <div id="docOcrProgressWrap" style="display:none; margin-top:14px;">
            <div style="display:flex; justify-content:space-between; font-size:0.82rem; color:var(--text-secondary); margin-bottom:4px;">
                <span id="docOcrStatus">Initializing OCR...</span>
                <span id="docOcrPct">0%</span>
            </div>
            <div style="height:8px; background:var(--border-color); border-radius:99px; overflow:hidden;">
                <div id="docOcrBar" style="height:100%; width:0%; background:var(--primary); transition:width .2s;"></div>
            </div>
        </div>

        <div style="margin-top:18px;">
            <h4 style="margin:0 0 8px; font-size:0.92rem;">Document Preview</h4>
            <div id="docOcrPreview" style="padding:12px; border-radius:10px; background:var(--bg-secondary); border:1px solid var(--border-color); min-height:220px; max-height:420px; overflow:auto; text-align:center;">
                <p class="empty-msg" style="padding:40px 10px;">Select an image or PDF above to preview and scan.</p>
            </div>
        </div>
    </div>

    <!-- Results & In-Website Analysis Card -->
    <div class="form-card">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
            <h3 style="margin:0;"><i class="fa-solid fa-microchip" style="color:var(--primary);"></i> OCR Extraction &amp; Analysis</h3>
            <div style="display:flex; gap:6px; flex-wrap:wrap;">
                <span id="docConfBadge" class="badge badge-info">Idle</span>
                <span id="docClarityBadge" class="badge badge-secondary" style="display:none;"></span>
            </div>
        </div>

        <div id="docStatsRow" style="display:none; grid-template-columns:repeat(auto-fit, minmax(110px, 1fr)); gap:10px; margin-bottom:14px;"></div>

        <div style="margin-bottom:14px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                <label style="margin:0; font-weight:600; font-size:0.88rem;">Extracted Text (Editable)</label>
                <div style="display:flex; gap:6px;">
                    <button type="button" class="btn btn-outline btn-sm" onclick="copyTeacherOcrText()"><i class="fa-regular fa-copy"></i> Copy</button>
                    <button type="button" class="btn btn-outline btn-sm" onclick="downloadTeacherOcrText()"><i class="fa-solid fa-download"></i> .TXT</button>
                </div>
            </div>
            <textarea id="docExtractedText" class="form-control" rows="10" style="font-size:0.84rem; line-height:1.5;" placeholder="Scanned text will appear here..."></textarea>
        </div>

        <div>
            <h4 style="margin:0 0 8px; font-size:0.95rem;"><i class="fa-solid fa-wand-magic-sparkles" style="color:var(--primary);"></i> Document Analysis</h4>
            <div id="docAiResultBox" style="padding:14px; border-radius:10px; background:var(--bg-secondary); border:1px solid var(--border-color); font-size:0.86rem; line-height:1.6;">
                Upload and scan a document to view structured AI summary, key concepts, dates/numbers, and insights right here.
            </div>
        </div>
    </div>
</div>

<script src="<?= BASE_URL ?>js/edusys_ocr.js"></script>
<script>
async function startTeacherDocumentOcr() {
    const file = document.getElementById('docOcrFileInput')?.files?.[0];
    if (!file) {
        alert('Please choose an image or PDF document first.');
        return;
    }

    const scanBtn = document.getElementById('docScanBtn');
    const reBtn = document.getElementById('docAiReanalyzeBtn');
    const progWrap = document.getElementById('docOcrProgressWrap');
    const st = document.getElementById('docOcrStatus');
    const pct = document.getElementById('docOcrPct');
    const bar = document.getElementById('docOcrBar');
    const confBadge = document.getElementById('docConfBadge');
    const clarityBadge = document.getElementById('docClarityBadge');
    const previewBox = document.getElementById('docOcrPreview');
    const statsRow = document.getElementById('docStatsRow');
    const textArea = document.getElementById('docExtractedText');

    scanBtn.disabled = true;
    reBtn.disabled = true;
    progWrap.style.display = 'block';
    confBadge.textContent = 'Scanning...';
    confBadge.className = 'badge badge-info';
    clarityBadge.style.display = 'none';

    try {
        const deepMode = !!document.getElementById('docOcrDeepMode')?.checked;
        const res = await EduSysOCR.scanDocument(file, {
            maxPages: 8,
            forceOcr: deepMode,
            deepScan: deepMode,
            onProgress: (p, msg) => {
                st.textContent = msg;
                pct.textContent = p + '%';
                bar.style.width = p + '%';
            }
        });

        textArea.value = res.text || '';
        reBtn.disabled = !(res.text && res.text.trim().length > 0);

        confBadge.textContent = 'OCR Confidence: ' + res.confidence + '%';
        confBadge.className = res.confidence >= 65 ? 'badge badge-success' : 'badge badge-warning';
        clarityBadge.style.display = 'inline-flex';
        clarityBadge.textContent = 'Clarity: ' + res.clarity.label + ' (' + res.clarity.score + '%)';

        if (res.previewDataUrls && res.previewDataUrls.length) {
            previewBox.innerHTML = res.previewDataUrls.map((u, i) =>
                `<div style="margin-bottom:10px;"><img src="${u}" style="max-width:100%; border-radius:6px; border:1px solid var(--border-color);" alt="Page ${i + 1}"></div>`
            ).join('');
        } else {
            previewBox.innerHTML = '<p class="empty-msg">Preview not available.</p>';
        }

        const metrics = EduSysOCR.analyzeGeneralText(res);
        statsRow.style.display = 'grid';
        statsRow.innerHTML = `
            <div style="padding:10px;border-radius:8px;background:var(--bg-secondary);border:1px solid var(--border-color);">
                <div style="font-size:0.74rem;color:var(--text-secondary);">Words</div>
                <div style="font-weight:700;font-size:1.05rem;">${metrics.wordCount}</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--bg-secondary);border:1px solid var(--border-color);">
                <div style="font-size:0.74rem;color:var(--text-secondary);">Lines</div>
                <div style="font-weight:700;font-size:1.05rem;">${metrics.lineCount}</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--bg-secondary);border:1px solid var(--border-color);">
                <div style="font-size:0.74rem;color:var(--text-secondary);">Pages Scanned</div>
                <div style="font-weight:700;font-size:1.05rem;">${res.pagesProcessed} / ${res.totalPages}</div>
            </div>
            <div style="padding:10px;border-radius:8px;background:var(--bg-secondary);border:1px solid var(--border-color);">
                <div style="font-size:0.74rem;color:var(--text-secondary);">Read Time</div>
                <div style="font-weight:700;font-size:1.05rem;">~${metrics.readingTimeMin} min</div>
            </div>
        `;

        if (res.text && res.text.trim()) {
            await analyzeTeacherOcrText();
        } else {
            document.getElementById('docAiResultBox').innerHTML = '<span style="color:var(--warning);">No readable text detected. Try turning on <strong>Deep Image OCR</strong> or uploading a higher-contrast image.</span>';
        }
    } catch (err) {
        confBadge.textContent = 'Error';
        confBadge.className = 'badge badge-danger';
        document.getElementById('docAiResultBox').innerHTML = '<span style="color:var(--danger);">' + EduSysOCR.escapeHtml(err.message || 'OCR error') + '</span>';
    } finally {
        progWrap.style.display = 'none';
        scanBtn.disabled = false;
    }
}

async function analyzeTeacherOcrText() {
    const text = (document.getElementById('docExtractedText')?.value || '').trim();
    const outBox = document.getElementById('docAiResultBox');
    const title = (document.getElementById('docOcrTitle')?.value || '').trim() || (document.getElementById('docOcrFileInput')?.files?.[0]?.name || 'Uploaded Document');
    const question = (document.getElementById('docOcrPrompt')?.value || '').trim();

    if (!text) {
        outBox.innerHTML = '<span style="color:var(--warning);">Extract or paste text before running analysis.</span>';
        return;
    }

    outBox.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Analyzing extracted document text...';
    try {
        const resp = await EduSysOCR.requestAiAnalysis('document-ocr.php', {
            text,
            mode: 'document',
            context: { title, question }
        });
        if (!resp || !resp.success || !resp.analysis) {
            outBox.innerHTML = '<span style="color:var(--danger);">' + EduSysOCR.escapeHtml((resp && resp.msg) || 'Analysis failed') + '</span>';
            return;
        }
        const a = resp.analysis;
        const renderList = (lbl, arr, col) => (arr && arr.length)
            ? `<div style="margin-top:10px;"><strong style="color:${col};">${lbl}</strong><ul style="margin:4px 0 0 18px;padding:0;">` + arr.map(x => `<li>${EduSysOCR.escapeHtml(x)}</li>`).join('') + '</ul></div>'
            : '';

        outBox.innerHTML = `
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
                <strong>Summary</strong>
                <span class="badge badge-primary">${EduSysOCR.escapeHtml(a.provider || 'analyzer')}${a.model ? (' &middot; ' + EduSysOCR.escapeHtml(a.model)) : ''}</span>
            </div>
            <div>${EduSysOCR.escapeHtml(a.summary)}</div>
            ${renderList('Key Points', a.key_points, 'var(--primary)')}
            ${renderList('Facts / Highlights', a.strengths, 'var(--success)')}
            ${renderList('Review Notes / Gaps', a.gaps, 'var(--warning)')}
            ${a.suggested_feedback ? `<div style="margin-top:10px;padding:10px;border-radius:8px;background:var(--surface);border:1px solid var(--border-color);"><strong>Takeaway / Answer:</strong> ${EduSysOCR.escapeHtml(a.suggested_feedback)}</div>` : ''}
        `;
    } catch (err) {
        outBox.innerHTML = '<span style="color:var(--danger);">' + EduSysOCR.escapeHtml(err.message || 'Analysis failed') + '</span>';
    }
}

function copyTeacherOcrText() {
    const val = document.getElementById('docExtractedText')?.value || '';
    if (!val) return;
    navigator.clipboard?.writeText(val);
}

function downloadTeacherOcrText() {
    const val = document.getElementById('docExtractedText')?.value || '';
    if (!val) return;
    const blob = new Blob([val], { type: 'text/plain;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'extracted-document.txt';
    document.body.appendChild(a);
    a.click();
    a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}
</script>

<?php require_once '../includes/footer.php'; ?>
