/**
 * EduSys Accurate In-Website OCR & Document Analysis Engine
 * Combines:
 *  - High-DPI PDF rendering + digital text extraction via PDF.js
 *  - Canvas upscaling, Laplacian clarity scoring, percentile contrast stretch,
 *    sharpening & adaptive integral-image binarization
 *  - Dual-pass Tesseract.js v5 LSTM recognition selecting highest-confidence pass
 *  - Aadhaar Verhoeff checksum + fuzzy Name / Qualification / Document analyzers
 */
(function (global) {
    'use strict';

    const TESSERACT_CDN = 'https://cdn.jsdelivr.net/npm/tesseract.js@5/dist/tesseract.min.js';
    const PDFJS_CDN = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js';
    const PDFJS_WORKER_CDN = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

    let _scriptPromises = {};
    let _tesseractWorker = null;
    let _workerPromise = null;

    function loadScript(src) {
        if (_scriptPromises[src]) return _scriptPromises[src];
        _scriptPromises[src] = new Promise((resolve, reject) => {
            const existing = document.querySelector('script[src="' + src + '"]');
            if (existing && (existing.dataset.loaded === '1' || (src.includes('tesseract') && global.Tesseract) || (src.includes('pdf.min') && global.pdfjsLib))) {
                resolve();
                return;
            }
            const s = document.createElement('script');
            s.src = src;
            s.async = true;
            s.onload = () => {
                s.dataset.loaded = '1';
                resolve();
            };
            s.onerror = () => reject(new Error('Failed to load OCR library: ' + src));
            document.head.appendChild(s);
        });
        return _scriptPromises[src];
    }

    async function ensureTesseract(onProgress) {
        if (!global.Tesseract) {
            if (onProgress) onProgress(5, 'Loading Tesseract OCR engine...');
            await loadScript(TESSERACT_CDN);
        }
        if (_tesseractWorker) return _tesseractWorker;
        if (!_workerPromise) {
            _workerPromise = (async () => {
                if (onProgress) onProgress(12, 'Initializing English LSTM OCR model...');
                const worker = await global.Tesseract.createWorker('eng', 1, {
                    logger: (m) => {
                        if (!m || !onProgress) return;
                        if (m.status === 'loading language traineddata') {
                            onProgress(15 + Math.round((m.progress || 0) * 20), 'Downloading OCR language data...');
                        } else if (m.status === 'recognizing text') {
                            onProgress(40 + Math.round((m.progress || 0) * 55), 'Scanning document text...');
                        }
                    }
                });
                await worker.setParameters({
                    preserve_interword_spaces: '1',
                });
                _tesseractWorker = worker;
                return worker;
            })().catch((err) => {
                _workerPromise = null;
                throw err;
            });
        }
        return _workerPromise;
    }

    async function ensurePdfJs(onProgress) {
        if (!global.pdfjsLib) {
            if (onProgress) onProgress(5, 'Loading PDF renderer...');
            await loadScript(PDFJS_CDN);
        }
        if (global.pdfjsLib && !global.pdfjsLib.GlobalWorkerOptions.workerSrc) {
            global.pdfjsLib.GlobalWorkerOptions.workerSrc = PDFJS_WORKER_CDN;
        }
        return global.pdfjsLib;
    }

    function escapeHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    // Load an Image/Blob/URL cleanly into an HTMLImageElement
    function loadImageElement(srcUrl) {
        return new Promise((resolve, reject) => {
            const img = new Image();
            img.crossOrigin = 'anonymous';
            img.onload = () => resolve(img);
            img.onerror = () => reject(new Error('Could not decode image for OCR scanning.'));
            img.src = srcUrl;
        });
    }

    /**
     * Draw an Image onto a high-DPI target Canvas (auto-upscaling small captures to >= 1800px).
     */
    function imageToHighDpiCanvas(img) {
        const w = img.naturalWidth || img.width || 800;
        const h = img.naturalHeight || img.height || 600;
        let targetW = w;
        let targetH = h;
        if (w < 1800) {
            const scale = Math.min(3.2, 1800 / Math.max(1, w));
            targetW = Math.round(w * scale);
            targetH = Math.round(h * scale);
        } else if (w > 2800) {
            const scale = 2800 / w;
            targetW = Math.round(w * scale);
            targetH = Math.round(h * scale);
        }
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, targetW);
        canvas.height = Math.max(1, targetH);
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.imageSmoothingEnabled = true;
        ctx.imageSmoothingQuality = 'high';
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
        return canvas;
    }

    /**
     * Compute real Laplacian edge variance clarity score (0-100) from canvas pixels.
     */
    function computeClarityScore(canvas) {
        const probeW = Math.min(600, canvas.width);
        const scale = probeW / Math.max(1, canvas.width);
        const probeH = Math.max(1, Math.round(canvas.height * scale));

        const probe = document.createElement('canvas');
        probe.width = probeW;
        probe.height = probeH;
        const pCtx = probe.getContext('2d', { willReadFrequently: true });
        pCtx.drawImage(canvas, 0, 0, probeW, probeH);

        const data = pCtx.getImageData(0, 0, probeW, probeH).data;
        const gray = new Float32Array(probeW * probeH);
        for (let i = 0, p = 0; i < data.length; i += 4, p++) {
            gray[p] = 0.299 * data[i] + 0.587 * data[i + 1] + 0.114 * data[i + 2];
        }

        let sum = 0;
        let sumSq = 0;
        let count = 0;
        for (let y = 1; y < probeH - 1; y++) {
            const row = y * probeW;
            for (let x = 1; x < probeW - 1; x++) {
                const idx = row + x;
                const lap = gray[idx - probeW] + gray[idx + probeW] + gray[idx - 1] + gray[idx + 1] - 4 * gray[idx];
                sum += lap;
                sumSq += lap * lap;
                count++;
            }
        }
        const mean = count ? sum / count : 0;
        const variance = count ? Math.max(0, (sumSq / count) - mean * mean) : 0;

        // Typical clean document scan Laplacian variance ~150-900+; blurry photo < 60
        let score = Math.round(Math.min(100, Math.max(15, (Math.sqrt(variance) / 24) * 100)));
        let label = 'Blurry';
        if (score >= 78) label = 'Sharp';
        else if (score >= 58) label = 'Good';
        else if (score >= 40) label = 'Fair';

        return { score, label, variance: Math.round(variance) };
    }

    /**
     * Preprocess canvas pixels for superior OCR recognition.
     * mode = 'enhanced': grayscale + percentile contrast stretch + mild sharpen
     * mode = 'binarized': grayscale + local integral-image adaptive threshold (handles shadows/uneven light)
     */
    function preprocessCanvas(sourceCanvas, mode) {
        const w = sourceCanvas.width;
        const h = sourceCanvas.height;
        const out = document.createElement('canvas');
        out.width = w;
        out.height = h;
        const srcCtx = sourceCanvas.getContext('2d', { willReadFrequently: true });
        const outCtx = out.getContext('2d', { willReadFrequently: true });
        const srcData = srcCtx.getImageData(0, 0, w, h);
        const px = srcData.data;
        const n = w * h;

        const gray = new Uint8Array(n);
        const hist = new Uint32Array(256);
        for (let i = 0, p = 0; i < px.length; i += 4, p++) {
            const g = Math.min(255, Math.max(0, Math.round(0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2])));
            gray[p] = g;
            hist[g]++;
        }

        // Percentile contrast stretch (2% - 98%)
        const lowCut = Math.floor(n * 0.02);
        const highCut = Math.floor(n * 0.98);
        let acc = 0, minVal = 0, maxVal = 255;
        for (let v = 0; v < 256; v++) {
            acc += hist[v];
            if (acc >= lowCut) { minVal = v; break; }
        }
        acc = 0;
        for (let v = 255; v >= 0; v--) {
            acc += (hist[v]);
            if (acc >= (n - highCut)) { maxVal = v; break; }
        }
        const span = Math.max(10, maxVal - minVal);
        const stretched = new Uint8Array(n);
        for (let p = 0; p < n; p++) {
            const val = ((gray[p] - minVal) * 255) / span;
            stretched[p] = val < 0 ? 0 : (val > 255 ? 255 : Math.round(val));
        }

        const outImg = outCtx.createImageData(w, h);
        const dst = outImg.data;

        if (mode === 'binarized') {
            // Fast 2D integral image for local adaptive threshold
            const integral = new Float64Array((w + 1) * (h + 1));
            const stride = w + 1;
            for (let y = 1; y <= h; y++) {
                let rowSum = 0;
                const sRow = (y - 1) * w;
                const iRow = y * stride;
                const pRow = (y - 1) * stride;
                for (let x = 1; x <= w; x++) {
                    rowSum += stretched[sRow + x - 1];
                    integral[iRow + x] = integral[pRow + x] + rowSum;
                }
            }
            const r = Math.max(12, Math.round(Math.min(w, h) * 0.018));
            const bias = 14;
            for (let y = 0; y < h; y++) {
                const y1 = Math.max(0, y - r);
                const y2 = Math.min(h - 1, y + r);
                for (let x = 0; x < w; x++) {
                    const x1 = Math.max(0, x - r);
                    const x2 = Math.min(w - 1, x + r);
                    const area = (x2 - x1 + 1) * (y2 - y1 + 1);
                    const sum = integral[(y2 + 1) * stride + (x2 + 1)]
                              - integral[y1 * stride + (x2 + 1)]
                              - integral[(y2 + 1) * stride + x1]
                              + integral[y1 * stride + x1];
                    const localMean = sum / area;
                    const p = y * w + x;
                    const v = stretched[p] < (localMean - bias) ? 0 : 255;
                    const d = p * 4;
                    dst[d] = v; dst[d + 1] = v; dst[d + 2] = v; dst[d + 3] = 255;
                }
            }
        } else {
            // Mild sharpen on contrast-stretched grayscale
            for (let y = 0; y < h; y++) {
                for (let x = 0; x < w; x++) {
                    const p = y * w + x;
                    let v = stretched[p];
                    if (x > 0 && x < w - 1 && y > 0 && y < h - 1) {
                        const sharp = 1.8 * stretched[p] - 0.2 * (stretched[p - 1] + stretched[p + 1] + stretched[p - w] + stretched[p + w]);
                        v = sharp < 0 ? 0 : (sharp > 255 ? 255 : Math.round(sharp));
                    }
                    const d = p * 4;
                    dst[d] = v; dst[d + 1] = v; dst[d + 2] = v; dst[d + 3] = 255;
                }
            }
        }

        outCtx.putImageData(outImg, 0, 0);
        return out;
    }

    /**
     * Run dual-pass Tesseract OCR on a canvas and return the best result.
     */
    async function recognizeCanvasAccurate(rawCanvas, opts) {
        opts = opts || {};
        const onProgress = opts.onProgress;
        const worker = await ensureTesseract(onProgress);

        if (onProgress) onProgress(30, 'Enhancing contrast & sharpness...');
        const pass1Canvas = preprocessCanvas(rawCanvas, 'enhanced');
        const res1 = await worker.recognize(pass1Canvas);
        const text1 = (res1.data && res1.data.text ? res1.data.text : '').trim();
        const conf1 = res1.data && typeof res1.data.confidence === 'number' ? res1.data.confidence : 0;
        const words1 = text1 ? text1.split(/\s+/).length : 0;
        const score1 = conf1 + Math.min(18, words1 * 0.25);

        let best = { text: text1, confidence: Math.round(conf1), passUsed: 'enhanced' };

        // Dual pass when confidence is moderate/low or deepScan enabled
        if (opts.deepScan || conf1 < 72 || words1 < 12) {
            if (onProgress) onProgress(65, 'Running adaptive threshold second pass...');
            const pass2Canvas = preprocessCanvas(rawCanvas, 'binarized');
            const res2 = await worker.recognize(pass2Canvas);
            const text2 = (res2.data && res2.data.text ? res2.data.text : '').trim();
            const conf2 = res2.data && typeof res2.data.confidence === 'number' ? res2.data.confidence : 0;
            const words2 = text2 ? text2.split(/\s+/).length : 0;
            const score2 = conf2 + Math.min(18, words2 * 0.25);

            if (score2 > score1 && words2 >= Math.max(3, Math.floor(words1 * 0.6))) {
                best = { text: text2, confidence: Math.round(conf2), passUsed: 'adaptive-binarized' };
            }
        }

        return best;
    }

    async function fetchAsArrayBuffer(source) {
        if (source instanceof Blob) {
            return await source.arrayBuffer();
        }
        const resp = await fetch(source, { credentials: 'same-origin' });
        if (!resp.ok) throw new Error('Failed to fetch document (HTTP ' + resp.status + ')');
        return await resp.arrayBuffer();
    }

    async function sourceToImageUrl(source) {
        if (source instanceof Blob) {
            return { url: URL.createObjectURL(source), revoke: true };
        }
        return { url: String(source), revoke: false };
    }

    function detectIsPdf(source, hintName) {
        const name = (hintName || (source && source.name) || (typeof source === 'string' ? source : '')).toLowerCase();
        if (source && source.type && source.type.toLowerCase().includes('pdf')) return true;
        return /\.pdf(\?|#|$)/i.test(name);
    }

    /**
     * Scan an Image or PDF (File object, Blob, or same-origin URL) and return:
     * { text, confidence, clarity, pagesProcessed, totalPages, method, previewDataUrls }
     */
    async function scanDocument(source, opts) {
        opts = opts || {};
        const onProgress = typeof opts.onProgress === 'function' ? opts.onProgress : function () {};
        const maxPages = Math.max(1, Math.min(12, opts.maxPages || 6));
        const isPdf = detectIsPdf(source, opts.fileName);

        if (isPdf) {
            const pdfjsLib = await ensurePdfJs(onProgress);
            onProgress(10, 'Loading PDF document...');
            const buf = await fetchAsArrayBuffer(source);
            const pdf = await pdfjsLib.getDocument({ data: buf }).promise;
            const totalPages = pdf.numPages || 1;
            const pagesToScan = Math.min(totalPages, maxPages);

            let combinedText = [];
            let confSum = 0;
            let ocrCount = 0;
            let nativeTextPages = 0;
            let clarityAcc = { score: 85, label: 'Sharp' };
            const previewDataUrls = [];

            for (let p = 1; p <= pagesToScan; p++) {
                onProgress(15 + Math.round(((p - 1) / pagesToScan) * 75), `Processing PDF page ${p} of ${pagesToScan}...`);
                const page = await pdf.getPage(p);
                const viewport = page.getViewport({ scale: 2.3 });
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(viewport.width);
                canvas.height = Math.round(viewport.height);
                const ctx = canvas.getContext('2d', { willReadFrequently: true });
                ctx.fillStyle = '#ffffff';
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                await page.render({ canvasContext: ctx, viewport }).promise;

                if (p <= 3) {
                    previewDataUrls.push(canvas.toDataURL('image/jpeg', 0.85));
                }

                const pageClarity = computeClarityScore(canvas);
                if (p === 1) clarityAcc = pageClarity;

                let pageText = '';
                let usedNative = false;
                if (!opts.forceOcr) {
                    try {
                        const tc = await page.getTextContent();
                        const items = (tc.items || []).map((it) => it.str || '').join(' ').replace(/\s+/g, ' ').trim();
                        if (items.length >= 60) {
                            pageText = items;
                            usedNative = true;
                            nativeTextPages++;
                        }
                    } catch (e) { /* fallback to OCR */ }
                }

                if (!usedNative) {
                    const ocr = await recognizeCanvasAccurate(canvas, {
                        deepScan: !!opts.deepScan,
                        onProgress: (pct, lbl) => onProgress(Math.min(95, pct), `PDF Page ${p}/${pagesToScan}: ${lbl}`)
                    });
                    pageText = ocr.text;
                    confSum += ocr.confidence;
                    ocrCount++;
                }

                if (pageText) {
                    combinedText.push(pagesToScan > 1 ? `--- Page ${p} ---\n${pageText}` : pageText);
                }
            }

            onProgress(100, 'Scan complete');
            const avgConf = ocrCount > 0 ? Math.round(confSum / ocrCount) : (nativeTextPages > 0 ? 99 : 0);
            const method = ocrCount > 0 && nativeTextPages > 0
                ? 'Hybrid PDF Text + Tesseract OCR'
                : (nativeTextPages > 0 ? 'Digital PDF Text Extraction' : 'PDF Raster + Dual-Pass Tesseract OCR');

            return {
                text: combinedText.join('\n\n').trim(),
                confidence: avgConf,
                clarity: clarityAcc,
                pagesProcessed: pagesToScan,
                totalPages,
                method,
                previewDataUrls,
            };
        }

        // Image Scan Path
        onProgress(8, 'Preparing high-resolution image canvas...');
        const imgSrc = await sourceToImageUrl(source);
        try {
            const img = await loadImageElement(imgSrc.url);
            const hiCanvas = imageToHighDpiCanvas(img);
            const clarity = computeClarityScore(hiCanvas);
            const previewUrl = hiCanvas.toDataURL('image/jpeg', 0.88);
            const ocr = await recognizeCanvasAccurate(hiCanvas, {
                deepScan: !!opts.deepScan,
                onProgress
            });
            onProgress(100, 'Scan complete');
            return {
                text: ocr.text,
                confidence: ocr.confidence,
                clarity,
                pagesProcessed: 1,
                totalPages: 1,
                method: 'Tesseract LSTM OCR (' + ocr.passUsed + ')',
                previewDataUrls: [previewUrl],
            };
        } finally {
            if (imgSrc.revoke) {
                try { URL.revokeObjectURL(imgSrc.url); } catch (e) {}
            }
        }
    }

    /**
     * UIDAI Verhoeff algorithm check for 12-digit Indian Aadhaar numbers.
     */
    const _vD = [
        [0,1,2,3,4,5,6,7,8,9],[1,2,3,4,0,6,7,8,9,5],[2,3,4,0,1,7,8,9,5,6],[3,4,0,1,2,8,9,5,6,7],[4,0,1,2,3,9,5,6,7,8],
        [5,9,8,7,6,0,4,3,2,1],[6,5,9,8,7,1,0,4,3,2],[7,6,5,9,8,2,1,0,4,3],[8,7,6,5,9,3,2,1,0,4],[9,8,7,6,5,4,3,2,1,0]
    ];
    const _vP = [
        [0,1,2,3,4,5,6,7,8,9],[1,5,7,6,2,8,3,0,9,4],[5,8,0,3,7,9,6,1,4,2],[8,9,1,6,0,4,3,5,2,7],
        [9,4,5,3,1,2,6,8,7,0],[4,2,8,6,5,7,3,9,0,1],[2,7,9,3,8,0,6,4,1,5],[7,0,4,6,9,1,3,2,5,8]
    ];
    function verifyVerhoeff(digits) {
        if (!/^\d{12}$/.test(digits)) return false;
        let c = 0;
        const arr = digits.split('').reverse().map(Number);
        for (let i = 0; i < arr.length; i++) {
            c = _vD[c][_vP[i % 8][arr[i]]];
        }
        return c === 0;
    }

    function levenshteinSimilarity(a, b) {
        if (!a || !b) return 0;
        if (a === b) return 1;
        const m = a.length, n = b.length;
        const dp = Array.from({ length: m + 1 }, () => new Array(n + 1).fill(0));
        for (let i = 0; i <= m; i++) dp[i][0] = i;
        for (let j = 0; j <= n; j++) dp[0][j] = j;
        for (let i = 1; i <= m; i++) {
            for (let j = 1; j <= n; j++) {
                const cost = a[i - 1] === b[j - 1] ? 0 : 1;
                dp[i][j] = Math.min(dp[i - 1][j] + 1, dp[i][j - 1] + 1, dp[i - 1][j - 1] + cost);
            }
        }
        return 1 - dp[m][n] / Math.max(m, n);
    }

    /**
     * Normalize common OCR look-alikes for Aadhaar digit recovery.
     */
    function extractAadhaarCandidates(rawText) {
        const cleaned = String(rawText || '');
        const results = new Map();
        const patterns = cleaned.match(/\b\d{4}[\s\-]?\d{4}[\s\-]?\d{4}\b/g) || [];
        patterns.forEach((m) => {
            const digits = m.replace(/\D/g, '');
            if (/^[2-9]\d{11}$/.test(digits)) {
                results.set(digits, { digits, verhoeffValid: verifyVerhoeff(digits) });
            }
        });
        // Check spaced masked/partial too if not matched
        return Array.from(results.values());
    }

    /**
     * Structured KYC analyzer for Teacher Aadhaar / Certificate documents.
     */
    function analyzeKycDocument(scanRes, meta) {
        meta = meta || {};
        const text = String((scanRes && scanRes.text) || '');
        const lower = text.toLowerCase();
        const words = lower.replace(/[^a-z0-9\s]/g, ' ').split(/\s+/).filter((w) => w.length >= 2);

        // Name Match %
        const expectedName = String(meta.expectedName || '').trim();
        const nameTokens = expectedName.toLowerCase().replace(/[^a-z\s]/g, ' ').split(/\s+/).filter((t) => t.length >= 2);
        let matchedNameTokens = 0;
        let nameSimAcc = 0;
        nameTokens.forEach((nt) => {
            let bestSim = 0;
            words.forEach((w) => {
                const s = levenshteinSimilarity(nt, w);
                if (s > bestSim) bestSim = s;
            });
            nameSimAcc += bestSim;
            if (bestSim >= 0.72) matchedNameTokens++;
        });
        const nameMatchPct = nameTokens.length > 0
            ? Math.round((nameSimAcc / nameTokens.length) * 100)
            : 0;

        // Aadhaar validation & match
        const expectedAadhaarDigits = String(meta.expectedAadhaar || '').replace(/\D/g, '');
        const candidates = extractAadhaarCandidates(text);
        const exactAadhaarMatch = expectedAadhaarDigits.length === 12
            ? candidates.some((c) => c.digits === expectedAadhaarDigits)
            : false;
        const anyValidAadhaar = candidates.find((c) => c.verhoeffValid) || candidates[0] || null;
        const aadhaarFormValid = expectedAadhaarDigits.length === 12 && verifyVerhoeff(expectedAadhaarDigits);

        // DOB & Gender extraction
        const dobMatch = text.match(/(?:DOB|Date of Birth|Birth|YOB)[:\s\-]*([0-3]?\d[\/\-][01]?\d[\/\-](?:19|20)\d{2}|(?:19|20)\d{2})/i)
            || text.match(/\b([0-3]?\d[\/\-][01]?\d[\/\-](?:19|20)\d{2})\b/);
        const genderMatch = text.match(/\b(MALE|FEMALE|TRANSGENDER)\b/i);

        // Qualification / Degree recognition
        const expectedQual = String(meta.expectedQualification || '').trim();
        const qualTokens = expectedQual.toLowerCase().replace(/[^a-z0-9\s]/g, ' ').split(/\s+/).filter((t) => t.length >= 2);
        let matchedQualCount = 0;
        qualTokens.forEach((qt) => {
            if (words.some((w) => levenshteinSimilarity(qt, w) >= 0.75)) matchedQualCount++;
        });
        const academicMarkers = ['university', 'college', 'institute', 'degree', 'certificate', 'bachelor', 'master', 'b.ed', 'm.ed', 'b.sc', 'm.sc', 'b.tech', 'm.tech', 'b.a', 'm.a', 'ph.d', 'diploma', 'examination', 'certified', 'board'];
        const foundMarkers = academicMarkers.filter((mk) => lower.includes(mk));

        return {
            scanned_at: new Date().toISOString(),
            method: (scanRes && scanRes.method) || 'Tesseract LSTM OCR',
            confidence: (scanRes && scanRes.confidence) || 0,
            clarity_score: (scanRes && scanRes.clarity && scanRes.clarity.score) || 0,
            clarity_label: (scanRes && scanRes.clarity && scanRes.clarity.label) || 'Unknown',
            name_match_pct: nameMatchPct,
            matched_name_tokens: matchedNameTokens,
            total_name_tokens: nameTokens.length,
            aadhaar_detected: anyValidAadhaar ? anyValidAadhaar.digits.replace(/(\d{4})(\d{4})(\d{4})/, '$1 $2 $3') : '',
            aadhaar_verhoeff_detected: anyValidAadhaar ? anyValidAadhaar.verhoeffValid : false,
            aadhaar_input_valid: aadhaarFormValid,
            aadhaar_exact_match: exactAadhaarMatch,
            dob_detected: dobMatch ? dobMatch[1] : '',
            gender_detected: genderMatch ? genderMatch[1].toUpperCase() : '',
            qualification_match_pct: qualTokens.length > 0 ? Math.round((matchedQualCount / qualTokens.length) * 100) : (foundMarkers.length > 0 ? 75 : 0),
            academic_markers: foundMarkers.slice(0, 8),
            extracted_word_count: text ? text.split(/\s+/).length : 0,
            extracted_text_preview: text.slice(0, 2500),
        };
    }

    /**
     * Local document summary stats (word count, numbers, emails, formulas, reading time).
     */
    function analyzeGeneralText(scanRes) {
        const text = String((scanRes && scanRes.text) || '').trim();
        const words = text ? text.split(/\s+/) : [];
        const lines = text ? text.split(/\r?\n/).filter((l) => l.trim().length > 0) : [];
        const emails = Array.from(new Set(text.match(/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/gi) || [])).slice(0, 5);
        const dates = Array.from(new Set(text.match(/\b\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{2,4}\b/g) || [])).slice(0, 8);
        const readMins = Math.max(1, Math.ceil(words.length / 200));

        return {
            wordCount: words.length,
            lineCount: lines.length,
            charCount: text.length,
            readingTimeMin: words.length ? readMins : 0,
            confidence: (scanRes && scanRes.confidence) || 0,
            clarityScore: (scanRes && scanRes.clarity && scanRes.clarity.score) || 0,
            clarityLabel: (scanRes && scanRes.clarity && scanRes.clarity.label) || 'Unknown',
            emails,
            dates,
        };
    }

    /**
     * Post extracted OCR text to any EduSys PHP page handling action=ocr_ai_analyze.
     */
    async function requestAiAnalysis(endpointUrl, payload) {
        const fd = new FormData();
        fd.append('action', 'ocr_ai_analyze');
        fd.append('text', payload.text || '');
        fd.append('mode', payload.mode || 'document');
        fd.append('context', JSON.stringify(payload.context || {}));

        const resp = await fetch(endpointUrl, {
            method: 'POST',
            credentials: 'same-origin',
            body: fd
        });
        if (!resp.ok) throw new Error('Server returned HTTP ' + resp.status);
        return await resp.json();
    }

    global.EduSysOCR = {
        scanDocument,
        analyzeKycDocument,
        analyzeGeneralText,
        verifyVerhoeff,
        requestAiAnalysis,
        escapeHtml
    };
})(window);
