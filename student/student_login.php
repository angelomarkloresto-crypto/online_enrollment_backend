<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";

header("Content-Type: application/json");
ensure_student_data_protection_ready();

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    exit;
}

$identifier = trim((string)($_POST["identifier"] ?? $_POST["login_identifier"] ?? $_POST["email"] ?? $_POST["gmail"] ?? ""));
$password = (string)($_POST["password"] ?? "");
if ($identifier === "" || $password === "") {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Login identifier and password are required."]);
    exit;
}

if (filter_var($identifier, FILTER_VALIDATE_EMAIL) !== false) {
    $normalizedEmail = normalize_student_email($identifier);
    $lookupField = "email_lookup";
    $lookupValue = $normalizedEmail === null ? "" : student_lookup_digest("email", $normalizedEmail);
} else {
    $normalizedPhone = normalize_student_phone_number($identifier);
    $lookupField = "cellphone_lookup";
    $lookupValue = $normalizedPhone === null ? "" : student_lookup_digest("cellphone_no", $normalizedPhone);
}
if ($lookupValue === "") {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Invalid identifier or password."]);
    $conn->close();
    exit;
}

$stmt = $conn->prepare(
    "SELECT student_id, first_name, last_name, password, must_change_password,
            lrn_ciphertext, lrn_nonce, lrn_tag,
            cellphone_ciphertext, cellphone_nonce, cellphone_tag,
            email_ciphertext, email_nonce, email_tag
     FROM students
     WHERE " . $lookupField . " = ?
     LIMIT 1"
);
if (!$stmt) {
    error_log("Student login prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Login could not be completed."]);
    $conn->close();
    exit;
}
$stmt->bind_param("s", $lookupValue);
if (!$stmt->execute()) {
    error_log("Student login lookup failed: " . $stmt->error);
    $stmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Login could not be completed."]);
    $conn->close();
    exit;
}
$student = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$student || !password_verify($password, $student["password"])) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Invalid identifier or password."]);
    $conn->close();
    exit;
}

try {
    $student = decrypt_student_identity($student);
    student_login_session($student, $conn);
} catch (Throwable $exception) {
    error_log("Student login identity handling failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Login could not be completed."]);
    $conn->close();
    exit;
}

echo json_encode([
    "success" => true,
    "message" => (int)$student["must_change_password"] === 1
        ? "Password change is required before continuing."
        : "Login successful.",
    "must_change_password" => (int)$student["must_change_password"] === 1,
    "student" => [
        "student_id" => (int)$student["student_id"],
        "lrn" => $student["lrn"],
        "first_name" => $student["first_name"],
        "last_name" => $student["last_name"],
        "email" => $student["email"],
        "gmail" => $student["email"]
    ]
]);

$conn->close();
?>
