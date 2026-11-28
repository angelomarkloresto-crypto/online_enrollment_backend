<?php

function enrollment_period_request_data(): array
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

function enrollment_period_schema_ready(EnrollmentPdoConnection $conn): bool
{
    $result = $conn->query(
        "SELECT
            COUNT(*) FILTER (WHERE table_name = 'enrollment_periods') AS period_table,
            COUNT(*) FILTER (WHERE table_name = 'enrollment_period_applications') AS applications_table
         FROM information_schema.tables
         WHERE table_schema = 'public'
           AND table_name IN ('enrollment_periods', 'enrollment_period_applications')"
    );
    if (!$result) {
        error_log("Enrollment period schema table check failed: " . $conn->error);
        return false;
    }
    $tables = $result->fetch_assoc();
    $result->free();
    if ((int)($tables["period_table"] ?? 0) !== 1
        || (int)($tables["applications_table"] ?? 0) !== 1) {
        return false;
    }

    $column = $conn->query(
        "SELECT COUNT(*) AS column_count
         FROM information_schema.columns
         WHERE table_schema = 'public'
           AND table_name = 'enrollments'
           AND column_name = 'enrollment_period_id'"
    );
    if (!$column) {
        error_log("Enrollment period schema column check failed: " . $conn->error);
        return false;
    }
    $hasColumn = (int)$column->fetch_assoc()["column_count"] === 1;
    $column->free();
    return $hasColumn;
}

function require_enrollment_period_schema(EnrollmentPdoConnection $conn): void
{
    if (enrollment_period_schema_ready($conn)) {
        return;
    }

    http_response_code(503);
    echo json_encode([
        "success" => false,
        "message" => "Enrollment period database migration is required before this feature can be used."
    ]);
    $conn->close();
    exit;
}

function is_enrollment_period_trigger_exception(Throwable $exception): bool
{
    if (!$exception instanceof PDOException || $exception->getCode() !== "P0001") {
        return false;
    }

    foreach ([
        "A valid enrollment period is required.",
        "The enrollment period is not open or does not match the school year.",
        "Grade and semester do not match the all-grade enrollment period.",
        "Only Grade 11 or Grade 12 second-semester enrollment is allowed."
    ] as $triggerMessage) {
        if (strpos($exception->getMessage(), $triggerMessage) !== false) {
            return true;
        }
    }
    return false;
}

function enrollment_period_school_year_start(string $schoolYear): ?int
{
    if (preg_match('/^(\d{4})-(\d{4})$/', $schoolYear, $matches) !== 1) {
        return null;
    }

    $start = (int)$matches[1];
    return (int)$matches[2] === $start + 1 ? $start : null;
}

function enrollment_period_parse_datetime(string $value): ?string
{
    $value = trim($value);
    if ($value === "") {
        return null;
    }

    foreach (["!Y-m-d\\TH:i", "!Y-m-d\\TH:i:s", "!Y-m-d H:i", "!Y-m-d H:i:s"] as $format) {
        $date = DateTimeImmutable::createFromFormat($format, $value);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date !== false
            && ($errors === false || ($errors["warning_count"] === 0 && $errors["error_count"] === 0))) {
            return $date->format("Y-m-d H:i:s");
        }
    }
    return null;
}

function enrollment_period_date_is_open(array $period, ?DateTimeImmutable $now = null): bool
{
    if (($period["status"] ?? null) !== "Open") {
        return false;
    }

    $now = $now ?? new DateTimeImmutable("now");
    if (!empty($period["opens_at"])
        && new DateTimeImmutable((string)$period["opens_at"]) > $now) {
        return false;
    }
    if (!empty($period["closes_at"])
        && new DateTimeImmutable((string)$period["closes_at"]) < $now) {
        return false;
    }
    return true;
}

function enrollment_period_submission_semester(array $period, int $gradeLevel): ?string
{
    if (($period["coverage"] ?? null) === "shs_second_semester") {
        return "2nd sem";
    }
    return $gradeLevel >= 11 ? "1st sem" : null;
}

