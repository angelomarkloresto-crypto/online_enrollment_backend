<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/student_password.php";

header("Content-Type: application/json");
ensure_student_data_protection_ready();

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    exit;
}

$first_name = trim((string)($_POST["first_name"] ?? ""));
$last_name = trim((string)($_POST["last_name"] ?? ""));
$middle_name = trim((string)($_POST["middle_name"] ?? ""));
$extension_name = trim((string)($_POST["extension_name"] ?? $_POST["suffix"] ?? ""));
$lrn = trim((string)($_POST["lrn"] ?? ""));
$emailInput = trim((string)($_POST["email"] ?? $_POST["gmail"] ?? ""));
$email = $emailInput === "" ? null : $emailInput;
$password = (string)($_POST["password"] ?? "");
$date_of_birth = trim((string)($_POST["date_of_birth"] ?? ""));
$sex = trim((string)($_POST["sex"] ?? ""));
$age = filter_var($_POST["age"] ?? null, FILTER_VALIDATE_INT);
$phoneInput = trim((string)($_POST["cellphone_no"] ?? $_POST["contact_no"] ?? $_POST["phone_number"] ?? ""));
$cellphone_no = normalize_student_phone_number($phoneInput);
$father_contact_number = trim((string)($_POST["father_contact_number"] ?? ""));
$mother_contact_number = trim((string)($_POST["mother_contact_number"] ?? ""));
$guardian_name = trim((string)($_POST["guardian_name"] ?? $_POST["guardian_fullname"] ?? ""));
$guardian_contact_number = trim((string)($_POST["guardian_contact_number"] ?? ""));
$mother_tongue = trim((string)($_POST["mother_tongue"] ?? ""));
$province = trim((string)($_POST["province"] ?? ""));
$city_municipality = trim((string)($_POST["city_municipality"] ?? ""));
$barangay = trim((string)($_POST["barangay"] ?? ""));
$house_number_street = trim((string)($_POST["house_number_street"] ?? $_POST["street_house_no"] ?? ""));
$country = trim((string)($_POST["country"] ?? "Philippines"));
$zip_code = trim((string)($_POST["zip_code"] ?? ""));

if ($first_name === "" || $last_name === "" || $lrn === "" || $date_of_birth === ""
    || $sex === "" || !$age || $age < 1 || $cellphone_no === null
    || !student_password_is_valid($password)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Required student fields are missing."]);
    exit;
}
if ($email !== null && normalize_student_email($email) === null) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid email address is required when provided."]);
    exit;
}

try {
    $identity = encrypted_student_identity($lrn, $cellphone_no, $email);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Student identity values are invalid."]);
    exit;
} catch (Throwable $exception) {
    error_log("Student registration encryption failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student registration could not be completed."]);
    exit;
}

$check = $conn->prepare(
    "SELECT student_id
     FROM students
     WHERE lrn_lookup = ?
        OR cellphone_lookup = ?
        OR (CAST(? AS BYTEA) IS NOT NULL AND email_lookup = ?)
     LIMIT 1"
);
if (!$check) {
    error_log("Student registration duplicate check prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student registration could not be completed."]);
    $conn->close();
    exit;
}
$emailLookupByteaText = $identity["email_lookup"] === null
    ? null
    : "\\x" . bin2hex($identity["email_lookup"]);
$checkValues = [
    $identity["lrn_lookup"],
    $identity["cellphone_lookup"],
    $emailLookupByteaText,
    $identity["email_lookup"]
];
student_bind_values($check, $checkValues);
if (!$check->execute()) {
    error_log("Student registration duplicate check failed: " . $check->error);
    $check->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student registration could not be completed."]);
    $conn->close();
    exit;
}
if ($check->get_result()->num_rows > 0) {
    $check->close();
    http_response_code(409);
    echo json_encode(["success" => false, "message" => "LRN, phone number, or email is already registered."]);
    $conn->close();
    exit;
}
$check->close();

$hashedPassword = password_hash($password, PASSWORD_DEFAULT);
if ($hashedPassword === false) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student registration could not be completed."]);
    $conn->close();
    exit;
}

$stmt = $conn->prepare(
    "INSERT INTO students (
        lrn_ciphertext, lrn_nonce, lrn_tag, lrn_lookup,
        first_name, middle_name, last_name, extension_name,
        date_of_birth, sex, age,
        mother_tongue, house_number_street, barangay, city_municipality, province,
        country, zip_code,
        cellphone_ciphertext, cellphone_nonce, cellphone_tag, cellphone_lookup,
        father_contact_number, mother_contact_number, guardian_name, guardian_contact_number,
        email_ciphertext, email_nonce, email_tag, email_lookup, password
    ) VALUES (" . implode(",", array_fill(0, 31, "?")) . ")"
);
if (!$stmt) {
    error_log("Student registration insert prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student registration could not be completed."]);
    $conn->close();
    exit;
}

$insertValues = [
    $identity["lrn_ciphertext"],
    $identity["lrn_nonce"],
    $identity["lrn_tag"],
    $identity["lrn_lookup"],
    $first_name,
    $middle_name,
    $last_name,
    $extension_name,
    $date_of_birth,
    $sex,
    (int)$age,
    $mother_tongue,
    $house_number_street,
    $barangay,
    $city_municipality,
    $province,
    $country,
    $zip_code,
    $identity["cellphone_ciphertext"],
    $identity["cellphone_nonce"],
    $identity["cellphone_tag"],
    $identity["cellphone_lookup"],
    $father_contact_number,
    $mother_contact_number,
    $guardian_name,
    $guardian_contact_number,
    $identity["email_ciphertext"],
    $identity["email_nonce"],
    $identity["email_tag"],
    $identity["email_lookup"],
    $hashedPassword
];
student_bind_values($stmt, $insertValues);

try {
    $registered = $stmt->execute();
} catch (PDOException $exception) {
    $registered = false;
    if ($exception->getCode() !== "23505") {
        error_log("Student registration failed: " . $exception->getMessage());
    }
}

if ($registered) {
    echo json_encode([
        "success" => true,
        "message" => "Student registered successfully.",
        "student_id" => $conn->insert_id
    ]);
} elseif ($stmt->errno === 1062) {
    http_response_code(409);
    echo json_encode(["success" => false, "message" => "LRN, phone number, or email is already registered."]);
} else {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student registration could not be completed."]);
}

$stmt->close();
$conn->close();
?>
