<?php
ini_set("display_errors", "0");
ini_set("display_startup_errors", "0");

include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/on_site_helpers.php";

header("Content-Type: application/json");
set_exception_handler(static function (Throwable $exception): void {
    error_log("get_sections: unhandled exception (" . get_class($exception) . ").");
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section data."]);
    exit;
});
on_site_require_staff($conn);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$gradeLevel = null;
if (isset($_GET["grade_level"])) {
    $gradeLevel = filter_var($_GET["grade_level"], FILTER_VALIDATE_INT);
    if (!$gradeLevel || $gradeLevel < 1) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "A valid grade_level is required."]);
        $conn->close();
        exit;
    }
}

$sql = "
    SELECT
        s.section_id,
        s.section_name,
        s.grade_level,
        s.semester,
        s.enrollment_period_id,
        s.strand_id,
        s.max_capacity,
        s.current_capacity,
        st.strand_name
    FROM sections s
    LEFT JOIN strands st ON st.strand_id = s.strand_id
";
if ($gradeLevel !== null) {
    $sql .= " WHERE s.grade_level = ?";
}
$sql .= " ORDER BY s.grade_level ASC, s.section_name ASC";

$sectionStmt = $conn->prepare($sql);
if (!$sectionStmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load sections."]);
    $conn->close();
    exit;
}
if ($gradeLevel !== null) {
    $sectionStmt->bind_param("i", $gradeLevel);
}
$settingsStmt = $conn->prepare(
    "SELECT setting_id, grade_level, schedule_type, class_start, class_end, break_enabled,
            break_start, break_duration, morning_break_start, morning_break_end,
            lunch_break_start, lunch_break_end, afternoon_break_start, afternoon_break_end,
            total_subjects, selected_days, term_weeks, generated
     FROM timetable_settings
     WHERE grade_level = ? OR section_id = ?
     ORDER BY grade_level IS NULL ASC
     LIMIT 1"
);
if (!$settingsStmt) {
    error_log("get_sections: timetable settings query preparation failed: " . $conn->error);
    $sectionStmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section timetable settings."]);
    $conn->close();
    exit;
}
$subjectsStmt = $conn->prepare(
    "SELECT subject_name, display_order, start_time, end_time,
            curriculum_type, subject_type, duration_minutes, required_hours
     FROM timetable_subjects
     WHERE setting_id = ?
     ORDER BY display_order ASC"
);
if (!$subjectsStmt) {
    error_log("get_sections: timetable subjects query preparation failed: " . $conn->error);
    $settingsStmt->close();
    $sectionStmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section subjects."]);
    $conn->close();
    exit;
}
$timetableStmt = $conn->prepare(
    "SELECT timetable_id, day, subject_name, start_time, end_time
     FROM timetable
     WHERE section_id = ?
     ORDER BY CASE day
                  WHEN 'Monday' THEN 1
                  WHEN 'Tuesday' THEN 2
                  WHEN 'Wednesday' THEN 3
                  WHEN 'Thursday' THEN 4
                  WHEN 'Friday' THEN 5
                  WHEN 'Saturday' THEN 6
                  ELSE 0
              END,
              start_time ASC"
);
if (!$timetableStmt) {
    error_log("get_sections: timetable query preparation failed: " . $conn->error);
    $settingsStmt->close();
    $subjectsStmt->close();
    $sectionStmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section timetable."]);
    $conn->close();
    exit;
}

if (!$sectionStmt->execute()) {
    error_log("get_sections: sections query execution failed: " . $sectionStmt->error);
    $sectionStmt->close();
    $settingsStmt->close();
    $subjectsStmt->close();
    $timetableStmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load sections."]);
    $conn->close();
    exit;
}

