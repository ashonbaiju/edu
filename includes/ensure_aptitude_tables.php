<?php
/**
 * Ensures the aptitude assessment exists in `assessments` with 30 seeded questions.
 */
function ensureAptitudeTables(mysqli $conn): int {
    $res = $conn->query("SELECT id, questions_json FROM assessments WHERE assessment_type = 'aptitude' ORDER BY id ASC LIMIT 1");
    if ($res && $row = $res->fetch_assoc()) {
        $qs = json_decode((string)$row['questions_json'], true);
        if (is_array($qs) && count($qs) > 0) {
            return (int)$row['id'];
        }
    }

    $seed = [
        ['id'=>1,'category'=>'logical','question'=>'Look at this series: 2, 4, 8, 16, ... What number should come next?','option_a'=>'20','option_b'=>'24','option_c'=>'32','option_d'=>'64','correct_answer'=>'c'],
        ['id'=>2,'category'=>'logical','question'=>'If all Bloops are Razzies and all Razzies are Lazzies, then all Bloops are definitely Lazzies?','option_a'=>'True','option_b'=>'False','option_c'=>'Uncertain','option_d'=>'None','correct_answer'=>'a'],
        ['id'=>3,'category'=>'logical','question'=>'Which word does NOT belong with the others?','option_a'=>'Apple','option_b'=>'Banana','option_c'=>'Carrot','option_d'=>'Mango','correct_answer'=>'c'],
        ['id'=>4,'category'=>'logical','question'=>'A is the brother of B. B is the daughter of C. How is A related to C?','option_a'=>'Son','option_b'=>'Father','option_c'=>'Uncle','option_d'=>'Cousin','correct_answer'=>'a'],
        ['id'=>5,'category'=>'logical','question'=>'Complete the pattern: AZ, BY, CX, ?','option_a'=>'DW','option_b'=>'DU','option_c'=>'EW','option_d'=>'DV','correct_answer'=>'a'],
        ['id'=>6,'category'=>'quant','question'=>'What is 15% of 200?','option_a'=>'25','option_b'=>'30','option_c'=>'35','option_d'=>'40','correct_answer'=>'b'],
        ['id'=>7,'category'=>'quant','question'=>'A train travels 120 km in 2 hours. What is its average speed?','option_a'=>'50 km/h','option_b'=>'55 km/h','option_c'=>'60 km/h','option_d'=>'65 km/h','correct_answer'=>'c'],
        ['id'=>8,'category'=>'quant','question'=>'Solve for x: 3x + 7 = 22','option_a'=>'3','option_b'=>'4','option_c'=>'5','option_d'=>'6','correct_answer'=>'c'],
        ['id'=>9,'category'=>'quant','question'=>'The perimeter of a square with side 9 cm is:','option_a'=>'18 cm','option_b'=>'27 cm','option_c'=>'36 cm','option_d'=>'81 cm','correct_answer'=>'c'],
        ['id'=>10,'category'=>'quant','question'=>'If a shirt costs ₹800 after a 20% discount, what was its original price?','option_a'=>'₹960','option_b'=>'₹1000','option_c'=>'₹1040','option_d'=>'₹900','correct_answer'=>'b'],
        ['id'=>11,'category'=>'verbal','question'=>'Choose the synonym of "ABUNDANT":','option_a'=>'Scarce','option_b'=>'Plentiful','option_c'=>'Tiny','option_d'=>'Weak','correct_answer'=>'b'],
        ['id'=>12,'category'=>'verbal','question'=>'Choose the antonym of "OPTIMISTIC":','option_a'=>'Hopeful','option_b'=>'Cheerful','option_c'=>'Pessimistic','option_d'=>'Bright','correct_answer'=>'c'],
        ['id'=>13,'category'=>'verbal','question'=>'Fill in the blank: She is proficient ___ English.','option_a'=>'at','option_b'=>'on','option_c'=>'in','option_d'=>'with','correct_answer'=>'c'],
        ['id'=>14,'category'=>'verbal','question'=>'Identify the correctly spelled word:','option_a'=>'Accomodate','option_b'=>'Accommodate','option_c'=>'Acommodate','option_d'=>'Accommoddate','correct_answer'=>'b'],
        ['id'=>15,'category'=>'verbal','question'=>'"Break a leg" is an idiom that means:','option_a'=>'Get injured','option_b'=>'Good luck','option_c'=>'Run fast','option_d'=>'Stop working','correct_answer'=>'b'],
        ['id'=>16,'category'=>'gk','question'=>'Which planet is known as the Red Planet?','option_a'=>'Venus','option_b'=>'Mars','option_c'=>'Jupiter','option_d'=>'Saturn','correct_answer'=>'b'],
        ['id'=>17,'category'=>'gk','question'=>'Who wrote the Indian National Anthem "Jana Gana Mana"?','option_a'=>'Bankim Chandra Chatterjee','option_b'=>'Rabindranath Tagore','option_c'=>'Mahatma Gandhi','option_d'=>'Subhas Chandra Bose','correct_answer'=>'b'],
        ['id'=>18,'category'=>'gk','question'=>'What is the chemical symbol for Gold?','option_a'=>'Ag','option_b'=>'Gd','option_c'=>'Au','option_d'=>'Go','correct_answer'=>'c'],
        ['id'=>19,'category'=>'gk','question'=>'Which is the longest river in the world?','option_a'=>'Amazon','option_b'=>'Nile','option_c'=>'Ganga','option_d'=>'Yangtze','correct_answer'=>'b'],
        ['id'=>20,'category'=>'gk','question'=>'How many continents are there on Earth?','option_a'=>'5','option_b'=>'6','option_c'=>'7','option_d'=>'8','correct_answer'=>'c'],
        ['id'=>21,'category'=>'analytical','question'=>'In a class of 40 students, Ravi ranks 12th from the top. What is his rank from the bottom?','option_a'=>'28th','option_b'=>'29th','option_c'=>'30th','option_d'=>'27th','correct_answer'=>'b'],
        ['id'=>22,'category'=>'analytical','question'=>'If CAT = 24, DOG = 26, then BAT = ?','option_a'=>'21','option_b'=>'22','option_c'=>'23','option_d'=>'24','correct_answer'=>'c'],
        ['id'=>23,'category'=>'analytical','question'=>'Five friends sit in a row. P is left of Q, R is right of Q. Who is in the middle among P, Q, R?','option_a'=>'P','option_b'=>'Q','option_c'=>'R','option_d'=>'Cannot say','correct_answer'=>'b'],
        ['id'=>24,'category'=>'analytical','question'=>'If today is Monday, what day will it be after 15 days?','option_a'=>'Monday','option_b'=>'Tuesday','option_c'=>'Wednesday','option_d'=>'Thursday','correct_answer'=>'b'],
        ['id'=>25,'category'=>'analytical','question'=>'A clock shows 3:00. What is the angle between the hour and minute hands?','option_a'=>'60°','option_b'=>'90°','option_c'=>'120°','option_d'=>'180°','correct_answer'=>'b'],
        ['id'=>26,'category'=>'problem_solving','question'=>'If 5 machines take 5 minutes to make 5 widgets, how long would 100 machines take to make 100 widgets?','option_a'=>'1 minute','option_b'=>'5 minutes','option_c'=>'20 minutes','option_d'=>'100 minutes','correct_answer'=>'b'],
        ['id'=>27,'category'=>'problem_solving','question'=>'You have a 3-liter jug and a 5-liter jug. How can you measure exactly 4 liters?','option_a'=>'Fill 5L, pour 3L, empty 3L, pour 2L, fill 5L, pour 1L','option_b'=>'Fill 3L twice','option_c'=>'Guess half of 5L','option_d'=>'Not possible','correct_answer'=>'a'],
        ['id'=>28,'category'=>'problem_solving','question'=>'A bat and a ball cost ₹110 in total. The bat costs ₹100 more than the ball. How much does the ball cost?','option_a'=>'₹10','option_b'=>'₹5','option_c'=>'₹15','option_d'=>'₹20','correct_answer'=>'b'],
        ['id'=>29,'category'=>'problem_solving','question'=>'If you overtake the person in 2nd place in a race, what place are you in now?','option_a'=>'1st place','option_b'=>'2nd place','option_c'=>'3rd place','option_d'=>'4th place','correct_answer'=>'b'],
        ['id'=>30,'category'=>'problem_solving','question'=>'Which approach is best when debugging a complex problem?','option_a'=>'Change random things','option_b'=>'Isolate variables and test step by step','option_c'=>'Ignore error messages','option_d'=>'Restart without checking','correct_answer'=>'b'],
    ];

    $json = json_encode($seed);
    $stmt = $conn->prepare("INSERT INTO assessments (assessment_type, title, total_marks, pass_marks, is_published, questions_json) VALUES ('aptitude', 'EduSys Career & Skill Aptitude Assessment', 30, 10, 1, ?)");
    if ($stmt) {
        $stmt->bind_param('s', $json);
        $stmt->execute();
        $id = (int)$conn->insert_id;
        $stmt->close();
        return $id;
    }
    return 0;
}