function enrollment_period_normalize_student_type(?string $studentType): ?string
{
    $normalized = strtolower(trim((string)$studentType));
    $studentTypes = [
        "new" => "New",
        "new student" => "New",
        "old" => "Old",
        "old student" => "Old",
        "returning" => "Returning",
        "returning student" => "Returning"
    ];
    return $studentTypes[$normalized] ?? null;
}

function enrollment_period_is_continuing_student(?string $studentType): bool
{
    return in_array($studentType, ["Old", "Returning"], true);
}

function enrollment_period_allows_no_history_grade(int $gradeLevel, ?string $studentType): bool
{
    $minimumGrade = $studentType === "Old" ? 8 : 7;
    return enrollment_period_is_continuing_student($studentType)
        && $gradeLevel >= $minimumGrade
        && $gradeLevel <= 12;
}

function enrollment_period_eligibility(
    array $period,
    array $enrollmentHistory,
    int $requestedGrade,
    ?string $requestedSemester,
    ?string $studentType = null,
    bool $allowContinuingStudentWithoutHistory = false
): array {
    if ($studentType === "Old" && $requestedGrade < 8) {
        return [
            "eligible" => false,
            "reason" => "Old students are not eligible for Grade 7."
        ];
    }

    $coverage = (string)($period["coverage"] ?? "");
    $schoolYear = (string)($period["school_year"] ?? "");
    $startYear = enrollment_period_school_year_start($schoolYear);
    if ($startYear === null) {
        return ["eligible" => false, "reason" => "The enrollment period school year is invalid."];
    }

    if ($coverage === "all_grade_levels") {
        $previousSchoolYear = ($startYear - 1) . "-" . $startYear;
        $previousYearGrades = [];
        $approvedHistory = [];
        $hasHistoryOutsideCurrentYear = false;
        $periodId = filter_var($period["enrollment_period_id"] ?? null, FILTER_VALIDATE_INT);
        $currentPeriodRejectedAttempts = [];
        foreach ($enrollmentHistory as $enrollment) {
            if ((string)($enrollment["school_year"] ?? "") !== $schoolYear) {
                $hasHistoryOutsideCurrentYear = true;
            }
            if ((string)($enrollment["school_year"] ?? "") === $schoolYear
                && ($enrollment["enrollment_status"] ?? "") === "Rejected"
                && ($periodId === false || $periodId === null
                    || (int)($enrollment["enrollment_period_id"] ?? 0) === $periodId)) {
                $currentPeriodRejectedAttempts[] = $enrollment;
            }
            if (($enrollment["enrollment_status"] ?? "Approved") === "Approved") {
                $approvedHistory[] = $enrollment;
            }
            if (($enrollment["enrollment_status"] ?? "Approved") === "Approved"
                && (string)($enrollment["school_year"] ?? "") === $previousSchoolYear) {
                $previousYearGrades[(int)$enrollment["grade_level"]] = true;
            }
        }

        foreach ($currentPeriodRejectedAttempts as $attempt) {
            $attemptSemester = $attempt["semester"] ?? null;
            if ((int)($attempt["grade_level"] ?? 0) !== $requestedGrade
                || $attemptSemester !== $requestedSemester) {
                return [
                    "eligible" => false,
                    "reason" => "A rejected application can only be resubmitted for the same grade and semester."
                ];
            }
        }

        if (count($previousYearGrades) > 1) {
            return [
                "eligible" => false,
                "reason" => "Conflicting approved grades in the previous school year require Admin review."
            ];
        }

        if (count($previousYearGrades) === 1) {
            $previousGrade = (int)array_key_first($previousYearGrades);
            $expectedGrade = $previousGrade + 1;
            if ($expectedGrade > 12) {
                return ["eligible" => false, "reason" => "No next grade is available for this student."];
            }
        } elseif ($allowContinuingStudentWithoutHistory
            && enrollment_period_is_continuing_student($studentType)
            && $enrollmentHistory === []) {
            if (!enrollment_period_allows_no_history_grade($requestedGrade, $studentType)) {
                return [
                    "eligible" => false,
                    "reason" => "The selected grade or semester does not match the student's eligible next grade."
                ];
            }
            $expectedGrade = $requestedGrade;
        } elseif (enrollment_period_is_continuing_student($studentType)
            && $enrollmentHistory !== []) {
            $onlyRejectedCurrentPeriod = !$hasHistoryOutsideCurrentYear
                && count($approvedHistory) === 0;
            foreach ($enrollmentHistory as $enrollment) {
                if ((string)($enrollment["school_year"] ?? "") !== $schoolYear
                    || ($enrollment["enrollment_status"] ?? "") !== "Rejected"
                    || ($periodId !== false && $periodId !== null
                        && (int)($enrollment["enrollment_period_id"] ?? 0) !== $periodId)) {
                    $onlyRejectedCurrentPeriod = false;
                }
            }
            if ($onlyRejectedCurrentPeriod
                && enrollment_period_allows_no_history_grade($requestedGrade, $studentType)) {
                $expectedGrade = $requestedGrade;
            } else {
                return [
                    "eligible" => false,
                    "reason" => "Existing enrollment history could not establish a valid next grade; Admin review is required."
                ];
            }
        } elseif (count($approvedHistory) === 0) {
            $expectedGrade = 7;
            if ($studentType === "New"
                && $requestedGrade === 11
                && $requestedSemester === "1st sem") {
                $expectedGrade = 11;
            }
        } else {
            return [
                "eligible" => false,
                "reason" => "An approved enrollment for the previous school year was not found; Admin review is required."
            ];
        }

        $expectedSemester = $expectedGrade >= 11 ? "1st sem" : null;
        if ($requestedGrade !== $expectedGrade || $requestedSemester !== $expectedSemester) {
            return [
                "eligible" => false,
                "reason" => "The selected grade or semester does not match the student's eligible next grade."
            ];
        }
        foreach ($enrollmentHistory as $enrollment) {
            $enrollmentSemester = $enrollment["semester"] ?? null;
            $sameTerm = $expectedSemester === null
                ? $enrollmentSemester === null
                : $enrollmentSemester === $expectedSemester;
            if ((string)($enrollment["school_year"] ?? "") === $schoolYear
                && (int)($enrollment["grade_level"] ?? 0) === $expectedGrade
                && $sameTerm
                && in_array($enrollment["enrollment_status"] ?? "", ["Pending", "Approved"], true)) {
                return [
                    "eligible" => false,
                    "reason" => "An active enrollment already exists for this grade and school year."
                ];
            }
        }
        return [
            "eligible" => true,
            "grade_level" => $expectedGrade,
            "semester" => $expectedSemester
        ];
    }

    if ($coverage === "shs_second_semester") {
        $qualifyingGrades = [];
        foreach ($enrollmentHistory as $enrollment) {
            if (($enrollment["enrollment_status"] ?? "Approved") === "Approved"
                && (string)($enrollment["school_year"] ?? "") === $schoolYear
                && (string)($enrollment["semester"] ?? "") === "1st sem"
                && in_array((int)($enrollment["grade_level"] ?? 0), [11, 12], true)) {
                $qualifyingGrades[(int)$enrollment["grade_level"]] = true;
            }
        }

        if ($allowContinuingStudentWithoutHistory
            && enrollment_period_is_continuing_student($studentType)
            && $enrollmentHistory === []
            && in_array($requestedGrade, [11, 12], true)
            && $requestedSemester === "2nd sem") {
            $expectedGrade = $requestedGrade;
        } elseif (count($qualifyingGrades) !== 1) {
            return [
                "eligible" => false,
                "reason" => "A unique approved Grade 11 or Grade 12 first-semester enrollment for this school year is required."
            ];
        } else {
            $expectedGrade = (int)array_key_first($qualifyingGrades);
        }

        if ($requestedGrade !== $expectedGrade || $requestedSemester !== "2nd sem") {
            return [
                "eligible" => false,
                "reason" => "The selected grade or semester does not match the qualifying first-semester enrollment."
            ];
        }
        foreach ($enrollmentHistory as $enrollment) {
            if ((string)($enrollment["school_year"] ?? "") === $schoolYear
                && (int)($enrollment["grade_level"] ?? 0) === $expectedGrade
                && (string)($enrollment["semester"] ?? "") === "2nd sem"
                && in_array($enrollment["enrollment_status"] ?? "", ["Pending", "Approved"], true)) {
                return [
                    "eligible" => false,
                    "reason" => "An active second-semester enrollment already exists for this school year."
                ];
            }
        }
        return [
            "eligible" => true,
            "grade_level" => $expectedGrade,
            "semester" => "2nd sem"
        ];
    }

    return ["eligible" => false, "reason" => "The enrollment period coverage is invalid."];
}

