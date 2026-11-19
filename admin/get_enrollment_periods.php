<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/enrollment_periods.php";

header("Content-Type: application/json");
require_admin_session($conn);
require_enrollment_period_schema($conn);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$result = $conn->query(
    "SELECT p.enrollment_period_id, p.school_year, p.coverage, p.semester, p.status,
            p.opens_at, p.closes_at, p.created_at, p.updated_at,
            a.email AS created_by,
            COUNT(e.enrollment_id) AS application_attempts,
            COUNT(DISTINCT CASE WHEN e.enrollment_status = 'Approved' THEN e.student_id END) AS enrolled_students
     FROM enrollment_periods p
     INNER JOIN admins a ON a.admin_id = p.created_by_admin_id
     LEFT JOIN enrollments e ON e.enrollment_period_id = p.enrollment_period_id
     GROUP BY p.enrollment_period_id, p.school_year, p.coverage, p.semester, p.status,
              p.opens_at, p.closes_at, p.created_at, p.updated_at, a.email
     ORDER BY p.school_year DESC, p.created_at DESC, p.enrollment_period_id DESC"
);
if (!$result) {
    error_log("Admin enrollment period list failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment periods could not be loaded."]);
    $conn->close();
    exit;
}

$periods = [];
while ($row = $result->fetch_assoc()) {
    $row["enrollment_period_id"] = (int)$row["enrollment_period_id"];
    $row["application_attempts"] = (int)$row["application_attempts"];
    $row["enrolled_students"] = (int)$row["enrolled_students"];
    $periods[] = $row;
}
$result->free();

$legacyResult = $conn->query(
    "SELECT school_year, semester, COUNT(*) AS application_attempts,
            COUNT(DISTINCT CASE WHEN enrollment_status = 'Approved' THEN student_id END) AS enrolled_students
     FROM enrollments
     WHERE enrollment_period_id IS NULL
     GROUP BY school_year, semester
     ORDER BY school_year DESC, semester"
);
if (!$legacyResult) {
    error_log("Admin legacy enrollment group query failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Legacy enrollment records could not be loaded."]);
    $conn->close();
    exit;
}

$legacyGroups = [];
$legacyGroupNumber = 0;
while ($row = $legacyResult->fetch_assoc()) {
    $hasPeriodData = $row["school_year"] !== null && $row["school_year"] !== ""
        && $row["semester"] !== null && $row["semester"] !== "";
    $row["display_label"] = $hasPeriodData
        ? "Legacy Enrollment – " . $row["school_year"] . " – " . $row["semester"]
        : "Legacy Enrollment – Period Not Recorded";
    $row["application_attempts"] = (int)$row["application_attempts"];
    $row["enrolled_students"] = (int)$row["enrolled_students"];
    $row["legacy_group_key"] = "legacy-" . $legacyGroupNumber++;
    $legacyGroups[] = $row;
}
$legacyResult->free();
$conn->close();

echo json_encode([
    "success" => true,
    "periods" => $periods,
    "legacy_enrollment_records" => [
        "read_only" => true,
        "groups" => $legacyGroups
    ]
], JSON_INVALID_UTF8_SUBSTITUTE);
?>
