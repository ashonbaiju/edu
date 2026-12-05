<?php
/**
 * EduSys Student Performance ML Predictor (Pure PHP Inference + DB Feature Extractor)
 *
 * Evaluates the exported XGBoost regression model (`ml/student_performance_model.json`)
 * trained on `ml/student_performance_30000_rows.csv` using 4 student features:
 *   0: assignment_mark_out_of_10 (0 - 10)
 *   1: exam_mark_percent         (0 - 100)
 *   2: attention_score_percent   (0 - 100, from live class face detection)
 *   3: attendance_percent        (0 - 100)
 *
 * Works identically on InfinityFree (no Python runtime required) and localhost.
 */

define('ML_MODEL_JSON_PATH', __DIR__ . '/../ml/student_performance_model.json');
define('ML_MODEL_CSV_PATH', __DIR__ . '/../ml/model_comparison_results.csv');

/**
 * Loads the exported XGBoost JSON model once per PHP request.
 */
function loadMlModel(bool $forceReload = false): ?array
{
    static $cached = null;
    if ($cached !== null && !$forceReload) {
        return $cached;
    }
    if (!is_file(ML_MODEL_JSON_PATH)) {
        return null;
    }
    $raw = @file_get_contents(ML_MODEL_JSON_PATH);
    if ($raw === false) {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || empty($decoded['trees'])) {
        return null;
    }
    $cached = $decoded;
    return $cached;
}

/**
 * Classifies predicted performance (0-100) into ML grade and EduSys risk label.
 */
function classifyMlPerformance(float $score): array
{
    if ($score >= 80.0) {
        $grade = 'Excellent';
        $gradeBadge = 'badge-success';
    } elseif ($score >= 60.0) {
        $grade = 'Good';
        $gradeBadge = 'badge-info';
    } elseif ($score >= 40.0) {
        $grade = 'Average';
        $gradeBadge = 'badge-warning';
    } else {
        $grade = 'Needs Improvement';
        $gradeBadge = 'badge-danger';
    }

    if ($score >= 70.0) {
        $risk = 'Low Risk';
        $riskBadge = 'badge-success';
    } elseif ($score >= 50.0) {
        $risk = 'Medium Risk';
        $riskBadge = 'badge-warning';
    } else {
        $risk = 'High Risk';
        $riskBadge = 'badge-danger';
    }

    return [
        'grade'       => $grade,
        'grade_badge' => $gradeBadge,
        'risk'        => $risk,
        'risk_badge'  => $riskBadge,
    ];
}

/**
 * Runs XGBoost tree-ensemble inference directly in PHP.
 * Returns score, grade, risk, model metadata, and normalized inputs.
 */
