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

$gradeLevel = filter_var($_GET["grade_level"] ?? null, FILTER_VALIDATE_INT);
if (!$gradeLevel || $gradeLevel < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid grade_level is required."]);
    $conn->close();
    exit;
}

$stmt = $conn->prepare(
    "SELECT section_id, section_name, grade_level, strand_id, semester,
            current_capacity, max_capacity
     FROM sections
     WHERE grade_level = ? AND status = 'active'
     ORDER BY section_name"
);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load sections."]);
    $conn->close();
    exit;
}
$stmt->bind_param("i", $gradeLevel);
if (!$stmt->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load sections."]);
    $stmt->close();
    $conn->close();
    exit;
}

$result = $stmt->get_result();
$sections = [];
while ($row = $result->fetch_assoc()) {
    $row["section_id"] = (int)$row["section_id"];
    $row["grade_level"] = (int)$row["grade_level"];
    $row["strand_id"] = $row["strand_id"] === null ? null : (int)$row["strand_id"];
    $row["current_capacity"] = (int)$row["current_capacity"];
    $row["max_capacity"] = (int)$row["max_capacity"];
    $sections[] = $row;
}
$stmt->close();
$conn->close();

echo json_encode(["success" => true, "sections" => $sections, "count" => count($sections)]);
?>
