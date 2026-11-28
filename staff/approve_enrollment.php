<?php
error_reporting(0);
ini_set("display_errors", 0);
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/staff_auth.php";
require_once __DIR__ . "/../config/enrollment_mailer.php";
require_once "../config/section_assignment.php";
staff_start_session();

header("Content-Type: application/json");
ensure_student_data_protection_ready();

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method not allowed."]);
    exit();
}

require_active_staff($conn);
session_write_close();

$enrollmentId = filter_var($_POST["enrollment_id"] ?? null, FILTER_VALIDATE_INT);
if (!$enrollmentId || $enrollmentId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Enrollment ID is required."]);
    $conn->close();
    exit();
}

$conn->begin_transaction();
$stmt = $conn->prepare(
    "SELECT
        e.grade_level,
        e.strand_id,
        e.semester,
        e.section_id,
        e.enrollment_mode,
        e.enrollment_status,
        e.student_id
     FROM enrollments e
     WHERE e.enrollment_id = ?
     FOR UPDATE"
);
if (!$stmt) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the enrollment."]);
    $conn->close();
    exit();
}

$stmt->bind_param("i", $enrollmentId);
if (!$stmt->execute()) {
    $stmt->close();
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the enrollment."]);
    $conn->close();
    exit();
}

$result = $stmt->get_result();
if ($result->num_rows === 0) {
    $stmt->close();
    $conn->rollback();
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Enrollment not found."]);
    $conn->close();
    exit();
}

$enrollment = $result->fetch_assoc();
$stmt->close();

if ($enrollment["enrollment_status"] !== "Pending") {
    $conn->rollback();
    http_response_code(409);
    echo json_encode([
        "success" => false,
        "already_processed" => $enrollment["enrollment_status"] === "Approved",
        "enrollment_status" => $enrollment["enrollment_status"],
        "message" => $enrollment["enrollment_status"] === "Approved"
            ? "Enrollment is already approved. No additional confirmation email was sent."
            : "Only pending enrollments can be approved."
    ]);
    $conn->close();
    exit();
}

$gradeLevel = (int)$enrollment["grade_level"];
$strandId = $enrollment["strand_id"] === null || $enrollment["strand_id"] === ""
    ? null
    : (int)$enrollment["strand_id"];
try {
    $semester = section_semester_for_grade($gradeLevel, $enrollment["semester"]);
} catch (InvalidArgumentException $exception) {
    $conn->rollback();
    http_response_code(409);
    echo json_encode([
        "success" => false,
        "message" => "The enrollment has no valid semester for its grade level and cannot be approved."
    ]);
    $conn->close();
    exit();
}
if ($gradeLevel >= 11 && $strandId === null) {
    $conn->rollback();
    http_response_code(409);
    echo json_encode([
        "success" => false,
        "message" => "The enrollment has no valid strand for its grade level and cannot be approved."
    ]);
    $conn->close();
    exit();
}
$section = null;

if ($enrollment["enrollment_mode"] === "online" && $enrollment["section_id"] !== null) {
    $previousSectionId = (int)$enrollment["section_id"];
    $previousSectionStmt = $conn->prepare(
        "SELECT section_id, section_name, grade_level, strand_id, semester
         FROM sections
         WHERE section_id = ? AND status = 'active'
           AND current_capacity < max_capacity
         FOR UPDATE"
    );
    if (!$previousSectionStmt) {
        $conn->rollback();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not validate the pending section assignment."]);
        $conn->close();
        exit();
    }
    $previousSectionStmt->bind_param("i", $previousSectionId);
    if (!$previousSectionStmt->execute()) {
        $previousSectionStmt->close();
        $conn->rollback();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not validate the pending section assignment."]);
        $conn->close();
        exit();
    }
    $previousSectionResult = $previousSectionStmt->get_result();
    if ($previousSectionResult->num_rows === 1) {
        $previousSection = $previousSectionResult->fetch_assoc();
        $strandMatches = $gradeLevel < 11
            || (int)$previousSection["strand_id"] === $strandId;
        $semesterMatches = section_matches_enrollment_semester(
            $gradeLevel,
            $previousSection["semester"] ?? null,
            $semester
        );
        if ((int)$previousSection["grade_level"] === $gradeLevel && $strandMatches && $semesterMatches) {
            $section = $previousSection;
        }
    }
    $previousSectionStmt->close();
}

