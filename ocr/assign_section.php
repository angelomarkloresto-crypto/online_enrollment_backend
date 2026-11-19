<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/section_assignment.php";

header("Content-Type: application/json");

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
$strandId = null;
if (isset($data["strand_id"]) && trim((string)$data["strand_id"]) !== "") {
    $strandId = filter_var($data["strand_id"], FILTER_VALIDATE_INT);
}
if (!$gradeLevel || $gradeLevel < 1 || ($strandId !== null && (!$strandId || $strandId < 1))) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid grade_level and optional strand_id are required."]);
    $conn->close();
    exit;
}

try {
    $section = find_heterogeneous_section($conn, $gradeLevel, $strandId);
} catch (RuntimeException $exception) {
    error_log("Section lookup failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not find an available section."]);
    $conn->close();
    exit;
}

if ($section === null) {
    http_response_code(409);
    echo json_encode([
        "success" => false,
        "message" => "No available section found for the selected grade level and strand."
    ]);
    $conn->close();
    exit;
}

echo json_encode([
    "success" => true,
    "section_id" => (int)$section["section_id"],
    "section_name" => $section["section_name"]
]);
$conn->close();
?>
