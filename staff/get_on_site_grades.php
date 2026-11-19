<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/on_site_helpers.php";

header("Content-Type: application/json");
on_site_require_staff($conn);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$result = $conn->query(
    "SELECT grade_level FROM sections WHERE status = 'active'
     UNION
     SELECT grade_level FROM enrollments
     ORDER BY grade_level"
);
if (!$result) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load grade levels."]);
    $conn->close();
    exit;
}

$grades = [];
while ($row = $result->fetch_assoc()) {
    $grades[] = (int)$row["grade_level"];
}
$conn->close();

echo json_encode([
    "success" => true,
    "grades" => $grades,
    "grade_levels" => $grades
]);
?>
