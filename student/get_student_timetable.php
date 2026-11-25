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

$enrollment = $conn->prepare("
    SELECT
        e.section_id,
        s.section_name,
        e.grade_level,
        e.enrollment_status,
        st.strand_name
    FROM enrollments e
    INNER JOIN sections s ON s.section_id = e.section_id
    LEFT JOIN strands st ON s.strand_id = st.strand_id
    WHERE e.student_id = ?
    AND e.enrollment_status = 'Approved'
    ORDER BY e.submitted_at DESC, e.enrollment_id DESC
    LIMIT 1
");

if (!$enrollment) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the student timetable."]);
    exit();
}

$enrollment->bind_param("i", $studentId);
$enrollment->execute();
$result = $enrollment->get_result();

if ($result->num_rows === 0) {
    echo json_encode([
        "success" => false,
        "message" => "Your enrollment has not been approved yet."
    ]);
    exit();
}

$student = $result->fetch_assoc();
$section_id = intval($student['section_id']);
$enrollment->close();

$timetable = $conn->prepare("
    SELECT day, subject_name, start_time, end_time
    FROM timetable
    WHERE section_id = ?
    ORDER BY
        CASE day
            WHEN 'Monday' THEN 1
            WHEN 'Tuesday' THEN 2
            WHEN 'Wednesday' THEN 3
            WHEN 'Thursday' THEN 4
            WHEN 'Friday' THEN 5
            WHEN 'Saturday' THEN 6
            ELSE 0
        END,
        start_time ASC
");

if (!$timetable) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the student timetable."]);
    exit();
}

$timetable->bind_param("i", $section_id);
$timetable->execute();
$timetableResult = $timetable->get_result();

$schedule = [];
while ($row = $timetableResult->fetch_assoc()) {
    $schedule[] = $row;
}
$timetable->close();

echo json_encode([
    "success" => true,
    "grade_level" => $student['grade_level'],
    "strand" => $student['strand_name'],
    "section" => $student['section_name'],
    "total_subjects" => count($schedule),
    "timetable" => $schedule
]);

$conn->close();
?>
