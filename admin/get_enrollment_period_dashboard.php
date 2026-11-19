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

$periodId = filter_var($_GET["enrollment_period_id"] ?? null, FILTER_VALIDATE_INT);
$legacy = ($_GET["legacy"] ?? "") === "1";
$legacyPeriodNotRecorded = ($_GET["period_not_recorded"] ?? "") === "1";
$legacySchoolYear = trim((string)($_GET["school_year"] ?? ""));
$legacySemester = trim((string)($_GET["semester"] ?? ""));
if (($legacy && $periodId !== false && $periodId !== null)
    || (!$legacy && (!$periodId || $periodId < 1))
    || ($legacy && !$legacyPeriodNotRecorded && ($legacySchoolYear === "" || $legacySemester === ""))
    || ($legacy && $legacyPeriodNotRecorded && ($legacySchoolYear !== "" || $legacySemester !== ""))) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Provide a valid period or an exact legacy group filter."]);
    $conn->close();
    exit;
}

if ($legacy) {
    $period = [
        "legacy" => true,
        "display_label" => $legacyPeriodNotRecorded
            ? "Legacy Enrollment – Period Not Recorded"
            : "Legacy Enrollment – " . $legacySchoolYear . " – " . $legacySemester,
        "read_only" => true
    ];
    $legacyFilter = $legacyPeriodNotRecorded
        ? "(e.school_year IS NULL OR e.school_year = '' OR e.semester IS NULL OR e.semester = '')"
        : "e.school_year = ? AND e.semester = ?";
    $sql = "
        SELECT e.grade_level, e.section_id, sec.section_name, e.strand_id, st.strand_name,
               COUNT(*) AS application_attempts,
               COUNT(DISTINCT CASE WHEN e.enrollment_status = 'Approved' THEN e.student_id END) AS enrolled_students
        FROM enrollments e
        LEFT JOIN sections sec ON sec.section_id = e.section_id
        LEFT JOIN strands st ON st.strand_id = e.strand_id
        WHERE e.enrollment_period_id IS NULL AND " . $legacyFilter . "
        GROUP BY e.grade_level, e.section_id, sec.section_name, e.strand_id, st.strand_name
        ORDER BY e.grade_level, sec.section_name, e.section_id
    ";
    if ($legacyPeriodNotRecorded) {
        $result = $conn->query($sql);
    } else {
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            error_log("Legacy enrollment dashboard prepare failed: " . $conn->error);
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Legacy enrollment records could not be loaded."]);
            $conn->close();
            exit;
        }
        $stmt->bind_param("ss", $legacySchoolYear, $legacySemester);
        if (!$stmt->execute()) {
            $stmt->close();
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Legacy enrollment records could not be loaded."]);
            $conn->close();
            exit;
        }
        $result = $stmt->get_result();
    }
} else {
    $periodStmt = $conn->prepare(
        "SELECT enrollment_period_id, school_year, coverage, semester, status, opens_at, closes_at
         FROM enrollment_periods WHERE enrollment_period_id = ? LIMIT 1"
    );
    if (!$periodStmt) {
        error_log("Enrollment period dashboard lookup prepare failed: " . $conn->error);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment period could not be loaded."]);
        $conn->close();
        exit;
    }
    $periodStmt->bind_param("i", $periodId);
    if (!$periodStmt->execute()) {
        $periodStmt->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment period could not be loaded."]);
        $conn->close();
        exit;
    }
    $period = $periodStmt->get_result()->fetch_assoc();
    $periodStmt->close();
    if (!$period) {
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Enrollment period not found."]);
        $conn->close();
        exit;
    }

    $sql = "
        SELECT e.grade_level, e.section_id, sec.section_name, e.strand_id, st.strand_name,
               COUNT(*) AS application_attempts,
               COUNT(DISTINCT CASE WHEN e.enrollment_status = 'Approved' THEN e.student_id END) AS enrolled_students
        FROM enrollments e
        LEFT JOIN sections sec ON sec.section_id = e.section_id
        LEFT JOIN strands st ON st.strand_id = e.strand_id
        WHERE e.enrollment_period_id = ?
        GROUP BY e.grade_level, e.section_id, sec.section_name, e.strand_id, st.strand_name
        ORDER BY e.grade_level, sec.section_name, e.section_id
    ";
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        error_log("Enrollment period dashboard prepare failed: " . $conn->error);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment period records could not be loaded."]);
        $conn->close();
        exit;
    }
    $stmt->bind_param("i", $periodId);
    if (!$stmt->execute()) {
        error_log("Enrollment period dashboard query failed: " . $stmt->error);
        $stmt->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment period records could not be loaded."]);
        $conn->close();
        exit;
    }
    $result = $stmt->get_result();
}

if (!$result) {
    error_log("Enrollment period dashboard query failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment period records could not be loaded."]);
    $conn->close();
    exit;
}
$sections = [];
$gradeLevels = [];
while ($row = $result->fetch_assoc()) {
    $row["grade_level"] = (int)$row["grade_level"];
    $row["section_id"] = $row["section_id"] === null ? null : (int)$row["section_id"];
    $row["strand_id"] = $row["strand_id"] === null ? null : (int)$row["strand_id"];
    $row["application_attempts"] = (int)$row["application_attempts"];
    $row["enrolled_students"] = (int)$row["enrolled_students"];
    $row["section_name"] = $row["section_name"] ?? ($row["section_id"] === null
        ? "Unassigned"
        : "Section no longer available");
    $row["capacity"] = null;
    $row["total_subjects"] = null;
    $gradeLevels[$row["grade_level"]] = true;
    $sections[] = $row;
}
if (isset($stmt)) {
    $stmt->close();
}
$conn->close();

echo json_encode([
    "success" => true,
    "period" => $period,
    "grade_levels" => array_map("intval", array_keys($gradeLevels)),
    "sections" => $sections,
    "history_note" => "Capacity and subject totals are not stored as enrollment-period snapshots and are omitted."
], JSON_INVALID_UTF8_SUBSTITUTE);
?>
