<?php

require_once __DIR__ . "/../config/section_semester.php";
require_once __DIR__ . "/../config/enrollment_periods.php";

function assert_section_semester(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: " . $message . PHP_EOL);
        exit(1);
    }
}

$allGradePeriod = [
    "coverage" => "all_grade_levels",
    "school_year" => "2026-2027",
    "status" => "Open"
];
$secondSemesterPeriod = [
    "coverage" => "shs_second_semester",
    "school_year" => "2026-2027",
    "status" => "Open"
];

assert_section_semester(
    enrollment_period_submission_semester($allGradePeriod, 7) === null
        && section_semester_for_grade(7, null) === null
        && section_matches_enrollment_semester(7, null, null),
    "JHS enrollment and assignment must remain semester-free."
);
assert_section_semester(
    section_semester_for_grade(11, "1st sem") === "1st sem"
        && section_matches_enrollment_semester(11, "1st sem", "1st sem")
        && enrollment_period_submission_semester($allGradePeriod, 11) === "1st sem",
    "SHS first-semester enrollment must match a first-semester section."
);
assert_section_semester(
    section_semester_for_grade(12, "2nd sem") === "2nd sem"
        && section_matches_enrollment_semester(12, "2nd sem", "2nd sem")
        && enrollment_period_submission_semester($secondSemesterPeriod, 12) === "2nd sem",
    "SHS second-semester enrollment must match a second-semester section."
);
assert_section_semester(
    section_semester_for_update(11, null, false, 11, "2nd sem") === "2nd sem"
        && section_semester_for_update(12, "1st sem", true, 12, "2nd sem") === "1st sem"
        && section_semester_for_update(7, null, false, 7, null) === null
        && section_semester_for_update(7, "", true, 11, "1st sem") === null,
    "Section edits must preserve an omitted semester and apply explicit semester or grade changes."
);
try {
    section_semester_for_update(12, null, false, 11, "1st sem");
    assert_section_semester(false, "Changing an SHS section's grade without a semester must be rejected.");
} catch (InvalidArgumentException $exception) {
}
assert_section_semester(
    !section_matches_enrollment_semester(11, "1st sem", "2nd sem")
        && !section_matches_enrollment_semester(12, "2nd sem", "1st sem")
        && !section_matches_enrollment_semester(7, "1st sem", null),
    "Sections with a different semester or an invalid JHS semester must not match."
);

foreach ([null, "", "3rd sem"] as $invalidSemester) {
    try {
        section_semester_for_grade(11, $invalidSemester);
        assert_section_semester(false, "SHS section creation must reject missing or invalid semesters.");
    } catch (InvalidArgumentException $exception) {
    }
    try {
        section_semester_for_grade(7, "1st sem");
        assert_section_semester(false, "JHS section creation must reject an assigned semester.");
    } catch (InvalidArgumentException $exception) {
    }
}

assert_section_semester(
    enrollment_semester_for_display(7, "1st sem") === null
        && enrollment_semester_for_display(10, null) === null
        && enrollment_semester_for_display(11, "1st sem") === "1st sem"
        && enrollment_semester_for_display(12, "2nd sem") === "2nd sem",
    "Approved enrollment details must hide JHS semesters and preserve the SHS semester."
);

$assignment = file_get_contents(__DIR__ . "/../config/section_assignment.php");
$assignmentEndpoint = file_get_contents(__DIR__ . "/../ocr/assign_section.php");
$submission = file_get_contents(__DIR__ . "/../student/submit_enrollment.php");
$approval = file_get_contents(__DIR__ . "/../staff/approve_enrollment.php");
$studentDetails = file_get_contents(__DIR__ . "/../staff/get_student_details.php");
$adminDetails = file_get_contents(__DIR__ . "/../admin/get_enrollment_record.php");
$migration = file_get_contents(__DIR__ . "/../migrations/20261127_section_semester.sql");
assert_section_semester(
    is_string($assignment)
        && strpos($assignment, "AND semester = ?") !== false
        && strpos($assignment, "AND semester IS NULL") !== false
        && is_string($assignmentEndpoint)
        && strpos($assignmentEndpoint, 'enrollment_period_submission_semester($period, $gradeLevel)') !== false
        && strpos($assignmentEndpoint, '$data["enrollment_period_id"]') !== false
        && is_string($submission)
        && strpos($submission, "section_matches_enrollment_semester(") !== false
        && is_string($approval)
        && strpos($approval, "section_matches_enrollment_semester(") !== false
        && is_string($studentDetails)
        && strpos($studentDetails, "THEN COALESCE(e.semester, ep.semester)") !== false
        && is_string($adminDetails)
        && strpos($adminDetails, "THEN COALESCE(e.semester, p.semester)") !== false,
    "Automatic assignment, student submission, and staff approval must enforce semester matching."
);
assert_section_semester(
    is_string($migration)
        && strpos($migration, "ADD COLUMN IF NOT EXISTS semester VARCHAR(7)") !== false
        && strpos($migration, "UPDATE sections") === false,
    "The migration must add nullable semester storage without guessing values for existing sections."
);

echo "JHS/SHS section semester creation, assignment, enrollment, and display checks passed.\n";
