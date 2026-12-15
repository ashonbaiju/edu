<?php
require_once __DIR__ . '/config/db.php';
$r = $conn->query("SHOW TABLES LIKE 'assessments'");
$r2 = $conn->query("SHOW TABLES LIKE 'assessment_results'");
echo ($r && $r->num_rows > 0 && $r2 && $r2->num_rows > 0)
    ? "Consolidated assessments & assessment_results tables are present.\n"
    : "Run setup.php or import schema/01_edusys_15_tables.sql.\n";
