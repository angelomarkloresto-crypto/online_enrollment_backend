<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/enrollment_periods.php";
require_once "../config/enrollment_learner_information.php";
require_once "../config/supabase_storage.php";
require_once "../config/section_semester.php";

header("Content-Type: application/json");
$studentId = require_student_id_session($conn);
require_enrollment_period_schema($conn);
require_enrollment_learner_information_schema($conn);
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    $conn->close();
    exit;
}

$data = json_decode(file_get_contents("php://input"), true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Invalid request data."]);
    $conn->close();
    exit;
}

try {
    $learnerInformation = validate_enrollment_learner_information($data);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => $exception->getMessage()]);
    $conn->close();
    exit;
}

$periodId = filter_var($data["enrollment_period_id"] ?? null, FILTER_VALIDATE_INT);
$gradeLevel = filter_var($data["grade_level"] ?? null, FILTER_VALIDATE_INT);
$sectionId = filter_var($data["section_id"] ?? null, FILTER_VALIDATE_INT);
$averageInput = trim((string)($data["average_grade"] ?? ""));
$studentTypeRaw = trim((string)($data["student_type"] ?? ""));
$strandId = null;
if (isset($data["strand_id"]) && trim((string)$data["strand_id"]) !== "") {
    $strandId = filter_var($data["strand_id"], FILTER_VALIDATE_INT);
    if (!$strandId || $strandId < 1) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "A valid strand_id is required."]);
        $conn->close();
        exit;
    }
}

if (!$periodId || $periodId < 1 || !$gradeLevel || $gradeLevel < 7 || $gradeLevel > 12
    || !$sectionId || $sectionId < 1 || !is_numeric($averageInput)
    || (float)$averageInput < 0 || (float)$averageInput > 100 || $studentTypeRaw === "") {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "A valid enrollment_period_id, grade_level, section_id, student_type, and average_grade are required."
    ]);
    $conn->close();
    exit;
}

$studentType = enrollment_period_normalize_student_type($studentTypeRaw);
if ($studentType === null) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Invalid student type."]);
    $conn->close();
    exit;
}

$averageGrade = (float)$averageInput;
$levelType = $gradeLevel >= 11 ? "SHS" : "JHS";
$fileFields = ocr_enrollment_requirement_fields($gradeLevel);
$enrollmentTempFiles = [];
$enrollmentSourceReferences = [];
register_shutdown_function(static function () use (&$enrollmentTempFiles): void {
    foreach ($enrollmentTempFiles as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }
});
$sourceFiles = [];
$uploadOwnershipDiagnosticEnabled = ocr_upload_ownership_diagnostic_enabled();
foreach ($fileFields as $field => $configuration) {
    $providedName = trim((string)($data[$field] ?? ""));
    if ($providedName === "") {
        if ($configuration["required"]) {
            http_response_code(400);
            echo json_encode(["success" => false, "message" => ucfirst(str_replace("_", " ", $field)) . " is required."]);
            $conn->close();
            exit;
        }
        continue;
    }
    if (basename($providedName) !== $providedName
        || preg_match('/\Areport_[a-f0-9]{32}\.(jpg|png)\z/i', $providedName) !== 1) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "An enrollment document name is invalid."]);
        $conn->close();
        exit;
    }
    $documentLookupResult = ocr_lookup_enrollment_document_for_submission(
        $field,
        $providedName,
        $studentId,
        $conn
    );
    $upload = $documentLookupResult["upload"];
    if ($upload === null) {
        $missingDocumentResponse = $documentLookupResult["missing_response"];
        http_response_code($missingDocumentResponse["status"]);
        echo json_encode($missingDocumentResponse["payload"]);
        $conn->close();
        exit;
    }
    $reference = (string)$upload["reference"];
    if (supabase_storage_parse_reference($reference) === null
        || strpos($reference, "supabase://ocr-temp/pending/") !== 0) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "An enrollment document reference is invalid."]);
        $conn->close();
        exit;
    }
    try {
        $sourcePath = supabase_storage_download_to_temp_file(
            $reference,
            "." . strtolower(pathinfo($providedName, PATHINFO_EXTENSION))
        );
    } catch (Throwable $exception) {
        error_log("Enrollment OCR upload retrieval failed: " . get_class($exception));
        http_response_code(502);
        echo json_encode(["success" => false, "message" => "An enrollment document could not be retrieved."]);
        $conn->close();
        exit;
    }
    $enrollmentTempFiles[] = $sourcePath;
    $sourceSize = filesize($sourcePath);
    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mime = $finfo === false ? false : finfo_file($finfo, $sourcePath);
    if ($finfo !== false) {
        finfo_close($finfo);
    }
    if ($sourceSize === false || $sourceSize < 1 || $sourceSize > 10 * 1024 * 1024
        || !in_array($mime, ["image/jpeg", "image/png"], true)) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Enrollment documents must be valid JPG or PNG files no larger than 10MB."]);
        $conn->close();
        exit;
    }
    $sourceFiles[$field] = [
        "path" => $sourcePath,
        "mime" => $mime,
        "extension" => $mime === "image/png" ? "png" : "jpg",
        "reference" => $reference
    ];
    $enrollmentSourceReferences[$reference] = $providedName;
}
if ($uploadOwnershipDiagnosticEnabled) {
    ocr_clear_upload_ownership_diagnostic_migration_state();
}

