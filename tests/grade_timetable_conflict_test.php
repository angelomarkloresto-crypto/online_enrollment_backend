<?php

require_once __DIR__ . "/../config/grade_timetable.php";

function assert_grade_conflict(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$registry = [];
grade_timetable_register_assignment(
    $registry,
    "Monday",
    "Mathematics",
    "07:00:00",
    "08:00:00",
    101
);

assert_grade_conflict(
    grade_timetable_assignment_conflicts(
        $registry,
        "Monday",
        "Mathematics",
        "07:00:00",
        "08:00:00",
        102
    ),
    "Same subject and identical time across sections must conflict."
);

assert_grade_conflict(
    grade_timetable_assignment_conflicts(
        $registry,
        "Monday",
        "Mathematics",
        "07:30:00",
        "08:30:00",
        102
    ),
    "Same subject and partially overlapping time across sections must conflict."
);

assert_grade_conflict(
    !grade_timetable_assignment_conflicts(
        $registry,
        "Monday",
        "English",
        "07:00:00",
        "08:00:00",
        102
    ),
    "Different subjects at the same time across sections must be allowed."
);

assert_grade_conflict(
    !grade_timetable_assignment_conflicts(
        $registry,
        "Monday",
        "Mathematics",
        "08:00:00",
        "09:00:00",
        102
    ),
    "Adjacent or non-overlapping time slots must be allowed."
);

assert_grade_conflict(
    !grade_timetable_assignment_conflicts(
        [],
        "Monday",
        "Mathematics",
        "07:00:00",
        "08:00:00",
        201
    ),
    "Same subject in a different grade must be independent when no shared constraint is registered."
);

$periods = [
    ["subject_name" => "Mathematics", "display_order" => 1, "start_time" => "07:00:00", "end_time" => "08:00:00"],
    ["subject_name" => "English", "display_order" => 2, "start_time" => "08:00:00", "end_time" => "09:00:00"],
    ["subject_name" => "Science", "display_order" => 3, "start_time" => "09:00:00", "end_time" => "10:00:00"]
];

$batchRegistry = [];
$sectionAssignments = [];
foreach ([101, 102, 103] as $sectionIndex => $sectionId) {
    $candidate = grade_timetable_find_nonconflicting_periods(
        $periods,
        $batchRegistry,
        "Monday",
        $sectionId,
        $sectionIndex
    );
    assert_grade_conflict(
        $candidate !== null,
        "Three batch sections must receive valid same-grade subject permutations."
    );
    $sectionAssignments[$sectionId] = $candidate;
    foreach ($candidate as $period) {
        grade_timetable_register_assignment(
            $batchRegistry,
            "Monday",
            (string)$period["subject_name"],
            (string)$period["start_time"],
            (string)$period["end_time"],
            $sectionId
        );
    }
}

$mathTimes = [];
foreach ($sectionAssignments as $sectionId => $candidate) {
    foreach ($candidate as $period) {
        if ($period["subject_name"] === "Mathematics") {
            $mathTimes[$sectionId] = [
                $period["start_time"],
                $period["end_time"]
            ];
        }
    }
}
assert_grade_conflict(
    count(array_unique(array_map(
        static fn(array $times): string => implode("-", $times),
        $mathTimes
    ))) === 3,
    "Multiple sections in one batch must not assign Mathematics to overlapping times."
);

$fullRegistry = [];
foreach ([101, 102, 103] as $sectionId) {
    foreach ($periods as $period) {
        if ($period["subject_name"] === "Mathematics") {
            grade_timetable_register_assignment(
                $fullRegistry,
                "Monday",
                "Mathematics",
                (string)$period["start_time"],
                (string)$period["end_time"],
                $sectionId
            );
        }
    }
}
$noSlot = grade_timetable_find_nonconflicting_periods(
    [
        ["subject_name" => "Mathematics", "display_order" => 1, "start_time" => "07:00:00", "end_time" => "08:00:00"]
    ],
    [],
    "Monday",
    104,
    0
);
assert_grade_conflict(
    $noSlot !== null,
    "An isolated one-period subject must remain schedulable."
);

$fullOneSlotRegistry = [];
grade_timetable_register_assignment(
    $fullOneSlotRegistry,
    "Monday",
    "Mathematics",
    "07:00:00",
    "08:00:00",
    101
);
assert_grade_conflict(
    grade_timetable_find_nonconflicting_periods(
        [
            ["subject_name" => "Mathematics", "display_order" => 1, "start_time" => "07:00:00", "end_time" => "08:00:00"]
        ],
        $fullOneSlotRegistry,
        "Monday",
        102,
        0
    ) === null,
    "No available slot must be reported by returning no candidate."
);

$applySource = file_get_contents(__DIR__ . "/../config/grade_timetable.php");
$generateSource = file_get_contents(__DIR__ . "/../staff/generate_timetable.php");
assert_grade_conflict(
    is_string($applySource)
        && is_string($generateSource)
        && strpos($applySource, 'newStart < existingEnd && newEnd > existingStart') === false
        && strpos($applySource, 'grade_timetable_find_nonconflicting_periods') !== false
        && strpos($applySource, 'Scheduling conflict: no available time slot') !== false
        && strpos($generateSource, 'apply_grade_timetable_to_sections') !== false,
    "Backend generation must allocate shared conflict-free periods and reject an unavailable batch slot."
);

echo "Grade-level cross-section timetable conflict tests passed.\n";
