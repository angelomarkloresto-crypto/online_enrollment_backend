<?php

require_once __DIR__ . "/../config/enrollment_periods.php";
require_once __DIR__ . "/../config/on_site_helpers.php";
require_once __DIR__ . "/../config/ocr_upload.php";

function assert_on_site_enrollment(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$gradeSevenPeriod = [
    "enrollment_period_id" => 4,
    "school_year" => "2026-2027",
    "coverage" => "all_grade_levels",
    "semester" => "1st sem",
    "status" => "Open",
    "opens_at" => null,
    "closes_at" => null
];
$selectedPeriod = on_site_find_eligible_enrollment_period(
    [$gradeSevenPeriod],
    [],
    7
);
assert_on_site_enrollment(
    $selectedPeriod !== null
        && (int)$selectedPeriod["enrollment_period_id"] === 4
        && $selectedPeriod["school_year"] === "2026-2027"
        && $selectedPeriod["submission_semester"] === null,
    "On-Site Grade 7 must select the eligible open all-grade period and derive a null enrollment semester."
);
assert_on_site_enrollment(
    on_site_find_eligible_enrollment_period([$gradeSevenPeriod], [], 8) === null,
    "An open period must not be selected for an ineligible grade."
);
$closedPeriod = $gradeSevenPeriod;
$closedPeriod["status"] = "Closed";
assert_on_site_enrollment(
    on_site_find_eligible_enrollment_period([$closedPeriod], [], 7) === null,
    "A closed period must not be selected."
);
assert_on_site_enrollment(
    on_site_find_eligible_enrollment_period([$gradeSevenPeriod], [], 7, [4]) === null,
    "A period with a pending or approved application must not be selected again."
);

$defaultChecklist = on_site_checklist_values([]);
assert_on_site_enrollment(
    $defaultChecklist === [
        "report_card_front_received" => 0,
        "report_card_back_received" => 0,
        "psa_birth_certificate_received" => 0,
        "good_moral_received" => 0
    ],
    "Saving an On-Site enrollment must leave unconfirmed physical documents unchecked."
);
$receivedChecklist = on_site_checklist_values([
    "report_card_front_received" => "true",
    "report_card_back_received" => "false",
    "good_moral_received" => false
]);
assert_on_site_enrollment(
    $receivedChecklist["report_card_front_received"] === 1
        && $receivedChecklist["report_card_back_received"] === 0
        && $receivedChecklist["good_moral_received"] === 0,
    "Explicit checklist values must be saved as received or not received."
);
try {
    on_site_checklist_values(["good_moral_received" => "not-a-boolean"]);
    throw new RuntimeException("Invalid checklist values must be rejected.");
} catch (InvalidArgumentException $exception) {
    assert_on_site_enrollment(
        strpos($exception->getMessage(), "good_moral_received") !== false,
        "Invalid checklist errors should identify the rejected field."
    );
}

$requirements = ocr_enrollment_requirement_fields(7);
assert_on_site_enrollment(
    $requirements["report_card_front"]["required"]
        && $requirements["report_card_back"]["required"]
        && $requirements["birth_certificate"]["required"]
        && !$requirements["good_moral"]["required"],
    "On-Site checklist handling must preserve required reports and the optional Good Moral requirement."
);

assert_on_site_enrollment(
    on_site_section_matches_strand(
        ["grade_level" => 11, "strand_id" => 6],
        11,
        6
    ),
    "An SHS section assigned to the selected strand is compatible."
);
assert_on_site_enrollment(
    !on_site_section_matches_strand(
        ["grade_level" => 11, "strand_id" => 7],
        11,
        6
    )
        && !on_site_section_matches_strand(
            ["grade_level" => 11, "strand_id" => 6],
            11,
            null
        ),
    "An SHS student must not be assigned to a different or unspecified strand."
);
assert_on_site_enrollment(
    on_site_section_matches_strand(
        ["grade_level" => 7, "strand_id" => null],
        7,
        null
    ),
    "JHS section assignment does not require a selected strand."
);

$endpoint = file_get_contents(__DIR__ . "/../staff/create_on_site_enrollment.php");
assert_on_site_enrollment(is_string($endpoint), "Could not read the On-Site endpoint.");
assert_on_site_enrollment(
    strpos($endpoint, '$data["enrollment_period_id"]') === false
        && strpos($endpoint, '$data["section_id"]') === false
        && strpos($endpoint, "on_site_find_eligible_enrollment_period(") !== false,
    "The endpoint must derive the period and section instead of requiring user-selected IDs."
);
assert_on_site_enrollment(
    strpos($endpoint, "find_heterogeneous_section(\$conn, \$gradeLevel, \$strandId, \$semester, true)") !== false
        && strpos($endpoint, "section_matches_enrollment_semester(") !== false
        && strpos($endpoint, "CAST(? AS BYTEA) IS NOT NULL") !== false,
    "The endpoint must use the existing capacity-aware assignment helper and PostgreSQL-safe email lookup."
);
assert_on_site_enrollment(
    strpos($endpoint, "'Completed', 'Approved', 'on_site'") !== false
        && strpos($endpoint, "SET current_capacity = current_capacity + 1") !== false
        && strpos($endpoint, '"enrollment_status" => "Approved"') !== false,
    "On-Site enrollment must be approved and consume section capacity."
);
assert_on_site_enrollment(
    strpos($endpoint, '$conn->begin_transaction()') < strpos($endpoint, 'INSERT INTO students')
        && strpos($endpoint, '$conn->rollBack()') !== false
        && strpos($endpoint, '$conn->commit()') !== false,
    "Student creation, enrollment approval, requirements, and capacity updates must share one rollback-capable transaction."
);
assert_on_site_enrollment(
    strpos($endpoint, 'INSERT INTO requirements') !== false
        && strpos($endpoint, 'error_log("On-site enrollment failed: " . $exception->getMessage())') === false,
    "Physical checklist persistence must not log exception details containing student data."
);

assert_on_site_enrollment(
    strpos($endpoint, '"school_year" => $schoolYear') !== false,
    "On-Site responses must confirm the enrollment period school year."
);

$periodEndpoint = file_get_contents(__DIR__ . "/../staff/get_on_site_enrollment_period.php");
assert_on_site_enrollment(
    is_string($periodEndpoint)
        && strpos($periodEndpoint, "enrollment_period_date_is_open(\$period)") !== false
        && strpos($periodEndpoint, '"active_period" => $periods[0] ?? null') !== false,
    "Staff must be able to load the same currently open enrollment periods as the online flow."
);

$onlineSubmission = file_get_contents(__DIR__ . "/../student/submit_enrollment.php");
assert_on_site_enrollment(
    is_string($onlineSubmission)
        && strpos($onlineSubmission, "on_site_find_eligible_enrollment_period") === false,
    "The On-Site period selection helper must not alter the regular online submission flow."
);

echo "On-Site enrollment tests passed." . PHP_EOL;
