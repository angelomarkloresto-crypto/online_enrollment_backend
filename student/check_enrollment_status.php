<?php
error_reporting(0);
ini_set('display_errors', 0);

include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/enrollment_periods.php";
require_once "../config/section_semester.php";

header("Content-Type: application/json");

$studentId = require_student_id_session($conn);
require_enrollment_period_schema($conn);

$periodProvided = array_key_exists("enrollment_period_id", $_GET);
$periodId = $periodProvided
    ? filter_var($_GET["enrollment_period_id"], FILTER_VALIDATE_INT)
    : null;
if ($periodProvided && (!$periodId || $periodId < 1)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid enrollment_period_id is required."]);
    $conn->close();
    exit;
}
if ($periodProvided && load_enrollment_period($conn, (int)$periodId, false) === null) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Enrollment period not found."]);
    $conn->close();
    exit;
}
$periodFilter = $periodProvided ? " AND e.enrollment_period_id = ?" : "";

$stmt = $conn->prepare("
    SELECT e.enrollment_id, e.enrollment_period_id, p.school_year,
           p.coverage, p.semester AS period_semester, e.semester,
           e.enrollment_status, e.grade_level, e.section_id, sec.section_name,
           e.rejection_reason, e.submitted_at
    FROM enrollments e
    LEFT JOIN enrollment_periods p ON p.enrollment_period_id = e.enrollment_period_id
    LEFT JOIN sections sec ON sec.section_id = e.section_id
    WHERE e.student_id = ?" . $periodFilter . "
    ORDER BY e.submitted_at DESC, e.enrollment_id DESC
");

if (!$stmt) {
   error_log("Student enrollment status prepare failed: " . $conn->error);
   http_response_code(500);
   echo json_encode(["success" => false, "message" => "Enrollment status could not be loaded."]);
   $conn->close();
    exit;
}

if ($periodFilter !== "") {
    $stmt->bind_param("ii", $studentId, $periodId);
} else {
    $stmt->bind_param("i", $studentId);
}
$executed = $stmt->execute();
if (!$executed) {
   error_log("Student enrollment status query failed: " . $stmt->error);
   http_response_code(500);
   echo json_encode(["success" => false, "message" => "Enrollment status could not be loaded."]);
   $stmt->close();
   $conn->close();
   exit;
}
$result = $stmt->get_result();

if ($result->num_rows === 0) {
    echo json_encode([
        "success" => true,
        "has_enrollment" => false,
        "enrollment_status" => null,
        "is_enrolled" => false,
        "enrollment_history" => []
    ]);
    $stmt->close();
    $conn->close();
    exit;
}

$history = [];
while ($row = $result->fetch_assoc()) {
    $gradeLevel = $row["grade_level"] === null ? null : (int)$row["grade_level"];
    $history[] = [
        "enrollment_id" => (int)$row["enrollment_id"],
        "enrollment_period_id" => $row["enrollment_period_id"] === null
            ? null
            : (int)$row["enrollment_period_id"],
        "school_year" => $row["school_year"],
        "coverage" => $row["coverage"],
        "period_semester" => $gradeLevel === null
            ? null
            : enrollment_semester_for_display($gradeLevel, $row["period_semester"]),
        "semester" => $gradeLevel === null
            ? null
            : enrollment_semester_for_display(
                $gradeLevel,
                $row["semester"] ?? $row["period_semester"]
            ),
        "enrollment_status" => $row["enrollment_status"],
        "grade_level" => $gradeLevel,
        "section_id" => $row["section_id"] === null ? null : (int)$row["section_id"],
        "section_name" => $row["section_name"],
        "rejection_reason" => $row["rejection_reason"],
        "submitted_at" => $row["submitted_at"]
    ];
}
$row = $history[0];
$stmt->close();
$conn->close();

echo json_encode([
    "success" => true,
    "has_enrollment" => true,
    "enrollment_status" => $row["enrollment_status"],
    "is_enrolled" => ($row["enrollment_status"] === "Approved"),
    "enrollment_id" => $row["enrollment_id"],
    "enrollment_period_id" => $row["enrollment_period_id"],
    "school_year" => $row["school_year"],
    "coverage" => $row["coverage"],
    "period_semester" => $row["period_semester"],
    "semester" => $row["semester"],
    "grade_level" => $row["grade_level"],
    "section_id" => $row["section_id"],
    "section_name" => $row["section_name"],
    "rejection_reason" => $row["rejection_reason"],
    "submitted_at" => $row["submitted_at"],
    "enrollment_history" => $history
]);
