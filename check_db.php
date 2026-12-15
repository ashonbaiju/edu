<?php
$conn = new mysqli('localhost', 'root', '', 'tuition_system');
$res = $conn->query("SHOW CREATE TABLE assessments");
if ($res) {
    print_r($res->fetch_assoc());
} else {
    echo "Error Assessments: " . $conn->error;
}
$res2 = $conn->query("SHOW CREATE TABLE assessment_results");
if ($res2) {
    print_r($res2->fetch_assoc());
} else {
    echo "\nError Assessment Results: " . $conn->error;
}
