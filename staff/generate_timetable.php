<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/on_site_helpers.php";
require_once "../config/grade_timetable.php";

header("Content-Type: application/json");
on_site_require_staff($conn);

function generate_grade_timetable_error(int $status, string $message, EnrollmentPdoConnection $conn): void
{
    http_response_code($status);
    echo json_encode(["success" => false, "message" => $message]);
    $conn->close();
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    generate_grade_timetable_error(405, "Only POST requests are allowed.", $conn);
}

$data = on_site_request_data();
$settingId = filter_var($data["setting_id"] ?? null, FILTER_VALIDATE_INT);
if (!$settingId || $settingId < 1) {
    generate_grade_timetable_error(400, "A valid grade-level timetable setting_id is required.", $conn);
}

$requestedSectionIds = $data["section_ids"] ?? null;
if (is_string($requestedSectionIds)) {
    $decodedIds = json_decode($requestedSectionIds, true);
    if (is_array($decodedIds)) {
        $requestedSectionIds = $decodedIds;
    } else {
        $requestedSectionIds = array_filter(array_map("trim", explode(",", $requestedSectionIds)));
    }
}
if ($requestedSectionIds !== null && !is_array($requestedSectionIds)) {
    generate_grade_timetable_error(400, "section_ids must be an array of section IDs.", $conn);
}

$gradeLevel = 0;
$periods = [];
$instructionalMinutes = 0;
$days = [];
$sectionIds = [];