if ($section === null) {
    try {
        $section = find_heterogeneous_section($conn, $gradeLevel, $strandId, $semester, true);
    } catch (RuntimeException $exception) {
        $conn->rollback();
        error_log("Section assignment failed: " . $exception->getMessage());
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not find an available section."]);
        $conn->close();
        exit();
    }
}

if ($section === null) {
    $conn->rollback();
    http_response_code(409);
    echo json_encode([
        "success" => false,
        "message" => "No available section for this grade level and strand."
    ]);
    $conn->close();
    exit();
}

$approve = $conn->prepare(
    "UPDATE enrollments
     SET enrollment_status = 'Approved', section_id = ?
     WHERE enrollment_id = ? AND enrollment_status = 'Pending'"
);
if (!$approve) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment approval could not be completed."]);
    $conn->close();
    exit();
}
$approve->bind_param("ii", $section["section_id"], $enrollmentId);

if (!$approve->execute() || $approve->affected_rows !== 1) {
    $approve->close();
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment approval could not be completed."]);
    $conn->close();
    exit();
}
$approve->close();

$updateCapacity = $conn->prepare(
    "UPDATE sections
     SET current_capacity = current_capacity + 1
     WHERE section_id = ? AND status = 'active' AND current_capacity < max_capacity"
);
if (!$updateCapacity) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment approval could not be completed."]);
    $conn->close();
    exit();
}
$updateCapacity->bind_param("i", $section["section_id"]);
$capacityUpdated = $updateCapacity->execute() && $updateCapacity->affected_rows === 1;
$updateCapacity->close();

if (!$capacityUpdated) {
    $conn->rollback();
    http_response_code(409);
    echo json_encode(["success" => false, "message" => "The selected section no longer has available capacity."]);
    $conn->close();
    exit();
}

$approvedQuery = $conn->prepare(
    "SELECT
        e.student_id,
        e.grade_level,
        e.enrollment_status,
        s.first_name,
        s.middle_name,
        s.last_name,
        s.extension_name,
        s.lrn_ciphertext,
        s.lrn_nonce,
        s.lrn_tag,
        s.email_ciphertext,
        s.email_nonce,
        s.email_tag,
        sec.section_name
     FROM enrollments e
     INNER JOIN students s ON s.student_id = e.student_id
     LEFT JOIN sections sec ON sec.section_id = e.section_id
     WHERE e.enrollment_id = ? AND e.enrollment_status = 'Approved'
     FOR UPDATE OF e, s"
);
if (!$approvedQuery) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load approved enrollment details."]);
    $conn->close();
    exit();
}
$approvedQuery->bind_param("i", $enrollmentId);
if (!$approvedQuery->execute()) {
    $approvedQuery->close();
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load approved enrollment details."]);
    $conn->close();
    exit();
}
$approvedResult = $approvedQuery->get_result();
if ($approvedResult->num_rows !== 1) {
    $approvedQuery->close();
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Approved enrollment details were not found."]);
    $conn->close();
    exit();
}
$approvedEnrollment = $approvedResult->fetch_assoc();
$approvedQuery->close();

