<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/enrollment_periods.php";
require_once "../config/on_site_helpers.php";

header("Content-Type: application/json");
on_site_require_staff($conn);
require_enrollment_period_schema($conn);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$result = $conn->query(
    "SELECT enrollment_period_id, school_year, coverage, semester, status, opens_at, closes_at
     FROM enrollment_periods
     WHERE status = 'Open'
     ORDER BY school_year DESC, created_at DESC, enrollment_period_id DESC"
);
if (!$result) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment periods could not be loaded."]);
    $conn->close();
    exit;
}

$periods = [];
while ($period = $result->fetch_assoc()) {
    if (!enrollment_period_date_is_open($period)) {
        continue;
    }
    $period["enrollment_period_id"] = (int)$period["enrollment_period_id"];
    $periods[] = $period;
}
$result->free();
$conn->close();

echo json_encode([
    "success" => true,
    "periods" => $periods,
    "active_period" => $periods[0] ?? null
], JSON_INVALID_UTF8_SUBSTITUTE);
?>
