<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/on_site_helpers.php";
require_once "../config/section_timetable.php";
require_once "../config/grade_timetable.php";
require_once "../config/section_semester.php";
require_once "../config/enrollment_periods.php";

header("Content-Type: application/json");
on_site_require_staff($conn);

function section_creation_error(int $status, string $message, EnrollmentPdoConnection $conn): void
{
    http_response_code($status);
    echo json_encode(["success" => false, "message" => $message]);
    $conn->close();
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    section_creation_error(405, "Only POST requests are allowed.", $conn);
}

$data = on_site_request_data();
$gradeLevel = filter_var($data["grade_level"] ?? null, FILTER_VALIDATE_INT);
if (!$gradeLevel || $gradeLevel < 1) {
    section_creation_error(400, "A valid grade_level is required.", $conn);
}
try {
    $semester = section_semester_for_grade($gradeLevel, $data["semester"] ?? null);
} catch (InvalidArgumentException $exception) {
    section_creation_error(400, $exception->getMessage(), $conn);
}

$enrollmentPeriodId = filter_var(
    $data["enrollment_period_id"] ?? null,
    FILTER_VALIDATE_INT
);
if (!$enrollmentPeriodId || $enrollmentPeriodId < 1) {
    section_creation_error(400, "A valid enrollment_period_id is required.", $conn);
}
$enrollmentPeriod = load_enrollment_period($conn, $enrollmentPeriodId);
if (!is_array($enrollmentPeriod)
    || ($enrollmentPeriod["status"] ?? null) !== "Open"
    || !enrollment_period_date_is_open($enrollmentPeriod)
    || enrollment_period_submission_semester($enrollmentPeriod, $gradeLevel)
        !== $semester) {
    section_creation_error(
        400,
        "The selected enrollment period does not apply to this grade and semester.",
        $conn
    );
}

$sectionEntries = $data["sections"] ?? null;
if (!is_array($sectionEntries)) {
    $names = $data["section_names"] ?? null;
    if (is_array($names)) {
        $sectionEntries = $names;
    } elseif (isset($data["number_of_sections"])) {
        $numberOfSections = filter_var($data["number_of_sections"], FILTER_VALIDATE_INT);
        if (!$numberOfSections || $numberOfSections < 1) {
            section_creation_error(400, "number_of_sections must be a positive integer.", $conn);
        }
        $sectionEntries = [];
        for ($index = 1; $index <= $numberOfSections; $index++) {
            $sectionEntries[] = "Section " . $index;
        }
    } elseif (isset($data["section_name"])) {
        $sectionEntries = [[
            "section_name" => $data["section_name"],
            "strand_id" => $data["strand_id"] ?? null,
            "max_capacity" => $data["max_capacity"] ?? 50
        ]];
    } else {
        section_creation_error(400, "Provide sections, section_names, or number_of_sections.", $conn);
    }
}

if (count($sectionEntries) < 1) {
    section_creation_error(400, "At least one section is required.", $conn);
}
if (isset($data["number_of_sections"])) {
    $requestedCount = filter_var($data["number_of_sections"], FILTER_VALIDATE_INT);
    if (!$requestedCount || $requestedCount < 1 || $requestedCount !== count($sectionEntries)) {
        section_creation_error(400, "number_of_sections must match the submitted section entries.", $conn);
    }
}

$commonTimetable = $data["grade_timetable"] ?? $data["common_timetable"] ?? null;
$commonSubjects = null;
$commonPeriods = null;
$commonConfig = null;
if ($commonTimetable !== null) {
    if (!is_array($commonTimetable)) {
        section_creation_error(400, "grade_timetable must be an object.", $conn);
    }
    if (!isset($commonTimetable["grade_level"])) {
        $commonTimetable["grade_level"] = $gradeLevel;
    }
    $commonSubjectsRaw = $commonTimetable["subjects"] ?? $data["subjects"] ?? null;
    if (!is_array($commonSubjectsRaw)) {
        section_creation_error(400, "The common grade_timetable must include a subjects array.", $conn);
    }
    try {
        $commonConfig = normalize_grade_timetable_config($commonTimetable);
        $commonSubjects = normalize_grade_timetable_subjects(
            $commonSubjectsRaw,
            $commonConfig["total_subjects"],
            $gradeLevel
        );
        $commonPeriods = generate_grade_timetable_periods($commonConfig, $commonSubjects);
        if (grade_timetable_periods_are_day_specific($commonPeriods)) {
            validate_grade_timetable_periods($commonPeriods, $commonConfig);
        }
    } catch (InvalidArgumentException $exception) {
        section_creation_error(400, $exception->getMessage(), $conn);
    }
    if ($commonConfig["grade_level"] !== $gradeLevel) {
        section_creation_error(400, "grade_timetable.grade_level must match the selected grade_level.", $conn);
    }
}

