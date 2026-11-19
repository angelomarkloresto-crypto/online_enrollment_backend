<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/enrollment_periods.php";

header("Content-Type: application/json");
require_admin_session($conn);
require_enrollment_period_schema($conn);
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    $conn->close();
    exit;
}

$data = enrollment_period_request_data();
$periodId = filter_var($data["enrollment_period_id"] ?? null, FILTER_VALIDATE_INT);
$nextStatus = trim((string)($data["status"] ?? ""));
if (!$periodId || $periodId < 1
    || !in_array($nextStatus, ["Open", "Closed", "Archived"], true)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid enrollment_period_id and status are required."]);
    $conn->close();
    exit;
}

if (!$conn->begin_transaction()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment period could not be updated."]);
    $conn->close();
    exit;
}
$period = load_enrollment_period($conn, $periodId, true);
if ($period === null) {
    $conn->rollback();
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Enrollment period not found."]);
    $conn->close();
    exit;
}

$allowedTransitions = [
    "Draft" => ["Open", "Archived"],
    "Open" => ["Closed"],
    "Closed" => ["Open", "Archived"],
    "Archived" => []
];
if (!in_array($nextStatus, $allowedTransitions[$period["status"]] ?? [], true)) {
    $conn->rollback();
    http_response_code(409);
    echo json_encode(["success" => false, "message" => "This enrollment period status transition is not allowed."]);
    $conn->close();
    exit;
}

$update = $conn->prepare(
    "UPDATE enrollment_periods SET status = ? WHERE enrollment_period_id = ?"
);
if (!$update) {
    $conn->rollback();
    error_log("Enrollment period status prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment period could not be updated."]);
    $conn->close();
    exit;
}
$update->bind_param("si", $nextStatus, $periodId);
if (!$update->execute() || !$conn->commit()) {
    $update->close();
    $conn->rollback();
    error_log("Enrollment period status update failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment period could not be updated."]);
    $conn->close();
    exit;
}
$update->close();
$conn->close();
echo json_encode([
    "success" => true,
    "enrollment_period_id" => $periodId,
    "status" => $nextStatus
]);
?>