$conn->begin_transaction();
try {
    $settingStmt = $conn->prepare(
        "SELECT grade_level, schedule_type, class_start, class_end, total_subjects,
                selected_days, morning_break_start, morning_break_end,
                lunch_break_start, lunch_break_end,
                afternoon_break_start, afternoon_break_end, term_weeks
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
    $settingResult = $settingStmt->get_result();
    if ($settingResult->num_rows !== 1) {
        $settingStmt->close();
        throw new DomainException("Grade-level timetable settings were not found.");
    }
    $setting = $settingResult->fetch_assoc();
    $settingResult->free();
    $settingStmt->close();

    $subjectStmt = $conn->prepare(
        "SELECT subject_name, display_order, start_time, end_time,
                curriculum_type, subject_type, duration_minutes, required_hours
         FROM timetable_subjects
         WHERE setting_id = ?
         ORDER BY display_order
         FOR UPDATE"
    );
    if (!$subjectStmt) {
        throw new RuntimeException("Could not load the grade-level subjects.");
    }
    $subjectStmt->bind_param("i", $settingId);
    if (!$subjectStmt->execute()) {
        $subjectStmt->close();
        throw new RuntimeException("Could not load the grade-level subjects.");
    }
    $subjectResult = $subjectStmt->get_result();
    $subjects = [];
    $existingPeriods = [];
    $periodsComplete = true;
    while ($subject = $subjectResult->fetch_assoc()) {
        $subjects[] = [
            "subject_name" => $subject["subject_name"],
            "display_order" => (int)$subject["display_order"],
            "curriculum_type" => $subject["curriculum_type"],
            "subject_type" => $subject["subject_type"],
            "duration_minutes" => $subject["duration_minutes"] === null
                ? null
                : (int)$subject["duration_minutes"],
            "required_hours" => $subject["required_hours"] === null
                ? null
                : (float)$subject["required_hours"]
        ];
        if ($subject["start_time"] === null || $subject["end_time"] === null) {
            $periodsComplete = false;
        } else {
            $existingPeriods[] = [
                "subject_name" => $subject["subject_name"],
                "display_order" => (int)$subject["display_order"],
                "start_time" => $subject["start_time"],
                "end_time" => $subject["end_time"],
                "day" => $subject["day"] ?? null
            ];
        }
    }
    $subjectResult->free();
    $subjectStmt->close();
    $normalizedSubjects = normalize_grade_timetable_subjects(
        $subjects,
        (int)$setting["total_subjects"],
        (int)$setting["grade_level"]
    );
    $strengthenedShs = false;
    foreach ($normalizedSubjects as $subject) {
        if (($subject["curriculum_type"] ?? null)
            === GRADE_TIMETABLE_CURRICULUM_STRENGTHENED_SHS) {
            $strengthenedShs = true;
            break;
        }
    }
    if ($strengthenedShs) {
        $periodsComplete = false;
    }

    $days = array_values(array_filter(array_map("trim", explode(",", $setting["selected_days"]))));
    $allowedDays = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
    if (count($days) === 0 || count(array_diff($days, $allowedDays)) > 0) {
        throw new DomainException("The saved grade-level timetable has an invalid selected_days value.");
    }
    $breaks = [];
    foreach (["morning", "lunch", "afternoon"] as $name) {
        $start = $setting[$name . "_break_start"];
        $end = $setting[$name . "_break_end"];
        if ($start !== null && $end !== null) {
            $breaks[] = ["name" => $name, "start_time" => $start, "end_time" => $end];
        } elseif ($start !== null || $end !== null) {
            throw new DomainException("The saved break configuration is incomplete.");
        }
    }
    $config = [
        "grade_level" => (int)$setting["grade_level"],
        "schedule_type" => $setting["schedule_type"],
        "class_start" => $setting["class_start"],
        "class_end" => $setting["class_end"],
        "total_subjects" => (int)$setting["total_subjects"],
        "selected_days" => $setting["selected_days"],
        "term_weeks" => $setting["term_weeks"],
        "breaks" => $breaks
    ];
    $instructionalMinutes = grade_timetable_available_minutes($config);
    $periods = $periodsComplete
        ? $existingPeriods
        : generate_grade_timetable_periods($config, $normalizedSubjects);
    if (grade_timetable_periods_are_day_specific($periods)) {
        validate_grade_timetable_periods($periods, $config);
    }

    $sectionStmt = $conn->prepare(
        "SELECT section_id
         FROM sections
         WHERE grade_level = ? AND status = 'active'
         ORDER BY section_id
         FOR UPDATE"
    );
    if (!$sectionStmt) {
        throw new RuntimeException("Could not load sections for the selected grade.");
    }
    $gradeLevel = (int)$setting["grade_level"];
    $sectionStmt->bind_param("i", $gradeLevel);
    if (!$sectionStmt->execute()) {
        $sectionStmt->close();
        throw new RuntimeException("Could not load sections for the selected grade.");
    }
    $sectionResult = $sectionStmt->get_result();
    $allSectionIds = [];
    while ($row = $sectionResult->fetch_assoc()) {
        $allSectionIds[] = (int)$row["section_id"];
    }
    $sectionResult->free();
    $sectionStmt->close();

    if ($requestedSectionIds === null) {
        $sectionIds = $allSectionIds;
    } else {
        $sectionIds = [];
        $seenIds = [];
        foreach ($requestedSectionIds as $rawId) {
            $sectionId = filter_var($rawId, FILTER_VALIDATE_INT);
            if (!$sectionId || $sectionId < 1 || isset($seenIds[$sectionId])) {
                throw new InvalidArgumentException("section_ids must contain unique positive integers.");
            }
            if (!in_array((int)$sectionId, $allSectionIds, true)) {
                throw new DomainException("Every selected section must be active and belong to the configured grade level.");
            }
            $seenIds[$sectionId] = true;
            $sectionIds[] = (int)$sectionId;
        }
    }
    if (count($sectionIds) === 0) {
        throw new DomainException("No active sections are available for this grade level.");
    }

    $existingScheduleStmt = $conn->prepare(
        "SELECT timetable_id FROM timetable WHERE section_id = ? LIMIT 1"
    );
    if (!$existingScheduleStmt) {
        throw new RuntimeException("Could not check existing section schedules.");
    }
    foreach ($sectionIds as $sectionId) {
        $existingScheduleStmt->bind_param("i", $sectionId);
        if (!$existingScheduleStmt->execute()) {
            $existingScheduleStmt->close();
            throw new RuntimeException("Could not check existing section schedules.");
        }
        if ($existingScheduleStmt->get_result()->num_rows > 0) {
            $existingScheduleStmt->close();
            throw new DomainException(
                "At least one selected section already has timetable rows; existing schedules were not overwritten."
            );
        }
    }
    $existingScheduleStmt->close();

    if (!$periodsComplete && !$strengthenedShs) {
        $updateSubject = $conn->prepare(
            "UPDATE timetable_subjects
             SET start_time = ?, end_time = ?
             WHERE setting_id = ? AND display_order = ?"
        );
        if (!$updateSubject) {
            throw new RuntimeException("Could not save generated subject periods.");
        }
        foreach ($periods as $period) {
            $startTime = $period["start_time"];
            $endTime = $period["end_time"];
            $displayOrder = $period["display_order"];
            $updateSubject->bind_param("ssii", $startTime, $endTime, $settingId, $displayOrder);
            if (!$updateSubject->execute() || $updateSubject->affected_rows !== 1) {
                $updateSubject->close();
                throw new RuntimeException("Could not save generated subject periods.");
            }
        }
        $updateSubject->close();
    }

    apply_grade_timetable_to_sections($conn, $gradeLevel, $sectionIds, $days, $periods);
    set_grade_timetable_generated($conn, $settingId, true);
    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit grade-level timetable generation.");
    }
} catch (InvalidArgumentException $exception) {
    $conn->rollback();
    generate_grade_timetable_error(400, $exception->getMessage(), $conn);
} catch (DomainException $exception) {
    $conn->rollback();
    generate_grade_timetable_error(409, $exception->getMessage(), $conn);
} catch (Throwable $exception) {
    $conn->rollback();
    error_log("Grade-level timetable generation failed: " . $exception->getMessage());
    generate_grade_timetable_error(500, "Grade-level timetable could not be generated.", $conn);
}

$subjectInstructionalTotals = grade_timetable_subject_totals(
    $periods,
    count($days)
);

$conn->close();
echo json_encode([
    "success" => true,
    "message" => "Common grade-level timetable generated and applied.",
    "setting_id" => $settingId,
    "grade_level" => $gradeLevel,
    "subjects" => $periods,
    "instructional_minutes" => $instructionalMinutes,
    "subject_instructional_totals" => $subjectInstructionalTotals,
    "days" => $days,
    "sections_applied" => $sectionIds,
    "total_schedule_rows" => count($sectionIds) * count($days) * count($periods)
]);
?>