function enrollment_period_eligible_options(
    array $period,
    array $enrollmentHistory,
    ?string $studentType = null,
    bool $allowContinuingStudentWithoutHistory = false
): array {
    if (!enrollment_period_date_is_open($period)) {
        return [
            "eligible" => false,
            "options" => [],
            "reason" => "This enrollment period is not open for submissions."
        ];
    }

    $grades = ($period["coverage"] ?? null) === "shs_second_semester" ? [11, 12] : range(7, 12);
    $options = [];
    $lastReason = "No eligible grade or semester is available for this enrollment period.";

    foreach ($grades as $grade) {
        $semester = enrollment_period_submission_semester($period, $grade);
        $candidate = enrollment_period_eligibility(
            $period,
            $enrollmentHistory,
            $grade,
            $semester,
            $studentType,
            $allowContinuingStudentWithoutHistory
        );
        if (!$candidate["eligible"]) {
            $lastReason = $candidate["reason"] ?? $lastReason;
            continue;
        }

        $options[] = [
            "grade_level" => $candidate["grade_level"],
            "semester" => $candidate["semester"]
        ];
    }

    return [
        "eligible" => $options !== [],
        "options" => $options,
        "reason" => $options === [] ? $lastReason : null
    ];
}

function load_student_enrollment_history(EnrollmentPdoConnection $conn, int $studentId, bool $forUpdate = false): array
{
    $sql =
        "SELECT enrollment_period_id, school_year, grade_level, semester, enrollment_status
         FROM enrollments
         WHERE student_id = ?
         ORDER BY submitted_at DESC, enrollment_id DESC";
    if ($forUpdate) {
        $sql .= " FOR UPDATE";
    }
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException("Could not check previous approved enrollments.");
    }
    $stmt->bind_param("i", $studentId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not check previous approved enrollments.");
    }

    $history = [];
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $history[] = $row;
    }
    $stmt->close();
    return $history;
}

