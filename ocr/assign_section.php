<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/section_assignment.php";
require_once "../config/enrollment_periods.php";

header("Content-Type: application/json");
require_enrollment_period_schema($conn);

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    $conn->close();
    exit;
}

$data = json_decode(file_get_contents("php://input"), true);
if (!is_array($data)) {
    echo json_encode(["success" => false, "message" => "Invalid request data."]);
    $conn->close();
    exit;
}

$gradeLevel = filter_var($data["grade_level"] ?? null, FILTER_VALIDATE_INT);
$periodId = filter_var($data["enrollment_period_id"] ?? null, FILTER_VALIDATE_INT);
$strandId = null;
if (isset($data["strand_id"]) && trim((string)$data["strand_id"]) !== "") {
    $strandId = filter_var($data["strand_id"], FILTER_VALIDATE_INT);
}
if (!$gradeLevel || $gradeLevel < 7 || $gradeLevel > 12
    || !$periodId || $periodId < 1
    || ($strandId !== null && (!$strandId || $strandId < 1))) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid grade_level, enrollment_period_id, and optional strand_id are required."]);
    $conn->close();
    exit;
}

try {
    $period = load_enrollment_period($conn, $periodId);
    if ($period === null || !enrollment_period_date_is_open($period)) {
        http_response_code(409);
        echo json_encode(["success" => false, "message" => "The selected enrollment period is not open."]);
        $conn->close();
        exit;
    }
    if ($gradeLevel <= 10 && ($period["coverage"] ?? null) === "shs_second_semester") {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Junior High School enrollment does not use a semester."]);
        $conn->close();
        exit;
    }
    $semester = enrollment_period_submission_semester($period, $gradeLevel);
    $section = find_heterogeneous_section($conn, $gradeLevel, $strandId, $semester);
} catch (RuntimeException $exception) {
    error_log("Section lookup failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not find an available section."]);
    $conn->close();
    exit;
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => $exception->getMessage()]);
    $conn->close();
    exit;
}

if ($section === null) {
    http_response_code(409);
    echo json_encode([
        "success" => false,
        "message" => "No available section found for the selected grade level, strand, and semester."
    ]);
    $conn->close();
    exit;
}

echo json_encode([
    "success" => true,
    "section_id" => (int)$section["section_id"],
    "section_name" => $section["section_name"],
    "semester" => $section["semester"]
]);
$conn->close();
?>
