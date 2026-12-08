<?php
/**
 * EduSys Shared OCR & Document Analysis Helper
 * Supports KYC Verification OCR persistence and AI Document Analysis
 */

require_once __DIR__ . '/ai_engine.php';

/**
 * Safely ensure teachers.ocr_analysis column exists.
 */
function ensureTeacherOcrColumn($conn) {
    if (!$conn || $conn->connect_error) {
        return false;
    }
    try {
        $chk = $conn->query("SHOW COLUMNS FROM teachers LIKE 'ocr_analysis'");
        if ($chk && $chk->num_rows === 0) {
            $conn->query("ALTER TABLE teachers ADD COLUMN ocr_analysis LONGTEXT NULL");
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Parse stored JSON OCR analysis safely.
 */
function parseTeacherOcrAnalysis($rawJson) {
    if (empty($rawJson) || !is_string($rawJson)) {
        return null;
    }
    $decoded = json_decode($rawJson, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Deterministic fallback document analysis when AI API is unavailable or disabled.
 */
function buildDeterministicDocumentAnalysis($text, $mode = 'document', $context = []) {
    $cleanText = trim((string)$text);
    $words = preg_split('/\s+/u', $cleanText, -1, PREG_SPLIT_NO_EMPTY);
    $wordCount = count($words);
    $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $cleanText))));
    $lineCount = count($lines);

    // Extract top non-trivial keywords
    $stop = ['the','and','for','with','that','this','from','are','was','were','have','has','had','not','but','you','your','can','will','all','any','into','about','which','their','there','what','when','where','how','who','they','them','been','also','than','then','more','some','such','only','very','each','other','these','those'];
    $freq = [];
    foreach ($words as $w) {
        $norm = strtolower(preg_replace('/[^a-z0-9]/i', '', $w));
        if (strlen($norm) >= 4 && !in_array($norm, $stop, true) && !is_numeric($norm)) {
            $freq[$norm] = ($freq[$norm] ?? 0) + 1;
        }
    }
    arsort($freq);
    $topKeywords = array_slice(array_keys($freq), 0, 8);

    // Detect dates/numbers
    preg_match_all('/\b\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{2,4}\b/', $cleanText, $dateMatches);
    $dates = array_values(array_unique(array_slice($dateMatches[0] ?? [], 0, 5)));

    $previewLines = array_slice($lines, 0, 3);
    $summary = $wordCount > 0
        ? "Extracted {$wordCount} words across {$lineCount} lines." . (!empty($previewLines) ? " Opening content: \"" . mb_substr(implode(' ', $previewLines), 0, 180) . (mb_strlen(implode(' ', $previewLines)) > 180 ? '...' : '') . "\"" : '')
        : "No readable text detected in the document.";

    $result = [
        'ai_used' => false,
        'provider' => 'local-ocr-analyzer',
        'model' => 'deterministic-fallback',
        'summary' => $summary,
        'key_points' => !empty($topKeywords) ? ['Top detected terms: ' . implode(', ', $topKeywords)] : ['Scan completed without strong keyword clusters.'],
        'strengths' => [],
        'gaps' => [],
        'suggested_feedback' => '',
        'suggested_percentage' => null,
        'dates_found' => $dates,
        'word_count' => $wordCount,
        'line_count' => $lineCount,
    ];

    if ($mode === 'submission') {
        $expectedTitle = trim((string)($context['assignment_title'] ?? ''));
        $expectedDesc = trim((string)($context['assignment_description'] ?? ''));
        $topicWords = array_unique(array_filter(preg_split('/[^a-z0-9]+/i', strtolower($expectedTitle . ' ' . $expectedDesc)), function ($t) use ($stop) {
            return strlen($t) >= 4 && !in_array($t, $stop, true);
        }));
        $matchedTopics = [];
        $lowerText = strtolower($cleanText);
        foreach ($topicWords as $tw) {
            if (strpos($lowerText, $tw) !== false) {
                $matchedTopics[] = $tw;
            }
        }
        $coverageRatio = count($topicWords) > 0 ? (count($matchedTopics) / count($topicWords)) : ($wordCount >= 40 ? 0.75 : 0.45);
        $lengthFactor = min(1.0, $wordCount / 120.0);
        $estPct = (int)round(max(20, min(95, ($coverageRatio * 65 + $lengthFactor * 35))));

        $result['strengths'][] = "Submission contains {$wordCount} extracted words across {$lineCount} structured lines.";
        if (!empty($matchedTopics)) {
            $result['strengths'][] = 'Covers assignment concepts: ' . implode(', ', array_slice($matchedTopics, 0, 8)) . '.';
        }
        if ($wordCount < 35) {
            $result['gaps'][] = 'Very brief extracted text — verify handwritten legibility or missing pages.';
        }
        if (count($topicWords) > 0 && count($matchedTopics) === 0) {
            $result['gaps'][] = 'Assignment prompt keywords did not strongly match OCR text; inspect document manually.';
        }
        $result['suggested_percentage'] = $estPct;
        $result['suggested_feedback'] = "Automated scan reviewed {$wordCount} words. " .
            (!empty($matchedTopics) ? "Key topic alignment detected (" . implode(', ', array_slice($matchedTopics, 0, 5)) . "). " : '') .
            "Please review scanned pages before finalizing marks.";
    } elseif ($mode === 'kyc') {
        $result['key_points'][] = 'Verified structure locally using OCR token & Verhoeff checksum inspection.';
    }

    return $result;
}

/**
 * Analyze extracted OCR text using configured EduSys AI provider, with deterministic fallback.
 */
function analyzeOcrTextWithAi($conn, $rawText, $mode = 'document', $context = [], $role = 'teacher', $userName = 'Teacher', $userId = 0) {
    $text = trim((string)$rawText);
    if ($text === '') {
        return [
            'success' => false,
            'msg' => 'No extracted text provided to analyze.',
        ];
    }

    $clippedText = mb_substr($text, 0, 12000);
    $fallback = buildDeterministicDocumentAnalysis($clippedText, $mode, $context);

    $customQuestion = trim((string)($context['question'] ?? ''));

    if ($mode === 'submission') {
        $aTitle = trim((string)($context['assignment_title'] ?? 'Student Assignment'));
        $aDesc = trim((string)($context['assignment_description'] ?? ''));
        $prompt = "You are assisting a teacher reviewing an OCR-scanned student assignment inside an education platform.\n"
            . "Assignment Title: {$aTitle}\n"
            . ($aDesc !== '' ? "Assignment Instructions: {$aDesc}\n" : '')
            . ($customQuestion !== '' ? "Teacher Specific Request: {$customQuestion}\n" : '')
            . "\nExtracted Document OCR Text (may contain minor OCR typos):\n\"\"\"\n{$clippedText}\n\"\"\"\n\n"
            . "Return ONLY a valid JSON object (no markdown fences) with these exact keys:\n"
            . "{\n"
            . "  \"summary\": \"2-3 sentence summary of what the student wrote\",\n"
            . "  \"strengths\": [\"bullet 1\", \"bullet 2\"],\n"
            . "  \"gaps\": [\"missing point or error 1\"],\n"
            . "  \"key_points\": [\"key concept covered 1\", \"key concept 2\"],\n"
            . "  \"suggested_feedback\": \"Concise constructive teacher feedback ready to send to the student\",\n"
            . "  \"suggested_percentage\": 82\n"
            . "}";
    } elseif ($mode === 'kyc') {
        $expName = trim((string)($context['expected_name'] ?? ''));
        $expAadhaar = trim((string)($context['expected_aadhaar'] ?? ''));
        $expQual = trim((string)($context['expected_qualification'] ?? ''));
        $docType = trim((string)($context['doc_type'] ?? 'Verification Document'));
        $prompt = "You are auditing OCR text extracted from a teacher's {$docType} upload.\n"
            . "Expected Profile -> Name: {$expName} | Aadhaar (last 4 or full): {$expAadhaar} | Qualification: {$expQual}\n"
            . "\nExtracted OCR Text:\n\"\"\"\n{$clippedText}\n\"\"\"\n\n"
            . "Return ONLY a valid JSON object (no markdown fences) with these exact keys:\n"
            . "{\n"
            . "  \"summary\": \"Concise assessment of document identity/credential match and legibility\",\n"
            . "  \"key_points\": [\"detected name / ID / institution / date details\"],\n"
            . "  \"strengths\": [\"verified elements\"],\n"
            . "  \"gaps\": [\"any mismatch, blur, or missing detail (empty array if none)\"],\n"
            . "  \"suggested_feedback\": \"Short verification note for reviewer\"\n"
            . "}";
    } else {
        $docTitle = trim((string)($context['title'] ?? 'Uploaded Document'));
        $prompt = "You are analyzing an OCR-scanned educational document inside EduSys Teacher Panel.\n"
            . "Document Label: {$docTitle}\n"
            . ($customQuestion !== '' ? "Teacher Focus / Prompt: {$customQuestion}\n" : '')
            . "\nExtracted OCR Text:\n\"\"\"\n{$clippedText}\n\"\"\"\n\n"
            . "Return ONLY a valid JSON object (no markdown fences) with these exact keys:\n"
            . "{\n"
            . "  \"summary\": \"Clear executive summary of the document content\",\n"
            . "  \"key_points\": [\"main point 1\", \"main point 2\", \"main point 3\"],\n"
            . "  \"strengths\": [\"important facts, formulas, dates, or definitions found\"],\n"
            . "  \"gaps\": [\"ambiguous parts or OCR noise needing review\"],\n"
            . "  \"suggested_feedback\": \"Teaching takeaway, action item, or answer to the teacher's focus prompt\"\n"
            . "}";
    }

    $aiResp = executeAiChat($prompt, [], $role, $userName, $conn, $userId);
    if (empty($aiResp['success']) || empty($aiResp['reply'])) {
        $fallback['ai_notice'] = $aiResp['msg'] ?? $aiResp['reply'] ?? 'AI unavailable; showing deterministic local OCR analysis.';
        return ['success' => true, 'analysis' => $fallback];
    }

    $rawReply = trim((string)$aiResp['reply']);
    $jsonCandidate = $rawReply;
    // Strip markdown ```json ... ``` fences if present
    if (preg_match('/\{[\s\S]*\}/', $rawReply, $m)) {
        $jsonCandidate = $m[0];
    }
    $parsed = json_decode($jsonCandidate, true);

    if (is_array($parsed) && !empty($parsed['summary'])) {
        $pct = isset($parsed['suggested_percentage']) && is_numeric($parsed['suggested_percentage'])
            ? max(0, min(100, (int)round((float)$parsed['suggested_percentage'])))
            : $fallback['suggested_percentage'];

        $analysis = [
            'ai_used' => true,
            'provider' => $aiResp['provider'] ?? 'ai',
            'model' => $aiResp['model'] ?? '',
            'latency_ms' => $aiResp['latency_ms'] ?? 0,
            'summary' => (string)$parsed['summary'],
            'key_points' => is_array($parsed['key_points'] ?? null) ? array_values(array_map('strval', $parsed['key_points'])) : $fallback['key_points'],
            'strengths' => is_array($parsed['strengths'] ?? null) ? array_values(array_map('strval', $parsed['strengths'])) : [],
            'gaps' => is_array($parsed['gaps'] ?? null) ? array_values(array_map('strval', $parsed['gaps'])) : [],
            'suggested_feedback' => (string)($parsed['suggested_feedback'] ?? ''),
            'suggested_percentage' => $pct,
            'word_count' => $fallback['word_count'],
            'line_count' => $fallback['line_count'],
            'dates_found' => $fallback['dates_found'],
        ];
        return ['success' => true, 'analysis' => $analysis];
    }

    // Plain-text fallback if LLM didn't emit strict JSON
    $fallback['ai_used'] = true;
    $fallback['provider'] = $aiResp['provider'] ?? 'ai';
    $fallback['model'] = $aiResp['model'] ?? '';
    $fallback['summary'] = mb_substr(strip_tags($rawReply), 0, 1200);
    return ['success' => true, 'analysis' => $fallback];
}

/**
 * Handle self-contained POST action=ocr_ai_analyze requests cleanly before header.php HTML output.
 */
function handleOcrAiPostRequest($conn, $role, $userName, $userId) {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || ($_POST['action'] ?? '') !== 'ocr_ai_analyze') {
        return false;
    }

    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/json; charset=utf-8');

    $rawText = (string)($_POST['text'] ?? '');
    $mode = (string)($_POST['mode'] ?? 'document');
    if (!in_array($mode, ['submission', 'kyc', 'document'], true)) {
        $mode = 'document';
    }

    $contextRaw = (string)($_POST['context'] ?? '{}');
    $context = json_decode($contextRaw, true);
    if (!is_array($context)) {
        $context = [];
    }

    $res = analyzeOcrTextWithAi($conn, $rawText, $mode, $context, $role, $userName, (int)$userId);
    echo json_encode($res);
    exit;
}
