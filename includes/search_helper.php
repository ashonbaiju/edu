<?php
/**
 * Global Dashboard Search Helper - EduSys
 * Searches teachers, subjects, batches, materials, live classes, and students by role.
 */

function performGlobalSearch(mysqli $conn, string $rawQuery, string $role, int $uid): array {
    $query = trim($rawQuery);
    if (mb_strlen($query) < 1) {
        return [];
    }

    $q = "%{$query}%";
    $results = [];

    $runPrepared = function (string $sql, string $types, array $params) use ($conn, &$results) {
        $stmt = $conn->prepare($sql);
        if (!$stmt) return;
        if ($types !== '' && !empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $res = $stmt->get_result();
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                $results[] = $row;
            }
        }
        $stmt->close();
    };

    if ($role === 'admin') {
        // Students
        $runPrepared(
            "SELECT 'student' AS type, u.name, u.email, s.roll_number AS extra,
                    CONCAT('admin/students.php?q=', u.name) AS url_raw
             FROM users u
             JOIN students s ON u.id = s.user_id
             WHERE u.name LIKE ? OR u.email LIKE ? OR s.roll_number LIKE ?
             ORDER BY u.name ASC LIMIT 6",
            'sss',
            [$q, $q, $q]
        );

        // Teachers
        $runPrepared(
            "SELECT 'teacher' AS type, u.name, u.email,
                    COALESCE(NULLIF(t.specialization, ''), t.qualification, 'Teacher') AS extra,
                    'admin/teachers.php' AS url_raw
             FROM users u
             JOIN teachers t ON u.id = t.user_id
             WHERE u.name LIKE ? OR u.email LIKE ? OR t.specialization LIKE ?
             ORDER BY u.name ASC LIMIT 6",
            'sss',
            [$q, $q, $q]
        );

        // Subjects
        $runPrepared(
            "SELECT 'subject' AS type, s.name, '' AS email,
                    COALESCE(NULLIF(s.description, ''), 'Subject') AS extra,
                    'admin/batches.php' AS url_raw
             FROM subjects s
             WHERE s.name LIKE ? OR s.description LIKE ?
             ORDER BY s.name ASC LIMIT 6",
            'ss',
            [$q, $q]
        );

        // Batches
        $runPrepared(
            "SELECT 'batch' AS type, b.name, '' AS email,
                    CONCAT(COALESCE(sub.name, 'Course'), IF(b.grade IS NOT NULL AND b.grade != '', CONCAT(' · Grade ', b.grade), '')) AS extra,
                    'admin/batches.php' AS url_raw
             FROM batches b
             LEFT JOIN subjects sub ON b.subject_id = sub.id
             WHERE b.name LIKE ? OR sub.name LIKE ?
             ORDER BY b.id DESC LIMIT 6",
            'ss',
            [$q, $q]
        );

    } elseif ($role === 'teacher') {
        $tRow = $conn->query("SELECT id FROM teachers WHERE user_id=$uid")->fetch_assoc();
        $tid = (int)($tRow['id'] ?? 0);

        // My Students
        $runPrepared(
            "SELECT DISTINCT 'student' AS type, u.name, u.email, s.roll_number AS extra,
                    CONCAT('teacher/student-profile.php?id=', s.id) AS url_raw
             FROM users u
             JOIN students s ON u.id = s.user_id
             JOIN batch_students bs ON s.id = bs.student_id
             JOIN batches b ON bs.batch_id = b.id
             WHERE b.teacher_id = ? AND (u.name LIKE ? OR u.email LIKE ? OR s.roll_number LIKE ?)
             ORDER BY u.name ASC LIMIT 6",
            'isss',
            [$tid, $q, $q, $q]
        );

        // All Subjects
        $runPrepared(
            "SELECT 'subject' AS type, s.name, '' AS email,
                    COALESCE(NULLIF(s.description, ''), 'Subject') AS extra,
                    'teacher/batches.php' AS url_raw
             FROM subjects s
             WHERE s.name LIKE ? OR s.description LIKE ?
             ORDER BY s.name ASC LIMIT 6",
            'ss',
            [$q, $q]
        );

        // My Batches
        $runPrepared(
            "SELECT 'batch' AS type, b.name, '' AS email,
                    CONCAT(COALESCE(sub.name, 'Course'), IF(b.grade IS NOT NULL AND b.grade != '', CONCAT(' · Grade ', b.grade), '')) AS extra,
                    'teacher/batches.php' AS url_raw
             FROM batches b
             LEFT JOIN subjects sub ON b.subject_id = sub.id
             WHERE b.teacher_id = ? AND (b.name LIKE ? OR sub.name LIKE ?)
             ORDER BY b.id DESC LIMIT 6",
            'iss',
            [$tid, $q, $q]
        );

        // Study Materials
        $runPrepared(
            "SELECT 'material' AS type, m.title AS name, '' AS email,
                    CONCAT(UPPER(m.type), IF(sub.name IS NOT NULL, CONCAT(' · ', sub.name), '')) AS extra,
                    'teacher/materials.php' AS url_raw
             FROM study_materials m
             LEFT JOIN subjects sub ON m.subject_id = sub.id
             WHERE m.title LIKE ? OR sub.name LIKE ?
             ORDER BY m.created_at DESC LIMIT 5",
            'ss',
            [$q, $q]
        );

    } elseif ($role === 'student') {
        // Every active Teacher across platform
        $runPrepared(
            "SELECT 'teacher' AS type, t.id AS item_id, u.name, u.email,
                    COALESCE(NULLIF(t.specialization, ''), NULLIF(t.qualification, ''), 'Teacher') AS extra,
                    CONCAT('student/classes.php?teacher_id=', t.id) AS url_raw
             FROM users u
             JOIN teachers t ON u.id = t.user_id
             WHERE u.role = 'teacher' AND u.status = 'active'
               AND (u.name LIKE ? OR u.email LIKE ? OR t.specialization LIKE ? OR t.qualification LIKE ?)
             ORDER BY u.name ASC LIMIT 8",
            'ssss',
            [$q, $q, $q, $q]
        );

        // Every Subject across platform
        $runPrepared(
            "SELECT 'subject' AS type, s.id AS item_id, s.name, '' AS email,
                    COALESCE(NULLIF(s.description, ''), 'Subject') AS extra,
                    CONCAT('student/classes.php?subject_id=', s.id) AS url_raw
             FROM subjects s
             WHERE s.name LIKE ? OR s.description LIKE ?
             ORDER BY s.name ASC LIMIT 8",
            'ss',
            [$q, $q]
        );

        // All Active Batches / Classes
        $runPrepared(
            "SELECT 'batch' AS type, b.id AS item_id, b.name, '' AS email,
                    CONCAT(COALESCE(sub.name, 'Course'), IF(u.name IS NOT NULL, CONCAT(' · ', u.name), ''), IF(b.grade IS NOT NULL AND b.grade != '', CONCAT(' · Grade ', b.grade), '')) AS extra,
                    'student/classes.php' AS url_raw,
                    b.name AS query_param
             FROM batches b
             LEFT JOIN subjects sub ON b.subject_id = sub.id
             LEFT JOIN teachers t ON b.teacher_id = t.id
             LEFT JOIN users u ON t.user_id = u.id
             WHERE b.status = 'active'
               AND (b.name LIKE ? OR sub.name LIKE ? OR u.name LIKE ? OR b.grade LIKE ?)
             ORDER BY b.id DESC LIMIT 8",
            'ssss',
            [$q, $q, $q, $q]
        );

        // Live & Scheduled Classes
        $runPrepared(
            "SELECT 'live_class' AS type, lc.id AS item_id, lc.title AS name, '' AS email,
                    CONCAT(UCASE(LEFT(lc.status, 1)), LCASE(SUBSTRING(lc.status, 2)), IF(b.name IS NOT NULL, CONCAT(' · ', b.name), '')) AS extra,
                    'student/live-class.php' AS url_raw
             FROM live_classes lc
             LEFT JOIN batches b ON lc.batch_id = b.id
             WHERE lc.status IN ('live', 'scheduled')
               AND (lc.title LIKE ? OR b.name LIKE ?)
             ORDER BY lc.scheduled_at DESC LIMIT 5",
            'ss',
            [$q, $q]
        );

        // Study Materials
        $runPrepared(
            "SELECT 'material' AS type, m.id AS item_id, m.title AS name, '' AS email,
                    CONCAT(UPPER(m.type), IF(sub.name IS NOT NULL, CONCAT(' · ', sub.name), '')) AS extra,
                    'student/materials.php' AS url_raw,
                    m.title AS query_param
             FROM study_materials m
             LEFT JOIN subjects sub ON m.subject_id = sub.id
             WHERE m.title LIKE ? OR m.description LIKE ? OR sub.name LIKE ?
             ORDER BY m.created_at DESC LIMIT 6",
            'sss',
            [$q, $q, $q]
        );

    } elseif ($role === 'parent') {
        // Teachers
        $runPrepared(
            "SELECT 'teacher' AS type, u.name, u.email,
                    COALESCE(NULLIF(t.specialization, ''), 'Teacher') AS extra,
                    'parent/messages.php' AS url_raw
             FROM users u
             JOIN teachers t ON u.id = t.user_id
             WHERE u.role = 'teacher' AND u.status = 'active'
               AND (u.name LIKE ? OR t.specialization LIKE ?)
             ORDER BY u.name ASC LIMIT 6",
            'ss',
            [$q, $q]
        );

        // Subjects
        $runPrepared(
            "SELECT 'subject' AS type, s.name, '' AS email,
                    COALESCE(NULLIF(s.description, ''), 'Subject') AS extra,
                    'parent/schedule.php' AS url_raw
             FROM subjects s
             WHERE s.name LIKE ? OR s.description LIKE ?
             ORDER BY s.name ASC LIMIT 6",
            'ss',
            [$q, $q]
        );

        // Study Materials
        $runPrepared(
            "SELECT 'material' AS type, m.title AS name, '' AS email,
                    UPPER(m.type) AS extra,
                    'parent/materials.php' AS url_raw
             FROM study_materials m
             WHERE m.title LIKE ?
             ORDER BY m.created_at DESC LIMIT 5",
            's',
            [$q]
        );
    }

    // Build final relative URLs cleanly
    foreach ($results as &$item) {
        $url = $item['url_raw'] ?? '';
        if (!empty($item['query_param'])) {
            $sep = strpos($url, '?') !== false ? '&' : '?';
            $url .= $sep . 'q=' . urlencode($item['query_param']);
        } elseif (($item['type'] ?? '') === 'student' && $role === 'admin') {
            $url = 'admin/students.php?q=' . urlencode($item['name']);
        }
        $item['url'] = $url;
        unset($item['url_raw'], $item['query_param']);
    }

    return $results;
}
