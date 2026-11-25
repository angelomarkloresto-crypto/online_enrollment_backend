<?php

function on_site_request_data(): array
{
    if ($_POST) {
        return $_POST;
    }

    $raw = file_get_contents("php://input");
    if ($raw === false || trim($raw) === "") {
        return [];
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function on_site_boolean_field(array $data, string $field): ?int
{
    if (!array_key_exists($field, $data)) {
        return null;
    }

    $value = filter_var($data[$field], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $value === null ? null : (int)$value;
}

function on_site_checklist_values(array $data): array
{
    $values = [];
    foreach ([
        "report_card_front_received",
        "report_card_back_received",
        "psa_birth_certificate_received",
        "good_moral_received"
    ] as $field) {
        $value = on_site_boolean_field($data, $field);
        if (array_key_exists($field, $data) && $value === null) {
            throw new InvalidArgumentException($field . " must be true or false.");
        }
        $values[$field] = $value ?? 0;
    }

    return $values;
}

function on_site_find_eligible_enrollment_period(
    array $periods,
    array $enrollmentHistory,
    int $gradeLevel,
    array $blockedPeriodIds = []
): ?array {
    $blocked = [];
    foreach ($blockedPeriodIds as $periodId) {
        $periodId = filter_var($periodId, FILTER_VALIDATE_INT);
        if ($periodId !== false && $periodId > 0) {
            $blocked[(int)$periodId] = true;
        }
    }

    foreach ($periods as $period) {
        $periodId = filter_var($period["enrollment_period_id"] ?? null, FILTER_VALIDATE_INT);
        if ($periodId === false || $periodId < 1
            || isset($blocked[(int)$periodId])
            || !enrollment_period_date_is_open($period)) {
            continue;
        }

        $semester = enrollment_period_submission_semester($period, $gradeLevel);
        $eligibility = enrollment_period_eligibility(
            $period,
            $enrollmentHistory,
            $gradeLevel,
            $semester
        );
        if ($eligibility["eligible"]) {
            $period["submission_semester"] = $semester;
            return $period;
        }
    }

    return null;
}

function on_site_section_matches_strand(array $section, int $gradeLevel, ?int $strandId): bool
{
    if ((int)($section["grade_level"] ?? 0) !== $gradeLevel) {
        return false;
    }

    if ($gradeLevel < 11) {
        return true;
    }

    return $strandId !== null
        && isset($section["strand_id"])
        && (int)$section["strand_id"] === $strandId;
}

function on_site_valid_date(string $date): bool
{
    $parts = explode("-", $date);
    return count($parts) === 3
        && checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
}

function on_site_require_staff(EnrollmentPdoConnection $conn): int
{
    require_once __DIR__ . "/staff_auth.php";
    staff_start_session();
    require_active_staff($conn);

    $staffId = (int)$_SESSION["staff_id"];
    session_write_close();
    return $staffId;
}
?>
