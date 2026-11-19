<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/on_site_helpers.php";
require_once "../config/section_timetable.php";
require_once "../config/grade_timetable.php";

header("Content-Type: application/json");
on_site_require_staff($conn);

function grade_settings_error(int $status, string $message, EnrollmentPdoConnection $conn): void
{
    http_response_code($status);
    echo json_encode(["success" => false, "message" => $message]);
    $conn->close();
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    grade_settings_error(405, "Only POST requests are allowed.", $conn);
}

$config = null;
$settingId = null;

try {
    $config = normalize_grade_timetable_config(on_site_request_data());
} catch (InvalidArgumentException $exception) {
    grade_settings_error(400, $exception->getMessage(), $conn);
}

$conn->begin_transaction();
try {
    $settingId = create_grade_timetable_settings($conn, $config);
    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit the grade-level timetable settings.");
    }
} catch (DomainException $exception) {
    $conn->rollback();
    grade_settings_error(409, $exception->getMessage(), $conn);
} catch (Throwable $exception) {
    $conn->rollback();
    error_log("Grade-level timetable settings failed: " . $exception->getMessage());
    grade_settings_error(500, "Grade-level timetable settings could not be saved.", $conn);
}

$conn->close();
if ($config !== null) {
    echo json_encode([
        "success" => true,
        "message" => "Grade-level timetable settings saved.",
        "setting_id" => $settingId,
        "grade_level" => $config["grade_level"],
        "total_subjects" => $config["total_subjects"]
    ]);
}
?>
