<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/student_data_protection.php";
require_once "../config/enrollment_periods.php";
require_once "../config/enrollment_learner_information.php";
require_once "../config/section_semester.php";

header("Content-Type: application/json");
header("Cache-Control: private, no-store");
ensure_student_data_protection_ready();
require_admin_session($conn);
require_enrollment_period_schema($conn);
require_enrollment_learner_information_schema($conn);
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$enrollmentId = filter_var($_GET["enrollment_id"] ?? null, FILTER_VALIDATE_INT);
if (!$enrollmentId || $enrollmentId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid enrollment_id is required."]);
    $conn->close();
    exit;
}

$stmt = $conn->prepare(
    "SELECT s.student_id, s.lrn_ciphertext, s.lrn_nonce, s.lrn_tag,
            s.cellphone_ciphertext, s.cellphone_nonce, s.cellphone_tag,
            s.email_ciphertext, s.email_nonce, s.email_tag,
            s.first_name, s.middle_name, s.last_name, s.extension_name,
            s.date_of_birth, s.sex, s.age, s.created_at AS account_created_at,
            e.enrollment_id, e.enrollment_period_id, e.school_year,
            CASE
                WHEN e.grade_level BETWEEN 11 AND 12
                THEN COALESCE(e.semester, p.semester)
                ELSE NULL
            END AS semester,
            e.student_type, e.grade_level, e.strand_id, e.level_type,
            e.average_grade, e.ocr_average, e.ocr_status, e.enrollment_status,
            e.enrollment_mode, e.rejection_reason, e.section_id, e.submitted_at,
            e.is_pwd, e.pwd_specification_ciphertext, e.pwd_specification_nonce,
            e.pwd_specification_tag, e.is_4ps_beneficiary,
            e.four_ps_household_id_ciphertext, e.four_ps_household_id_nonce,
            e.four_ps_household_id_tag,
            sec.section_name, st.strand_name, p.coverage AS period_coverage,
            p.status AS period_status
     FROM enrollments e
     INNER JOIN students s ON s.student_id = e.student_id
     LEFT JOIN sections sec ON sec.section_id = e.section_id
     LEFT JOIN strands st ON st.strand_id = e.strand_id
     LEFT JOIN enrollment_periods p ON p.enrollment_period_id = e.enrollment_period_id
     WHERE e.enrollment_id = ?
     LIMIT 1"
);
if (!$stmt) {
    error_log("Admin enrollment record prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student enrollment record could not be loaded."]);
    $conn->close();
    exit;
}
$stmt->bind_param("i", $enrollmentId);
if (!$stmt->execute()) {
    error_log("Admin enrollment record query failed: " . $stmt->error);
    $stmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student enrollment record could not be loaded."]);
    $conn->close();
    exit;
}
$record = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$record) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Student enrollment record not found."]);
    $conn->close();
    exit;
}
$storedSemester = $record["semester"];
$record["semester"] = enrollment_semester_for_display(
    (int)$record["grade_level"],
    $record["semester"]
);