$result = $sectionStmt->get_result();
$sections = [];
while ($row = $result->fetch_assoc()) {
    $sectionId = (int)$row["section_id"];
    $row["section_id"] = $sectionId;
    $row["grade_level"] = (int)$row["grade_level"];
    $row["enrollment_period_id"] = $row["enrollment_period_id"] === null
        ? null
        : (int)$row["enrollment_period_id"];
    $row["strand_id"] = $row["strand_id"] === null ? null : (int)$row["strand_id"];
    $row["current_capacity"] = (int)$row["current_capacity"];
    $row["max_capacity"] = (int)$row["max_capacity"];
    $row["subjects"] = [];
    $row["timetable"] = [];
    $row["timetable_settings"] = null;
    $row["total_subjects"] = 0;

    $gradeLevel = $row["grade_level"];
    $settingsStmt->bind_param("ii", $gradeLevel, $sectionId);
    if (!$settingsStmt->execute()) {
        error_log("get_sections: timetable settings query execution failed: " . $settingsStmt->error);
        $result->free();
        $sectionStmt->close();
        $settingsStmt->close();
        $subjectsStmt->close();
        $timetableStmt->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not load section timetable details."]);
        $conn->close();
        exit;
    }
    $settingResult = $settingsStmt->get_result();
    if ($settingResult->num_rows > 0) {
        $setting = $settingResult->fetch_assoc();
        $settingResult->free();
        if (!is_array($setting)
            || !array_key_exists("setting_id", $setting)
            || !array_key_exists("total_subjects", $setting)
            || !array_key_exists("class_start", $setting)
            || !array_key_exists("class_end", $setting)) {
            error_log("get_sections: timetable settings query returned an invalid row.");
            $result->free();
            $sectionStmt->close();
            $settingsStmt->close();
            $subjectsStmt->close();
            $timetableStmt->close();
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Could not load section timetable details."]);
            $conn->close();
            exit;
        }
        $settingId = (int)$setting["setting_id"];
        $row["total_subjects"] = (int)$setting["total_subjects"];
        $setting["school_start_time"] = $setting["class_start"];
        $setting["school_end_time"] = $setting["class_end"];
        $row["timetable_settings"] = $setting;
        $row["timetable_setting_id"] = $settingId;
        $subjectsStmt->bind_param("i", $settingId);
        if (!$subjectsStmt->execute()) {
            error_log("get_sections: timetable subjects query execution failed: " . $subjectsStmt->error);
            $result->free();
            $sectionStmt->close();
            $settingsStmt->close();
            $subjectsStmt->close();
            $timetableStmt->close();
            http_response_code(500);
            echo json_encode(["success" => false, "message" => "Could not load section subjects."]);
            $conn->close();
            exit;
        }
        $subjectResult = $subjectsStmt->get_result();
        while ($subject = $subjectResult->fetch_assoc()) {
            $subject["display_order"] = (int)$subject["display_order"];
            $subject["duration_minutes"] = $subject["duration_minutes"] === null
                ? null
                : (int)$subject["duration_minutes"];
            $subject["required_hours"] = $subject["required_hours"] === null
                ? null
                : (float)$subject["required_hours"];
            $row["subjects"][] = $subject;
        }
        $subjectResult->free();
    } else {
        $settingResult->free();
    }

    $timetableStmt->bind_param("i", $sectionId);
    if (!$timetableStmt->execute()) {
        error_log("get_sections: timetable query execution failed: " . $timetableStmt->error);
        $result->free();
        $sectionStmt->close();
        $settingsStmt->close();
        $subjectsStmt->close();
        $timetableStmt->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not load section timetable."]);
        $conn->close();
        exit;
    }
    $scheduleResult = $timetableStmt->get_result();
    while ($schedule = $scheduleResult->fetch_assoc()) {
        $row["timetable"][] = $schedule;
    }
    $scheduleResult->free();

    $sections[] = $row;
}

$result->free();
$sectionStmt->close();
$settingsStmt->close();
$subjectsStmt->close();
$timetableStmt->close();
$conn->close();

echo json_encode([
    "success" => true,
    "count" => count($sections),
    "existing_section_count" => count($sections),
    "sections" => $sections
]);
?>