function mlPredictRaw(
    float $assignmentOutOf10,
    float $examPercent,
    float $attentionScorePercent,
    float $attendancePercent
): array {
    $a10 = max(0.0, min(10.0, $assignmentOutOf10));
    $ex  = max(0.0, min(100.0, $examPercent));
    $atn = max(0.0, min(100.0, $attentionScorePercent));
    $att = max(0.0, min(100.0, $attendancePercent));

    $model = loadMlModel();
    if ($model !== null) {
        $sum = (float)($model['base_score'] ?? 0.5);
        $features = [$a10, $ex, $atn, $att];

        foreach ($model['trees'] as $tree) {
            $idx = 0;
            $lc  = $tree['lc'];
            $rc  = $tree['rc'];
            $si  = $tree['si'];
            $sc  = $tree['sc'];
            $bw  = $tree['bw'];
            while ($lc[$idx] !== -1) {
                $val = $features[$si[$idx]];
                $idx = ($val < $sc[$idx]) ? $lc[$idx] : $rc[$idx];
            }
            $sum += $bw[$idx];
        }

        $score = max(0.0, min(100.0, round($sum, 2)));
        $modelName = (string)($model['model_name'] ?? 'XGBoost');
        $r2 = isset($model['r2_score']) ? (float)$model['r2_score'] : null;
        $mae = isset($model['mae']) ? (float)$model['mae'] : null;
        $rmse = isset($model['rmse']) ? (float)$model['rmse'] : null;
        $engine = 'xgboost_json';
    } else {
        // Fallback linear blend only if JSON model file is missing
        $score = max(0.0, min(100.0, round(($a10 * 10.0 * 0.20) + ($ex * 0.35) + ($atn * 0.25) + ($att * 0.20), 2)));
        $modelName = 'Fallback Weighted Blend';
        $r2 = null;
        $mae = null;
        $rmse = null;
        $engine = 'fallback';
    }

    $cls = classifyMlPerformance($score);

    return [
        'predicted_score' => $score,
        'grade'           => $cls['grade'],
        'grade_badge'     => $cls['grade_badge'],
        'risk'            => $cls['risk'],
        'risk_badge'      => $cls['risk_badge'],
        'model_name'      => $modelName,
        'r2_score'        => $r2,
        'mae'             => $mae,
        'rmse'            => $rmse,
        'engine'          => $engine,
        'features'        => [
            'assignment_mark_out_of_10' => round($a10, 2),
            'exam_mark_percent'         => round($ex, 2),
            'attention_score_percent'   => round($atn, 2),
            'attendance_percent'        => round($att, 2),
        ],
    ];
}

/**
 * Safely runs a single prepared SELECT returning one associative row.
 */
function _mlFetchOne(mysqli $conn, string $sql, string $types, ...$params): ?array
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        return null;
    }
    if ($types !== '' && !empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $row = $res ? $res->fetch_assoc() : null;
    $stmt->close();
    return $row ?: null;
}

/**
 * Extracts the 4 ML input features + context stats for a single student from MySQL.
 */