$requirementStmt = $conn->prepare(
    "SELECT report_card_front, report_card_back, psa_birth_certificate,
            good_moral, certificate_of_transfer,
            report_card_front_received, report_card_back_received,
            psa_birth_certificate_received, good_moral_received, uploaded_at
     FROM requirements
     WHERE enrollment_id = ?
     ORDER BY uploaded_at DESC, requirement_id DESC"
);
if (!$requirementStmt) {
    error_log("Enrollment requirements prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment requirements could not be loaded."]);
    $conn->close();
    exit;
}
$requirementStmt->bind_param("i", $enrollmentId);
if (!$requirementStmt->execute()) {
    error_log("Enrollment requirements query failed: " . $requirementStmt->error);
    $requirementStmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment requirements could not be loaded."]);
    $conn->close();
    exit;
}
$requirementData = [
    "report_card_front" => null,
    "report_card_back" => null,
    "psa_birth_certificate" => null,
    "good_moral" => null,
    "certificate_of_transfer" => null,
    "report_card_front_received" => null,
    "report_card_back_received" => null,
    "psa_birth_certificate_received" => null,
    "good_moral_received" => null,
    "uploaded_at" => null
];
$requirementFieldsForMerge = [
    "report_card_front", "report_card_back", "psa_birth_certificate",
    "good_moral", "certificate_of_transfer"
];
$checklistFieldsForMerge = [
    "report_card_front_received", "report_card_back_received",
    "psa_birth_certificate_received", "good_moral_received"
];
$requirementRows = $requirementStmt->get_result();
while ($requirementRow = $requirementRows->fetch_assoc()) {
    foreach ($requirementFieldsForMerge as $field) {
        if ($requirementData[$field] === null && !empty($requirementRow[$field])) {
            $requirementData[$field] = $requirementRow[$field];
        }
    }
    foreach ($checklistFieldsForMerge as $field) {
        if ($requirementData[$field] === null && $requirementRow[$field] !== null) {
            $requirementData[$field] = $requirementRow[$field];
        }
    }
    if ($requirementData["uploaded_at"] === null) {
        $requirementData["uploaded_at"] = $requirementRow["uploaded_at"];
    }
}
$requirementStmt->close();
foreach ($requirementData as $field => $value) {
    $record[$field] = $value;
}

try {
    $record = decrypt_student_identity($record);
    $record["is_pwd"] = $record["is_pwd"] === null
        ? null
        : enrollment_learner_answer((string)$record["is_pwd"]);
    $record["pwd_specification"] = decrypt_enrollment_learner_value(
        "pwd_specification",
        $record["pwd_specification_ciphertext"],
        $record["pwd_specification_nonce"],
        $record["pwd_specification_tag"]
    );
    $record["is_4ps_beneficiary"] = $record["is_4ps_beneficiary"] === null
        ? null
        : enrollment_learner_answer((string)$record["is_4ps_beneficiary"]);
    $record["four_ps_household_id"] = decrypt_enrollment_learner_value(
        "four_ps_household_id",
        $record["four_ps_household_id_ciphertext"],
        $record["four_ps_household_id_nonce"],
        $record["four_ps_household_id_tag"]
    );
} catch (Throwable $exception) {
    error_log("Admin enrollment identity decryption failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student enrollment record could not be loaded."]);
    $conn->close();
    exit;
}
$studentId = (int)$record["student_id"];
if ($record["enrollment_period_id"] === null) {
    $attempts = $conn->prepare(
        "SELECT enrollment_id, enrollment_period_id, school_year, semester, grade_level,
                enrollment_status, rejection_reason, submitted_at, section_id
         FROM enrollments
         WHERE student_id = ? AND enrollment_period_id IS NULL
           AND school_year IS NOT DISTINCT FROM ?
           AND semester IS NOT DISTINCT FROM ?
         ORDER BY submitted_at, enrollment_id"
    );
    if (!$attempts) {
        error_log("Legacy enrollment attempt history prepare failed: " . $conn->error);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment attempt history could not be loaded."]);
        $conn->close();
        exit;
    }
    $legacySchoolYear = $record["school_year"];
    $legacySemester = $storedSemester;
    $attempts->bind_param("iss", $studentId, $legacySchoolYear, $legacySemester);
} else {
    $attempts = $conn->prepare(
        "SELECT e.enrollment_id, e.enrollment_period_id, e.school_year,
                CASE
                    WHEN e.grade_level BETWEEN 11 AND 12
                    THEN COALESCE(e.semester, p.semester)
                    ELSE NULL
                END AS semester,
                e.grade_level,
                e.enrollment_status, e.rejection_reason, e.submitted_at, e.section_id
         FROM enrollments e
         LEFT JOIN enrollment_periods p ON p.enrollment_period_id = e.enrollment_period_id
         WHERE e.student_id = ? AND e.enrollment_period_id = ?
         ORDER BY e.submitted_at, e.enrollment_id"
    );
    if (!$attempts) {
        error_log("Enrollment attempt history prepare failed: " . $conn->error);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment attempt history could not be loaded."]);
        $conn->close();
        exit;
    }
    $recordPeriodId = (int)$record["enrollment_period_id"];
    $attempts->bind_param("ii", $studentId, $recordPeriodId);
}
if (!$attempts->execute()) {
    error_log("Enrollment attempt history query failed: " . $attempts->error);
    $attempts->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment attempt history could not be loaded."]);
    $conn->close();
    exit;
}
$attemptHistory = [];
$attemptResult = $attempts->get_result();
while ($attempt = $attemptResult->fetch_assoc()) {
    $attempt["enrollment_id"] = (int)$attempt["enrollment_id"];
    $attempt["enrollment_period_id"] = $attempt["enrollment_period_id"] === null
        ? null
        : (int)$attempt["enrollment_period_id"];
    $attempt["grade_level"] = (int)$attempt["grade_level"];
    $attempt["semester"] = enrollment_semester_for_display(
        $attempt["grade_level"],
        $attempt["semester"]
    );
    $attempt["section_id"] = $attempt["section_id"] === null ? null : (int)$attempt["section_id"];
    $attemptRequiresSemester = $attempt["grade_level"] >= 11;
    if ($attempt["enrollment_period_id"] === null
        && (empty($attempt["school_year"])
            || ($attemptRequiresSemester && empty($attempt["semester"])))) {
        $attempt["period_label"] = "Legacy Enrollment – Period Not Recorded";
    } elseif ($attempt["enrollment_period_id"] === null) {
        $attempt["period_label"] = "Legacy Enrollment – "
            . $attempt["school_year"]
            . ($attempt["semester"] === null ? "" : " – " . $attempt["semester"]);
    }
    $attemptHistory[] = $attempt;
}
$attempts->close();
unset(
    $record["student_id"],
    $record["lrn_ciphertext"], $record["lrn_nonce"], $record["lrn_tag"],
    $record["cellphone_ciphertext"], $record["cellphone_nonce"], $record["cellphone_tag"],
    $record["email_ciphertext"], $record["email_nonce"], $record["email_tag"],
    $record["pwd_specification_ciphertext"], $record["pwd_specification_nonce"],
    $record["pwd_specification_tag"], $record["four_ps_household_id_ciphertext"],
    $record["four_ps_household_id_nonce"], $record["four_ps_household_id_tag"]
);
$record["enrollment_id"] = (int)$record["enrollment_id"];
$record["enrollment_period_id"] = $record["enrollment_period_id"] === null
    ? null
    : (int)$record["enrollment_period_id"];
