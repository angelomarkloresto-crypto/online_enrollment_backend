<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/student_password.php";

header("Content-Type: application/json");
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    exit;
}

$identity = require_student_session($conn, true);
$currentPassword = (string)($_POST["current_password"] ?? "");
$newPassword = (string)($_POST["new_password"] ?? "");
$confirmPassword = (string)($_POST["confirm_password"] ?? "");
if ($currentPassword === "" || $newPassword === "" || $confirmPassword === "") {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Please complete all fields."]);
    exit;
}
if ($newPassword !== $confirmPassword) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Password confirmation does not match."]);
    exit;
}
if (!student_password_is_valid($newPassword)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Password must be at least 8 characters."]);
    exit;
}

$studentId = (int)$identity["student_id"];
$read = $conn->prepare("SELECT password FROM students WHERE student_id = ? LIMIT 1");
if (!$read) {
    error_log("Student password lookup prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password change could not be completed."]);
    $conn->close();
    exit;
}
$read->bind_param("i", $studentId);
if (!$read->execute()) {
    error_log("Student password lookup failed: " . $read->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password change could not be completed."]);
    $read->close();
    $conn->close();
    exit;
}
$row = $read->get_result()->fetch_assoc();
$read->close();
if (!$row || !password_verify($currentPassword, $row["password"])) {
    http_response_code(401);
    echo json_encode(["success" => false, "message" => "Current password is incorrect."]);
    $conn->close();
    exit;
}

$passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
if ($passwordHash === false) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password change could not be completed."]);
    $conn->close();
    exit;
}
$update = $conn->prepare(
    "UPDATE students SET password = ?, must_change_password = 0 WHERE student_id = ?"
);
if (!$update) {
    error_log("Student password update prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password change could not be completed."]);
    $conn->close();
    exit;
}
$update->bind_param("si", $passwordHash, $studentId);
if (!$update->execute() || $update->affected_rows !== 1) {
    error_log("Student password update failed: " . $update->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Password change could not be completed."]);
    $update->close();
    $conn->close();
    exit;
}
$update->close();
$_SESSION["must_change_password"] = 0;
session_regenerate_id(true);
echo json_encode(["success" => true, "message" => "Password changed successfully."]);
$conn->close();
?>
