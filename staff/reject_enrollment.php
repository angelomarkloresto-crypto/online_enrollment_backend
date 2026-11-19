<?php
error_reporting(0);
ini_set("display_errors", 0);
include "../config/cors.php";
include "../config/db.php";
require_once "../config/staff_auth.php";
staff_start_session();
header("Content-Type: application/json");

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode([
        "success" => false,
        "message" => "Method not allowed."
    ]);
    exit();
}

require_active_staff($conn);
session_write_close();

$enrollment_id = isset($_POST["enrollment_id"]) ? (int)$_POST["enrollment_id"] : 0;
$rejection_reason = trim((string)($_POST["rejection_reason"] ?? ""));

if ($enrollment_id <= 0) {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "Enrollment ID is required."
    ]);
    exit();
}

if ($rejection_reason === "") {
    http_response_code(400);
    echo json_encode([
        "success" => false,
        "message" => "A rejection reason is required."
    ]);
    exit();
}

$stmt = $conn->prepare(
    "UPDATE enrollments
     SET enrollment_status = 'Rejected', rejection_reason = ?
     WHERE enrollment_id = ? AND enrollment_status = 'Pending'"
);
$stmt->bind_param("si", $rejection_reason, $enrollment_id);

if ($stmt->execute()) {
    if ($stmt->affected_rows > 0) {
        echo json_encode([
            "success" => true,
            "message" => "Enrollment rejected successfully."
        ]);
    } else {
        http_response_code(409);
        echo json_encode([
            "success" => false,
            "message" => "Enrollment was not found or is no longer pending."
        ]);
    }
} else {
    echo json_encode([
        "success" => false,
        "message" => $stmt->error
    ]);
}

$stmt->close();
$conn->close();
?>