$record["grade_level"] = (int)$record["grade_level"];
$record["section_id"] = $record["section_id"] === null ? null : (int)$record["section_id"];
$recordRequiresSemester = $record["grade_level"] >= 11;
$record["period_label"] = $record["enrollment_period_id"] === null
    ? ((empty($record["school_year"])
        || ($recordRequiresSemester && empty($record["semester"])))
        ? "Legacy Enrollment – Period Not Recorded"
        : "Legacy Enrollment – " . $record["school_year"]
            . ($record["semester"] === null ? "" : " – " . $record["semester"]))
    : null;

$requirementFields = [
    "report_card_front" => "Report Card Front",
    "report_card_back" => "Report Card Back",
    "psa_birth_certificate" => "PSA / Birth Certificate",
    "good_moral" => "Good Moral Certificate",
    "certificate_of_transfer" => "Certificate of Transfer"
];
$requirements = [];
foreach ($requirementFields as $field => $label) {
    $requirements[] = [
        "type" => $field,
        "label" => $label,
        "submitted" => !empty($record[$field]),
        "view_url" => empty($record[$field])
            ? null
            : "view_enrollment_requirement.php?enrollment_id=" . $enrollmentId . "&type=" . rawurlencode($field)
    ];
    unset($record[$field]);
}
$record["requirements"] = $requirements;
$record["attempt_history"] = $attemptHistory;
$conn->close();

echo json_encode(["success" => true, "student_enrollment" => $record], JSON_INVALID_UTF8_SUBSTITUTE);
?>
