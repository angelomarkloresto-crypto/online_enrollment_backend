<?php
require_once __DIR__ . "/../config/enrollment_periods.php";

function assert_period_rule(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: " . $message . PHP_EOL);
        exit(1);
    }
}

$regularPeriod = [
    "school_year" => "2026-2027",
    "coverage" => "all_grade_levels",
    "status" => "Open"
];
$secondSemesterPeriod = [
    "school_year" => "2026-2027",
    "coverage" => "shs_second_semester",
    "status" => "Open"
];
assert_period_rule(
    enrollment_period_submission_semester($regularPeriod, 11) === "1st sem",
    "All-grade Grade 11 submissions use the first semester."
);
assert_period_rule(
    enrollment_period_submission_semester($secondSemesterPeriod, 11) === "2nd sem",
    "SHS second-semester submissions keep their required semester."
);

$result = enrollment_period_eligibility($regularPeriod, [], 7, null);
assert_period_rule($result["eligible"], "A student without approved history may enroll in Grade 7.");
assert_period_rule(
    !enrollment_period_eligibility($regularPeriod, [], 8, null)["eligible"],
    "A student without approved history may not choose a higher grade."
);
assert_period_rule(
    enrollment_period_eligibility($regularPeriod, [], 11, "1st sem", "New")["eligible"],
    "A first-time New student may enter Grade 11 first semester without prior in-system enrollment history."
);
assert_period_rule(
    enrollment_period_eligibility($regularPeriod, [], 11, "1st sem", "Old", true)["eligible"],
    "An Old student without in-system history may submit for Grade 11 first semester."
);
assert_period_rule(
    enrollment_period_eligibility($regularPeriod, [], 11, "1st sem", "Returning", true)["eligible"]
        && enrollment_period_eligibility($regularPeriod, [], 8, null, "Returning", true)["eligible"],
    "A Returning student without in-system history may use the same continuing-student eligibility path."
);
assert_period_rule(
    !enrollment_period_eligibility($regularPeriod, [], 12, "1st sem", "New")["eligible"],
    "A first-time New student cannot skip the Grade 11 entry grade."
);
assert_period_rule(
    !enrollment_period_eligibility($secondSemesterPeriod, [], 11, "2nd sem", "New")["eligible"],
    "A first-time New student cannot enter SHS directly in the second semester."
);
assert_period_rule(
    !enrollment_period_eligibility($regularPeriod, [[
        "school_year" => "2024-2025",
        "grade_level" => 10,
        "semester" => null,
        "enrollment_status" => "Approved"
    ]], 11, "1st sem", "New")["eligible"],
    "A New student with older approved history still requires admin review when the previous-year record is missing."
);

$openGradeSevenPeriod = [
    "enrollment_period_id" => 4,
    "school_year" => "2026-2027",
    "coverage" => "all_grade_levels",
    "semester" => "1st sem",
    "status" => "Open",
    "opens_at" => null,
    "closes_at" => null
];
$gradeSevenEligibility = enrollment_period_eligibility(
    $openGradeSevenPeriod,
    [],
    7,
    enrollment_period_submission_semester($openGradeSevenPeriod, 7)
);
assert_period_rule(
    enrollment_period_date_is_open($openGradeSevenPeriod)
        && $gradeSevenEligibility["eligible"]
        && $gradeSevenEligibility["grade_level"] === 7
        && $gradeSevenEligibility["semester"] === null
        && enrollment_period_submission_semester($openGradeSevenPeriod, 7) === null,
    "An Open 2026-2027 all-grade period with null dates accepts eligible Grade 7 without a semester."
);
assert_period_rule(
    enrollment_period_submission_semester($openGradeSevenPeriod, 7) === null,
    "Grade 7 submission semantics are derived from coverage and grade, not the period's display semester."
);
$submissionSource = file_get_contents(__DIR__ . "/../student/submit_enrollment.php");
assert_period_rule(
    is_string($submissionSource)
        && strpos(
            $submissionSource,
            '$semester = enrollment_period_submission_semester($period, $gradeLevel);'
        ) !== false
        && strpos($submissionSource, '$semesterInput') === false,
    "Final submission derives the semester from server-validated period data instead of rejecting its display label."
);
assert_period_rule(
    is_string($submissionSource)
        && strpos($submissionSource, '$studentType = enrollment_period_normalize_student_type($studentTypeRaw);') !== false
        && strpos($submissionSource, 'if ($studentType === null)') !== false
        && strpos($submissionSource, '"message" => "Invalid student type."') !== false
        && strpos(
            $submissionSource,
            '$studentType,' . PHP_EOL . '        true' . PHP_EOL . '    );'
        ) !== false
        && strpos($submissionSource, '$studentTypeRaw === "New"') === false,
    "Normalized student type reaches the online eligibility rule without raw-string branching."
);
assert_period_rule(
    !enrollment_period_eligibility($openGradeSevenPeriod, [], 8, null)["eligible"],
    "An otherwise open all-grade period rejects an ineligible Grade 8 selection."
);
$closedGradeSevenPeriod = $openGradeSevenPeriod;
$closedGradeSevenPeriod["status"] = "Closed";
assert_period_rule(
    !enrollment_period_date_is_open($closedGradeSevenPeriod),
    "A closed period remains unavailable even when its dates are null."
);

