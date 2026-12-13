<?php

include "../config/cors.php";
header("Content-Type: application/json");

include "../config/db.php";
require_once "../config/staff_auth.php";
require_once "../config/on_site_helpers.php";
require_once "../config/section_timetable.php";
require_active_staff($conn);

if ($_SERVER["REQUEST_METHOD"] != "POST") {

    echo json_encode([
        "success" => false,
        "message" => "Invalid request."
    ]);

    exit();

}

$data = on_site_request_data();
$setting_id = filter_var($data["setting_id"] ?? null, FILTER_VALIDATE_INT);

$schedule_type = trim((string)($data["schedule_type"] ?? ""));

$class_start = trim((string)($data["class_start"] ?? ""));

$class_end = trim((string)($data["class_end"] ?? ""));

$break_enabled = trim((string)($data["break_enabled"] ?? ""));

$break_start = trim((string)($data["break_start"] ?? ""));

$break_duration = filter_var($data["break_duration"] ?? 0, FILTER_VALIDATE_INT);

$total_subjects = filter_var($data["total_subjects"] ?? 0, FILTER_VALIDATE_INT);

$selected_days = trim((string)($data["selected_days"] ?? ""));
$termWeeksProvided = array_key_exists("term_weeks", $data);
$termWeeks = null;

$schedules = $data["schedules"] ?? null;
if (is_string($schedules)) {
    $decodedSchedules = json_decode($schedules, true);
    if (is_array($decodedSchedules)) {
        $schedules = $decodedSchedules;
    }
}

if (

    !$setting_id ||
    $setting_id < 1 ||

    empty($schedule_type) ||

    empty($class_start) ||

    empty($class_end) ||

    empty($selected_days) ||
    $break_duration === false ||
    $break_duration < 0 ||
    !$total_subjects ||
    $total_subjects < 1 ||
    !section_is_valid_time($class_start) ||
    !section_is_valid_time($class_end) ||
    $class_start >= $class_end ||
    !in_array($break_enabled, ["Yes", "No"], true) ||
    ($break_enabled === "Yes"
        && (!section_is_valid_time($break_start)
            || $break_duration < 5
            || $break_duration > 120))

) {

    echo json_encode([

        "success" => false,

        "message" => "Please complete valid timetable settings."

    ]);

    exit();

}

if (!$conn->begin_transaction()) {
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Timetable update could not be started."
    ]);
    $conn->close();
    exit;
}
try {
    $settingStmt = $conn->prepare(
        "SELECT section_id, grade_level, class_start, class_end, break_enabled,
                break_start, break_duration, morning_break_start, morning_break_end,
                lunch_break_start, lunch_break_end, afternoon_break_start,
                afternoon_break_end, term_weeks
         FROM timetable_settings
         WHERE setting_id = ?
         FOR UPDATE"
    );
    if (!$settingStmt) {
        throw new RuntimeException("Could not load timetable setting.");
    }
    $settingStmt->bind_param("i", $setting_id);
    if (!$settingStmt->execute()) {
        $settingStmt->close();
        throw new RuntimeException("Could not load timetable setting.");
    }
    $settingResult = $settingStmt->get_result();
    $setting = $settingResult->fetch_assoc();
    $settingResult->free();
    $settingStmt->close();
    if (!is_array($setting)
        || ($setting["section_id"] === null && $setting["grade_level"] === null)) {
        throw new DomainException("A section timetable setting was not found.");
    }
    $sectionId = $setting["section_id"] === null
        ? null
        : (int)$setting["section_id"];
    if ($termWeeksProvided) {
        $termWeeksRaw = trim((string)($data["term_weeks"] ?? ""));
        if ($termWeeksRaw === "") {
            $termWeeks = null;
        } else {
            $termWeeks = filter_var($termWeeksRaw, FILTER_VALIDATE_FLOAT);
            if ($termWeeks === false || $termWeeks <= 0 || $termWeeks > 52) {
                throw new InvalidArgumentException(
                    "term_weeks must be a positive number no greater than 52."
                );
            }
        }
    } else {
        $termWeeks = $setting["term_weeks"];
    }

    $stmt = $conn->prepare("

UPDATE timetable_settings

SET

schedule_type=?,

class_start=?,

class_end=?,

break_enabled=?,

break_start=?,

break_duration=?,

total_subjects=?,

selected_days=?,

term_weeks=?,

generated='No'

WHERE setting_id=?

");

    $stmt->bind_param(

    "sssssiisdi",

    $schedule_type,

    $class_start,

    $class_end,

    $break_enabled,

    $break_start,

    $break_duration,

    $total_subjects,

    $selected_days,

    $termWeeks,

    $setting_id

    );

    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Failed to update timetable settings.");
    }
    $stmt->close();

    if ($schedules !== null) {
        if (!is_array($schedules)) {
            throw new InvalidArgumentException("schedules must be an array.");
        }
        if ($sectionId === null) {
            throw new InvalidArgumentException(
                "Manual schedule edits require a section timetable setting."
            );
        }
        $replacementSettings = array_merge($setting, [
            "class_start" => $class_start,
            "class_end" => $class_end,
            "break_enabled" => $break_enabled,
            "break_start" => $break_start,
            "break_duration" => $break_duration,
            "term_weeks" => $termWeeks
        ]);
        replace_section_timetable_schedules(
            $conn,
            $sectionId,
            $schedules,
            $replacementSettings
        );
    }
    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit timetable update.");
    }
} catch (InvalidArgumentException $exception) {
    $conn->rollback();
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => $exception->getMessage()
    ]);
    $conn->close();
    exit;
} catch (DomainException $exception) {
    $conn->rollback();
    http_response_code(409);
    echo json_encode([
        "success" => false,
        "message" => $exception->getMessage()
    ]);
    $conn->close();
    exit;
} catch (Throwable $exception) {
    $conn->rollback();
    error_log("Timetable update failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Timetable could not be updated."
    ]);
    $conn->close();
    exit;
}

echo json_encode([

    "success" => true,

    "message" => "Timetable settings updated successfully."

]);
$conn->close();

?>
