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
$file = $_FILES["report_card"] ?? $_FILES["image"] ?? $_FILES["file"] ?? null;
if (!is_array($file) || ($file["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    || ($file["size"] ?? 0) < 1 || $file["size"] > 10 * 1024 * 1024
    || !is_uploaded_file((string)($file["tmp_name"] ?? ""))) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid image no larger than 10MB is required."]);
    $conn->close();
    exit;
}

$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime = $finfo === false ? false : finfo_file($finfo, $file["tmp_name"]);
if ($finfo !== false) {
    finfo_close($finfo);
}
$allowedTypes = ["image/jpeg" => "jpg", "image/png" => "png"];
if ($mime === false || !isset($allowedTypes[$mime])) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Only JPG and PNG are allowed."]);
    $conn->close();
    exit;
}

$reference = null;
try {
    $token = bin2hex(random_bytes(16));
    $fileName = "report_" . $token . "." . $allowedTypes[$mime];
    $reference = supabase_storage_upload_file(
        "ocr-temp",
        "pending/" . $token . "." . $allowedTypes[$mime],
        $file["tmp_name"],
        $mime,
        10 * 1024 * 1024
    );
    if (!isset($_SESSION["ocr_uploads"]) || !is_array($_SESSION["ocr_uploads"])) {
        $_SESSION["ocr_uploads"] = [];
    }
    $_SESSION["ocr_uploads"][$fileName] = [
        "reference" => $reference,
        "student_id" => $studentId,
        "created_at" => time()
    ];
    session_write_close();
    $conn->close();
} catch (Throwable $exception) {
    if ($reference !== null) {
        try {
            supabase_storage_delete($reference);
        } catch (Throwable $cleanupException) {
            error_log("Failed OCR upload could not be removed from Storage.");
        }
    }
    error_log("OCR source upload failed: " . get_class($exception));
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Failed to save image for OCR."]);
    $conn->close();
    exit;
}

echo json_encode([
    "success" => true,
    "message" => "Image uploaded successfully.",
    "filename" => $fileName,
    "file_name" => $fileName
]);
