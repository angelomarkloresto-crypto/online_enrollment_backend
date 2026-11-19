<?php

error_reporting(0);
ini_set("display_errors", 0);
include "../config/cors.php";
include "../config/db.php";
require_once "../config/staff_auth.php";
require_once "../config/student_data_protection.php";

header("Content-Type: application/json");
require_active_staff($conn);
ensure_student_data_protection_ready();

$sql = "
SELECT
    e.enrollment_id,
    s.student_id,
    s.lrn_ciphertext,
    s.lrn_nonce,
    s.lrn_tag,
    CONCAT(TRIM(s.first_name), ' ', TRIM(s.last_name)) AS student_name,
    st.strand_name,
    e.student_type,
    e.grade_level,
    e.average_grade,
    e.ocr_average,
    e.ocr_status,
    e.enrollment_status,
    e.submitted_at,
    e.level_type
FROM enrollments e
LEFT JOIN students s ON s.student_id = e.student_id
LEFT JOIN strands st ON st.strand_id = e.strand_id
WHERE e.enrollment_status = 'Pending'
ORDER BY e.submitted_at DESC
";

$result = $conn->query($sql);

$enrollments = [];

if ($result) {
    while ($row = $result->fetch_assoc()) {
        if ($row["student_id"] !== null) {
            try {
                $row["lrn"] = decrypt_student_value(
                    "lrn",
                    (string)$row["lrn_ciphertext"],
                    (string)$row["lrn_nonce"],
                    (string)$row["lrn_tag"]
                );
                $row["student_id"] = (int)$row["student_id"];
            } catch (Throwable $exception) {
                error_log("Pending enrollment LRN decryption failed: " . $exception->getMessage());
                http_response_code(500);
                echo json_encode(["success" => false, "message" => "Could not load pending enrollments."]);
                $conn->close();
                exit;
            }
        } else {
            $row["lrn"] = null;
        }
        unset($row["lrn_ciphertext"], $row["lrn_nonce"], $row["lrn_tag"]);
        $enrollments[] = $row;
    }
} else {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Could not load pending enrollments."
    ]);
    $conn->close();
    exit;
}

echo json_encode([
    "success" => true,
    "enrollments" => $enrollments,
    "count" => count($enrollments)
]);

$conn->close();

?>