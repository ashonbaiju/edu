<?php
$conn = new mysqli('localhost', 'root', '', 'tuition_system');
$stmt = $conn->prepare("INSERT INTO communications (channel_type, title, body, sub_type, target_id, sender_id, is_pinned) VALUES ('notice', ?, ?, ?, ?, ?, ?)");
if (!$stmt) { die($conn->error); }
$title='test'; $content='test'; $target='all'; $batch_id=null; $uid=1; $pinned=0;
$stmt->bind_param('sssiii', $title, $content, $target, $batch_id, $uid, $pinned);
if(!$stmt->execute()) echo $stmt->error; else echo 'SUCCESS';
