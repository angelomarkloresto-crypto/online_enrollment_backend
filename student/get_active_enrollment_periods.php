<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/enrollment_periods.php";

header("Cache-Control: no-store");
require_enrollment_period_schema($conn);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$result = $conn->query(
    "SELECT enrollment_period_id, school_year, coverage, semester
     FROM enrollment_periods
     WHERE status = 'Open'
       AND (opens_at IS NULL OR opens_at <= CURRENT_TIMESTAMP)
       AND (closes_at IS NULL OR closes_at >= CURRENT_TIMESTAMP)
     ORDER BY school_year DESC, created_at DESC, enrollment_period_id DESC"
);
if (!$result) {
    error_log("Public active enrollment period lookup failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Active enrollment periods could not be loaded."]);
    $conn->close();
    exit;
}

$periods = [];
while ($row = $result->fetch_assoc()) {
    $row["enrollment_period_id"] = (int)$row["enrollment_period_id"];
    $periods[] = $row;
}
$result->free();
$conn->close();

echo json_encode(["success" => true, "periods" => $periods], JSON_INVALID_UTF8_SUBSTITUTE);
?>
