<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/student_data_protection.php";

header("Content-Type: application/json");
ensure_student_data_protection_ready();
$adminId = require_admin_session($conn);
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    $conn->close();
    exit;
}

$data = json_decode(file_get_contents("php://input"), true);
$studentId = filter_var(is_array($data) ? ($data["student_id"] ?? null) : null, FILTER_VALIDATE_INT);
if (!$studentId || $studentId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid student_id is required."]);
    $conn->close();
    exit;
}

if (!$conn->begin_transaction()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password reset could not be started."]);
    $conn->close();
    exit;
}

$stmt = $conn->prepare(
    "SELECT lrn_ciphertext, lrn_nonce, lrn_tag
     FROM students
     WHERE student_id = ?
     FOR UPDATE"
);
if (!$stmt) {
    $conn->rollback();
    error_log("Admin password reset lookup prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password reset could not be completed."]);
    $conn->close();
    exit;
}
$stmt->bind_param("i", $studentId);
if (!$stmt->execute()) {
    $stmt->close();
    $conn->rollback();
    error_log("Admin password reset lookup failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password reset could not be completed."]);
    $conn->close();
    exit;
}
$student = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$student) {
    $conn->rollback();
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Student not found."]);
    $conn->close();
    exit;
}

try {
    $lrn = decrypt_student_value(
        "lrn",
        (string)$student["lrn_ciphertext"],
        (string)$student["lrn_nonce"],
        (string)$student["lrn_tag"]
    );
    $passwordHash = password_hash($lrn, PASSWORD_DEFAULT);
    if ($passwordHash === false) {
        throw new RuntimeException("Password hashing failed.");
    }
} catch (Throwable $exception) {
    $conn->rollback();
    error_log("Admin password reset preparation failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password reset could not be completed."]);
    $conn->close();
    exit;
}

$update = $conn->prepare(
    "UPDATE students SET password = ?, must_change_password = 1 WHERE student_id = ?"
);
if (!$update) {
    $conn->rollback();
    error_log("Admin password reset update prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password reset could not be completed."]);
    $conn->close();
    exit;
}
$update->bind_param("si", $passwordHash, $studentId);
if (!$update->execute() || $update->affected_rows !== 1) {
    $update->close();
    $conn->rollback();
    error_log("Admin password reset update failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password reset could not be completed."]);
    $conn->close();
    exit;
}
$update->close();

$audit = $conn->prepare(
    "INSERT INTO admin_student_password_reset_audit (admin_id, student_id, outcome)
     VALUES (?, ?, 'success')"
);
if (!$audit) {
    $conn->rollback();
    error_log("Admin password reset audit prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password reset could not be completed."]);
    $conn->close();
    exit;
}
$audit->bind_param("ii", $adminId, $studentId);
if (!$audit->execute()) {
    $audit->close();
    $conn->rollback();
    error_log("Admin password reset audit insert failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password reset could not be completed."]);
    $conn->close();
    exit;
}
$audit->close();
if (!$conn->commit()) {
    $conn->rollback();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password reset could not be completed."]);
    $conn->close();
    exit;
}

$conn->close();
echo json_encode(["success" => true, "must_change_password" => true, "message" => "Student password reset successfully."]);
?>
