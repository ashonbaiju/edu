<?php
/**
 * Ensures default/test parent accounts and parent_students links exist (15-Table Edition).
 */
function ensureParentSchema(mysqli $conn): void {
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

        $cEm = $conn->real_escape_string($ps['child_email']);
        $cRow = $conn->query("SELECT id FROM users WHERE email='$cEm' AND role='student'")->fetch_assoc();
        if (!$cRow) {
            $cRow = $conn->query("SELECT id FROM users WHERE role='student' ORDER BY id ASC LIMIT 1")->fetch_assoc();
        }
        if ($cRow) {
            $sid = (int)$cRow['id'];
            $rel = $conn->real_escape_string($ps['rel']);
            $conn->query("INSERT IGNORE INTO parent_students (parent_id, student_id, relationship, is_primary) VALUES ($pUid, $sid, '$rel', 1)");
        }
    }
}