function load_enrollment_period(EnrollmentPdoConnection $conn, int $periodId, bool $forUpdate = false): ?array
{
    $sql = "SELECT enrollment_period_id, school_year, coverage, semester, status,
                   opens_at, closes_at
            FROM enrollment_periods
            WHERE enrollment_period_id = ?
            LIMIT 1";
    if ($forUpdate) {
        $sql .= " FOR UPDATE";
    }

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException("Could not load the enrollment period.");
    }
    $stmt->bind_param("i", $periodId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not load the enrollment period.");
    }
    $period = $stmt->get_result()->fetch_assoc() ?: null;
    $stmt->close();
    return $period;
}

function check_student_period_eligibility(
    EnrollmentPdoConnection $conn,
    int $studentId,
    array $period,
    int $gradeLevel,
    ?string $semester,
    bool $forUpdate = false,
    ?string $studentType = null,
    bool $allowContinuingStudentWithoutHistory = false
): array {
    if (!enrollment_period_date_is_open($period)) {
        return ["eligible" => false, "reason" => "This enrollment period is not open for submissions."];
    }

    $history = load_student_enrollment_history($conn, $studentId, $forUpdate);
    return enrollment_period_eligibility(
        $period,
        $history,
        $gradeLevel,
        $semester,
        $studentType,
        $allowContinuingStudentWithoutHistory
    );
}
