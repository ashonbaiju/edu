<?php
/**
 * Ensures aptitude_questions, aptitude_results, and aptitude_answers tables exist
 * and seeds default aptitude questions if the table is empty.
 */
function ensureAptitudeTables(mysqli $conn): void {
    $conn->query("
        CREATE TABLE IF NOT EXISTS `aptitude_questions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `category` ENUM('logical','quant','verbal','gk','analytical','problem_solving') NOT NULL,
            `question` TEXT NOT NULL,
            `option_a` VARCHAR(255) NOT NULL,
            `option_b` VARCHAR(255) NOT NULL,
            `option_c` VARCHAR(255) NOT NULL,
            `option_d` VARCHAR(255) NOT NULL,
            `correct_answer` ENUM('a','b','c','d') NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS `aptitude_results` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `total_score` INT NOT NULL DEFAULT 0,
            `logical_score` INT NOT NULL DEFAULT 0,
            `quant_score` INT NOT NULL DEFAULT 0,
            `verbal_score` INT NOT NULL DEFAULT 0,
            `gk_score` INT NOT NULL DEFAULT 0,
            `analytical_score` INT NOT NULL DEFAULT 0,
            `problem_solving_score` INT NOT NULL DEFAULT 0,
            `interest_area` VARCHAR(50) DEFAULT NULL,
            `learning_path` TEXT DEFAULT NULL,
            `interest_prediction` VARCHAR(255) DEFAULT NULL,
            `scores` TEXT DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    $conn->query("
        CREATE TABLE IF NOT EXISTS `aptitude_answers` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `result_id` INT NOT NULL,
            `question_id` INT NOT NULL,
            `selected_answer` ENUM('a','b','c','d') NOT NULL,
            `is_correct` TINYINT(1) NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // Ensure aptitude_results has all required columns even if created earlier
    $neededCols = [
        'logical_score' => "INT NOT NULL DEFAULT 0",
        'quant_score' => "INT NOT NULL DEFAULT 0",
        'verbal_score' => "INT NOT NULL DEFAULT 0",
        'gk_score' => "INT NOT NULL DEFAULT 0",
        'analytical_score' => "INT NOT NULL DEFAULT 0",
        'problem_solving_score' => "INT NOT NULL DEFAULT 0",
        'interest_area' => "VARCHAR(50) DEFAULT NULL",
        'learning_path' => "TEXT DEFAULT NULL",
    ];
    $existingCols = [];
    $colRes = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'aptitude_results'");
    if ($colRes) {
        while ($c = $colRes->fetch_assoc()) $existingCols[$c['COLUMN_NAME']] = true;
    }
    foreach ($neededCols as $colName => $colDef) {
        if (!isset($existingCols[$colName])) {
            $conn->query("ALTER TABLE `aptitude_results` ADD COLUMN `$colName` $colDef");
        }
    }

    $cntRes = $conn->query("SELECT COUNT(*) as c FROM aptitude_questions");
    $cnt = $cntRes ? (int)($cntRes->fetch_assoc()['c'] ?? 0) : 0;
    if ($cnt > 0) return;

    $seed = [
        ['logical', 'Look at this series: 2, 4, 8, 16, ... What number should come next?', '20', '24', '32', '64', 'c'],
        ['logical', 'If all Bloops are Razzies and all Razzies are Lazzies, then all Bloops are definitely Lazzies?', 'True', 'False', 'Uncertain', 'None', 'a'],
        ['logical', 'Which word does NOT belong with the others?', 'Apple', 'Banana', 'Carrot', 'Mango', 'c'],
        ['logical', 'A is the brother of B. B is the daughter of C. How is A related to C?', 'Son', 'Father', 'Uncle', 'Cousin', 'a'],
        ['logical', 'Complete the pattern: AZ, BY, CX, ?', 'DW', 'DU', 'EW', 'DV', 'a'],

        ['quant', 'What is 15% of 200?', '25', '30', '35', '40', 'b'],
        ['quant', 'A train travels 120 km in 2 hours. What is its average speed?', '50 km/h', '55 km/h', '60 km/h', '65 km/h', 'c'],
        ['quant', 'Solve for x: 3x + 7 = 22', '3', '4', '5', '6', 'c'],
        ['quant', 'The perimeter of a square with side 9 cm is:', '18 cm', '27 cm', '36 cm', '81 cm', 'c'],
        ['quant', 'If a shirt costs ₹800 after a 20% discount, what was its original price?', '₹960', '₹1000', '₹1040', '₹900', 'b'],

        ['verbal', 'Choose the synonym of "ABUNDANT":', 'Scarce', 'Plentiful', 'Tiny', 'Weak', 'b'],
        ['verbal', 'Choose the antonym of "OPTIMISTIC":', 'Hopeful', 'Cheerful', 'Pessimistic', 'Bright', 'c'],
        ['verbal', 'Fill in the blank: She is proficient ___ English.', 'at', 'on', 'in', 'with', 'c'],
        ['verbal', 'Identify the correctly spelled word:', 'Accomodate', 'Accommodate', 'Acommodate', 'Accommoddate', 'b'],
        ['verbal', '"Break a leg" is an idiom that means:', 'Get injured', 'Good luck', 'Run fast', 'Stop working', 'b'],

        ['gk', 'Which planet is known as the Red Planet?', 'Venus', 'Mars', 'Jupiter', 'Saturn', 'b'],
        ['gk', 'Who wrote the Indian National Anthem "Jana Gana Mana"?', 'Bankim Chandra Chatterjee', 'Rabindranath Tagore', 'Mahatma Gandhi', 'Subhas Chandra Bose', 'b'],
        ['gk', 'What is the chemical symbol for Gold?', 'Ag', 'Gd', 'Au', 'Go', 'c'],
        ['gk', 'Which is the longest river in the world?', 'Amazon', 'Nile', 'Ganga', 'Yangtze', 'b'],
        ['gk', 'How many continents are there on Earth?', '5', '6', '7', '8', 'c'],

        ['analytical', 'In a class of 40 students, Ravi ranks 12th from the top. What is his rank from the bottom?', '28th', '29th', '30th', '27th', 'b'],
        ['analytical', 'If CAT = 24, DOG = 26, then BAT = ?', '21', '22', '23', '24', 'c'],
        ['analytical', 'Five friends sit in a row. P is left of Q, R is right of Q. Who is in the middle among P, Q, R?', 'P', 'Q', 'R', 'Cannot say', 'b'],
        ['analytical', 'If today is Monday, what day will it be after 15 days?', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'b'],
        ['analytical', 'A clock shows 3:00. What is the angle between the hour and minute hands?', '60°', '90°', '120°', '180°', 'b'],

        ['problem_solving', 'If 5 machines take 5 minutes to make 5 widgets, how long would 100 machines take to make 100 widgets?', '1 minute', '5 minutes', '20 minutes', '100 minutes', 'b'],
        ['problem_solving', 'You have a 3-liter jug and a 5-liter jug. How can you measure exactly 4 liters?', 'Fill 5L, pour 3L, empty 3L, pour 2L, fill 5L, pour 1L', 'Fill 3L twice', 'Guess half of 5L', 'Not possible', 'a'],
        ['problem_solving', 'A bat and a ball cost ₹110 in total. The bat costs ₹100 more than the ball. How much does the ball cost?', '₹10', '₹5', '₹15', '₹20', 'b'],
        ['problem_solving', 'If you overtake the person in 2nd place in a race, what place are you in now?', '1st place', '2nd place', '3rd place', '4th place', 'b'],
        ['problem_solving', 'Which approach is best when debugging a complex problem?', 'Change random things', 'Isolate variables and test step by step', 'Ignore error messages', 'Restart without checking', 'b'],
    ];

    $stmt = $conn->prepare("INSERT INTO aptitude_questions (category, question, option_a, option_b, option_c, option_d, correct_answer) VALUES (?, ?, ?, ?, ?, ?, ?)");
    foreach ($seed as $q) {
        $stmt->bind_param('sssssss', $q[0], $q[1], $q[2], $q[3], $q[4], $q[5], $q[6]);
        $stmt->execute();
    }
}