function extractStudentMlFeatures(mysqli $conn, int $sid): array
{
    // 1. Attendance % (manual attendance + live_attendance)
    $attManual = _mlFetchOne(
        $conn,
        "SELECT COUNT(*) AS total,
                SUM(CASE WHEN status='present' THEN 1.0 WHEN status='late' THEN 0.8 ELSE 0.0 END) AS weighted
         FROM attendance WHERE student_id = ?",
        'i',
        $sid
    );
    $attLive = _mlFetchOne(
        $conn,
        "SELECT COUNT(*) AS cnt, AVG(percentage) AS avg_pct FROM live_attendance WHERE student_id = ?",
        'i',
        $sid
    );

    $manualCnt = (int)($attManual['total'] ?? 0);
    $liveCnt   = (int)($attLive['cnt'] ?? 0);
    $hasAttData = ($manualCnt + $liveCnt) > 0;

    if ($hasAttData) {
        $weightedSum = ($manualCnt > 0 ? ((float)$attManual['weighted'] * 100.0) : 0.0)
                     + ($liveCnt > 0 ? ((float)$attLive['avg_pct'] * $liveCnt) : 0.0);
        $attendancePct = round($weightedSum / ($manualCnt + $liveCnt), 2);
    } else {
        $attendancePct = 75.0; // Default baseline when no attendance sessions recorded yet
    }

    // 2. Exam Mark % (written/teacher results + online test_attempts)
    $resRow = _mlFetchOne(
        $conn,
        "SELECT COUNT(*) AS cnt, AVG((r.marks_obtained / NULLIF(e.total_marks, 0)) * 100) AS avg_pct
         FROM results r JOIN exams e ON r.exam_id = e.id
         WHERE r.student_id = ? AND e.total_marks > 0",
        'i',
        $sid
    );
    $taRow = _mlFetchOne(
        $conn,
        "SELECT COUNT(*) AS cnt, AVG((score / NULLIF(total_questions, 0)) * 100) AS avg_pct
         FROM test_attempts WHERE student_id = ? AND total_questions > 0",
        'i',
        $sid
    );

    $resCnt = (int)($resRow['cnt'] ?? 0);
    $taCnt  = (int)($taRow['cnt'] ?? 0);
    $hasExamData = ($resCnt + $taCnt) > 0;

    // 3. Assignment Mark /10 & Pending Assignments
    $subRow = _mlFetchOne(
        $conn,
        "SELECT COUNT(marks) AS graded_cnt,
                COUNT(*) AS submitted_cnt,
                AVG(marks) AS avg_marks
         FROM submissions WHERE student_id = ?",
        'i',
        $sid
    );
    $assignTotals = _mlFetchOne(
        $conn,
        "SELECT COUNT(DISTINCT a.id) AS total_assigned,
                COUNT(DISTINCT CASE WHEN a.due_date IS NULL OR a.due_date <= NOW() THEN a.id END) AS due_assigned,
                SUM(CASE WHEN sub.id IS NULL THEN 1 ELSE 0 END) AS pending_cnt
         FROM assignments a
         JOIN batch_students bs ON bs.batch_id = a.batch_id
         LEFT JOIN submissions sub ON sub.assignment_id = a.id AND sub.student_id = bs.student_id
         WHERE bs.student_id = ?",
        'i',
        $sid
    );

    $gradedCnt     = (int)($subRow['graded_cnt'] ?? 0);
    $submittedCnt  = (int)($subRow['submitted_cnt'] ?? 0);
    $totalAssigned = (int)($assignTotals['total_assigned'] ?? 0);
    $dueAssigned   = (int)($assignTotals['due_assigned'] ?? 0);
    $pendingCnt    = (int)($assignTotals['pending_cnt'] ?? 0);
    $hasAssignData = $gradedCnt > 0;

    if ($hasExamData) {
        $examWeighted = ($resCnt > 0 ? ((float)$resRow['avg_pct'] * $resCnt) : 0.0)
                      + ($taCnt > 0 ? ((float)$taRow['avg_pct'] * $taCnt) : 0.0);
        $examPct = round($examWeighted / ($resCnt + $taCnt), 2);
    } elseif ($hasAssignData) {
        // Estimate exam baseline from graded assignments if no exam scores recorded yet
        $rawAvg = (float)$subRow['avg_marks'];
        $examPct = round($rawAvg > 10.0 ? $rawAvg : ($rawAvg * 10.0), 2);
    } else {
        $examPct = 60.0;
    }

    if ($hasAssignData) {
        $rawAvg = (float)$subRow['avg_marks'];
        // EduSys submissions are typically graded 0-100; normalize values > 10 to 0-10 scale
        $assignmentOutOf10 = round($rawAvg > 10.0 ? ($rawAvg / 10.0) : $rawAvg, 2);
    } else {
        $assignmentOutOf10 = round($examPct / 10.0, 2);
    }
    $assignmentOutOf10 = max(0.0, min(10.0, $assignmentOutOf10));

    // 4. Live Class Face-Detection Attention Score % (from driver-monitor telemetry in live_attendance)
    static $attnColChecked = false;
    if (!$attnColChecked) {
        $attnColChecked = true;
        $colChk = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'live_attendance' AND COLUMN_NAME = 'attention_score'");
        if ($colChk && $colChk->num_rows === 0) {
            $conn->query("ALTER TABLE live_attendance ADD COLUMN attention_score DECIMAL(5,2) NULL DEFAULT NULL AFTER percentage, ADD COLUMN attention_state VARCHAR(50) NULL DEFAULT NULL AFTER attention_score, ADD COLUMN drowsy_alerts INT NOT NULL DEFAULT 0 AFTER attention_state, ADD COLUMN absent_alerts INT NOT NULL DEFAULT 0 AFTER drowsy_alerts, ADD COLUMN attention_updated_at TIMESTAMP NULL DEFAULT NULL AFTER absent_alerts");
        }
    }

    $attnRow = _mlFetchOne(
        $conn,
        "SELECT COUNT(attention_score) AS cnt,
                AVG(attention_score) AS avg_attn,
                COALESCE(SUM(drowsy_alerts), 0) AS drowsy_alerts,
                COALESCE(SUM(absent_alerts), 0) AS absent_alerts
         FROM live_attendance
         WHERE student_id = ? AND attention_score IS NOT NULL",
        'i',
        $sid
    );
    $attnCnt = (int)($attnRow['cnt'] ?? 0);
    $hasAttentionData = $attnCnt > 0;
    if ($hasAttentionData) {
        $attentionScorePct = round((float)$attnRow['avg_attn'], 2);
    } else {
        // Baseline estimate before student attends a camera-monitored live class
        $attentionScorePct = round(($attendancePct * 0.6) + ($examPct * 0.4), 2);
    }

    return [
        'assignment_mark_out_of_10' => max(0.0, min(10.0, $assignmentOutOf10)),
        'exam_mark_percent'         => max(0.0, min(100.0, $examPct)),
        'attention_score_percent'   => max(0.0, min(100.0, $attentionScorePct)),
        'attendance_percent'        => max(0.0, min(100.0, $attendancePct)),
        'pending_assignments'       => $pendingCnt,
        'total_assignments'         => $totalAssigned,
        'graded_submissions'        => $gradedCnt,
        'exams_count'               => $resCnt + $taCnt,
        'attendance_records'        => $manualCnt + $liveCnt,
        'attention_sessions'        => $attnCnt,
        'drowsy_alerts'             => (int)($attnRow['drowsy_alerts'] ?? 0),
        'absent_alerts'             => (int)($attnRow['absent_alerts'] ?? 0),
        'sources'                   => [
            'assignment' => $hasAssignData ? 'db' : 'estimated',
            'exam'       => $hasExamData ? 'db' : 'estimated',
            'attention'  => $hasAttentionData ? 'db' : 'estimated',
            'attendance' => $hasAttData ? 'db' : 'estimated',
        ],
    ];
}

