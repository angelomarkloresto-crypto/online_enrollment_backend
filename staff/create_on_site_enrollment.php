<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/on_site_helpers.php";
require_once "../config/enrollment_periods.php";
require_once "../config/enrollment_learner_information.php";
require_once "../config/section_assignment.php";
require_once "../config/student_password.php";

header("Content-Type: application/json");
ensure_student_data_protection_ready();
on_site_require_staff($conn);
require_enrollment_period_schema($conn);
require_enrollment_learner_information_schema($conn);

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    $conn->close();
    exit;
}

$data = on_site_request_data();
try {
    $learnerInformation = validate_enrollment_learner_information($data);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => $exception->getMessage()]);
    $conn->close();
    exit;
}

$lrn = trim((string)($data["lrn"] ?? $data["student_id"] ?? ""));
$studentType = trim((string)($data["student_type"] ?? ""));
$gradeLevel = filter_var($data["grade_level"] ?? null, FILTER_VALIDATE_INT);
$averageInput = trim((string)($data["average_grade"] ?? ""));
$strandId = null;

if ($lrn === "" || strlen($lrn) > 50) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid student LRN is required."]);
    $conn->close();
    exit;
}
if (!in_array($studentType, ["New", "Old", "Returning"], true)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Student type must be New, Old, or Returning."]);
    $conn->close();
    exit;
}
if (!$gradeLevel || $gradeLevel < 7 || $gradeLevel > 12
    || !is_numeric($averageInput) || (float)$averageInput < 0 || (float)$averageInput > 100) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid grade level and average grade are required."]);
    $conn->close();
    exit;
}
if ($gradeLevel >= 11) {
    $strandId = filter_var($data["strand_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$strandId || $strandId < 1) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "A valid strand_id is required for Senior High School."]);
        $conn->close();
        exit;
    }
}

try {
    $checklist = on_site_checklist_values($data);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => $exception->getMessage()]);
    $conn->close();
    exit;
}
$reportFrontReceived = $checklist["report_card_front_received"];
$reportBackReceived = $checklist["report_card_back_received"];
$birthCertificateReceived = $checklist["psa_birth_certificate_received"];
$goodMoralReceived = $checklist["good_moral_received"];

$averageGrade = (float)$averageInput;
$levelType = $gradeLevel >= 11 ? "SHS" : "JHS";
$transactionStarted = false;

