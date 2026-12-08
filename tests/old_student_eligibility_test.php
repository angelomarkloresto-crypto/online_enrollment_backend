<?php

require_once __DIR__ . "/../config/enrollment_periods.php";

function assert_old_student_eligibility(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function online_old_student_eligibility(
    array $period,
    array $history,
    int $grade,
    ?string $semester
): array {
    return enrollment_period_eligibility($period, $history, $grade, $semester, "Old", true);
}

function online_continuing_student_eligibility(
    array $period,
    array $history,
    int $grade,
    ?string $semester,
    string $studentType
): array {
    return enrollment_period_eligibility($period, $history, $grade, $semester, $studentType, true);
}

$allGradePeriod = [
    "school_year" => "2026-2027",
    "coverage" => "all_grade_levels",
    "status" => "Open"
];
$secondSemesterPeriod = [
    "school_year" => "2026-2027",
    "coverage" => "shs_second_semester",
    "status" => "Open"
];
$nextSchoolYearPeriod = [
    "enrollment_period_id" => 20272028,
    "school_year" => "2027-2028",
    "coverage" => "all_grade_levels",
    "status" => "Open"
];
$priorSchoolYearGradeSeven = [[
    "enrollment_period_id" => 20262027,
    "school_year" => "2026-2027",
    "grade_level" => 7,
    "semester" => null,
    "enrollment_status" => "Approved"
]];
$nextSchoolYearOptions = enrollment_period_eligible_options(
    $nextSchoolYearPeriod,
    $priorSchoolYearGradeSeven,
    "Old",
    true
);
assert_old_student_eligibility(
    array_map(
        static fn(array $option): array => [$option["grade_level"], $option["semester"]],
        $nextSchoolYearOptions["options"]
    ) === [[8, null]]
        && online_old_student_eligibility(
            $nextSchoolYearPeriod,
            $priorSchoolYearGradeSeven,
            8,
            null
        )["eligible"]
        && !online_old_student_eligibility(
            $nextSchoolYearPeriod,
            $priorSchoolYearGradeSeven,
            9,
            null
        )["eligible"],
    "An Old student approved for Grade 7 in 2026-2027 may enroll in Grade 8, but not skip to Grade 9, in 2027-2028."
);

foreach ([[8, null], [9, null], [10, null], [11, "1st sem"], [12, "1st sem"]] as [$grade, $semester]) {
    $result = online_old_student_eligibility($allGradePeriod, [], $grade, $semester);
    assert_old_student_eligibility(
        $result["eligible"]
            && $result["grade_level"] === $grade
            && $result["semester"] === $semester,
        "An Old student without in-system history must be able to apply for Grade " . $grade . "."
    );
}

assert_old_student_eligibility(
    !online_old_student_eligibility($allGradePeriod, [], 7, null)["eligible"],
    "Old students must never be eligible for Grade 7, even with empty internal history."
);

$priorGradeSixApproved = [[
    "school_year" => "2025-2026",
    "grade_level" => 6,
    "semester" => null,
    "enrollment_status" => "Approved"
]];
$priorGradeSixRejected = [[
    "school_year" => "2025-2026",
    "grade_level" => 6,
    "semester" => null,
    "enrollment_status" => "Rejected"
]];
assert_old_student_eligibility(
    !online_old_student_eligibility($allGradePeriod, $priorGradeSixApproved, 7, null)["eligible"]
        && !online_old_student_eligibility($allGradePeriod, $priorGradeSixRejected, 7, null)["eligible"],
    "Old Grade 7 must be rejected before progression for approved or rejected Grade 6 history."
);
$oldOptionsWithGradeSixHistory = enrollment_period_eligible_options(
    $allGradePeriod,
    $priorGradeSixApproved,
    "Old",
    true
);
assert_old_student_eligibility(
    !in_array(
        7,
        array_column($oldOptionsWithGradeSixHistory["options"], "grade_level"),
        true
    ),
    "Old period-list options must never include Grade 7 when approved history exists."
);

foreach ([[11, "2nd sem"], [12, "2nd sem"]] as [$grade, $semester]) {
    $result = online_old_student_eligibility(
        $secondSemesterPeriod,
        [],
        $grade,
        $semester
    );
    assert_old_student_eligibility(
        $result["eligible"] && $result["grade_level"] === $grade,
        "An Old student without in-system first-semester history must be able to apply for Grade "
            . $grade . " second semester."
    );
}

assert_old_student_eligibility(
    !online_old_student_eligibility($allGradePeriod, [], 13, "1st sem")["eligible"]
        && !online_old_student_eligibility($allGradePeriod, [], 7, null)["eligible"]
        && !online_old_student_eligibility($allGradePeriod, [], 11, "2nd sem")["eligible"]
        && !online_old_student_eligibility($allGradePeriod, [], 8, "1st sem")["eligible"]
        && !online_old_student_eligibility($secondSemesterPeriod, [], 10, "2nd sem")["eligible"]
        && !online_old_student_eligibility($secondSemesterPeriod, [], 11, "1st sem")["eligible"]
        && !enrollment_period_eligibility($allGradePeriod, [], 11, "1st sem", "Old")["eligible"],
    "The no-history allowance must retain grade and semester validation."
);

foreach ([
    [$allGradePeriod, [[7, null], [8, null], [9, null], [10, null], [11, "1st sem"], [12, "1st sem"]]],
    [$secondSemesterPeriod, [[11, "2nd sem"], [12, "2nd sem"]]]
] as [$period, $expectedOptions]) {
    $listedOptions = enrollment_period_eligible_options($period, [], "Returning", true);
    assert_old_student_eligibility(
        $listedOptions["eligible"]
            && array_map(
                static fn(array $option): array => [$option["grade_level"], $option["semester"]],
                $listedOptions["options"]
            ) === $expectedOptions,
        "Returning period-list options must include only grade and semester choices allowed by the active period."
    );
    foreach ($listedOptions["options"] as $option) {
        assert_old_student_eligibility(
            online_continuing_student_eligibility(
                $period,
                [],
                $option["grade_level"],
                $option["semester"],
                "Returning"
            )["eligible"],
            "Every Returning option displayed by the period list must pass submission eligibility."
        );
    }
}

$oldListedOptions = enrollment_period_eligible_options($allGradePeriod, [], "Old", true);
$oldSecondSemesterOptions = enrollment_period_eligible_options($secondSemesterPeriod, [], "Old", true);
$validStudentTypeLabels = [
    "New" => "New",
    "New Student" => "New",
    "Old" => "Old",
    "Old Student" => "Old",
    "Returning" => "Returning",
    "Returning Student" => "Returning"
];
foreach ($validStudentTypeLabels as $label => $expectedType) {
    assert_old_student_eligibility(
        enrollment_period_normalize_student_type($label) === $expectedType,
        "The valid student type label " . $label . " must normalize to " . $expectedType . "."
    );
}
foreach ([
    [" nEw ", "New"],
    [" NEW STUDENT ", "New"],
    ["oLd", "Old"],
    [" OLD STUDENT ", "Old"],
    ["rEtUrNiNg", "Returning"],
    [" RETURNING STUDENT ", "Returning"]
] as [$label, $expectedType]) {
    assert_old_student_eligibility(
        enrollment_period_normalize_student_type($label) === $expectedType,
        "Trimmed case-insensitive label " . $label . " must normalize exactly."
    );
}
foreach ([
    "Not New",
    "Not Old",
    "Not Returning",
    "New Applicant",
    "Old Returning",
    "",
    "Transfer Student",
    null
] as $invalidStudentType) {
    assert_old_student_eligibility(
        enrollment_period_normalize_student_type($invalidStudentType) === null,
        "Invalid student type labels must return null."
    );
}
assert_old_student_eligibility(
    array_map(
        static fn(array $option): array => [$option["grade_level"], $option["semester"]],
        $oldListedOptions["options"]
    ) === [[8, null], [9, null], [10, null], [11, "1st sem"], [12, "1st sem"]]
        && array_map(
            static fn(array $option): array => [$option["grade_level"], $option["semester"]],
            $oldSecondSemesterOptions["options"]
        ) === [[11, "2nd sem"], [12, "2nd sem"]]
        && enrollment_period_normalize_student_type("Old") === "Old"
        && enrollment_period_normalize_student_type("Returning") === "Returning"
        && !enrollment_period_is_continuing_student("New"),
    "Old and Returning share the no-history continuation policy while retaining their grade ranges and New classification."
);
foreach (array_merge($oldListedOptions["options"], $oldSecondSemesterOptions["options"]) as $option) {
    $period = in_array($option["semester"], ["2nd sem"], true)
        ? $secondSemesterPeriod
        : $allGradePeriod;
    assert_old_student_eligibility(
        online_continuing_student_eligibility(
            $period,
            [],
            $option["grade_level"],
            $option["semester"],
            "Old"
        )["eligible"],
        "Every Old option displayed by the period list must pass submission eligibility."
    );
}

$priorGradeSeven = [[
    "school_year" => "2025-2026",
    "grade_level" => 7,
    "semester" => null,
    "enrollment_status" => "Approved"
]];
assert_old_student_eligibility(
    online_old_student_eligibility($allGradePeriod, $priorGradeSeven, 8, null)["eligible"]
        && !online_old_student_eligibility($allGradePeriod, $priorGradeSeven, 9, null)["eligible"],
    "Reliable JHS history must permit the next grade and reject grade skipping."
);
assert_old_student_eligibility(
    online_old_student_eligibility($allGradePeriod, $priorGradeSeven, 8, null)["eligible"],
    "An Old student with approved Grade 7 history must be allowed to progress to Grade 8."
);
assert_old_student_eligibility(
    online_continuing_student_eligibility($allGradePeriod, $priorGradeSeven, 8, null, "Returning")["eligible"]
        && !online_continuing_student_eligibility($allGradePeriod, $priorGradeSeven, 9, null, "Returning")["eligible"],
    "Returning students with reliable history must retain the existing progression check."
);

$priorGradeEleven = [[
    "school_year" => "2025-2026",
    "grade_level" => 11,
    "semester" => "1st sem",
    "enrollment_status" => "Approved"
]];
assert_old_student_eligibility(
    online_old_student_eligibility($allGradePeriod, $priorGradeEleven, 12, "1st sem")["eligible"]
        && !online_old_student_eligibility($allGradePeriod, $priorGradeEleven, 12, "2nd sem")["eligible"],
    "Reliable SHS history must permit grade progression only with the active first-semester term."
);

$currentGradeElevenFirstSemester = [[
    "school_year" => "2026-2027",
    "grade_level" => 11,
    "semester" => "1st sem",
    "enrollment_status" => "Approved"
]];
$currentGradeTwelveFirstSemester = [[
    "school_year" => "2026-2027",
    "grade_level" => 12,
    "semester" => "1st sem",
    "enrollment_status" => "Approved"
]];
assert_old_student_eligibility(
    online_old_student_eligibility(
        $secondSemesterPeriod,
        $currentGradeElevenFirstSemester,
        11,
        "2nd sem"
    )["eligible"]
        && online_old_student_eligibility(
            $secondSemesterPeriod,
            $currentGradeTwelveFirstSemester,
            12,
            "2nd sem"
        )["eligible"]
        && !online_old_student_eligibility(
            $secondSemesterPeriod,
            $currentGradeElevenFirstSemester,
            12,
            "2nd sem"
        )["eligible"],
    "Reliable SHS first-semester history must allow only the same grade in second semester."
);

$conflictingPreviousGrades = $priorGradeSeven;
$conflictingPreviousGrades[] = [
    "school_year" => "2025-2026",
    "grade_level" => 8,
    "semester" => null,
    "enrollment_status" => "Approved"
];
$olderIncompleteHistory = [[
    "school_year" => "2024-2025",
    "grade_level" => 10,
    "semester" => null,
    "enrollment_status" => "Approved"
]];
$olderRejectedHistory = [[
    "school_year" => "2024-2025",
    "grade_level" => 10,
    "semester" => null,
    "enrollment_status" => "Rejected"
]];
$olderPendingHistory = [[
    "school_year" => "2024-2025",
    "grade_level" => 10,
    "semester" => null,
    "enrollment_status" => "Pending"
]];
assert_old_student_eligibility(
    !online_old_student_eligibility(
        $allGradePeriod,
        $conflictingPreviousGrades,
        9,
        null
    )["eligible"]
        && strpos(
            online_old_student_eligibility(
                $allGradePeriod,
                $olderIncompleteHistory,
                11,
                "1st sem"
            )["reason"],
            "Admin review"
        ) !== false
        && !online_old_student_eligibility(
            $allGradePeriod,
            $olderRejectedHistory,
            11,
            "1st sem"
        )["eligible"]
        && !online_old_student_eligibility(
            $allGradePeriod,
            $olderRejectedHistory,
            7,
            null
        )["eligible"]
        && !online_old_student_eligibility(
            $allGradePeriod,
            $olderPendingHistory,
            7,
            null
        )["eligible"]
        && strpos(
            online_continuing_student_eligibility(
                $allGradePeriod,
                $olderRejectedHistory,
                7,
                null,
                "Returning"
            )["reason"],
            "Admin review"
        ) !== false
        && strpos(
            online_continuing_student_eligibility(
                $allGradePeriod,
                $olderPendingHistory,
                7,
                null,
                "Returning"
            )["reason"],
            "Admin review"
        ) !== false,
    "Conflicting or incomplete records from another school year must not be treated as no history."
);

$sameYearRejectedAttempt = [[
    "school_year" => "2026-2027",
    "grade_level" => 11,
    "semester" => "1st sem",
    "enrollment_status" => "Rejected"
]];
assert_old_student_eligibility(
    online_old_student_eligibility(
        $allGradePeriod,
        $sameYearRejectedAttempt,
        11,
        "1st sem"
    )["eligible"],
    "A rejected current-year application remains resubmittable without approved progression history."
);

$rejectedResubmissionPeriod = $allGradePeriod;
$rejectedResubmissionPeriod["enrollment_period_id"] = 77;
$sameYearRejectedGradeEight = [[
    "enrollment_period_id" => 77,
    "school_year" => "2026-2027",
    "grade_level" => 8,
    "semester" => null,
    "enrollment_status" => "Rejected"
]];
assert_old_student_eligibility(
    online_continuing_student_eligibility(
        $rejectedResubmissionPeriod,
        $sameYearRejectedGradeEight,
        8,
        null,
        "Returning"
    )["eligible"]
        && !online_continuing_student_eligibility(
            $rejectedResubmissionPeriod,
            $sameYearRejectedGradeEight,
            9,
            null,
            "Returning"
        )["eligible"]
        && !online_continuing_student_eligibility(
            $rejectedResubmissionPeriod,
            $sameYearRejectedGradeEight,
            7,
            null,
            "Returning"
        )["eligible"],
    "A Returning student may resubmit a same-period rejected Grade 8 application only for Grade 8."
);
$rejectedGradeEightOptions = enrollment_period_eligible_options(
    $rejectedResubmissionPeriod,
    $sameYearRejectedGradeEight,
    "Returning",
    true
);
assert_old_student_eligibility(
    array_map(
        static fn(array $option): array => [$option["grade_level"], $option["semester"]],
        $rejectedGradeEightOptions["options"]
    ) === [[8, null]],
    "A rejected period must list only the original grade and semester as resubmission options."
);

$pendingCurrentGrade = [[
    "school_year" => "2026-2027",
    "grade_level" => 11,
    "semester" => "1st sem",
    "enrollment_status" => "Pending"
]];
assert_old_student_eligibility(
    !online_old_student_eligibility(
        $allGradePeriod,
        $pendingCurrentGrade,
        11,
        "1st sem"
    )["eligible"],
    "A pending application must continue to block a duplicate term."
);

assert_old_student_eligibility(
    enrollment_period_eligibility($allGradePeriod, [], 7, null, "New")["eligible"]
        && enrollment_period_eligibility($allGradePeriod, [], 11, "1st sem", "New")["eligible"]
        && !enrollment_period_eligibility($allGradePeriod, [], 12, "1st sem", "New")["eligible"]
        && !enrollment_period_eligibility($secondSemesterPeriod, [], 11, "2nd sem", "New")["eligible"],
    "Existing New Student first-grade and SHS-entry rules must remain unchanged."
);

$newStudentAliases = ["New", "New Student"];
foreach ($newStudentAliases as $studentTypeAlias) {
    $normalizedType = enrollment_period_normalize_student_type($studentTypeAlias);
    $newAliasOptions = enrollment_period_eligible_options(
        $allGradePeriod,
        [],
        $normalizedType,
        true
    );
    assert_old_student_eligibility(
        $normalizedType === "New"
            && array_map(
                static fn(array $option): array => [$option["grade_level"], $option["semester"]],
                $newAliasOptions["options"]
            ) === [[7, null], [11, "1st sem"]],
        $studentTypeAlias . " must expose the same valid New Student period-list options."
    );
    foreach ($newAliasOptions["options"] as $option) {
        assert_old_student_eligibility(
            enrollment_period_eligibility(
                $allGradePeriod,
                [],
                $option["grade_level"],
                $option["semester"],
                $normalizedType,
                true
            )["eligible"],
            $studentTypeAlias . " period-list options must be accepted by New Student submission eligibility."
        );
    }
}

$newListedOptions = enrollment_period_eligible_options($allGradePeriod, [], "New", true);
assert_old_student_eligibility(
    array_map(
        static fn(array $option): array => [$option["grade_level"], $option["semester"]],
        $newListedOptions["options"]
    ) === [[7, null], [11, "1st sem"]],
    "New Student period-list options must include every grade and semester accepted by submission."
);
foreach ($newListedOptions["options"] as $option) {
    assert_old_student_eligibility(
        enrollment_period_eligibility(
            $allGradePeriod,
            [],
            $option["grade_level"],
            $option["semester"],
            "New",
            true
        )["eligible"],
        "Every New Student period-list option must pass submission eligibility."
    );
}

$closedPeriod = $allGradePeriod;
$closedPeriod["status"] = "Closed";
$closedSecondSemester = $secondSemesterPeriod;
$closedSecondSemester["status"] = "Closed";
assert_old_student_eligibility(
    !enrollment_period_date_is_open($closedPeriod)
        && !enrollment_period_date_is_open($closedSecondSemester)
        && !enrollment_period_eligible_options($closedPeriod, [], "Returning", true)["eligible"]
        && enrollment_period_submission_semester($allGradePeriod, 11) === "1st sem"
        && enrollment_period_submission_semester($secondSemesterPeriod, 11) === "2nd sem",
    "The no-history rule must not alter period status or period-derived semester checks."
);

$submissionSource = file_get_contents(__DIR__ . "/../student/submit_enrollment.php");
$periodListSource = file_get_contents(__DIR__ . "/../student/get_enrollment_periods.php");
$approvalSource = file_get_contents(__DIR__ . "/../staff/approve_enrollment.php");
$periodListInvalidTypePosition = strpos($periodListSource, 'if ($studentType === null)');
$periodListOptionsPosition = strpos($periodListSource, 'enrollment_period_eligible_options(');
$submissionInvalidTypePosition = strpos($submissionSource, 'if ($studentType === null)');
$submissionInvalidStatusPosition = strpos(
    $submissionSource,
    'http_response_code(400);',
    $submissionInvalidTypePosition
);
$periodListInvalidStatusPosition = strpos(
    $periodListSource,
    'http_response_code(400);',
    $periodListInvalidTypePosition
);
assert_old_student_eligibility(
    is_string($submissionSource)
        && is_string($periodListSource)
        && is_string($approvalSource)
        && strpos(
            $submissionSource,
            '$studentType = enrollment_period_normalize_student_type($studentTypeRaw);'
        ) !== false
        && strpos($submissionSource, 'if ($studentType === null)') !== false
        && strpos($submissionSource, '"message" => "Invalid student type."') !== false
        && $submissionInvalidTypePosition !== false
        && $submissionInvalidStatusPosition !== false
        && $submissionInvalidTypePosition < $submissionInvalidStatusPosition
        && strpos(
            $submissionSource,
            '$studentType,' . PHP_EOL . '        true' . PHP_EOL . '    );'
        ) !== false
        && strpos($submissionSource, '$studentTypeRaw === "New"') === false
        && strpos(
            file_get_contents(__DIR__ . "/../config/enrollment_periods.php"),
            'SELECT enrollment_period_id, school_year, grade_level, semester, enrollment_status'
        ) !== false
        && strpos($submissionSource, '$schoolYear = (string)$period["school_year"];') !== false
        && strpos($submissionSource, '$data["school_year"]') === false
        && strpos($submissionSource, '$semester = enrollment_period_submission_semester($period, $gradeLevel);') !== false
        && strpos($submissionSource, 'if (!enrollment_period_date_is_open($period))') !== false
        && strpos($periodListSource, '$_GET["student_type"]') !== false
        && strpos($periodListSource, 'if ($studentType === null)') !== false
        && strpos($periodListSource, '"message" => "Invalid student type."') !== false
        && $periodListInvalidStatusPosition !== false
        && $periodListInvalidTypePosition < $periodListInvalidStatusPosition
        && $periodListInvalidTypePosition !== false
        && $periodListOptionsPosition !== false
        && $periodListInvalidTypePosition < $periodListOptionsPosition
        && strpos($periodListSource, 'enrollment_period_eligible_options(') !== false
        && strpos($periodListSource, '$period["eligible_options"] = $eligibleResult["options"];') !== false,
    "Period listing and submission must reject invalid student types and share normalized eligibility."
);
$eligibilityPosition = strpos($submissionSource, "check_student_period_eligibility(");
$submissionNormalizePosition = strpos(
    $submissionSource,
    '$studentType = enrollment_period_normalize_student_type($studentTypeRaw);'
);
$submissionInvalidTypePosition = strpos($submissionSource, 'if ($studentType === null)');
$enrollmentInsertPosition = strpos($submissionSource, "INSERT INTO enrollments");
assert_old_student_eligibility(
    $eligibilityPosition !== false
        && $submissionNormalizePosition !== false
        && $submissionInvalidTypePosition !== false
        && $submissionNormalizePosition < $submissionInvalidTypePosition
        && $submissionInvalidTypePosition < $eligibilityPosition
        && $enrollmentInsertPosition !== false
        && $eligibilityPosition < $enrollmentInsertPosition
        && strpos($submissionSource, "'Completed', 'Pending'") !== false
        && strpos($submissionSource, '"enrollment_status" => "Pending"') !== false
        && strpos($submissionSource, 'if ($configuration["required"])') !== false
        && strpos($submissionSource, "ocr_enrollment_requirement_fields(\$gradeLevel)") !== false
        && strpos($submissionSource, "INSERT INTO requirements") !== false
        && strpos($submissionSource, 'in_array($previousAttempt["enrollment_status"], ["Pending", "Approved"], true)') !== false
        && strpos($submissionSource, 'catch (DomainException $exception)') !== false
        && strpos($submissionSource, 'http_response_code(409);') !== false,
    "Eligible submissions must retain required documents, duplicate checks, and Pending approval status."
);
assert_old_student_eligibility(
    strpos($approvalSource, "SET enrollment_status = 'Approved'") !== false
        && strpos($approvalSource, "WHERE enrollment_id = ? AND enrollment_status = 'Pending'") !== false,
    "Staff approval must remain a separate action on pending enrollments."
);

echo "Old Student eligibility regression tests passed.\n";
