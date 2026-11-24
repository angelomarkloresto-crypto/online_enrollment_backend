<?php
include "../config/cors.php";
require_once "../config/student_data_protection.php";
require_once "../config/supabase_storage.php";
require_once "../config/ocr_upload.php";

header("Content-Type: application/json");
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    exit;
}

student_start_session();
$file = $_FILES["report_card"] ?? $_FILES["image"] ?? $_FILES["file"] ?? null;
$uploadValidation = ocr_validate_report_card_upload($file);
if ($uploadValidation === null) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid image no larger than 10MB is required."]);
    exit;
}
$mime = $uploadValidation["mime"];
$extension = $uploadValidation["extension"];

$reference = null;
try {
    $token = bin2hex(random_bytes(16));
    $fileName = "report_" . $token . "." . $extension;
    $reference = supabase_storage_upload_file(
        "ocr-temp",
        "pending/" . $token . "." . $extension,
        $file["tmp_name"],
        $mime,
        10 * 1024 * 1024
    );
    ocr_store_session_upload($fileName, $reference);
    session_write_close();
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
    exit;
}

echo json_encode([
    "success" => true,
    "message" => "Image uploaded successfully.",
    "filename" => $fileName,
    "file_name" => $fileName
]);
