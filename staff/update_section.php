<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/on_site_helpers.php";
require_once "../config/section_semester.php";

header("Content-Type: application/json");
on_site_require_staff($conn);

function update_section_error(int $status, string $message, EnrollmentPdoConnection $conn): void
{
    http_response_code($status);
    echo json_encode(["success" => false, "message" => $message]);
    $conn->close();
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    update_section_error(405, "Only POST requests are allowed.", $conn);
}

$data = on_site_request_data();
$sectionId = filter_var($data["section_id"] ?? null, FILTER_VALIDATE_INT);
$sectionName = trim((string)($data["section_name"] ?? ""));
$gradeLevel = filter_var($data["grade_level"] ?? null, FILTER_VALIDATE_INT);
$semesterInput = $data["semester"] ?? null;
$strandId = null;
if (isset($data["strand_id"]) && trim((string)$data["strand_id"]) !== "") {
    $strandId = filter_var($data["strand_id"], FILTER_VALIDATE_INT);
}
$maxCapacity = filter_var($data["max_capacity"] ?? null, FILTER_VALIDATE_INT);

if (!$sectionId || $sectionId < 1 || $sectionName === "" || strlen($sectionName) > 255
    || !$gradeLevel || $gradeLevel < 1 || $maxCapacity === false || $maxCapacity < 1
    || ($strandId !== null && (!$strandId || $strandId < 1))) {
    update_section_error(400, "Section details are missing or invalid.", $conn);
}
if ($gradeLevel >= 11 && $strandId === null) {
    update_section_error(400, "A strand is required for Grade 11 or Grade 12 sections.", $conn);
}

$conn->begin_transaction();
$currentStmt = $conn->prepare(
    "SELECT grade_level, semester, current_capacity, enrollment_period_id
     FROM sections
     WHERE section_id = ?
     FOR UPDATE"
);
if (!$currentStmt) {
    $conn->rollback();
    update_section_error(500, "Could not load the section.", $conn);
}
$currentStmt->bind_param("i", $sectionId);
if (!$currentStmt->execute()) {
    $currentStmt->close();
    $conn->rollback();
    update_section_error(500, "Could not load the section.", $conn);
}
$currentResult = $currentStmt->get_result();
if ($currentResult->num_rows !== 1) {
    $currentStmt->close();
    $conn->rollback();
    update_section_error(404, "Section was not found.", $conn);
}
$currentSection = $currentResult->fetch_assoc();
$currentGradeLevel = (int)$currentSection["grade_level"];
$currentSemester = $currentSection["semester"];
$currentCapacity = (int)$currentSection["current_capacity"];
$currentEnrollmentPeriodId = $currentSection["enrollment_period_id"] === null
    ? null
    : (int)$currentSection["enrollment_period_id"];
$currentStmt->close();
try {
    $semester = section_semester_for_update(
        $gradeLevel,
        $semesterInput,
        array_key_exists("semester", $data),
        $currentGradeLevel,
        $currentSemester
    );
} catch (InvalidArgumentException $exception) {
    $conn->rollback();
    update_section_error(400, $exception->getMessage(), $conn);
}
if ($maxCapacity < $currentCapacity) {
    $conn->rollback();
    update_section_error(409, "max_capacity cannot be lower than current_capacity.", $conn);
}

$duplicateCheck = $conn->prepare(
    "SELECT section_id
     FROM sections
     WHERE LOWER(BTRIM(section_name)) = LOWER(BTRIM(?))
       AND grade_level = ?
       AND semester IS NOT DISTINCT FROM ?
       AND enrollment_period_id IS NOT DISTINCT FROM ?
       AND section_id <> ?
     LIMIT 1
     FOR UPDATE"
);
if (!$duplicateCheck) {
    $conn->rollback();
    update_section_error(500, "Could not validate the section name.", $conn);
}
$duplicateCheck->bind_param(
    "sisii",
    $sectionName,
    $gradeLevel,
    $semester,
    $currentEnrollmentPeriodId,
    $sectionId
);
if (!$duplicateCheck->execute()) {
    $duplicateCheck->close();
    $conn->rollback();
    update_section_error(500, "Could not validate the section name.", $conn);
}
if ($duplicateCheck->get_result()->num_rows > 0) {
    $duplicateCheck->close();
    $conn->rollback();
    update_section_error(409, "Section already exists for the selected grade level.", $conn);
}
$duplicateCheck->close();

$stmt = $conn->prepare(
    "UPDATE sections
     SET section_name = ?, grade_level = ?, strand_id = ?, max_capacity = ?, semester = ?
     WHERE section_id = ?"
);
if (!$stmt) {
    $conn->rollback();
    update_section_error(500, "Could not prepare the section update.", $conn);
}
$stmt->bind_param("siiisi", $sectionName, $gradeLevel, $strandId, $maxCapacity, $semester, $sectionId);
if (!$stmt->execute()) {
    $stmt->close();
    $conn->rollback();
    update_section_error(500, "Section could not be updated.", $conn);
}
$stmt->close();
if (!$conn->commit()) {
    $conn->rollback();
    update_section_error(500, "Section update could not be committed.", $conn);
}

$conn->close();
echo json_encode(["success" => true, "message" => "Section updated successfully."]);
?>
