<?php
/**
 * Global Dashboard Search Helper - EduSys (Consolidated 15-Table Edition)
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
        $runPrepared(
            "SELECT 'student' AS type, name, email, roll_number AS extra,
                    CONCAT('admin/students.php?q=', name) AS url_raw
             FROM users
             WHERE role = 'student' AND (name LIKE ? OR email LIKE ? OR roll_number LIKE ?)
             ORDER BY name ASC LIMIT 6",
            'sss',
            [$q, $q, $q]
        );

        $runPrepared(
            "SELECT 'teacher' AS type, name, email,
                    COALESCE(NULLIF(specialization, ''), qualification, 'Teacher') AS extra,
                    'admin/teachers.php' AS url_raw
             FROM users
             WHERE role = 'teacher' AND (name LIKE ? OR email LIKE ? OR specialization LIKE ?)
             ORDER BY name ASC LIMIT 6",
            'sss',
            [$q, $q, $q]
        );

        $runPrepared(
            "SELECT 'subject' AS type, setting_value AS name, '' AS email,
                    COALESCE(NULLIF(meta_json, ''), 'Subject') AS extra,
                    'admin/batches.php' AS url_raw
             FROM app_settings
             WHERE setting_group = 'subject' AND (setting_value LIKE ? OR meta_json LIKE ?)
             ORDER BY setting_value ASC LIMIT 6",
            'ss',
            [$q, $q]
        );

        $runPrepared(
            "SELECT 'batch' AS type, b.name, '' AS email,
                    CONCAT(COALESCE(sub.setting_value, 'Course'), IF(b.grade IS NOT NULL AND b.grade != '', CONCAT(' · Grade ', b.grade), '')) AS extra,
                    'admin/batches.php' AS url_raw
             FROM batches b
             LEFT JOIN app_settings sub ON b.subject_id = sub.id AND sub.setting_group = 'subject'
             WHERE b.batch_type = 'online_batch' AND (b.name LIKE ? OR sub.setting_value LIKE ?)
             ORDER BY b.id DESC LIMIT 6",
            'ss',
            [$q, $q]
        );

    } elseif ($role === 'teacher') {
        $runPrepared(
            "SELECT DISTINCT 'student' AS type, u.name, u.email, u.roll_number AS extra,
                    CONCAT('teacher/student-profile.php?id=', u.id) AS url_raw
             FROM users u
             JOIN batch_enrollments be ON u.id = be.student_id AND be.status = 'approved'
             JOIN batches b ON be.batch_id = b.id
             WHERE b.teacher_id = ? AND (u.name LIKE ? OR u.email LIKE ? OR u.roll_number LIKE ?)
             ORDER BY u.name ASC LIMIT 6",
            'isss',
            [$uid, $q, $q, $q]
        );

        $runPrepared(
            "SELECT 'subject' AS type, setting_value AS name, '' AS email,
                    COALESCE(NULLIF(meta_json, ''), 'Subject') AS extra,
                    'teacher/batches.php' AS url_raw
             FROM app_settings
             WHERE setting_group = 'subject' AND (setting_value LIKE ? OR meta_json LIKE ?)
             ORDER BY setting_value ASC LIMIT 6",
            'ss',
            [$q, $q]
        );

        $runPrepared(
            "SELECT 'batch' AS type, b.name, '' AS email,
                    CONCAT(COALESCE(sub.setting_value, 'Course'), IF(b.grade IS NOT NULL AND b.grade != '', CONCAT(' · Grade ', b.grade), '')) AS extra,
                    'teacher/batches.php' AS url_raw
             FROM batches b
             LEFT JOIN app_settings sub ON b.subject_id = sub.id AND sub.setting_group = 'subject'
             WHERE b.batch_type = 'online_batch' AND b.teacher_id = ? AND (b.name LIKE ? OR sub.setting_value LIKE ?)
             ORDER BY b.id DESC LIMIT 6",
            'iss',
            [$uid, $q, $q]
        );

        $runPrepared(
            "SELECT 'material' AS type, m.title AS name, '' AS email,
                    CONCAT(UPPER(m.type), IF(sub.setting_value IS NOT NULL, CONCAT(' · ', sub.setting_value), '')) AS extra,
                    'teacher/materials.php' AS url_raw
             FROM learning_resources m
             LEFT JOIN app_settings sub ON m.subject_id = sub.id AND sub.setting_group = 'subject'
             WHERE m.resource_kind = 'material' AND (m.title LIKE ? OR sub.setting_value LIKE ?)
             ORDER BY m.created_at DESC LIMIT 5",
            'ss',
            [$q, $q]
        );

    } elseif ($role === 'student') {
        $runPrepared(
            "SELECT 'teacher' AS type, id AS item_id, name, email,
                    COALESCE(NULLIF(specialization, ''), NULLIF(qualification, ''), 'Teacher') AS extra,
                    CONCAT('student/classes.php?teacher_id=', id) AS url_raw
             FROM users
             WHERE role = 'teacher' AND status = 'active'
               AND (name LIKE ? OR email LIKE ? OR specialization LIKE ? OR qualification LIKE ?)
             ORDER BY name ASC LIMIT 8",
            'ssss',
            [$q, $q, $q, $q]
        );

        $runPrepared(
            "SELECT 'subject' AS type, id AS item_id, setting_value AS name, '' AS email,
                    COALESCE(NULLIF(meta_json, ''), 'Subject') AS extra,
                    CONCAT('student/classes.php?subject_id=', id) AS url_raw
             FROM app_settings
             WHERE setting_group = 'subject' AND (setting_value LIKE ? OR meta_json LIKE ?)
             ORDER BY setting_value ASC LIMIT 8",
            'ss',
            [$q, $q]
        );

        $runPrepared(
            "SELECT 'batch' AS type, b.id AS item_id, b.name, '' AS email,
                    CONCAT(COALESCE(sub.setting_value, 'Course'), IF(u.name IS NOT NULL, CONCAT(' · ', u.name), ''), IF(b.grade IS NOT NULL AND b.grade != '', CONCAT(' · Grade ', b.grade), '')) AS extra,
                    'student/classes.php' AS url_raw,
                    b.name AS query_param
             FROM batches b
             LEFT JOIN app_settings sub ON b.subject_id = sub.id AND sub.setting_group = 'subject'
             LEFT JOIN users u ON b.teacher_id = u.id
             WHERE b.batch_type = 'online_batch' AND b.status = 'active'
               AND (b.name LIKE ? OR sub.setting_value LIKE ? OR u.name LIKE ? OR b.grade LIKE ?)
             ORDER BY b.id DESC LIMIT 8",
            'ssss',
            [$q, $q, $q, $q]
        );

        $runPrepared(
            "SELECT 'live_class' AS type, s.id AS item_id, s.title AS name, '' AS email,
                    CONCAT(UCASE(LEFT(s.status, 1)), LCASE(SUBSTRING(s.status, 2)), IF(b.name IS NOT NULL, CONCAT(' · ', b.name), '')) AS extra,
                    'student/live-class.php' AS url_raw
             FROM sessions s
             LEFT JOIN batches b ON s.batch_id = b.id
             WHERE s.session_type = 'live_class' AND s.status IN ('live', 'scheduled')
               AND (s.title LIKE ? OR b.name LIKE ?)
             ORDER BY s.scheduled_at DESC LIMIT 5",
            'ss',
            [$q, $q]
        );

        $runPrepared(
            "SELECT 'material' AS type, m.id AS item_id, m.title AS name, '' AS email,
                    CONCAT(UPPER(m.type), IF(sub.setting_value IS NOT NULL, CONCAT(' · ', sub.setting_value), '')) AS extra,
                    'student/materials.php' AS url_raw,
                    m.title AS query_param
             FROM learning_resources m
             LEFT JOIN app_settings sub ON m.subject_id = sub.id AND sub.setting_group = 'subject'
             WHERE m.resource_kind = 'material' AND (m.title LIKE ? OR m.description LIKE ? OR sub.setting_value LIKE ?)
             ORDER BY m.created_at DESC LIMIT 6",
            'sss',
            [$q, $q, $q]
        );

    } elseif ($role === 'parent') {
        $runPrepared(
            "SELECT 'teacher' AS type, name, email,
                    COALESCE(NULLIF(specialization, ''), 'Teacher') AS extra,
                    'parent/messages.php' AS url_raw
             FROM users
             WHERE role = 'teacher' AND status = 'active'
               AND (name LIKE ? OR specialization LIKE ?)
             ORDER BY name ASC LIMIT 6",
            'ss',
            [$q, $q]
        );

        $runPrepared(
            "SELECT 'subject' AS type, setting_value AS name, '' AS email,
                    COALESCE(NULLIF(meta_json, ''), 'Subject') AS extra,
                    'parent/schedule.php' AS url_raw
             FROM app_settings
             WHERE setting_group = 'subject' AND (setting_value LIKE ? OR meta_json LIKE ?)
             ORDER BY setting_value ASC LIMIT 6",
            'ss',
            [$q, $q]
        );
    }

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
