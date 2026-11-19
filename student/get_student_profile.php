<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";

header("Content-Type: application/json");
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    exit;
}

$identity = require_student_session($conn);
$stmt = $conn->prepare(
    "SELECT
        student_id, first_name, middle_name, last_name, extension_name,
        date_of_birth, sex, age, mother_tongue, house_number_street,
        barangay, city_municipality, province, country, zip_code,
        telephone_no, father_contact_number, mother_contact_number,
        guardian_name, guardian_contact_number, father_name, mother_maiden_name,
        preferred_learning_modality, indigenous_people, ip_specification,
        psa_birth_certificate_no
     FROM students
     WHERE student_id = ?
     LIMIT 1"
);
if (!$stmt) {
    error_log("Student profile prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student profile could not be loaded."]);
    $conn->close();
    exit;
}
$studentId = (int)$identity["student_id"];
$stmt->bind_param("i", $studentId);
if (!$stmt->execute()) {
    error_log("Student profile query failed: " . $stmt->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student profile could not be loaded."]);
    $stmt->close();
    $conn->close();
    exit;
}
$student = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$student) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Student not found."]);
    $conn->close();
    exit;
}

$student["student_id"] = $studentId;
$student["lrn"] = $identity["lrn"];
$student["cellphone_no"] = $identity["cellphone_no"];
$student["email"] = $identity["email"];
echo json_encode(["success" => true, "student" => $student]);
$conn->close();
?>
