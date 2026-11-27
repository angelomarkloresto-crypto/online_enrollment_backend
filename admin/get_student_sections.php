<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/enrollment_periods.php";

header("Content-Type: application/json");
require_admin_session($conn);
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$gradeLevel = filter_var($_GET["grade_level"] ?? null, FILTER_VALIDATE_INT);
$schoolYear = trim((string)($_GET["school_year"] ?? ""));
$periodIdInput = trim((string)($_GET["enrollment_period_id"] ?? ""));
$periodId = $periodIdInput === "" ? null : filter_var($periodIdInput, FILTER_VALIDATE_INT);
if (!$gradeLevel || $gradeLevel < 1
    || ($schoolYear !== "" && !preg_match('/^\d{4}-\d{4}$/', $schoolYear))
    || ($periodIdInput !== "" && (!$periodId || $periodId < 1))
    || ($periodId !== null && $schoolYear !== "")) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid grade_level and either enrollment_period_id or school_year are required."]);
    $conn->close();
    exit;
}

$periodFilter = $periodId === null ? "" : " AND e2.enrollment_period_id = ?";
$yearFilter = $periodId !== null || $schoolYear === "" ? "" : " AND e2.school_year = ?";
$sql = "
    SELECT sec.section_id, sec.section_name, sec.grade_level, sec.semester, sec.status,
           COUNT(e.enrollment_id) AS student_count
    FROM sections sec
    LEFT JOIN enrollments e
      ON e.section_id = sec.section_id
     AND e.enrollment_status = 'Approved'
     AND e.enrollment_id = (
         SELECT e2.enrollment_id
         FROM enrollments e2
         WHERE e2.student_id = e.student_id
           AND e2.enrollment_status = 'Approved'" . $periodFilter . $yearFilter . "
         ORDER BY e2.submitted_at DESC, e2.enrollment_id DESC
         LIMIT 1
     )
    WHERE sec.grade_level = ?
    GROUP BY sec.section_id, sec.section_name, sec.grade_level, sec.semester, sec.status
    ORDER BY sec.section_name, sec.section_id
";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    error_log("Admin section list prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Sections could not be loaded."]);
    $conn->close();
    exit;
}
if ($periodId !== null) {
    require_enrollment_period_schema($conn);
    $periodCheck = $conn->prepare(
        "SELECT enrollment_period_id FROM enrollment_periods WHERE enrollment_period_id = ? LIMIT 1"
    );
    if (!$periodCheck) {
        error_log("Admin section period lookup prepare failed: " . $conn->error);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment period could not be verified."]);
        $conn->close();
        exit;
    }
    $periodCheck->bind_param("i", $periodId);
    if (!$periodCheck->execute()) {
        error_log("Admin section period lookup failed: " . $periodCheck->error);
        $periodCheck->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment period could not be verified."]);
        $conn->close();
        exit;
    }
    $periodExists = $periodCheck->get_result()->num_rows === 1;
    $periodCheck->close();
    if (!$periodExists) {
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Enrollment period not found."]);
        $conn->close();
        exit;
    }
    $stmt->bind_param("ii", $periodId, $gradeLevel);
} elseif ($schoolYear !== "") {
    $stmt->bind_param("si", $schoolYear, $gradeLevel);
} else {
    $stmt->bind_param("i", $gradeLevel);
}
if (!$stmt->execute()) {
    error_log("Admin section list query failed: " . $stmt->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Sections could not be loaded."]);
    $stmt->close();
    $conn->close();
    exit;
}

$sections = [];
$result = $stmt->get_result();
while ($row = $result->fetch_assoc()) {
    $row["section_id"] = (int)$row["section_id"];
    $row["grade_level"] = (int)$row["grade_level"];
    $row["student_count"] = (int)$row["student_count"];
    $sections[] = $row;
}
$stmt->close();
$conn->close();
echo json_encode(["success" => true, "sections" => $sections]);
?>
