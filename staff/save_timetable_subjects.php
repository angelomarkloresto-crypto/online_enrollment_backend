<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/on_site_helpers.php";
require_once "../config/grade_timetable.php";

header("Content-Type: application/json");
on_site_require_staff($conn);

function grade_subjects_error(int $status, string $message, EnrollmentPdoConnection $conn): void
{
    http_response_code($status);
    echo json_encode(["success" => false, "message" => $message]);
    $conn->close();
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    grade_subjects_error(405, "Only POST requests are allowed.", $conn);
}

$data = on_site_request_data();
$settingId = filter_var($data["setting_id"] ?? null, FILTER_VALIDATE_INT);
$subjects = $data["subjects"] ?? null;
if (is_string($subjects)) {
    $decodedSubjects = json_decode($subjects, true);
    if (is_array($decodedSubjects)) {
        $subjects = $decodedSubjects;
    }
}
if (!$settingId || $settingId < 1 || !is_array($subjects)) {
    grade_subjects_error(400, "A valid setting_id and subjects array are required.", $conn);
}

$setting = null;
$normalizedSubjects = [];

$conn->begin_transaction();
try {
    $settingStmt = $conn->prepare(
        "SELECT grade_level, total_subjects
         FROM timetable_settings
         WHERE setting_id = ? AND grade_level IS NOT NULL AND section_id IS NULL
         FOR UPDATE"
    );
    if (!$settingStmt) {
        throw new RuntimeException("Could not load grade-level timetable settings.");
    }
    $settingStmt->bind_param("i", $settingId);
    if (!$settingStmt->execute()) {
        $settingStmt->close();
        throw new RuntimeException("Could not load grade-level timetable settings.");
    }
    $result = $settingStmt->get_result();
    if ($result->num_rows !== 1) {
        $settingStmt->close();
        throw new DomainException("Grade-level timetable settings were not found.");
    }
    $setting = $result->fetch_assoc();
    $result->free();
    $settingStmt->close();

    $existingStmt = $conn->prepare(
        "SELECT COUNT(*) AS subject_count
         FROM timetable_subjects
         WHERE setting_id = ?"
    );
    if (!$existingStmt) {
        throw new RuntimeException("Could not check the existing subject list.");
    }
    $existingStmt->bind_param("i", $settingId);
    if (!$existingStmt->execute()) {
        $existingStmt->close();
        throw new RuntimeException("Could not check the existing subject list.");
    }
    $existingCount = (int)$existingStmt->get_result()->fetch_assoc()["subject_count"];
    $existingStmt->close();
    if ($existingCount > 0) {
        throw new DomainException("Subjects already exist for this grade; existing subject data was not overwritten.");
    }

    $normalizedSubjects = normalize_grade_timetable_subjects(
        $subjects,
        (int)$setting["total_subjects"],
        (int)$setting["grade_level"]
    );
    insert_grade_timetable_subjects($conn, $settingId, $normalizedSubjects);
    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit the grade-level subject list.");
    }
} catch (InvalidArgumentException $exception) {
    $conn->rollback();
    grade_subjects_error(400, $exception->getMessage(), $conn);
} catch (DomainException $exception) {
    $conn->rollback();
    grade_subjects_error(409, $exception->getMessage(), $conn);
} catch (Throwable $exception) {
    $conn->rollback();
    error_log("Grade-level subjects failed: " . $exception->getMessage());
    grade_subjects_error(500, "Grade-level subjects could not be saved.", $conn);
}

$conn->close();
echo json_encode([
    "success" => true,
    "message" => "Grade-level subjects saved.",
    "setting_id" => $settingId,
    "grade_level" => (int)$setting["grade_level"],
    "total_subjects" => count($normalizedSubjects)
]);
?>
