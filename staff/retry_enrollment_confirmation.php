<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/staff_auth.php";
require_once __DIR__ . "/../config/enrollment_mailer.php";
staff_start_session();
ensure_student_data_protection_ready();

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    exit();
}

require_active_staff($conn);
session_write_close();

$emailLogId = filter_var($_POST["email_log_id"] ?? null, FILTER_VALIDATE_INT);
if (!$emailLogId || $emailLogId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid email_log_id is required."]);
    $conn->close();
    exit();
}

$conn->begin_transaction();
$stmt = $conn->prepare(
    "SELECT
        email_log.email_log_id,
        email_log.status,
        email_log.student_id,
        email_log.recipient_email_ciphertext,
        email_log.recipient_email_nonce,
        email_log.recipient_email_tag,
        e.enrollment_status,
        e.grade_level,
        e.section_id,
        s.first_name,
        s.middle_name,
        s.last_name,
        s.extension_name,
        s.lrn_ciphertext,
        s.lrn_nonce,
        s.lrn_tag,
        sec.section_name
     FROM enrollment_email_logs email_log
     INNER JOIN enrollments e ON e.enrollment_id = email_log.enrollment_id
     INNER JOIN students s ON s.student_id = email_log.student_id
     LEFT JOIN sections sec ON sec.section_id = e.section_id
     WHERE email_log.email_log_id = ?
       AND email_log.email_type = 'enrollment_approval'
     FOR UPDATE OF email_log, e, s"
);
if (!$stmt) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the email record."]);
    $conn->close();
    exit();
}

$stmt->bind_param("i", $emailLogId);
if (!$stmt->execute()) {
    $stmt->close();
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the email record."]);
    $conn->close();
    exit();
}

$result = $stmt->get_result();
if ($result->num_rows !== 1) {
    $stmt->close();
    $conn->rollback();
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Email record not found."]);
    $conn->close();
    exit();
}

$emailRecord = $result->fetch_assoc();
$stmt->close();
try {
    $emailRecord["lrn"] = decrypt_student_value(
        "lrn",
        (string)$emailRecord["lrn_ciphertext"],
        (string)$emailRecord["lrn_nonce"],
        (string)$emailRecord["lrn_tag"]
    );
    $emailRecord["recipient_email"] = $emailRecord["recipient_email_ciphertext"] === null
        ? null
        : decrypt_student_value(
            "email",
            (string)$emailRecord["recipient_email_ciphertext"],
            (string)$emailRecord["recipient_email_nonce"],
            (string)$emailRecord["recipient_email_tag"]
        );
} catch (Throwable $exception) {
    $conn->rollback();
    error_log("Enrollment email retry identity decryption failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the email record."]);
    $conn->close();
    exit();
}

if ($emailRecord["enrollment_status"] !== "Approved") {
    $conn->rollback();
    http_response_code(409);
    echo json_encode(["success" => false, "message" => "Only approved enrollments can receive a confirmation email."]);
    $conn->close();
    exit();
}

if ($emailRecord["status"] !== "Failed") {
    $conn->rollback();
    http_response_code(409);
    echo json_encode([
        "success" => false,
        "email_status" => $emailRecord["status"],
        "message" => $emailRecord["status"] === "Sent"
            ? "The confirmation email has already been sent."
            : "The confirmation email is already pending; it was not sent again."
    ]);
    $conn->close();
    exit();
}

$claim = $conn->prepare(
    "UPDATE enrollment_email_logs
     SET status = 'Pending', error_details = NULL
     WHERE email_log_id = ? AND status = 'Failed'"
);
if (!$claim) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not prepare the email retry."]);
    $conn->close();
    exit();
}
$claim->bind_param("i", $emailLogId);
$claimed = $claim->execute() && $claim->affected_rows === 1;
$claim->close();
if (!$claimed || !$conn->commit()) {
    $conn->rollback();
    http_response_code(409);
    echo json_encode(["success" => false, "message" => "The email retry could not be claimed."]);
    $conn->close();
    exit();
}

$studentName = trim(implode(" ", array_filter([
    $emailRecord["first_name"],
    $emailRecord["middle_name"],
    $emailRecord["last_name"],
    $emailRecord["extension_name"]
], static function ($part) {
    return trim((string)$part) !== "";
})));
$mailResult = attempt_enrollment_approval_email([
    "student_name" => $studentName,
    "lrn" => $emailRecord["lrn"],
    "email" => $emailRecord["recipient_email"],
    "grade_level" => $emailRecord["grade_level"],
    "section_name" => $emailRecord["section_name"]
]);
$emailSkipped = !empty($mailResult["skipped"]);
$emailStatus = $mailResult["sent"] ? "Sent" : ($emailSkipped ? "Skipped" : "Failed");
$safeError = $mailResult["sent"] || $emailSkipped ? null : $mailResult["error"];
$update = $conn->prepare(
    "UPDATE enrollment_email_logs
     SET status = ?,
         attempt_count = attempt_count + 1,
         last_attempt_at = CURRENT_TIMESTAMP,
         sent_at = CASE WHEN ? = 'Sent' THEN CURRENT_TIMESTAMP ELSE NULL END,
         error_details = ?
     WHERE email_log_id = ? AND status = 'Pending'"
);
$recorded = false;
if ($update) {
    $update->bind_param("sssi", $emailStatus, $emailStatus, $safeError, $emailLogId);
    $recorded = $update->execute() && $update->affected_rows === 1;
    $update->close();
}
$conn->close();

if (!$recorded) {
    error_log("Enrollment confirmation retry result could not be recorded for email_log_id " . $emailLogId . ".");
    echo json_encode([
        "success" => false,
        "email_status" => "Pending",
        "message" => "Email retry result could not be recorded. Do not retry again until an administrator checks the log."
    ]);
    exit();
}

echo json_encode([
    "success" => $mailResult["sent"] || $emailSkipped,
    "email_status" => $emailStatus,
    "message" => $mailResult["sent"]
        ? "Enrollment confirmation email sent."
        : ($emailStatus === "Skipped"
            ? "Confirmation email skipped because no valid email address is on file."
            : "Enrollment confirmation email failed. Check the email log before retrying.")
]);
?>
