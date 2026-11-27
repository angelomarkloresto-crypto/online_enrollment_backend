<?php
error_reporting(0);
ini_set("display_errors", 0);

include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/enrollment_periods.php";
require_once "../config/enrollment_learner_information.php";
require_once "../config/staff_auth.php";

header("Content-Type: application/json");
header("Cache-Control: private, no-store");

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

staff_start_session();
require_active_staff($conn);
session_write_close();

ensure_student_data_protection_ready();
require_enrollment_period_schema($conn);
require_enrollment_learner_information_schema($conn);

$periodResult = $conn->query(
    "SELECT enrollment_period_id, school_year, coverage, semester, status, opens_at, closes_at
     FROM enrollment_periods
     ORDER BY school_year DESC, semester ASC, enrollment_period_id ASC"
);
if (!$periodResult) {
    error_log("Staff student management period query failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load school-year groups."]);
    $conn->close();
    exit;
}

$periods = [];
while ($period = $periodResult->fetch_assoc()) {
    $period["enrollment_period_id"] = (int)$period["enrollment_period_id"];
    $periods[] = $period;
}
$periodResult->free();

$sql = "
    SELECT
        e.enrollment_id,
        e.enrollment_period_id,
        ep.school_year,
        ep.coverage,
        CASE
            WHEN e.grade_level BETWEEN 11 AND 12
            THEN COALESCE(e.semester, ep.semester)
            ELSE NULL
        END AS semester,
        s.student_id,
        s.lrn_ciphertext,
        s.lrn_nonce,
        s.lrn_tag,
        s.first_name,
        s.middle_name,
        s.last_name,
        CONCAT(TRIM(s.first_name), ' ', TRIM(s.last_name)) AS full_name,
        e.grade_level,
        e.section_id,
        e.is_pwd,
        e.is_4ps_beneficiary,
        sec.section_name,
        e.strand_id,
        st.strand_name,
        e.level_type,
        e.enrollment_status,
        e.submitted_at
    FROM enrollment_period_applications a
    INNER JOIN enrollments e
        ON e.enrollment_id = a.current_enrollment_id
        AND e.student_id = a.student_id
        AND e.enrollment_period_id = a.enrollment_period_id
    INNER JOIN enrollment_periods ep
        ON ep.enrollment_period_id = e.enrollment_period_id
    INNER JOIN students s ON s.student_id = e.student_id
    LEFT JOIN sections sec ON sec.section_id = e.section_id
    LEFT JOIN strands st ON st.strand_id = e.strand_id
    WHERE e.enrollment_status IN ('Approved', 'Pending')
    ORDER BY ep.school_year DESC, ep.semester ASC, e.grade_level ASC,
             sec.section_name ASC, s.last_name ASC, s.first_name ASC
";

$result = $conn->query($sql);
if (!$result) {
    error_log("Staff student management enrollment query failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load enrolled students."]);
    $conn->close();
    exit;
}

$students = [];
while ($row = $result->fetch_assoc()) {
    try {
        $lrn = decrypt_student_value(
            "lrn",
            (string)$row["lrn_ciphertext"],
            (string)$row["lrn_nonce"],
            (string)$row["lrn_tag"]
        );
        $isPwd = $row["is_pwd"] === null
            ? null
            : enrollment_learner_answer((string)$row["is_pwd"]);
        $isFourPs = $row["is_4ps_beneficiary"] === null
            ? null
            : enrollment_learner_answer((string)$row["is_4ps_beneficiary"]);
    } catch (Throwable $exception) {
        error_log("Enrolled student information could not be decoded: " . $exception->getMessage());
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not load enrolled students."]);
        $result->free();
        $conn->close();
        exit;
    }

    $students[] = [
        "enrollment_id" => (int)$row["enrollment_id"],
        "enrollment_period_id" => (int)$row["enrollment_period_id"],
        "school_year" => $row["school_year"],
        "coverage" => $row["coverage"],
        "semester" => $row["semester"],
        "student_id" => (int)$row["student_id"],
        "lrn" => $lrn,
        "name" => trim((string)$row["full_name"]) ?: "Student",
        "first_name" => trim((string)$row["first_name"]),
        "middle_name" => trim((string)($row["middle_name"] ?? "")),
        "last_name" => trim((string)$row["last_name"]),
        "grade_level" => (int)$row["grade_level"],
        "section_id" => $row["section_id"] === null ? null : (int)$row["section_id"],
        "section_name" => $row["section_name"],
        "is_pwd" => $isPwd,
        "is_4ps_beneficiary" => $isFourPs,
        "strand_id" => $row["strand_id"] === null ? null : (int)$row["strand_id"],
        "strand_name" => $row["strand_name"],
        "level_type" => $row["level_type"] ?? "JHS",
        "enrollment_status" => $row["enrollment_status"],
        "submitted_at" => $row["submitted_at"]
    ];
}
$result->free();

$legacyResult = $conn->query(
    "SELECT COUNT(*) AS record_count
     FROM enrollments
     WHERE enrollment_period_id IS NULL"
);
if (!$legacyResult) {
    error_log("Staff student management legacy count query failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not verify ungrouped enrollment records."]);
    $conn->close();
    exit;
}
$legacyPeriodRecords = (int)$legacyResult->fetch_assoc()["record_count"];
$legacyResult->free();
$conn->close();

echo json_encode([
    "success" => true,
    "periods" => $periods,
    "students" => $students,
    "count" => count($students),
    "records_without_enrollment_period" => $legacyPeriodRecords
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
?>
