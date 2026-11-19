<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/student_data_protection.php";
require_once "../config/enrollment_periods.php";

ensure_student_data_protection_ready();
require_admin_session($conn);
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$sectionId = filter_var($_GET["section_id"] ?? null, FILTER_VALIDATE_INT);
$schoolYear = trim((string)($_GET["school_year"] ?? ""));
$periodIdInput = trim((string)($_GET["enrollment_period_id"] ?? ""));
$periodId = $periodIdInput === "" ? null : filter_var($periodIdInput, FILTER_VALIDATE_INT);
if (!$sectionId || $sectionId < 1
    || ($schoolYear !== "" && !preg_match('/^\d{4}-\d{4}$/', $schoolYear))
    || ($periodIdInput !== "" && (!$periodId || $periodId < 1))
    || ($periodId !== null && $schoolYear !== "")) {
    http_response_code(400);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "A valid section_id and either enrollment_period_id or school_year are required."]);
    $conn->close();
    exit;
}

$periodFilter = $periodId === null ? "" : " AND e2.enrollment_period_id = ?";
$yearFilter = $periodId !== null || $schoolYear === "" ? "" : " AND e2.school_year = ?";
$sql = "
    SELECT
        s.student_id, s.lrn_ciphertext, s.lrn_nonce, s.lrn_tag,
        s.first_name, s.middle_name, s.last_name, s.extension_name,
        e.school_year, e.grade_level, sec.section_name
    FROM enrollments e
    INNER JOIN students s ON s.student_id = e.student_id
    INNER JOIN sections sec ON sec.section_id = e.section_id
    WHERE e.section_id = ?
      AND e.enrollment_status = 'Approved'
      AND e.enrollment_id = (
          SELECT e2.enrollment_id
          FROM enrollments e2
          WHERE e2.student_id = e.student_id
            AND e2.enrollment_status = 'Approved'" . $periodFilter . $yearFilter . "
          ORDER BY e2.submitted_at DESC, e2.enrollment_id DESC
          LIMIT 1
      )
    ORDER BY s.last_name, s.first_name, s.student_id
";
$stmt = $conn->prepare($sql);
if (!$stmt) {
    error_log("Admin CSV roster prepare failed: " . $conn->error);
    http_response_code(500);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "Student export could not be prepared."]);
    $conn->close();
    exit;
}
if ($periodId !== null) {
    require_enrollment_period_schema($conn);
    $periodCheck = $conn->prepare(
        "SELECT enrollment_period_id FROM enrollment_periods WHERE enrollment_period_id = ? LIMIT 1"
    );
    if (!$periodCheck) {
        error_log("Admin CSV period lookup prepare failed: " . $conn->error);
        http_response_code(500);
        header("Content-Type: application/json");
        echo json_encode(["success" => false, "message" => "Enrollment period could not be verified."]);
        $conn->close();
        exit;
    }
    $periodCheck->bind_param("i", $periodId);
    if (!$periodCheck->execute()) {
        error_log("Admin CSV period lookup failed: " . $periodCheck->error);
        $periodCheck->close();
        http_response_code(500);
        header("Content-Type: application/json");
        echo json_encode(["success" => false, "message" => "Enrollment period could not be verified."]);
        $conn->close();
        exit;
    }
    $periodExists = $periodCheck->get_result()->num_rows === 1;
    $periodCheck->close();
    if (!$periodExists) {
        http_response_code(404);
        header("Content-Type: application/json");
        echo json_encode(["success" => false, "message" => "Enrollment period not found."]);
        $conn->close();
        exit;
    }
    $stmt->bind_param("ii", $sectionId, $periodId);
} elseif ($schoolYear !== "") {
    $stmt->bind_param("is", $sectionId, $schoolYear);
} else {
    $stmt->bind_param("i", $sectionId);
}
if (!$stmt->execute()) {
    error_log("Admin CSV roster query failed: " . $stmt->error);
    http_response_code(500);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "Student export could not be loaded."]);
    $stmt->close();
    $conn->close();
    exit;
}

function csv_safe_cell(string $value): string
{
    return preg_match('/^\s*[=+\-@]/', $value) ? "'" . $value : $value;
}

$rows = [];
try {
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $lrn = decrypt_student_value(
            "lrn",
            (string)$row["lrn_ciphertext"],
            (string)$row["lrn_nonce"],
            (string)$row["lrn_tag"]
        );
        $rows[] = [
            (string)$row["student_id"],
            $lrn,
            (string)$row["last_name"],
            (string)$row["first_name"],
            (string)($row["middle_name"] ?? ""),
            (string)($row["extension_name"] ?? ""),
            (string)$row["grade_level"],
            (string)$row["section_name"],
            (string)$row["school_year"]
        ];
    }
} catch (Throwable $exception) {
    error_log("Admin CSV roster LRN decryption failed: " . $exception->getMessage());
    http_response_code(500);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "Student export could not be generated."]);
    $stmt->close();
    $conn->close();
    exit;
}
$stmt->close();
$conn->close();

header("Content-Type: text/csv; charset=utf-8");
header("Content-Disposition: attachment; filename=\"section-" . $sectionId . "-students.csv\"");
$output = fopen("php://output", "wb");
if ($output === false) {
    http_response_code(500);
    exit;
}
fputcsv($output, ["Student ID", "LRN", "Last Name", "First Name", "Middle Name", "Extension", "Grade Level", "Section", "School Year"]);
foreach ($rows as $row) {
    fputcsv($output, array_map("csv_safe_cell", $row));
}
fclose($output);
?>