try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException("Could not start the enrollment transaction.");
    }
    $transactionStarted = true;

    $lrnLookup = student_lookup_digest("lrn", normalize_student_lrn($lrn));
    $studentLookup = $conn->prepare("SELECT student_id FROM students WHERE lrn_lookup = ? FOR UPDATE");
    if (!$studentLookup) {
        throw new RuntimeException("Could not check the student account.");
    }
    $studentLookup->bind_param("s", $lrnLookup);
    if (!$studentLookup->execute()) {
        $studentLookup->close();
        throw new RuntimeException("Could not check the student account.");
    }
    $studentRow = $studentLookup->get_result()->fetch_assoc();
    $studentLookup->close();
    $studentId = $studentRow ? (int)$studentRow["student_id"] : 0;

    if ($studentId === 0) {
        $firstName = trim((string)($data["first_name"] ?? ""));
        $middleName = trim((string)($data["middle_name"] ?? ""));
        $lastName = trim((string)($data["last_name"] ?? ""));
        $extensionName = trim((string)($data["extension_name"] ?? $data["suffix"] ?? ""));
        $dateOfBirth = trim((string)($data["date_of_birth"] ?? ""));
        $sex = trim((string)($data["sex"] ?? ""));
        $age = filter_var($data["age"] ?? null, FILTER_VALIDATE_INT);
        $phone = normalize_student_phone_number((string)($data["cellphone_no"] ?? $data["contact_no"] ?? $data["phone_number"] ?? ""));
        $emailInput = trim((string)($data["email"] ?? $data["gmail"] ?? ""));
        $email = $emailInput === "" ? null : $emailInput;
        $password = (string)($data["password"] ?? "");

        if ($firstName === "" || strlen($firstName) > 100 || $lastName === "" || strlen($lastName) > 100
            || strlen($middleName) > 100 || strlen($extensionName) > 20
            || !on_site_valid_date($dateOfBirth) || !in_array($sex, ["Male", "Female"], true)
            || !$age || $age < 1 || $phone === null || !student_password_is_valid($password)) {
            throw new InvalidArgumentException("Required student account fields are missing or invalid.");
        }
        if ($email !== null && normalize_student_email($email) === null) {
            throw new InvalidArgumentException("A valid email address is required when provided.");
        }

        $identity = encrypted_student_identity($lrn, $phone, $email);
        $duplicateCheck = $conn->prepare(
            "SELECT student_id
             FROM students
             WHERE cellphone_lookup = ?
                OR (CAST(? AS BYTEA) IS NOT NULL AND email_lookup = ?)
             LIMIT 1"
        );
        if (!$duplicateCheck) {
            throw new RuntimeException("Could not validate student contact details.");
        }
        $emailLookupByteaText = $identity["email_lookup"] === null
            ? null
            : "\\x" . bin2hex($identity["email_lookup"]);
        $duplicateValues = [
            $identity["cellphone_lookup"],
            $emailLookupByteaText,
            $identity["email_lookup"]
        ];
        student_bind_values($duplicateCheck, $duplicateValues);
        if (!$duplicateCheck->execute()) {
            $duplicateCheck->close();
            throw new RuntimeException("Could not validate student contact details.");
        }
        $hasDuplicate = $duplicateCheck->get_result()->num_rows > 0;
        $duplicateCheck->close();
        if ($hasDuplicate) {
            throw new DomainException("Phone number or email is already registered to another student.");
        }

        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        if ($hashedPassword === false) {
            throw new RuntimeException("Could not create the student account.");
        }
        $createStudent = $conn->prepare(
            "INSERT INTO students
                (lrn_ciphertext, lrn_nonce, lrn_tag, lrn_lookup,
                 first_name, middle_name, last_name, extension_name,
                 date_of_birth, sex, age,
                 cellphone_ciphertext, cellphone_nonce, cellphone_tag, cellphone_lookup,
                 email_ciphertext, email_nonce, email_tag, email_lookup, password)
             VALUES (" . implode(",", array_fill(0, 20, "?")) . ")"
        );
        if (!$createStudent) {
            throw new RuntimeException("Could not create the student account.");
        }
        $createStudentValues = [
            $identity["lrn_ciphertext"],
            $identity["lrn_nonce"],
            $identity["lrn_tag"],
            $identity["lrn_lookup"],
            $firstName,
            $middleName === "" ? null : $middleName,
            $lastName,
            $extensionName === "" ? null : $extensionName,
            $dateOfBirth,
            $sex,
            (int)$age,
            $identity["cellphone_ciphertext"],
            $identity["cellphone_nonce"],
            $identity["cellphone_tag"],
            $identity["cellphone_lookup"],
            $identity["email_ciphertext"],
            $identity["email_nonce"],
            $identity["email_tag"],
            $identity["email_lookup"],
            $hashedPassword
        ];
        student_bind_values($createStudent, $createStudentValues);
        try {
            $studentCreated = $createStudent->execute();
        } catch (PDOException $exception) {
            $studentCreated = false;
            if ($exception->getCode() === "23505") {
                $createStudent->close();
                throw new DomainException("LRN, phone number, or email is already registered.");
            }
            $createStudent->close();
            throw new RuntimeException("Could not create the student account.");
        }
        if (!$studentCreated) {
            $duplicateKey = $createStudent->errno === 1062;
            $createStudent->close();
            if ($duplicateKey) {
                throw new DomainException("LRN, phone number, or email is already registered.");
            }
            throw new RuntimeException("Could not create the student account.");
        }
        $studentId = (int)$conn->insert_id;
        $createStudent->close();
    }

    $periodQuery = $conn->prepare(
        "SELECT enrollment_period_id, school_year, coverage, semester, status,
                opens_at, closes_at
         FROM enrollment_periods
         WHERE status = 'Open'
         ORDER BY school_year DESC, created_at DESC, enrollment_period_id DESC
         FOR UPDATE"
    );
    if (!$periodQuery || !$periodQuery->execute()) {
        if ($periodQuery) {
            $periodQuery->close();
        }
        throw new RuntimeException("Could not load active enrollment periods.");
    }
    $openPeriods = [];
    $periodResult = $periodQuery->get_result();
    while ($row = $periodResult->fetch_assoc()) {
        $openPeriods[] = $row;
    }
    $periodQuery->close();

    $history = load_student_enrollment_history($conn, $studentId, true);
    $activePeriodsQuery = $conn->prepare(
        "SELECT a.enrollment_period_id
         FROM enrollment_period_applications a
         INNER JOIN enrollments e ON e.enrollment_id = a.current_enrollment_id
         WHERE a.student_id = ? AND e.enrollment_status IN ('Pending', 'Approved')
         FOR UPDATE OF a, e"
    );
    if (!$activePeriodsQuery) {
        throw new RuntimeException("Could not check previous enrollment attempts.");
    }
    $activePeriodsQuery->bind_param("i", $studentId);
    if (!$activePeriodsQuery->execute()) {
        $activePeriodsQuery->close();
        throw new RuntimeException("Could not check previous enrollment attempts.");
    }
    $blockedPeriodIds = [];
    $activePeriodsResult = $activePeriodsQuery->get_result();
    while ($row = $activePeriodsResult->fetch_assoc()) {
        $blockedPeriodIds[] = (int)$row["enrollment_period_id"];
    }
    $activePeriodsQuery->close();

    $period = on_site_find_eligible_enrollment_period(
        $openPeriods,
        $history,
        $gradeLevel,
        $blockedPeriodIds
    );
    if ($period === null) {
        throw new DomainException("No open enrollment period is eligible for this student and grade level.");
    }
    $periodId = (int)$period["enrollment_period_id"];
    $schoolYear = (string)$period["school_year"];
    $semester = $period["submission_semester"];

    if ($gradeLevel >= 11) {
        $strandLookup = $conn->prepare(
            "SELECT strand_id FROM strands
             WHERE strand_id = ? AND status = 'active'
             FOR UPDATE"
        );
        if (!$strandLookup) {
            throw new RuntimeException("Could not validate the selected strand.");
        }
        $strandLookup->bind_param("i", $strandId);
        if (!$strandLookup->execute()) {
            $strandLookup->close();
            throw new RuntimeException("Could not validate the selected strand.");
        }
        $strandExists = $strandLookup->get_result()->num_rows === 1;
        $strandLookup->close();
        if (!$strandExists) {
            throw new InvalidArgumentException("The selected strand is not active.");
        }
    }

    try {
        $section = find_heterogeneous_section($conn, $gradeLevel, $strandId, $semester, true);
    } catch (RuntimeException $exception) {
        throw new RuntimeException("Could not assign an available section.");
    }
    if ($section === null) {
        throw new DomainException("No available section exists for this grade level and strand.");
    }
    if (!on_site_section_matches_strand($section, $gradeLevel, $strandId)
        || !section_matches_enrollment_semester($gradeLevel, $section["semester"] ?? null, $semester)) {
        throw new DomainException("No available section exists for this grade level, strand, and semester.");
    }
    $sectionId = (int)$section["section_id"];

    $eligibility = enrollment_period_eligibility(
        $period,
        $history,
        $gradeLevel,
        $semester
    );
    if (!$eligibility["eligible"]) {
        throw new DomainException((string)$eligibility["reason"]);
    }

    $activeApplication = $conn->prepare(
        "SELECT e.enrollment_status
         FROM enrollment_period_applications a
         INNER JOIN enrollments e ON e.enrollment_id = a.current_enrollment_id
         WHERE a.enrollment_period_id = ? AND a.student_id = ?
         FOR UPDATE"
    );
    if (!$activeApplication) {
        throw new RuntimeException("Could not check for previous enrollment attempts.");
    }
    $activeApplication->bind_param("ii", $periodId, $studentId);
    if (!$activeApplication->execute()) {
        $activeApplication->close();
        throw new RuntimeException("Could not check for previous enrollment attempts.");
    }
    $previousAttempt = $activeApplication->get_result()->fetch_assoc() ?: null;
    $activeApplication->close();
    if ($previousAttempt !== null
        && in_array($previousAttempt["enrollment_status"], ["Pending", "Approved"], true)) {
        throw new DomainException("This student already has an active application for this enrollment period.");
    }

    $pwdSpecification = encrypt_enrollment_learner_value(
        "pwd_specification",
        $learnerInformation["pwd_specification"]
    );
    $householdId = encrypt_enrollment_learner_value(
        "four_ps_household_id",
        $learnerInformation["four_ps_household_id"]
    );
    $insertEnrollment = $conn->prepare(
        "INSERT INTO enrollments
            (student_id, enrollment_period_id, school_year, student_type, grade_level,
             semester, strand_id, level_type,
             average_grade, ocr_average, ocr_status, enrollment_status, enrollment_mode,
             section_id, is_pwd, pwd_specification_ciphertext,
             pwd_specification_nonce, pwd_specification_tag, is_4ps_beneficiary,
             four_ps_household_id_ciphertext, four_ps_household_id_nonce,
             four_ps_household_id_tag)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Completed', 'Approved', 'on_site',
                 ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$insertEnrollment) {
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
    if (!student_bind_values($insertEnrollment, $insertValues) || !$insertEnrollment->execute()) {
        $insertEnrollment->close();
        throw new RuntimeException("Could not save the enrollment.");
    }
    $enrollmentId = $conn->insert_id;
    $insertEnrollment->close();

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

    $insertChecklist = $conn->prepare(
        "INSERT INTO requirements
            (enrollment_id, report_card_front_received, report_card_back_received,
             psa_birth_certificate_received, good_moral_received)
         VALUES (?, ?, ?, ?, ?)"
    );
    if (!$insertChecklist) {
        throw new RuntimeException("Could not prepare the physical document checklist.");
    }
    $insertChecklist->bind_param(
        "iiiii",
        $enrollmentId,
        $reportFrontReceived,
        $reportBackReceived,
        $birthCertificateReceived,
        $goodMoralReceived
    );
    if (!$insertChecklist->execute()) {
        $insertChecklist->close();
        throw new RuntimeException("Could not save the physical document checklist.");
    }
    $insertChecklist->close();

    $updateCapacity = $conn->prepare(
        "UPDATE sections
         SET current_capacity = current_capacity + 1
         WHERE section_id = ? AND status = 'active' AND current_capacity < max_capacity"
    );
    if (!$updateCapacity) {
        throw new RuntimeException("Could not update section capacity.");
    }
    $updateCapacity->bind_param("i", $sectionId);
    $capacityUpdated = $updateCapacity->execute() && $updateCapacity->affected_rows === 1;
    $updateCapacity->close();
    if (!$capacityUpdated) {
        throw new DomainException("The assigned section no longer has available capacity.");
    }

    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit the enrollment.");
    }
} catch (InvalidArgumentException $exception) {
    if ($transactionStarted && $conn->inTransaction()) {
        $conn->rollBack();
    }
    http_response_code(400);
    echo json_encode(["success" => false, "message" => $exception->getMessage()]);
    $conn->close();
    exit;
} catch (DomainException $exception) {
    if ($transactionStarted && $conn->inTransaction()) {
        $conn->rollBack();
    }
    http_response_code(409);
    echo json_encode(["success" => false, "message" => $exception->getMessage()]);
    $conn->close();
    exit;
} catch (Throwable $exception) {
    if ($transactionStarted && $conn->inTransaction()) {
        $conn->rollBack();
    }
    if (is_enrollment_period_trigger_exception($exception)) {
        http_response_code(409);
        echo json_encode([
            "success" => false,
            "message" => "The enrollment period is no longer available for this application. Refresh and try again."
        ]);
        $conn->close();
        exit;
    }
    $errorCode = (string)$exception->getCode();
    if (preg_match('/\A[A-Z0-9]{5}\z/', $errorCode) !== 1) {
        $errorCode = "unclassified";
    }
    error_log("On-site enrollment failed; exception=" . get_class($exception) . "; code=" . $errorCode);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "On-site enrollment could not be completed."]);
    $conn->close();
    exit;
}

$conn->close();
http_response_code(201);
echo json_encode([
    "success" => true,
    "message" => "On-site enrollment saved and approved.",
    "enrollment_id" => $enrollmentId,
    "lrn" => $lrn,
    "enrollment_period_id" => $periodId,
    "school_year" => $schoolYear,
    "semester" => $semester,
    "section_id" => $sectionId,
    "enrollment_status" => "Approved",
    "enrollment_mode" => "on_site"
]);
?>
