<?php
/**
 * Ensures parent role support in users.role enum, parent_students / ptm_requests /
 * ai_predictions / aptitude_results tables, and default/test parent accounts.
 */
function ensureParentSchema(mysqli $conn): void {
    // 1. Ensure users.role enum includes 'parent'
    $colRes = $conn->query("SHOW COLUMNS FROM `users` LIKE 'role'");
    if ($colRes && ($col = $colRes->fetch_assoc())) {
        if (stripos($col['Type'] ?? '', "'parent'") === false) {
            $conn->query("ALTER TABLE `users` MODIFY COLUMN `role` ENUM('admin','teacher','student','parent') NOT NULL DEFAULT 'student'");
        }
    }

    // 2. Ensure parent_students table exists
    $conn->query("
        CREATE TABLE IF NOT EXISTS `parent_students` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `parent_id` INT NOT NULL,
            `student_id` INT NOT NULL,
            `relationship` VARCHAR(50) DEFAULT 'guardian',
            `is_primary` TINYINT(1) NOT NULL DEFAULT 1,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `uniq_parent_student` (`parent_id`, `student_id`),
            KEY `idx_parent` (`parent_id`),
            KEY `idx_student` (`student_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 3. Ensure ptm_requests table exists
    $conn->query("
        CREATE TABLE IF NOT EXISTS `ptm_requests` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `parent_id` INT NOT NULL,
            `teacher_id` INT NOT NULL,
            `student_id` INT NOT NULL,
            `requested_date` DATE NOT NULL,
            `requested_time` TIME DEFAULT NULL,
            `reason` TEXT DEFAULT NULL,
            `status` ENUM('pending','approved','rejected','completed') DEFAULT 'pending',
            `teacher_remarks` TEXT DEFAULT NULL,
            `meeting_status` ENUM('not_started','live','ended') NOT NULL DEFAULT 'not_started',
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_ptm_parent` (`parent_id`),
            KEY `idx_ptm_teacher` (`teacher_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $ptmCol = $conn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ptm_requests' AND COLUMN_NAME = 'meeting_status'");
    if ($ptmCol && $ptmCol->num_rows === 0) {
        $conn->query("ALTER TABLE `ptm_requests` ADD COLUMN `meeting_status` ENUM('not_started','live','ended') NOT NULL DEFAULT 'not_started' AFTER `teacher_remarks`");
    }

    // 4. Ensure ai_predictions and aptitude_results exist for parent/aptitude.php
    $conn->query("
        CREATE TABLE IF NOT EXISTS `ai_predictions` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `prediction_type` VARCHAR(50) NOT NULL DEFAULT 'performance',
            `predicted_value` VARCHAR(100) NOT NULL,
            `confidence_score` DECIMAL(5,2) NOT NULL DEFAULT 0,
            `factors` TEXT NULL,
            `generated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_student_type` (`student_id`, `prediction_type`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS `aptitude_results` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `student_id` INT NOT NULL,
            `total_score` INT NOT NULL DEFAULT 0,
            `interest_prediction` VARCHAR(255) DEFAULT NULL,
            `scores` TEXT DEFAULT NULL,
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // 5. Seed demo/test parent accounts if not present and link to students
    $parentSeeds = [
        ['name' => 'Demo Parent',    'email' => 'parent@edusys.com', 'pass' => 'password',   'child_email' => 'student@edusys.com', 'rel' => 'guardian'],
        ['name' => 'Rajesh Kumar',   'email' => 'a@parent.com',      'pass' => 'a@password', 'child_email' => 'a@student.com',      'rel' => 'father'],
        ['name' => 'Suresh Patel',   'email' => 'b@parent.com',      'pass' => 'b@password', 'child_email' => 'b@student.com',      'rel' => 'father'],
    ];

    foreach ($parentSeeds as $ps) {
        $em = $conn->real_escape_string($ps['email']);
        $uRow = $conn->query("SELECT id FROM users WHERE email='$em'")->fetch_assoc();
        if ($uRow) {
            $pUid = (int)$uRow['id'];
        } else {
            $hash = password_hash($ps['pass'], PASSWORD_BCRYPT);
            $stmt = $conn->prepare("INSERT INTO users (name, email, password, role, status) VALUES (?, ?, ?, 'parent', 'active')");
            if (!$stmt) continue;
            $stmt->bind_param('sss', $ps['name'], $ps['email'], $hash);
            if (!$stmt->execute()) { $stmt->close(); continue; }
            $pUid = (int)$conn->insert_id;
            $stmt->close();
        }

        // Link to corresponding child student (fallback to first available student)
        $cEm = $conn->real_escape_string($ps['child_email']);
        $cRow = $conn->query("SELECT s.id FROM students s JOIN users u ON s.user_id=u.id WHERE u.email='$cEm'")->fetch_assoc();
        if (!$cRow) {
            $cRow = $conn->query("SELECT id FROM students ORDER BY id ASC LIMIT 1")->fetch_assoc();
        }
        if ($cRow) {
            $sid = (int)$cRow['id'];
            $rel = $conn->real_escape_string($ps['rel']);
            $conn->query("INSERT IGNORE INTO parent_students (parent_id, student_id, relationship, is_primary) VALUES ($pUid, $sid, '$rel', 1)");
        }
    }
}