$sections = [];
$seenNames = [];
foreach ($sectionEntries as $entry) {
    if (is_array($entry)) {
        $sectionName = trim((string)($entry["section_name"] ?? $entry["name"] ?? ""));
        $strandRaw = $entry["strand_id"] ?? $data["strand_id"] ?? null;
        $capacityRaw = $entry["max_capacity"] ?? $data["max_capacity"] ?? 50;
    } else {
        $sectionName = trim((string)$entry);
        $strandRaw = $data["strand_id"] ?? null;
        $capacityRaw = $data["max_capacity"] ?? 50;
    }

    if ($sectionName === "" || strlen($sectionName) > 255) {
        section_creation_error(400, "Every section must have a non-blank name of at most 255 characters.", $conn);
    }
    $nameKey = strtolower($sectionName);
    if (isset($seenNames[$nameKey])) {
        section_creation_error(400, "Duplicate section names are not allowed within the selected grade level.", $conn);
    }
    $seenNames[$nameKey] = true;

    $strandId = null;
    if ($strandRaw !== null && trim((string)$strandRaw) !== "") {
        $strandId = filter_var($strandRaw, FILTER_VALIDATE_INT);
        if (!$strandId || $strandId < 1) {
            section_creation_error(400, "strand_id must be a positive integer when provided.", $conn);
        }
    }
    if ($gradeLevel >= 11 && $strandId === null) {
        section_creation_error(400, "A strand is required for Grade 11 or Grade 12 sections.", $conn);
    }

    $maxCapacity = filter_var($capacityRaw, FILTER_VALIDATE_INT);
    if ($maxCapacity === false || $maxCapacity < 1) {
        section_creation_error(400, "max_capacity must be a positive integer.", $conn);
    }

    if (is_array($entry) && (isset($entry["subjects"]) || isset($entry["total_subjects"])
        || isset($entry["timetable_settings"]))) {
        section_creation_error(
            400,
            "Configure subjects once in the grade_timetable object, not separately for each section.",
            $conn
        );
    }

    $sections[] = [
        "section_name" => $sectionName,
        "strand_id" => $strandId,
        "max_capacity" => $maxCapacity
    ];
}

$createdSections = [];
$createdSectionIds = [];
$settingId = null;
$appliedPeriods = [];

