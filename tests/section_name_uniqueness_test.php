<?php

require_once __DIR__ . "/../config/section_semester.php";

function assert_section_name_uniqueness(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$createSource = file_get_contents(__DIR__ . "/../staff/create_section.php");
$updateSource = file_get_contents(__DIR__ . "/../staff/update_section.php");
$migration = file_get_contents(
    __DIR__ . "/../migrations/20261213_section_name_period_uniqueness.sql"
);

assert_section_name_uniqueness(
    is_string($createSource)
        && is_string($updateSource)
        && is_string($migration),
    "Could not read section uniqueness implementation files."
);

assert_section_name_uniqueness(
    section_semester_for_grade(7, null) === null
        && section_semester_for_grade(11, "1st sem") === "1st sem"
        && section_semester_for_grade(12, "2nd sem") === "2nd sem",
    "JHS and SHS semester normalization must remain compatible."
);

assert_section_name_uniqueness(
    strpos($createSource, "semester IS NOT DISTINCT FROM ?") !== false
        && strpos($createSource, "enrollment_period_id IS NOT DISTINCT FROM ?") !== false
        && strpos($createSource, "LOWER(BTRIM(section_name)) = LOWER(BTRIM(?))") !== false
        && strpos($createSource, '$enrollmentPeriodId') !== false,
    "Section creation must compare normalized names within the same grade, semester, and period."
);

assert_section_name_uniqueness(
    strpos($updateSource, "semester IS NOT DISTINCT FROM ?") !== false
        && strpos($updateSource, "enrollment_period_id IS NOT DISTINCT FROM ?") !== false
        && strpos($updateSource, "LOWER(BTRIM(section_name)) = LOWER(BTRIM(?))") !== false,
    "Section updates must apply the same normalized uniqueness scope."
);

assert_section_name_uniqueness(
    strpos($migration, "ADD COLUMN IF NOT EXISTS enrollment_period_id BIGINT") !== false
        && strpos($migration, "CREATE UNIQUE INDEX IF NOT EXISTS uq_sections_name_grade_semester_period") !== false
        && strpos($migration, "LOWER(BTRIM(section_name))") !== false
        && strpos($migration, "COALESCE(semester, '')") !== false
        && strpos($migration, "COALESCE(enrollment_period_id, 0)") !== false
        && strpos($migration, "duplicate_count") !== false
        && strpos($migration, "RAISE EXCEPTION") !== false
        && strpos($migration, "enrollment_period_id") !== false
        && strpos($migration, "AFTER") === false,
    "The PostgreSQL migration must enforce normalized name uniqueness by grade, semester, and period."
);

assert_section_name_uniqueness(
    strpos($migration, "COALESCE(enrollment_period_id, 0)") !== false
        && strpos($migration, "COALESCE(semester, '')") !== false,
    "NULL semester and NULL enrollment period values must not bypass uniqueness."
);

assert_section_name_uniqueness(
    strpos($createSource, 'section_semester_for_grade($gradeLevel, $data["semester"] ?? null)') !== false
        && strpos(
            $createSource,
            'enrollment_period_submission_semester($enrollmentPeriod, $gradeLevel)'
        ) !== false,
    "The normalized semester must be validated against the selected enrollment period."
);

echo "Section name uniqueness scope tests passed.\n";
