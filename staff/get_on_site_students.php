<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/on_site_helpers.php";

header("Content-Type: application/json");
ensure_student_data_protection_ready();
on_site_require_staff($conn);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$gradeLevel = filter_var($_GET["grade_level"] ?? null, FILTER_VALIDATE_INT);
$sectionId = filter_var($_GET["section_id"] ?? null, FILTER_VALIDATE_INT);
if (!$gradeLevel || $gradeLevel < 1 || !$sectionId || $sectionId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Valid grade_level and section_id are required."]);
    $conn->close();
    exit;
}

$stmt = $conn->prepare(
    "SELECT
        e.enrollment_id,
        e.student_id,
        e.grade_level,
        e.enrollment_status,
        s.lrn_ciphertext,
        s.lrn_nonce,
        s.lrn_tag,
        CONCAT_WS(' ', s.first_name, NULLIF(s.middle_name, ''), s.last_name, NULLIF(s.extension_name, '')) AS student_name
     FROM enrollments e
     INNER JOIN students s ON s.student_id = e.student_id
     INNER JOIN sections sec ON sec.section_id = e.section_id
     WHERE e.grade_level = ?
       AND e.section_id = ?
       AND e.enrollment_mode IN ('online', 'on_site')
       AND e.enrollment_status IN ('Pending', 'Approved')
     ORDER BY s.last_name, s.first_name, e.submitted_at DESC"
);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load on-site students."]);
    $conn->close();
    exit;
}
$stmt->bind_param("ii", $gradeLevel, $sectionId);
if (!$stmt->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load on-site students."]);
    $stmt->close();
    $conn->close();
    exit;
}

$result = $stmt->get_result();
$students = [];
while ($row = $result->fetch_assoc()) {
    try {
        $row["lrn"] = decrypt_student_value(
            "lrn",
            (string)$row["lrn_ciphertext"],
            (string)$row["lrn_nonce"],
            (string)$row["lrn_tag"]
        );
    } catch (Throwable $exception) {
        error_log("On-site student LRN decryption failed: " . $exception->getMessage());
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not load on-site students."]);
        $stmt->close();
        $conn->close();
        exit;
    }
    unset($row["lrn_ciphertext"], $row["lrn_nonce"], $row["lrn_tag"]);
    $row["student_id"] = (int)$row["student_id"];
    $row["enrollment_id"] = (int)$row["enrollment_id"];
    $row["grade_level"] = (int)$row["grade_level"];
    $students[] = $row;
}
$stmt->close();
$conn->close();

echo json_encode(["success" => true, "students" => $students, "count" => count($students)]);
?>