$priorGradeSeven = [[
    "school_year" => "2025-2026",
    "grade_level" => 7,
    "semester" => null,
    "enrollment_status" => "Approved"
]];
$result = enrollment_period_eligibility($regularPeriod, $priorGradeSeven, 8, null);
assert_period_rule($result["eligible"], "Approved Grade 7 advances to Grade 8.");
assert_period_rule(
    !enrollment_period_eligibility($regularPeriod, $priorGradeSeven, 9, null)["eligible"],
    "Approved Grade 7 does not allow skipping to Grade 9."
);
for ($previousGrade = 8; $previousGrade <= 11; $previousGrade++) {
    $previousEnrollment = [[
        "school_year" => "2025-2026",
        "grade_level" => $previousGrade,
        "semester" => $previousGrade >= 11 ? "1st sem" : null,
        "enrollment_status" => "Approved"
    ]];
    $nextGrade = $previousGrade + 1;
    $nextSemester = $nextGrade >= 11 ? "1st sem" : null;
    assert_period_rule(
        enrollment_period_eligibility($regularPeriod, $previousEnrollment, $nextGrade, $nextSemester)["eligible"],
        "Approved Grade " . $previousGrade . " advances only to Grade " . $nextGrade . "."
    );
}
$approvedGradeTwelve = [[
    "school_year" => "2025-2026",
    "grade_level" => 12,
    "semester" => "1st sem",
    "enrollment_status" => "Approved"
]];
assert_period_rule(
    !enrollment_period_eligibility($regularPeriod, $approvedGradeTwelve, 12, "1st sem")["eligible"],
    "Grade 12 has no next grade level."
);

$pendingGradeSeven = [[
    "school_year" => "2025-2026",
    "grade_level" => 7,
    "semester" => null,
    "enrollment_status" => "Pending"
]];
assert_period_rule(
    enrollment_period_eligibility($regularPeriod, $pendingGradeSeven, 7, null)["eligible"],
    "Pending history does not count as an approved promotion record."
);

$rejectedGradeSeven = [[
    "school_year" => "2026-2027",
    "grade_level" => 7,
    "semester" => null,
    "enrollment_status" => "Rejected"
]];
assert_period_rule(
    enrollment_period_eligibility($regularPeriod, $rejectedGradeSeven, 7, null)["eligible"],
    "A rejected attempt may be resubmitted while the period is open."
);

$pendingCurrentGradeSeven = [[
    "school_year" => "2026-2027",
    "grade_level" => 7,
    "semester" => null,
    "enrollment_status" => "Pending"
]];
assert_period_rule(
    !enrollment_period_eligibility($regularPeriod, $pendingCurrentGradeSeven, 7, null)["eligible"],
    "An active application for the same school-year term blocks a duplicate."
);
$pendingNewGradeEleven = [[
    "school_year" => "2026-2027",
    "grade_level" => 11,
    "semester" => "1st sem",
    "enrollment_status" => "Pending"
]];
assert_period_rule(
    !enrollment_period_eligibility($regularPeriod, $pendingNewGradeEleven, 11, "1st sem", "New")["eligible"],
    "A pending New Grade 11 application blocks another first-semester attempt."
);

