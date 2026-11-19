<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/supabase_storage.php";

header("Content-Type: application/json");
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    $conn->close();
    exit;
}

$studentId = require_student_id_session($conn);
$enrollmentId = filter_var($_POST["enrollment_id"] ?? null, FILTER_VALIDATE_INT);
if (!$enrollmentId || $enrollmentId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid enrollment_id is required."]);
    $conn->close();
    exit;
}
$ownership = $conn->prepare(
    "SELECT enrollment_id FROM enrollments WHERE enrollment_id = ? AND student_id = ? LIMIT 1"
);
if (!$ownership) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not verify the enrollment."]);
    $conn->close();
    exit;
}
$ownership->bind_param("ii", $enrollmentId, $studentId);
if (!$ownership->execute()) {
    $ownership->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not verify the enrollment."]);
    $conn->close();
    exit;
}
$ownsEnrollment = $ownership->get_result()->num_rows === 1;
$ownership->close();
if (!$ownsEnrollment) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Enrollment not found."]);
    $conn->close();
    exit;
}

$fieldTypes = [
    "report_card_front" => "report_card_front",
    "report_card_back" => "report_card_back",
    "psa_birth_certificate" => "psa_birth_certificate",
    "good_moral" => "good_moral",
    "certificate_of_transfer" => "certificate_of_transfer"
];
$requiredFields = ["report_card_front", "report_card_back", "psa_birth_certificate"];
$extensions = [
    "image/jpeg" => "jpg",
    "image/png" => "png",
    "image/webp" => "webp",
    "application/pdf" => "pdf"
];
$uploadedReferences = [];
$storedPaths = array_fill_keys(array_keys($fieldTypes), null);
try {
    foreach ($fieldTypes as $field => $objectType) {
        $file = $_FILES[$field] ?? null;
        if (!is_array($file) || ($file["error"] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            if (in_array($field, $requiredFields, true)) {
                throw new InvalidArgumentException(ucfirst(str_replace("_", " ", $field)) . " is required.");
            }
            continue;
        }
        if (($file["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
            || ($file["size"] ?? 0) < 1 || $file["size"] > 10 * 1024 * 1024
            || !is_uploaded_file((string)($file["tmp_name"] ?? ""))) {
            throw new InvalidArgumentException("Each requirement must be a valid file no larger than 10MB.");
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo === false ? false : finfo_file($finfo, $file["tmp_name"]);
        if ($finfo !== false) {
            finfo_close($finfo);
        }
        if ($mime === false || !isset($extensions[$mime])) {
            throw new InvalidArgumentException("Requirements must be JPG, PNG, WEBP, or PDF files.");
        }
        $reference = supabase_storage_upload_file(
            "student-documents",
            "enrollments/" . $enrollmentId . "/" . $objectType . "-"
                . bin2hex(random_bytes(16)) . "." . $extensions[$mime],
            $file["tmp_name"],
            $mime,
            10 * 1024 * 1024
        );
        $uploadedReferences[] = $reference;
        $storedPaths[$field] = $reference;
    }

    $stmt = $conn->prepare(
        "INSERT INTO requirements
            (enrollment_id, report_card_front, report_card_back, psa_birth_certificate,
             good_moral, certificate_of_transfer)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        throw new RuntimeException("Could not prepare the requirements record.");
    }
    $stmt->bind_param(
        "isssss",
        $enrollmentId,
        $storedPaths["report_card_front"],
        $storedPaths["report_card_back"],
        $storedPaths["psa_birth_certificate"],
        $storedPaths["good_moral"],
        $storedPaths["certificate_of_transfer"]
    );
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not save the requirements record.");
    }
    $stmt->close();
} catch (InvalidArgumentException $exception) {
    foreach ($uploadedReferences as $reference) {
        try {
            supabase_storage_delete($reference);
        } catch (Throwable $cleanupException) {
            error_log("Invalid enrollment upload could not be removed from Storage.");
        }
    }
    http_response_code(400);
    echo json_encode(["success" => false, "message" => $exception->getMessage()]);
    $conn->close();
    exit;
} catch (Throwable $exception) {
    foreach ($uploadedReferences as $reference) {
        try {
            supabase_storage_delete($reference);
        } catch (Throwable $cleanupException) {
            error_log("Uncommitted enrollment upload could not be removed from Storage.");
        }
    }
    error_log("Enrollment requirements upload failed: " . get_class($exception));
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Requirements could not be uploaded."]);
    $conn->close();
    exit;
}

$conn->close();
echo json_encode(["success" => true, "message" => "Requirements uploaded successfully."]);
