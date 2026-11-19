<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/enrollment_periods.php";

header("Content-Type: application/json");
$adminId = require_admin_session($conn);
require_enrollment_period_schema($conn);
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    $conn->close();
    exit;
}

$data = enrollment_period_request_data();
$schoolYear = trim((string)($data["school_year"] ?? ""));
$coverage = trim((string)($data["coverage"] ?? ""));
$opensAtInput = trim((string)($data["opens_at"] ?? ""));
$closesAtInput = trim((string)($data["closes_at"] ?? ""));
$startYear = enrollment_period_school_year_start($schoolYear);
if ($startYear === null
    || !in_array($coverage, ["all_grade_levels", "shs_second_semester"], true)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid consecutive school_year and coverage are required."]);
    $conn->close();
    exit;
}

$opensAt = enrollment_period_parse_datetime($opensAtInput);
$closesAt = enrollment_period_parse_datetime($closesAtInput);
if (($opensAtInput !== "" && $opensAt === null)
    || ($closesAtInput !== "" && $closesAt === null)
    || ($opensAt !== null && $closesAt !== null && $closesAt <= $opensAt)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Opening and closing dates are invalid."]);
    $conn->close();
    exit;
}

$semester = $coverage === "shs_second_semester" ? "2nd sem" : "1st sem";
$stmt = $conn->prepare(
    "INSERT INTO enrollment_periods
        (school_year, coverage, semester, status, opens_at, closes_at, created_by_admin_id)
     VALUES (?, ?, ?, 'Draft', ?, ?, ?)"
);
if (!$stmt) {
    error_log("Enrollment period create prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment period could not be created."]);
    $conn->close();
    exit;
}
$stmt->bind_param("sssssi", $schoolYear, $coverage, $semester, $opensAt, $closesAt, $adminId);
try {
    $created = $stmt->execute();
} catch (PDOException $exception) {
    $created = false;
    if ($exception->getCode() !== "23505") {
        error_log("Enrollment period create failed: " . $exception->getMessage());
    }
}
if (!$created) {
    $duplicate = $stmt->errno === 1062;
    $stmt->close();
    http_response_code($duplicate ? 409 : 500);
    echo json_encode([
        "success" => false,
        "message" => $duplicate
            ? "A period for this school year and coverage already exists."
            : "Enrollment period could not be created."
    ]);
    $conn->close();
    exit;
}

$periodId = (int)$conn->insert_id;
$stmt->close();
$conn->close();
http_response_code(201);
echo json_encode([
    "success" => true,
    "message" => "Enrollment period created as Draft.",
    "enrollment_period_id" => $periodId,
    "school_year" => $schoolYear,
    "coverage" => $coverage,
    "semester" => $semester,
    "status" => "Draft"
]);
?>
