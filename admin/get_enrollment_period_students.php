<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/student_data_protection.php";
require_once "../config/enrollment_periods.php";
require_once "../config/section_semester.php";

header("Content-Type: application/json");
header("Cache-Control: private, no-store");
ensure_student_data_protection_ready();
require_admin_session($conn);
require_enrollment_period_schema($conn);
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$periodId = filter_var($_GET["enrollment_period_id"] ?? null, FILTER_VALIDATE_INT);
$legacy = ($_GET["legacy"] ?? "") === "1";
$legacyPeriodNotRecorded = ($_GET["period_not_recorded"] ?? "") === "1";
$legacySchoolYear = trim((string)($_GET["school_year"] ?? ""));
$legacySemester = trim((string)($_GET["semester"] ?? ""));
$sectionId = filter_var($_GET["section_id"] ?? null, FILTER_VALIDATE_INT);
if (($legacy && $periodId !== false && $periodId !== null)
    || (!$legacy && (!$periodId || $periodId < 1))
    || ($legacy && !$legacyPeriodNotRecorded && ($legacySchoolYear === "" || $legacySemester === ""))
    || ($legacy && $legacyPeriodNotRecorded && ($legacySchoolYear !== "" || $legacySemester !== ""))
    || $sectionId === false || $sectionId === null || $sectionId < 0) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid period or exact legacy group and section_id are required."]);
    $conn->close();
    exit;
}

$periodFilter = $legacy ? "e.enrollment_period_id IS NULL" : "e.enrollment_period_id = ?";
$legacyFilter = $legacy
    ? ($legacyPeriodNotRecorded
        ? " AND (e.school_year IS NULL OR e.school_year = '' OR e.semester IS NULL OR e.semester = '')"
        : " AND e.school_year = ? AND e.semester = ?")
    : "";
$sectionFilter = $sectionId === 0 ? "e.section_id IS NULL" : "e.section_id = ?";
$attemptNumber = $legacy
    ? "(SELECT COUNT(*) FROM enrollments prior
        WHERE prior.student_id = e.student_id
          AND prior.enrollment_period_id IS NULL
          AND prior.school_year IS NOT DISTINCT FROM e.school_year
          AND prior.semester IS NOT DISTINCT FROM e.semester
          AND prior.enrollment_id <= e.enrollment_id)"
    : "(SELECT COUNT(*) FROM enrollments prior
        WHERE prior.student_id = e.student_id
          AND prior.enrollment_period_id = e.enrollment_period_id
          AND prior.enrollment_id <= e.enrollment_id)";
$sql = "
    SELECT s.student_id, s.lrn_ciphertext, s.lrn_nonce, s.lrn_tag,
           s.first_name, s.middle_name, s.last_name, s.extension_name,
           e.enrollment_id, e.enrollment_period_id, e.school_year,
           CASE
               WHEN e.grade_level BETWEEN 11 AND 12
               THEN COALESCE(e.semester, ep.semester)
               ELSE NULL
           END AS semester,
           e.grade_level, e.enrollment_status, e.enrollment_mode, e.submitted_at,
           e.rejection_reason, e.section_id, sec.section_name, e.strand_id, st.strand_name,
           " . $attemptNumber . " AS attempt_number
    FROM enrollments e
    INNER JOIN students s ON s.student_id = e.student_id
    LEFT JOIN enrollment_periods ep ON ep.enrollment_period_id = e.enrollment_period_id
    LEFT JOIN sections sec ON sec.section_id = e.section_id
    LEFT JOIN strands st ON st.strand_id = e.strand_id
    WHERE " . $periodFilter . $legacyFilter . " AND " . $sectionFilter . "
    ORDER BY s.last_name, s.first_name, s.student_id, e.submitted_at, e.enrollment_id
";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    error_log("Period student list prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student enrollment records could not be loaded."]);
    $conn->close();
    exit;
}
if ($legacy && $legacyPeriodNotRecorded) {
    if ($sectionId !== 0) {
        $stmt->bind_param("i", $sectionId);
    }
} elseif ($legacy) {
    if ($sectionId === 0) {
        $stmt->bind_param("ss", $legacySchoolYear, $legacySemester);
    } else {
        $stmt->bind_param("ssi", $legacySchoolYear, $legacySemester, $sectionId);
    }
} else {
    if ($sectionId === 0) {
        $stmt->bind_param("i", $periodId);
    } else {
        $stmt->bind_param("ii", $periodId, $sectionId);
    }
}
if (!$stmt->execute()) {
    error_log("Period student list query failed: " . $stmt->error);
    $stmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student enrollment records could not be loaded."]);
    $conn->close();
    exit;
}

$students = [];
$result = $stmt->get_result();
try {
    while ($row = $result->fetch_assoc()) {
        $row["lrn"] = decrypt_student_value(
            "lrn",
            (string)$row["lrn_ciphertext"],
            (string)$row["lrn_nonce"],
            (string)$row["lrn_tag"]
        );
        unset($row["student_id"], $row["lrn_ciphertext"], $row["lrn_nonce"], $row["lrn_tag"]);
        $row["enrollment_id"] = (int)$row["enrollment_id"];
        $row["enrollment_period_id"] = $row["enrollment_period_id"] === null
            ? null
            : (int)$row["enrollment_period_id"];
        $row["grade_level"] = (int)$row["grade_level"];
        $row["semester"] = enrollment_semester_for_display(
            $row["grade_level"],
            $row["semester"]
        );
        $row["section_id"] = $row["section_id"] === null ? null : (int)$row["section_id"];
        $row["strand_id"] = $row["strand_id"] === null ? null : (int)$row["strand_id"];
        $row["section_name"] = $row["section_name"] ?? "Unassigned";
        $row["attempt_number"] = (int)$row["attempt_number"];
        if ($legacy && (empty($row["school_year"]) || empty($row["semester"]))) {
            $row["period_label"] = "Legacy Enrollment – Period Not Recorded";
        }
        $students[] = $row;
    }
} catch (Throwable $exception) {
    error_log("Period student list LRN decryption failed: " . $exception->getMessage());
    $stmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student enrollment records could not be loaded."]);
    $conn->close();
    exit;
}
$stmt->close();
$conn->close();

echo json_encode([
    "success" => true,
    "students" => $students,
    "count" => count($students),
    "read_only" => $legacy
], JSON_INVALID_UTF8_SUBSTITUTE);
?>
