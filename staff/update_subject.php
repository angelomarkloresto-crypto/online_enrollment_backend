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
$subject_name = trim($_POST['subject_name'] ?? '');
$subject_code = trim($_POST['subject_code'] ?? '');
$strand_id = isset($_POST['strand_id']) && $_POST['strand_id'] !== '' ? $_POST['strand_id'] : null;

if (!$subject_id || $subject_name === '' || $subject_code === '') {
    echo json_encode([
        "success" => false,
        "message" => "Subject information is incomplete."
    ]);
    exit();
}

$check = $conn->prepare(
    "SELECT subject_id FROM subjects WHERE (subject_name = ? OR subject_code = ?) AND subject_id != ?"
);
$check->bind_param("ssi", $subject_name, $subject_code, $subject_id);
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
    "UPDATE subjects SET subject_name = ?, subject_code = ?, strand_id = ? WHERE subject_id = ?"
);
$stmt->bind_param("ssii", $subject_name, $subject_code, $strand_id, $subject_id);

if ($stmt->execute()) {
    echo json_encode([
        "success" => true,
        "message" => "Subject updated successfully."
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