/**
 * Extracts live DB features for a student and returns full ML prediction + breakdown.
 */
function mlPredictStudent(mysqli $conn, int $sid): array
{
    $fx = extractStudentMlFeatures($conn, $sid);
    $pred = mlPredictRaw(
        $fx['assignment_mark_out_of_10'],
        $fx['exam_mark_percent'],
        $fx['attention_score_percent'],
        $fx['attendance_percent']
    );
    $pred['db_features'] = $fx;
    return $pred;
}

/**
 * Ensures the `ai_predictions` table exists in MySQL.
 */
function ensureAiPredictionsTable(mysqli $conn): void
{
    $conn->query("
        CREATE TABLE IF NOT EXISTS `ai_predictions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `prediction_type` VARCHAR(50) NOT NULL DEFAULT 'performance',
            `predicted_value` VARCHAR(100) NOT NULL,
            `confidence_score` DECIMAL(5,2) NOT NULL DEFAULT 0,
            `factors` TEXT NULL,
            `generated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/**
 * Generates and stores ML predictions in `ai_predictions` for all or selected students.
 * Preserves existing factor keys (`attendance_pct`, `avg_marks_pct`, `pending_assignments`)
 * alongside the full 4-feature ML metadata (`predicted_score`, `ml_grade`, etc.).
 */
function generateAllStudentMlPredictions(mysqli $conn, ?array $studentIds = null, bool $forceUpdate = true): int
{
    ensureAiPredictionsTable($conn);

    if ($studentIds !== null) {
        $ids = array_values(array_unique(array_filter(array_map('intval', $studentIds), fn($id) => $id > 0)));
    } else {
        $ids = [];
        $res = $conn->query("SELECT id FROM students");
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $ids[] = (int)$row['id'];
            }
        }
    }

    if (empty($ids)) {
        return 0;
    }

    $existingStmt = $conn->prepare("SELECT id FROM ai_predictions WHERE student_id = ? AND prediction_type = 'performance' LIMIT 1");
    $insertStmt   = $conn->prepare("INSERT INTO ai_predictions (student_id, prediction_type, predicted_value, confidence_score, factors) VALUES (?, 'performance', ?, ?, ?)");
    $updateStmt   = $conn->prepare("UPDATE ai_predictions SET predicted_value = ?, confidence_score = ?, factors = ?, generated_at = NOW() WHERE student_id = ? AND prediction_type = 'performance'");

    $count = 0;
    foreach ($ids as $sid) {
        $existingStmt->bind_param('i', $sid);
        $existingStmt->execute();
        $exists = $existingStmt->get_result()->num_rows > 0;

        if ($exists && !$forceUpdate) {
            continue;
        }

        $ml = mlPredictStudent($conn, $sid);
        $fx = $ml['db_features'];
        $risk = $ml['risk'];
        $score = $ml['predicted_score'];

        $factors = json_encode([
            'assignment_mark_out_of_10' => $fx['assignment_mark_out_of_10'],
            'exam_mark_percent'         => $fx['exam_mark_percent'],
            'attention_score_percent'   => $fx['attention_score_percent'],
            'attendance_percent'        => $fx['attendance_percent'],
            'attention_sessions'        => $fx['attention_sessions'],
            'drowsy_alerts'             => $fx['drowsy_alerts'],
            'absent_alerts'             => $fx['absent_alerts'],
            // Legacy compatibility keys
            'attendance_pct'            => round($fx['attendance_percent']),
            'avg_marks_pct'             => round($fx['exam_mark_percent']),
            'pending_assignments'       => $fx['pending_assignments'],
            // Model output metadata
            'predicted_score'           => $score,
            'ml_grade'                  => $ml['grade'],
            'model_name'                => $ml['model_name'],
            'r2_score'                  => $ml['r2_score'],
            'sources'                   => $fx['sources'],
        ]);

        if ($exists) {
            $updateStmt->bind_param('sdsi', $risk, $score, $factors, $sid);
            $updateStmt->execute();
        } else {
            $insertStmt->bind_param('isds', $sid, $risk, $score, $factors);
            $insertStmt->execute();
        }
        $count++;
    }

    $existingStmt->close();
    $insertStmt->close();
    $updateStmt->close();

    return $count;
}

