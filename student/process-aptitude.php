<?php
require_once '../includes/auth.php';
require_once '../config/db.php';
requireRole('student');
require_once '../includes/ensure_aptitude_tables.php';
$aptExamId = (int)ensureAptitudeTables($conn);

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_POST['answer'])) {
    header("Location: dashboard.php");
    exit;
}

$uid = (int)$_SESSION['user_id'];
$sid = $uid;

$answers = $_POST['answer']; // Array of question_id => selected_option
$scores = [
    'logical' => 0,
    'quant' => 0,
    'verbal' => 0,
    'gk' => 0,
    'analytical' => 0,
    'problem_solving' => 0
];
$total_score = 0;
$detailed_data = [];

// Load aptitude questions from assessments.questions_json
$aptRow = $conn->query("SELECT questions_json FROM assessments WHERE id=$aptExamId LIMIT 1")->fetch_assoc();
$allAptQs = $aptRow ? (json_decode((string)($aptRow['questions_json'] ?? '[]'), true) ?: []) : [];
$correct_info = [];
foreach ($allAptQs as $q) {
    $correct_info[(int)($q['id'] ?? 0)] = $q;
}

foreach ($answers as $q_id => $ans) {
    $qidInt = (int)$q_id;
    if (!isset($correct_info[$qidInt])) continue;
    $is_correct = ($ans === ($correct_info[$qidInt]['correct_answer'] ?? '')) ? 1 : 0;
    if ($is_correct) {
        $category = $correct_info[$qidInt]['category'] ?? 'logical';
        if (isset($scores[$category])) {
            $scores[$category]++;
        }
        $total_score++;
    }
    $detailed_data[] = [
        'q_id' => $qidInt,
        'ans' => $ans,
        'correct' => $is_correct
    ];
}

// Logic for interest area (AI prediction)
arsort($scores);
$interest_area = array_key_first($scores);

$path_map = [
    'logical' => 'Focus on Data Science, Software Development, or Artificial Intelligence. Strong logical reasoning is key to algorithmic thinking.',
    'quant' => 'Recommended paths include Finance, Actuarial Science, Accounting, or Engineering. You excel at numerical patterns and calculations.',
    'verbal' => 'Consider careers in Law, Journalism, Content Creation, or Public Relations. Your command over language is a major asset.',
    'gk' => 'General knowledge strength suggests potential in Civil Services, Teaching, or Research fields.',
    'analytical' => 'Your analytical mindset is perfect for Business Analysis, Market Research, or Strategic Planning.',
    'problem_solving' => 'Excellent problem-solving skills make you a great fit for Entrepreneurship, Product Management, or Operations.'
];
$learning_path = $path_map[$interest_area];

$answersJson = json_encode($answers);
$catScoresJson = json_encode([
    'logical'         => $scores['logical'],
    'quant'           => $scores['quant'],
    'verbal'          => $scores['verbal'],
    'gk'              => $scores['gk'],
    'analytical'      => $scores['analytical'],
    'problem_solving' => $scores['problem_solving'],
    'detailed'        => $detailed_data,
]);

// Save Result in assessment_results
$stmt = $conn->prepare("INSERT INTO assessment_results (assessment_id, student_id, answers_json, marks_obtained, total_marks, is_evaluated, is_published, category_scores_json, interest_area, learning_path) VALUES (?, ?, ?, ?, 30, 1, 1, ?, ?, ?)");
$stmt->bind_param('iisdsss',
    $aptExamId,
    $sid,
    $answersJson,
    $total_score,
    $catScoresJson,
    $interest_area,
    $learning_path
);

if ($stmt->execute()) {
    $result_id = $stmt->insert_id;
    header("Location: aptitude-results.php?id=" . $result_id);
    exit;
} else {
    die("Error saving results: " . $conn->error);
}
