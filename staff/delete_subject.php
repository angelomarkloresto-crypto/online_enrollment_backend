<?php
include "../config/cors.php";
include "../config/db.php";
require_once "../config/staff_auth.php";
header("Content-Type: application/json");
require_active_staff($conn);

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Method not allowed."]);
    exit();
}

$subject_id = $_POST['subject_id'] ?? null;

if (!$subject_id) {
    echo json_encode([
        "success" => false,
        "message" => "Subject ID is required."
    ]);
    exit();
}

$stmt = $conn->prepare("DELETE FROM subjects WHERE subject_id = ?");
$stmt->bind_param("i", $subject_id);

if ($stmt->execute()) {
    echo json_encode([
        "success" => true,
        "message" => "Subject deleted successfully."
    ]);
} else {
    echo json_encode([
        "success" => false,
        "message" => $stmt->error
    ]);
}

$stmt->close();
$conn->close();
?>
