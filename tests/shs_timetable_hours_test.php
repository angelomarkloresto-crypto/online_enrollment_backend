<?php

require_once __DIR__ . "/../config/grade_timetable.php";
require_once __DIR__ . "/../config/section_timetable.php";

function assert_shs_timetable(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function shs_subject(
    string $subjectType,
    float $requiredHours = 0,
    int $durationMinutes = 60
): array {
    return [
        "subject_name" => "Test Subject",
        "display_order" => 1,
        "curriculum_type" => GRADE_TIMETABLE_CURRICULUM_STRENGTHENED_SHS,
        "subject_type" => $subjectType,
        "duration_minutes" => $durationMinutes,
        "required_hours" => $requiredHours ?: null
    ];
}

function shs_config(int $gradeLevel, array $days, string $classEnd = "12:00"): array
{
    return [
        "grade_level" => $gradeLevel,
        "schedule_type" => "whole_day",
        "class_start" => "07:00:00",
        "class_end" => $classEnd . ":00",
        "total_subjects" => 1,
        "selected_days" => implode(",", $days),
        "term_weeks" => 20,
        "breaks" => []
    ];
}

$core = normalize_grade_timetable_subjects(
    [shs_subject(GRADE_TIMETABLE_SUBJECT_CORE)],
    1,
    11
)[0];
$academic80 = normalize_grade_timetable_subjects(
    [shs_subject(GRADE_TIMETABLE_SUBJECT_ACADEMIC_ELECTIVE, 80)],
    1,
    11
)[0];
$academic160 = normalize_grade_timetable_subjects(
    [shs_subject(GRADE_TIMETABLE_SUBJECT_ACADEMIC_ELECTIVE, 160)],
    1,
    12
)[0];
$tech11 = normalize_grade_timetable_subjects(
    [shs_subject(GRADE_TIMETABLE_SUBJECT_TECH_PRO)],
    1,
    11
)[0];
$tech12 = normalize_grade_timetable_subjects(
    [shs_subject(GRADE_TIMETABLE_SUBJECT_TECH_PRO)],
    1,
    12
)[0];

assert_shs_timetable(
    grade_timetable_subject_requirement($core, 11, 20)["required_hours"] === 160.0
        && grade_timetable_subject_requirement($core, 11, 20)["term_count"] === 3
        && grade_timetable_subject_requirement($core, 11, 20)["weekly_minutes"] === 160,
    "Strengthened SHS core subjects must require 160 hours across 3 terms."
);
assert_shs_timetable(
    grade_timetable_subject_requirement($academic80, 11, 20)["required_hours"] === 80.0
        && grade_timetable_subject_requirement($academic80, 11, 20)["term_count"] === 1
        && grade_timetable_subject_requirement($academic80, 11, 20)["weekly_minutes"] === 240
        && grade_timetable_subject_requirement($academic160, 12, 20)["weekly_minutes"] === 480,
    "Academic electives must support 80 or 160 hours for one term."
);
assert_shs_timetable(
    grade_timetable_subject_requirement($tech11, 11, 20)["term_count"] === 3
        && grade_timetable_subject_requirement($tech11, 11, 20)["weekly_minutes"] === 320
        && grade_timetable_subject_requirement($tech12, 12, 20)["term_count"] === 1
        && grade_timetable_subject_requirement($tech12, 12, 20)["weekly_minutes"] === 960,
    "Grade 11 and Grade 12 Tech-Pro subjects must use their different term counts."
);

$corePeriods = generate_grade_timetable_periods(
    shs_config(11, ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"]),
    [$core]
);
assert_shs_timetable(
    array_column($corePeriods, "duration") === [80, 80]
        && array_values(array_unique(array_column($corePeriods, "day")))
            === ["Monday", "Tuesday"],
    "A subject's required minutes must be distributed across multiple days."
);
$coreTotals = grade_timetable_subject_totals($corePeriods, 5);
assert_shs_timetable(
    $coreTotals["Test Subject"]["minutes"] === 160
        && $coreTotals["Test Subject"]["hours"] === 2.67,
    "Generated subject totals must report the required instructional minutes and hours."
);

$coreThirtyMinute = normalize_grade_timetable_subjects(
    [shs_subject(GRADE_TIMETABLE_SUBJECT_CORE, 0, 30)],
    1,
    11
)[0];
$coreThirtyMinutePeriods = generate_grade_timetable_periods(
    shs_config(11, ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"]),
    [$coreThirtyMinute]
);
$coreThirtyMinuteTotals = grade_timetable_subject_totals(
    $coreThirtyMinutePeriods,
    5
);
assert_shs_timetable(
    array_column($coreThirtyMinutePeriods, "duration") === [32, 32, 32, 32, 32]
        && $coreThirtyMinuteTotals["Test Subject"]["minutes"] === 160
        && count(array_unique(array_column($coreThirtyMinutePeriods, "day"))) > 1
        && min(array_column($coreThirtyMinutePeriods, "duration")) >= 30,
    "A configured 30-minute duration must preserve 160 minutes without short periods."
);

$overlap = [
    [
        "subject_name" => "Mathematics",
        "schedules" => [
            ["day" => "Monday", "start_time" => "07:00", "end_time" => "08:00"],
            ["day" => "Monday", "start_time" => "07:30", "end_time" => "08:30"]
        ]
    ]
];
$overlapRejected = false;
try {
    normalize_section_subjects($overlap, 1, true);
} catch (InvalidArgumentException) {
    $overlapRejected = true;
}
assert_shs_timetable($overlapRejected, "Same-section overlapping intervals must be rejected.");

$backToBack = [
    [
        "subject_name" => "Mathematics",
        "schedules" => [
            ["day" => "Monday", "start_time" => "07:00", "end_time" => "08:00"],
            ["day" => "Monday", "start_time" => "08:00", "end_time" => "09:00"]
        ]
    ]
];
assert_shs_timetable(
    normalize_section_subjects($backToBack, 1, true)[0]["schedules"][1]["start_time"] === "08:00:00",
    "Back-to-back schedules must be allowed."
);

$schoolSettings = [
    "class_start" => "07:00:00",
    "class_end" => "17:00:00",
    "break_enabled" => "Yes",
    "break_start" => "12:00:00",
    "break_duration" => 60
];
validate_section_timetable_school_bounds(
    normalize_section_subjects([
        [
            "subject_name" => "Mathematics",
            "schedules" => [
                ["day" => "Monday", "start_time" => "11:00", "end_time" => "12:00"],
                ["day" => "Monday", "start_time" => "13:00", "end_time" => "14:00"]
            ]
        ]
    ], 1, true),
    $schoolSettings
);
$breakOverlapRejected = false;
try {
    validate_section_timetable_school_bounds(
        normalize_section_subjects([
            [
                "subject_name" => "Mathematics",
                "schedules" => [
                    ["day" => "Monday", "start_time" => "12:30", "end_time" => "13:30"]
                ]
            ]
        ], 1, true),
        $schoolSettings
    );
} catch (InvalidArgumentException) {
    $breakOverlapRejected = true;
}
assert_shs_timetable(
    $breakOverlapRejected,
    "Manual schedules must reject overlap with configured break periods."
);
$outsideHoursRejected = false;
try {
    validate_section_timetable_school_bounds(
        normalize_section_subjects([
            [
                "subject_name" => "Mathematics",
                "schedules" => [
                    ["day" => "Monday", "start_time" => "06:30", "end_time" => "07:30"]
                ]
            ]
        ], 1, true),
        $schoolSettings
    );
} catch (InvalidArgumentException) {
    $outsideHoursRejected = true;
}
assert_shs_timetable(
    $outsideHoursRejected,
    "Manual schedules must reject ranges outside school hours."
);

$invalidRangeRejected = false;
try {
    normalize_section_subjects([
        [
            "subject_name" => "Mathematics",
            "schedules" => [
                ["day" => "Monday", "start_time" => "09:00", "end_time" => "09:00"]
            ]
        ]
    ], 1, true);
} catch (InvalidArgumentException) {
    $invalidRangeRejected = true;
}
assert_shs_timetable($invalidRangeRejected, "Invalid start/end ranges must be rejected.");

$insufficientRejected = false;
try {
    generate_grade_timetable_periods(
        shs_config(11, ["Monday"], "08:00"),
        [$core]
    );
} catch (InvalidArgumentException) {
    $insufficientRejected = true;
}
assert_shs_timetable(
    $insufficientRejected,
    "A schedule that cannot satisfy the required instructional time must be rejected."
);

$jhsConfig = [
    "grade_level" => 7,
    "schedule_type" => "whole_day",
    "class_start" => "07:00:00",
    "class_end" => "09:00:00",
    "total_subjects" => 2,
    "selected_days" => "Monday",
    "term_weeks" => null,
    "breaks" => []
];
$jhsPeriods = generate_grade_timetable_periods(
    $jhsConfig,
    [
        ["subject_name" => "Mathematics", "display_order" => 1],
        ["subject_name" => "English", "display_order" => 2]
    ]
);
assert_shs_timetable(
    count($jhsPeriods) === 2
        && grade_timetable_minutes($jhsPeriods[0]["end_time"])
            - grade_timetable_minutes($jhsPeriods[0]["start_time"]) === 60
        && grade_timetable_minutes($jhsPeriods[1]["end_time"])
            - grade_timetable_minutes($jhsPeriods[1]["start_time"]) === 60,
    "JHS timetable behavior must retain equal period allocation."
);

$legacyShs = normalize_grade_timetable_subjects(
    [
        [
            "subject_name" => "Legacy Subject",
            "display_order" => 1,
            "curriculum_type" => GRADE_TIMETABLE_CURRICULUM_LEGACY_SHS
        ]
    ],
    1,
    11
)[0];
$legacyConfig = [
    "grade_level" => 11,
    "schedule_type" => "whole_day",
    "class_start" => "07:00:00",
    "class_end" => "08:00:00",
    "total_subjects" => 1,
    "selected_days" => "Monday",
    "term_weeks" => null,
    "breaks" => []
];
assert_shs_timetable(
    count(generate_grade_timetable_periods($legacyConfig, [$legacyShs])) === 1,
    "Legacy SHS records must retain the existing period behavior."
);

$migration = file_get_contents(__DIR__ . "/../migrations/20261212_shs_timetable_subject_requirements.sql");
$updateSource = file_get_contents(__DIR__ . "/../staff/update_timetable.php");
assert_shs_timetable(
    is_string($migration)
        && strpos($migration, "term_weeks DECIMAL(4,1) DEFAULT NULL") !== false
        && strpos($migration, "curriculum_type VARCHAR(32) DEFAULT NULL") !== false
        && strpos($migration, "duration_minutes INTEGER DEFAULT NULL") !== false
        && strpos($migration, "required_hours DECIMAL(6,2) DEFAULT NULL") !== false,
    "The migration must add nullable timetable metadata so existing records remain valid."
);
assert_shs_timetable(
    is_string($updateSource)
        && strpos($updateSource, "replace_section_timetable_schedules(") !== false
        && strpos($updateSource, '$conn->begin_transaction()') !== false
        && strpos($updateSource, "term_weeks") !== false,
    "Manual timetable edits must use transaction-safe interval validation."
);

echo "SHS timetable instructional-hour and conflict tests passed.\n";