$olderApproval = [[
    "school_year" => "2024-2025",
    "grade_level" => 7,
    "semester" => null,
    "enrollment_status" => "Approved"
]];
assert_period_rule(
    !enrollment_period_eligibility($regularPeriod, $olderApproval, 8, null)["eligible"],
    "A missing immediately previous school-year approval requires Admin review."
);

$conflictingPreviousGrades = $priorGradeSeven;
$conflictingPreviousGrades[] = [
    "school_year" => "2025-2026",
    "grade_level" => 8,
    "semester" => null,
    "enrollment_status" => "Approved"
];
assert_period_rule(
    !enrollment_period_eligibility($regularPeriod, $conflictingPreviousGrades, 9, null)["eligible"],
    "Conflicting approved grades require Admin review."
);

$firstSemesterGradeEleven = [[
    "school_year" => "2026-2027",
    "grade_level" => 11,
    "semester" => "1st sem",
    "enrollment_status" => "Approved"
]];
assert_period_rule(
    enrollment_period_eligibility($secondSemesterPeriod, $firstSemesterGradeEleven, 11, "2nd sem")["eligible"],
    "Approved Grade 11 first semester permits Grade 11 second semester."
);
assert_period_rule(
    !enrollment_period_eligibility($secondSemesterPeriod, $firstSemesterGradeEleven, 12, "2nd sem")["eligible"],
    "Second-semester eligibility keeps the same grade level."
);
assert_period_rule(
    !enrollment_period_eligibility($secondSemesterPeriod, $firstSemesterGradeEleven, 11, "1st sem")["eligible"],
    "Second-semester periods reject first-semester submissions."
);

$firstSemesterGradeTwelve = [[
    "school_year" => "2026-2027",
    "grade_level" => 12,
    "semester" => "1st sem",
    "enrollment_status" => "Approved"
]];
assert_period_rule(
    enrollment_period_eligibility($secondSemesterPeriod, $firstSemesterGradeTwelve, 12, "2nd sem")["eligible"],
    "Approved Grade 12 first semester permits Grade 12 second semester."
);
assert_period_rule(
    !enrollment_period_eligibility($secondSemesterPeriod, [], 11, "2nd sem")["eligible"],
    "An SHS second-semester application without a qualifying first semester is rejected."
);
assert_period_rule(
    !enrollment_period_eligibility($secondSemesterPeriod, [[
        "school_year" => "2026-2027",
        "grade_level" => 10,
        "semester" => "1st sem",
        "enrollment_status" => "Approved"
    ]], 10, "2nd sem")["eligible"],
    "Junior High School students cannot enroll in an SHS second-semester period."
);

$rejectedSecondSemester = $firstSemesterGradeEleven;
$rejectedSecondSemester[] = [
    "school_year" => "2026-2027",
    "grade_level" => 11,
    "semester" => "2nd sem",
    "enrollment_status" => "Rejected"
];
assert_period_rule(
    enrollment_period_eligibility($secondSemesterPeriod, $rejectedSecondSemester, 11, "2nd sem")["eligible"],
    "A rejected SHS second-semester attempt may be resubmitted."
);

$activeSecondSemester = $firstSemesterGradeEleven;
$activeSecondSemester[] = [
    "school_year" => "2026-2027",
    "grade_level" => 11,
    "semester" => "2nd sem",
    "enrollment_status" => "Pending"
];
assert_period_rule(
    !enrollment_period_eligibility($secondSemesterPeriod, $activeSecondSemester, 11, "2nd sem")["eligible"],
    "A pending second-semester application blocks another attempt."
);

assert_period_rule(
    !enrollment_period_date_is_open([
        "status" => "Closed",
        "opens_at" => null,
        "closes_at" => null
    ]),
    "Closed periods reject submissions."
);
assert_period_rule(
    enrollment_period_parse_datetime("2026-11-17T10:30") === "2026-11-17 10:30:00",
    "ISO local date input is parsed in database-compatible format."
);
assert_period_rule(
    enrollment_period_parse_datetime("2026-02-31T10:30") === null,
    "Invalid calendar dates are rejected."
);

echo "Enrollment period eligibility tests passed." . PHP_EOL;
