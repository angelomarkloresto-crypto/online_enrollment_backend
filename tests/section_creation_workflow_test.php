<?php

require_once __DIR__ . "/../config/section_timetable.php";
require_once __DIR__ . "/../config/grade_timetable.php";
require_once __DIR__ . "/../config/section_semester.php";

function assert_section_workflow(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$endpoint = file_get_contents(__DIR__ . "/../staff/create_section.php");
$schema = file_get_contents(__DIR__ . "/../online_enrollment_supabase_migration.sql");
assert_section_workflow(
    is_string($endpoint) && is_string($schema),
    "Could not read the section creation endpoint or schema."
);

$lookupPosition = strpos($endpoint, '"SELECT setting_id, generated');
$reusePosition = strpos($endpoint, 'if ($commonSetting !== null && $commonSetting["generated"] === "Yes")');
$reuseCallPosition = strpos($endpoint, 'apply_grade_timetable_to_new_sections(');
$newConfigurationPosition = strpos($endpoint, 'insert_grade_timetable_configuration(');
$uniqueGradeConstraintPosition = strpos($schema, 'CONSTRAINT unique_timetable_settings_grade_level UNIQUE (grade_level)');
assert_section_workflow(
    $lookupPosition !== false
        && $reusePosition !== false
        && $reuseCallPosition !== false
        && $newConfigurationPosition !== false
        && $uniqueGradeConstraintPosition !== false
        && $lookupPosition < $reusePosition
        && $reusePosition < $newConfigurationPosition,
    "A saved grade-level timetable must be reused before creating a new unique grade-level setting."
);

$transactionStart = strpos($endpoint, '$conn->begin_transaction()');
$transactionCommit = strpos($endpoint, '$conn->commit()');
$rollbackPosition = strpos($endpoint, '$conn->rollBack()');
$successPosition = strpos($endpoint, '"success" => true');
assert_section_workflow(
    $transactionStart !== false
        && $transactionCommit !== false
        && $rollbackPosition !== false
        && $successPosition !== false
        && $transactionStart < $transactionCommit
        && $transactionCommit < $successPosition
        && strpos($endpoint, 'count($createdSections) !== count($sections)') !== false,
    "Section creation must save all requested records, commit before success, and roll back on failure."
);

assert_section_workflow(
    strpos($endpoint, 'max_capacity must be a positive integer.') !== false
        && strpos($endpoint, 'strand_id must be a positive integer when provided.') !== false
        && strpos(
            $endpoint,
            'INSERT INTO sections
            (section_name, grade_level, strand_id, max_capacity, current_capacity, semester)'
        ) !== false
        && strpos($endpoint, 'VALUES (?, ?, ?, ?, 0, ?)') !== false
        && strpos($endpoint, '$semester = section_semester_for_grade($gradeLevel, $data["semester"] ?? null);') !== false,
    "Section creation must preserve capacity rules and persist the validated semester."
);
assert_section_workflow(
    strpos($endpoint, 'error_log(') !== false
        && strpos(
            $endpoint,
            'section_creation_error(500, "Section creation could not be completed. No sections were saved.", $conn)'
        ) !== false,
    "Database failures must be logged safely and must not expose exception details to clients."
);
assert_section_workflow(
    section_semester_for_grade(7, null) === null
        && section_semester_for_grade(10, null) === null
        && section_semester_for_grade(11, "1st sem") === "1st sem"
        && section_semester_for_grade(12, "2nd sem") === "2nd sem",
    "JHS sections must have no semester and SHS sections must retain either valid semester."
);
foreach ([null, "", "3rd sem"] as $invalidSemester) {
    try {
        section_semester_for_grade(11, $invalidSemester);
        assert_section_workflow(false, "SHS section creation must reject missing or invalid semesters.");
    } catch (InvalidArgumentException $exception) {
    }
}

$config = normalize_grade_timetable_config([
    "grade_level" => 12,
    "schedule_type" => "whole_day",
    "school_start_time" => "08:00",
    "school_end_time" => "16:00",
    "lunch_break_start" => "12:00",
    "lunch_break_end" => "13:00",
    "total_subjects" => 7,
    "selected_days" => ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"]
]);
$subjects = normalize_grade_timetable_subjects([
    "English",
    "Filipino",
    "Mathematics",
    "Science",
    "Araling Panlipunan",
    "Physical Education",
    "Specialization"
], 7);
$periods = generate_grade_timetable_periods($config, $subjects);
$beforeLunch = array_filter($periods, static function ($period) {
    return $period["end_time"] <= "12:00:00";
});
$afterLunch = array_filter($periods, static function ($period) {
    return $period["start_time"] >= "13:00:00";
});
assert_section_workflow(
    count($periods) === 7
        && $periods[0]["start_time"] === "08:00:00"
        && count($beforeLunch) > 0
        && count($afterLunch) > 0
        && $periods[6]["end_time"] === "16:00:00",
    "Grade-level timetable generation must keep all periods within school hours and across breaks."
);

echo "Section creation reuse, transaction, capacity, strand, and timetable workflow checks passed.\n";