$stage = "transaction_begin";
$transactionStarted = false;
try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException("Could not start section creation transaction.");
    }
    $transactionStarted = true;

    $stage = "grade_timetable_lookup";
    $commonSettingStmt = $conn->prepare(
        "SELECT setting_id, generated
         FROM timetable_settings
         WHERE grade_level = ? AND section_id IS NULL
         LIMIT 1
         FOR UPDATE"
    );
    if (!$commonSettingStmt) {
        throw new RuntimeException("Could not check the existing grade-level timetable.");
    }
    $commonSettingStmt->bind_param("i", $gradeLevel);
    if (!$commonSettingStmt->execute()) {
        $commonSettingStmt->close();
        throw new RuntimeException("Could not check the existing grade-level timetable.");
    }
    $commonSettingResult = $commonSettingStmt->get_result();
    $commonSetting = $commonSettingResult->num_rows === 1
        ? $commonSettingResult->fetch_assoc()
        : null;
    $commonSettingResult->free();
    $commonSettingStmt->close();

    $stage = "section_statement_prepare";
    $duplicateCheck = $conn->prepare(
        "SELECT section_id, section_name
         FROM sections
         WHERE grade_level = ?
           AND semester IS NOT DISTINCT FROM ?
           AND enrollment_period_id IS NOT DISTINCT FROM ?
           AND LOWER(BTRIM(section_name)) = LOWER(BTRIM(?))
         LIMIT 1
         FOR UPDATE"
    );
    $insertSection = $conn->prepare(
        "INSERT INTO sections
        (section_name, grade_level, strand_id, max_capacity, current_capacity,
         semester, enrollment_period_id)
     VALUES (?, ?, ?, ?, 0, ?, ?)"
    );
    if (!$duplicateCheck || !$insertSection) {
        throw new RuntimeException("Could not prepare section creation.");
    }

    foreach ($sections as $section) {
        $stage = "section_name_check";
        $sectionName = $section["section_name"];
        $duplicateCheck->bind_param(
            "isis",
            $gradeLevel,
            $semester,
            $enrollmentPeriodId,
            $sectionName
        );
        if (!$duplicateCheck->execute()) {
            throw new RuntimeException("Could not validate section names.");
        }
        $duplicateResult = $duplicateCheck->get_result();
        if ($duplicateResult->num_rows > 0) {
            $existingSection = $duplicateResult->fetch_assoc();
            throw new DomainException(
                "Section name '" . $existingSection["section_name"] . "' already exists for Grade "
                . $gradeLevel . "; no sections were created."
            );
        }

        $strandId = $section["strand_id"];
        $maxCapacity = $section["max_capacity"];
        $stage = "section_insert";
        $insertSection->bind_param(
            "siiisi",
            $sectionName,
            $gradeLevel,
            $strandId,
            $maxCapacity,
            $semester,
            $enrollmentPeriodId
        );
        if (!$insertSection->execute()) {
            throw new RuntimeException("Could not create the sections.");
        }
        $sectionId = (int)$conn->insert_id;
        if ($sectionId < 1) {
            throw new RuntimeException("Could not identify a newly created section.");
        }
        $createdSectionIds[] = $sectionId;

        $createdSections[] = [
            "section_id" => $sectionId,
            "section_name" => $sectionName,
            "grade_level" => $gradeLevel,
            "semester" => $semester
        ];
    }

    if ($commonSetting !== null && $commonSetting["generated"] === "Yes") {
        $settingId = (int)$commonSetting["setting_id"];
        $stage = "grade_timetable_apply";
        $appliedPeriods = apply_grade_timetable_to_new_sections(
            $conn,
            $gradeLevel,
            $createdSectionIds,
            $settingId
        );
        if ($appliedPeriods === false) {
            throw new DomainException("The saved grade-level timetable has an incomplete subject list.");
        }
    } elseif ($commonSetting !== null && $commonConfig !== null) {
        throw new DomainException("The saved grade-level timetable is incomplete; no sections were created.");
    } elseif ($commonConfig !== null) {
        $stage = "grade_timetable_create";
        $settingId = insert_grade_timetable_configuration(
            $conn,
            $commonConfig,
            $commonSubjects,
            $commonPeriods
        );
        apply_grade_timetable_to_sections(
            $conn,
            $gradeLevel,
            $createdSectionIds,
            explode(",", $commonConfig["selected_days"]),
            $commonPeriods
        );
        $appliedPeriods = $commonPeriods;
    }

    $duplicateCheck->close();
    $insertSection->close();
    if (count($createdSections) !== count($sections)) {
        throw new RuntimeException("Not all requested sections were created.");
    }
    $stage = "transaction_commit";
    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit section creation.");
    }
    $transactionStarted = false;
} catch (DomainException $exception) {
    if ($transactionStarted) {
        $conn->rollBack();
    }
    section_creation_error(409, $exception->getMessage(), $conn);
} catch (InvalidArgumentException $exception) {
    if ($transactionStarted) {
        $conn->rollBack();
    }
    section_creation_error(400, $exception->getMessage(), $conn);
} catch (Throwable $exception) {
    if ($transactionStarted) {
        $conn->rollBack();
    }
    $sqlState = (string)$exception->getCode();
    if (preg_match('/\A[A-Z0-9]{5}\z/i', $sqlState) !== 1) {
        $sqlState = "n/a";
    }
    error_log(
        "Section creation failed during " . $stage . " ("
        . get_class($exception) . ", SQLSTATE " . $sqlState . ")."
    );
    section_creation_error(500, "Section creation could not be completed. No sections were saved.", $conn);
}

$conn->close();
echo json_encode([
    "success" => true,
    "message" => "Section(s) created successfully.",
    "count" => count($createdSections),
    "sections" => $createdSections,
    "timetable_setting_id" => $settingId,
    "timetable_applied" => count($appliedPeriods) > 0
]);
?>