if (!$conn->begin_transaction()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment could not be started."]);
    $conn->close();
    exit;
}
$uploadedReferences = [];
$removeUploadedReferences = static function () use (&$uploadedReferences): void {
    foreach ($uploadedReferences as $reference) {
        try {
            supabase_storage_delete($reference);
        } catch (Throwable $exception) {
            error_log("Uncommitted enrollment document could not be removed from Storage.");
        }
    }
};
try {
    $studentLock = $conn->prepare(
        "SELECT student_id FROM students WHERE student_id = ? FOR UPDATE"
    );
    if (!$studentLock) {
        throw new RuntimeException("Could not verify the student session.");
    }
    $studentLock->bind_param("i", $studentId);
    if (!$studentLock->execute() || $studentLock->get_result()->num_rows !== 1) {
        $studentLock->close();
        throw new RuntimeException("Could not verify the student session.");
    }
    $studentLock->close();

    $period = load_enrollment_period($conn, $periodId, true);
    if ($period === null) {
        throw new InvalidArgumentException("Enrollment period not found.");
    }
    if (!enrollment_period_date_is_open($period)) {
        throw new DomainException("This enrollment period is not open for submissions.");
    }
    if ($studentType === "Old" && $gradeLevel === 7) {
        throw new DomainException("Old students are not eligible for Grade 7.");
    }
    $semester = enrollment_period_submission_semester($period, $gradeLevel);

    $sectionCheck = $conn->prepare(
        "SELECT grade_level, strand_id, semester
         FROM sections
         WHERE section_id = ? AND status = 'active'
         FOR UPDATE"
    );
    if (!$sectionCheck) {
        throw new RuntimeException("Could not validate the selected section.");
    }
    $sectionCheck->bind_param("i", $sectionId);
    if (!$sectionCheck->execute()) {
        $sectionCheck->close();
        throw new RuntimeException("Could not validate the selected section.");
    }
    $section = $sectionCheck->get_result()->fetch_assoc();
    $sectionCheck->close();
    if (!$section || (int)$section["grade_level"] !== $gradeLevel) {
        throw new InvalidArgumentException("The selected section does not belong to the eligible grade level.");
    }
    if (!section_matches_enrollment_semester($gradeLevel, $section["semester"] ?? null, $semester)) {
        throw new InvalidArgumentException("The selected section does not match the enrollment semester.");
    }
    if ($gradeLevel >= 11 && ($strandId === null || (int)$section["strand_id"] !== $strandId)) {
        throw new InvalidArgumentException("The selected section does not match the selected strand.");
    }
    if ($section["strand_id"] !== null) {
        if ($strandId !== null && (int)$section["strand_id"] !== $strandId) {
            throw new InvalidArgumentException("The selected section does not match the selected strand.");
        }
        $strandId = (int)$section["strand_id"];
    }

    $eligibility = check_student_period_eligibility(
        $conn,
        $studentId,
        $period,
        $gradeLevel,
        $semester,
        true,
        $studentType,
        true
    );
    if (!$eligibility["eligible"]) {
        throw new DomainException((string)$eligibility["reason"]);
    }

    $currentAttempt = $conn->prepare(
        "SELECT e.enrollment_id, e.enrollment_status
         FROM enrollment_period_applications a
         INNER JOIN enrollments e ON e.enrollment_id = a.current_enrollment_id
         WHERE a.enrollment_period_id = ? AND a.student_id = ?
         FOR UPDATE"
    );
    if (!$currentAttempt) {
        throw new RuntimeException("Could not check previous enrollment attempts.");
    }
    $currentAttempt->bind_param("ii", $periodId, $studentId);
    if (!$currentAttempt->execute()) {
        $currentAttempt->close();
        throw new RuntimeException("Could not check previous enrollment attempts.");
    }
    $previousAttempt = $currentAttempt->get_result()->fetch_assoc() ?: null;
    $currentAttempt->close();
    if ($previousAttempt !== null
        && in_array($previousAttempt["enrollment_status"], ["Pending", "Approved"], true)) {
        throw new DomainException(
            $previousAttempt["enrollment_status"] === "Pending"
                ? "You already have a pending application for this enrollment period."
                : "You already have an approved application for this enrollment period."
        );
    }

    $schoolYear = (string)$period["school_year"];
    $pwdSpecification = encrypt_enrollment_learner_value(
        "pwd_specification",
        $learnerInformation["pwd_specification"]
    );
    $householdId = encrypt_enrollment_learner_value(
        "four_ps_household_id",
        $learnerInformation["four_ps_household_id"]
    );
    $stmt = $conn->prepare(
        "INSERT INTO enrollments
            (student_id, enrollment_period_id, school_year, student_type, grade_level,
             semester, strand_id, level_type, average_grade, ocr_average, ocr_status,
             enrollment_status, section_id, is_pwd, pwd_specification_ciphertext,
             pwd_specification_nonce, pwd_specification_tag, is_4ps_beneficiary,
             four_ps_household_id_ciphertext, four_ps_household_id_nonce,
             four_ps_household_id_tag)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Completed', 'Pending', ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        throw new RuntimeException("Could not prepare the enrollment record.");
    }
    $insertValues = [
        $studentId,
        $periodId,
        $schoolYear,
        $studentType,
        $gradeLevel,
        $semester,
        $strandId,
        $levelType,
        $averageGrade,
        $averageGrade,
        $sectionId,
        $learnerInformation["is_pwd"],
        $pwdSpecification["ciphertext"],
        $pwdSpecification["nonce"],
        $pwdSpecification["tag"],
        $learnerInformation["is_4ps_beneficiary"],
        $householdId["ciphertext"],
        $householdId["nonce"],
        $householdId["tag"]
    ];
    if (!student_bind_values($stmt, $insertValues) || !$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not save the enrollment record.");
    }
    $enrollmentId = (int)$conn->insert_id;
    $stmt->close();

    $requirementPaths = [];
    foreach ($fileFields as $field => $configuration) {
        if (!isset($sourceFiles[$field])) {
            $requirementPaths[$field] = null;
            continue;
        }
        $sourceFile = $sourceFiles[$field];
        $objectPath = "enrollments/" . $enrollmentId . "/" . $configuration["type"]
            . "-" . bin2hex(random_bytes(16)) . "." . $sourceFile["extension"];
        try {
            $reference = supabase_storage_upload_file(
                "student-documents",
                $objectPath,
                $sourceFile["path"],
                $sourceFile["mime"],
                10 * 1024 * 1024
            );
        } catch (SupabaseStorageHttpException $exception) {
            error_log(
                "Enrollment requirement Storage upload failed"
                . " (bucket=student-documents, requirement=" . $field
                . ", status=" . $exception->httpStatus
                . ", code=" . $exception->diagnosticCode
                . ", diagnostic=" . $exception->diagnosticMessage . ")."
            );
            throw $exception;
        }
        $uploadedReferences[] = $reference;
        $requirementPaths[$field] = $reference;
    }

    $requirements = $conn->prepare(
        "INSERT INTO requirements
            (enrollment_id, report_card_front, report_card_back, psa_birth_certificate,
             good_moral, certificate_of_transfer)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    if (!$requirements) {
        throw new RuntimeException("Could not prepare enrollment requirements.");
    }
    $requirements->bind_param(
        "isssss",
        $enrollmentId,
        $requirementPaths["report_card_front"],
        $requirementPaths["report_card_back"],
        $requirementPaths["birth_certificate"],
        $requirementPaths["good_moral"],
        $requirementPaths["certificate_of_transfer"]
    );
    if (!$requirements->execute()) {
        $requirements->close();
        throw new RuntimeException("Could not save enrollment requirements.");
    }
    $requirements->close();

    if ($previousAttempt === null) {
        $application = $conn->prepare(
            "INSERT INTO enrollment_period_applications
                (enrollment_period_id, student_id, current_enrollment_id)
             VALUES (?, ?, ?)"
        );
        if (!$application) {
            throw new RuntimeException("Could not record the enrollment attempt.");
        }
        $application->bind_param("iii", $periodId, $studentId, $enrollmentId);
    } else {
        $application = $conn->prepare(
            "UPDATE enrollment_period_applications
             SET current_enrollment_id = ?
             WHERE enrollment_period_id = ? AND student_id = ?"
        );
        if (!$application) {
            throw new RuntimeException("Could not record the resubmission attempt.");
        }
        $application->bind_param("iii", $enrollmentId, $periodId, $studentId);
    }
    if (!$application->execute() || $application->affected_rows !== 1) {
        $application->close();
        throw new RuntimeException("Could not record the enrollment attempt.");
    }
    $application->close();

    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit the enrollment.");
    }
} catch (InvalidArgumentException $exception) {
    $conn->rollback();
    $removeUploadedReferences();
    http_response_code(400);
    echo json_encode(["success" => false, "message" => $exception->getMessage()]);
    $conn->close();
    exit;
} catch (DomainException $exception) {
    $conn->rollback();
    $removeUploadedReferences();
    http_response_code(409);
    echo json_encode(["success" => false, "message" => $exception->getMessage()]);
    $conn->close();
    exit;
} catch (Throwable $exception) {
    $conn->rollback();
    $removeUploadedReferences();
    if (is_enrollment_period_trigger_exception($exception)) {
        http_response_code(409);
        echo json_encode([
            "success" => false,
            "message" => "The enrollment period is no longer available for this application. Refresh and try again."
        ]);
        $conn->close();
        exit;
    }
    error_log("Student enrollment submission failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment could not be submitted."]);
    $conn->close();
    exit;
}

foreach ($enrollmentSourceReferences as $reference => $providedName) {
    unset($_SESSION["ocr_uploads"][$providedName]);
    try {
        ocr_delete_student_upload_reference($conn, $providedName, $reference, $studentId);
    } catch (Throwable $exception) {
        error_log("Consumed OCR upload reference could not be removed.");
    }
    try {
        supabase_storage_delete($reference);
    } catch (Throwable $exception) {
        error_log("Consumed OCR upload could not be removed from Supabase Storage.");
    }
}
if (isset($_SESSION["ocr_uploads"]) && $_SESSION["ocr_uploads"] === []) {
    unset($_SESSION["ocr_uploads"]);
}
session_write_close();
$conn->close();
http_response_code(201);
echo json_encode([
    "success" => true,
    "message" => $previousAttempt === null
        ? "Enrollment submitted successfully."
        : "Enrollment resubmitted successfully. Previous attempts were preserved.",
    "enrollment_id" => $enrollmentId,
    "enrollment_period_id" => $periodId,
    "enrollment_status" => "Pending"
]);
?>
