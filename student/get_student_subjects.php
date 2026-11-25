<?php
error_reporting(0);
ini_set('display_errors', 0);

include "../config/cors.php";
include "../config/db.php";
require_once "../config/student_data_protection.php";

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    echo json_encode(["success" => false, "message" => "Invalid request."]);
    exit();
}

$studentId = require_student_id_session($conn);

$sectionQuery = $conn->prepare("
    SELECT section_id
    FROM enrollments
    WHERE student_id = ?
    AND enrollment_status = 'Approved'
    ORDER BY submitted_at DESC, enrollment_id DESC
    LIMIT 1
");

if (!$sectionQuery) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the student subjects."]);
    exit();
}

$sectionQuery->bind_param("i", $studentId);
$sectionQuery->execute();
$result = $sectionQuery->get_result();

if ($result->num_rows === 0) {
    echo json_encode([
        "success" => false,
        "message" => "No approved enrollment found."
    ]);
    exit();
}

$section = $result->fetch_assoc();
$section_id = intval($section['section_id']);
$sectionQuery->close();

$subjectQuery = $conn->prepare("
    SELECT DISTINCT subject_name
    FROM timetable
    WHERE section_id = ?
    ORDER BY subject_name ASC
");

if (!$subjectQuery) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the student subjects."]);
    exit();
}

$subjectQuery->bind_param("i", $section_id);
$subjectQuery->execute();
$subjectResult = $subjectQuery->get_result();

$subjects = [];
while ($row = $subjectResult->fetch_assoc()) {
    $subjects[] = $row['subject_name'];
}
$subjectQuery->close();

echo json_encode([
    "success" => true,
    "total_subjects" => count($subjects),
    "subjects" => $subjects
]);

$conn->close();
?>
