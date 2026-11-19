<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";

header("Content-Type: application/json");
require_admin_session($conn);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$result = $conn->query("SELECT DISTINCT grade_level FROM sections ORDER BY grade_level");
if (!$result) {
    error_log("Admin grade levels query failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Grade levels could not be loaded."]);
    $conn->close();
    exit;
}

$gradeLevels = [];
while ($row = $result->fetch_assoc()) {
    $gradeLevels[] = (int)$row["grade_level"];
}
$result->free();
$conn->close();
echo json_encode(["success" => true, "grade_levels" => $gradeLevels]);
?>