try {
    $approvedEnrollment["lrn"] = decrypt_student_value(
        "lrn",
        (string)$approvedEnrollment["lrn_ciphertext"],
        (string)$approvedEnrollment["lrn_nonce"],
        (string)$approvedEnrollment["lrn_tag"]
    );
    $recipientEmail = $approvedEnrollment["email_ciphertext"] === null
        ? null
        : decrypt_student_value(
            "email",
            (string)$approvedEnrollment["email_ciphertext"],
            (string)$approvedEnrollment["email_nonce"],
            (string)$approvedEnrollment["email_tag"]
        );
} catch (Throwable $exception) {
    $conn->rollback();
    error_log("Enrollment approval identity decryption failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment approval could not be completed."]);
    $conn->close();
    exit();
}
$hasValidEmail = filter_var((string)$recipientEmail, FILTER_VALIDATE_EMAIL) !== false;
$encryptedRecipient = $hasValidEmail ? encrypt_student_value("email", $recipientEmail) : null;
$recipientEmail = $hasValidEmail ? $recipientEmail : null;
$initialEmailStatus = $hasValidEmail ? "Pending" : "Skipped";
$emailLog = $conn->prepare(
    "INSERT INTO enrollment_email_logs
        (enrollment_id, student_id, recipient_email_ciphertext, recipient_email_nonce,
         recipient_email_tag, email_type, status)
     VALUES (?, ?, ?, ?, ?, 'enrollment_approval', ?)"
);
if (!$emailLog) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Enrollment approval could not be recorded. Please try again."
    ]);
    $conn->close();
    exit();
}
$recipientCiphertext = $encryptedRecipient["ciphertext"] ?? null;
$recipientNonce = $encryptedRecipient["nonce"] ?? null;
$recipientTag = $encryptedRecipient["tag"] ?? null;
$emailLog->bind_param(
    "iissss",
    $enrollmentId,
    $approvedEnrollment["student_id"],
    $recipientCiphertext,
    $recipientNonce,
    $recipientTag,
    $initialEmailStatus
);
if (!$emailLog->execute()) {
    $emailLog->close();
    $conn->rollback();
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Enrollment approval could not be recorded. Please try again."
    ]);
    $conn->close();
    exit();
}
$emailLogId = $conn->insert_id;
$emailLog->close();

if (!$conn->commit()) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment approval could not be committed."]);
    $conn->close();
    exit();
}

$studentName = trim(implode(" ", array_filter([
    $approvedEnrollment["first_name"],
    $approvedEnrollment["middle_name"],
    $approvedEnrollment["last_name"],
    $approvedEnrollment["extension_name"]
], static function ($part) {
    return trim((string)$part) !== "";
})));
$mailResult = $hasValidEmail
    ? attempt_enrollment_approval_email([
        "student_name" => $studentName,
        "lrn" => $approvedEnrollment["lrn"],
        "email" => $recipientEmail,
        "grade_level" => $approvedEnrollment["grade_level"],
        "section_name" => $approvedEnrollment["section_name"]
    ])
    : ["sent" => false, "skipped" => true, "error" => null];
$emailSkipped = !empty($mailResult["skipped"]);
$emailStatus = $mailResult["sent"] ? "Sent" : ($emailSkipped ? "Skipped" : "Failed");
$safeError = $mailResult["sent"] || $emailSkipped ? null : $mailResult["error"];
$updateEmailLog = $conn->prepare(
    "UPDATE enrollment_email_logs
     SET status = ?,
         attempt_count = attempt_count + 1,
         last_attempt_at = CURRENT_TIMESTAMP,
         sent_at = CASE WHEN ? = 'Sent' THEN CURRENT_TIMESTAMP ELSE NULL END,
         error_details = ?
     WHERE email_log_id = ? AND status = 'Pending'"
);

$emailStatusRecorded = $emailStatus === "Skipped";
if ($updateEmailLog) {
    if ($emailStatus !== "Skipped") {
        $updateEmailLog->bind_param("sssi", $emailStatus, $emailStatus, $safeError, $emailLogId);
        $emailStatusRecorded = $updateEmailLog->execute() && $updateEmailLog->affected_rows === 1;
    }
    $updateEmailLog->close();
}

$conn->close();

if (!$emailStatusRecorded) {
    error_log("Enrollment confirmation email result could not be recorded for email_log_id " . $emailLogId . ".");
    echo json_encode([
        "success" => true,
        "approval_status" => "Approved",
        "email_status" => "Pending",
        "email_log_id" => $emailLogId,
        "message" => "Enrollment approved, but the email result could not be recorded. Do not retry approval; contact an administrator."
    ]);
    exit();
}

echo json_encode([
    "success" => true,
    "approval_status" => "Approved",
    "email_status" => $emailStatus,
    "email_log_id" => $emailLogId,
    "message" => $emailStatus === "Sent"
        ? "Enrollment approved and confirmation email sent."
        : ($emailStatus === "Skipped"
            ? "Enrollment approved. No confirmation email was sent because no valid email address is on file."
            : "Enrollment approved, but the confirmation email failed. An authorized staff member can retry it.")
]);
?>