/**
 * Reads model comparison metrics (XGBoost, Gradient Boosting, Random Forest) + model metadata.
 */
function getMlModelSummary(): array
{
    $model = loadMlModel();
    $comparison = [];

    if (!empty($model['model_comparison']) && is_array($model['model_comparison'])) {
        $comparison = $model['model_comparison'];
    } elseif (is_file(ML_MODEL_CSV_PATH) && ($fh = @fopen(ML_MODEL_CSV_PATH, 'r')) !== false) {
        $header = fgetcsv($fh);
        while (($row = fgetcsv($fh)) !== false) {
            if (count($row) >= 4) {
                $comparison[] = [
                    'Model'           => $row[0],
                    'R2 Score (%)'    => (float)$row[1],
                    'MAE'             => (float)$row[2],
                    'RMSE'            => (float)$row[3],
                ];
            }
        }
        fclose($fh);
    }

    return [
        'available'  => $model !== null,
        'model_name' => $model['model_name'] ?? 'XGBoost',
        'r2_score'   => $model['r2_score'] ?? ($comparison[0]['R2 Score (%)'] ?? null),
        'mae'        => $model['mae'] ?? ($comparison[0]['MAE'] ?? null),
        'rmse'       => $model['rmse'] ?? ($comparison[0]['RMSE'] ?? null),
        'train_rows' => $model['train_rows'] ?? 24000,
        'test_rows'  => $model['test_rows'] ?? 6000,
        'num_trees'  => $model['num_trees'] ?? (isset($model['trees']) ? count($model['trees']) : 0),
        'trained_at' => $model['trained_at'] ?? null,
        'comparison' => $comparison,
    ];
}
