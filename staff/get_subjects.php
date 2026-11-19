<?php
include "../config/cors.php";
include "../config/db.php";
require_once "../config/staff_auth.php";
header("Content-Type: application/json");
require_active_staff($conn);

$sql = "
    SELECT s.subject_id, s.subject_name, s.subject_code, s.strand_id, st.strand_name
    FROM subjects s
    LEFT JOIN strands st ON s.strand_id = st.strand_id
    ORDER BY s.subject_name ASC
";

$result = $conn->query($sql);
$subjects = [];

while ($row = $result->fetch_assoc()) {
    $subjects[] = $row;
}

echo json_encode([
    "success" => true,
    "subjects" => $subjects,
]);

$conn->close();
?>
