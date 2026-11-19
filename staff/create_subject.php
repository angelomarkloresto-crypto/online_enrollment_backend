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

$subject_name = trim($_POST['subject_name'] ?? '');
$subject_code = trim($_POST['subject_code'] ?? '');
$strand_id = isset($_POST['strand_id']) && $_POST['strand_id'] !== '' ? $_POST['strand_id'] : null;

if ($subject_name === '' || $subject_code === '') {
    echo json_encode([
        "success" => false,
        "message" => "Subject name and code are required."
    ]);
    exit();
}

$check = $conn->prepare(
    "SELECT subject_id FROM subjects WHERE subject_name = ? OR subject_code = ?"
);
$check->bind_param("ss", $subject_name, $subject_code);
$check->execute();

if ($check->get_result()->num_rows > 0) {
    echo json_encode([
        "success" => false,
        "message" => "Subject name or code already exists."
    ]);
    $check->close();
    $conn->close();
    exit();
}

$stmt = $conn->prepare(
    "INSERT INTO subjects (subject_name, subject_code, strand_id) VALUES (?, ?, ?)"
);
$stmt->bind_param("ssi", $subject_name, $subject_code, $strand_id);

if ($stmt->execute()) {
    echo json_encode([
        "success" => true,
        "message" => "Subject created successfully."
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
