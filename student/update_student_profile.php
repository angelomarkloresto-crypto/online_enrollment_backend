<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";

header("Content-Type: application/json");
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    exit;
}

$identity = require_student_session($conn);
$firstName = trim((string)($_POST["first_name"] ?? ""));
$middleName = trim((string)($_POST["middle_name"] ?? ""));
$lastName = trim((string)($_POST["last_name"] ?? ""));
$extensionName = trim((string)($_POST["extension_name"] ?? $_POST["suffix"] ?? ""));
$phoneInput = trim((string)($_POST["cellphone_no"] ?? $_POST["contact_no"] ?? $_POST["phone_number"] ?? ""));
$phone = normalize_student_phone_number($phoneInput);
$dateOfBirth = trim((string)($_POST["date_of_birth"] ?? ""));
$age = filter_var($_POST["age"] ?? 0, FILTER_VALIDATE_INT);
$fatherContact = trim((string)($_POST["father_contact_number"] ?? ""));
$motherContact = trim((string)($_POST["mother_contact_number"] ?? ""));
$motherTongue = trim((string)($_POST["mother_tongue"] ?? ""));
$street = trim((string)($_POST["house_number_street"] ?? $_POST["street_house_no"] ?? ""));
$barangay = trim((string)($_POST["barangay"] ?? ""));
$city = trim((string)($_POST["city_municipality"] ?? ""));
$province = trim((string)($_POST["province"] ?? ""));
$country = trim((string)($_POST["country"] ?? "Philippines"));
$zipCode = trim((string)($_POST["zip_code"] ?? ""));
$guardianName = trim((string)($_POST["guardian_name"] ?? $_POST["guardian_fullname"] ?? ""));
$guardianContact = trim((string)($_POST["guardian_contact_number"] ?? ""));
$emailProvided = array_key_exists("email", $_POST) || array_key_exists("gmail", $_POST);
$emailInput = trim((string)($_POST["email"] ?? $_POST["gmail"] ?? ""));
$email = $emailProvided ? ($emailInput === "" ? null : $emailInput) : $identity["email"];

if ($phone === null) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid phone number is required."]);
    $conn->close();
    exit;
}
if ($email !== null && normalize_student_email($email) === null) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid email address is required when provided."]);
    $conn->close();
    exit;
}

try {
    $protected = encrypted_student_identity($identity["lrn"], $phone, $email);
} catch (Throwable $exception) {
    error_log("Student profile identity encryption failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Profile update could not be completed."]);
    $conn->close();
    exit;
}

$studentId = (int)$identity["student_id"];
$duplicate = $conn->prepare(
    "SELECT student_id
     FROM students
     WHERE (cellphone_lookup = ? AND student_id <> ?)
        OR (? IS NOT NULL AND email_lookup = ? AND student_id <> ?)
     LIMIT 1"
);
if (!$duplicate) {
    error_log("Student profile duplicate check prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Profile update could not be completed."]);
    $conn->close();
    exit;
}
$duplicateValues = [
    $protected["cellphone_lookup"],
    $studentId,
    $protected["email_lookup"],
    $protected["email_lookup"],
    $studentId
];
student_bind_values($duplicate, $duplicateValues);
if (!$duplicate->execute()) {
    error_log("Student profile duplicate check failed: " . $duplicate->error);
    $duplicate->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Profile update could not be completed."]);
    $conn->close();
    exit;
}
if ($duplicate->get_result()->num_rows > 0) {
    $duplicate->close();
    http_response_code(409);
    echo json_encode(["success" => false, "message" => "Phone number or email is already registered."]);
    $conn->close();
    exit;
}
$duplicate->close();

$stmt = $conn->prepare(
    "UPDATE students SET
        first_name = ?, middle_name = ?, last_name = ?, extension_name = ?,
        cellphone_ciphertext = ?, cellphone_nonce = ?, cellphone_tag = ?, cellphone_lookup = ?,
        date_of_birth = ?, age = ?, father_contact_number = ?, mother_contact_number = ?,
        mother_tongue = ?, house_number_street = ?, barangay = ?, city_municipality = ?,
        province = ?, country = ?, zip_code = ?, guardian_name = ?, guardian_contact_number = ?,
        email_ciphertext = ?, email_nonce = ?, email_tag = ?, email_lookup = ?
     WHERE student_id = ?"
);
if (!$stmt) {
    error_log("Student profile update prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Profile update could not be completed."]);
    $conn->close();
    exit;
}

$values = [
    $firstName,
    $middleName,
    $lastName,
    $extensionName,
    $protected["cellphone_ciphertext"],
    $protected["cellphone_nonce"],
    $protected["cellphone_tag"],
    $protected["cellphone_lookup"],
    $dateOfBirth,
    (int)$age,
    $fatherContact,
    $motherContact,
    $motherTongue,
    $street,
    $barangay,
    $city,
    $province,
    $country,
    $zipCode,
    $guardianName,
    $guardianContact,
    $protected["email_ciphertext"],
    $protected["email_nonce"],
    $protected["email_tag"],
    $protected["email_lookup"],
    $studentId
];
student_bind_values($stmt, $values);
try {
    $updated = $stmt->execute();
} catch (PDOException $exception) {
    $updated = false;
    if ($exception->getCode() === "23505") {
        http_response_code(409);
    } else {
        error_log("Student profile update failed: " . $exception->getMessage());
    }
}

if ($updated) {
    echo json_encode(["success" => true, "message" => "Profile updated successfully."]);
} elseif ($stmt->errno === 1062) {
    http_response_code(409);
    echo json_encode(["success" => false, "message" => "Phone number or email is already registered."]);
} else {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Profile update could not be completed."]);
}

$stmt->close();
$conn->close();
?>
