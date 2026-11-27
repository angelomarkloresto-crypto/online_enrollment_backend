<?php
include "../config/cors.php";
require_once "../config/db.php";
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
$stage = "reference_creation";
try {
    $token = bin2hex(random_bytes(16));
    $fileName = "report_" . $token . "." . $extension;
    $objectPath = "pending/" . $token . "." . $extension;
    $reference = supabase_storage_reference("ocr-temp", $objectPath);

    $stage = "storage_request";
    ocr_upload_and_store_session_reference(
        $fileName,
        $reference,
        static function () use ($objectPath, $file, $mime): string {
            return supabase_storage_upload_file(
                "ocr-temp",
                $objectPath,
                $file["tmp_name"],
                $mime,
                10 * 1024 * 1024
            );
        },
        $conn,
        null,
        static function (string $phase) use (&$stage): void {
            $stage = $phase;
        }
    );

    $stage = "session_persist";
    if (!session_write_close()) {
        throw new RuntimeException("Could not persist the OCR upload session.");
    }
} catch (Throwable $exception) {
    if ($reference !== null) {
        try {
            supabase_storage_delete($reference);
        } catch (Throwable $cleanupException) {
            error_log(
                "OCR upload cleanup failed (" .
                ocr_storage_failure_diagnostic($cleanupException) .
                ")."
            );
        }
    }
    if (in_array($stage, ["registry_rebind", "registry_persist"], true)) {
        try {
            $roleStatement = $conn->query("SELECT current_user");
            $roleRow = $roleStatement ? $roleStatement->fetch(PDO::FETCH_NUM) : false;
            $roleName = is_array($roleRow) && is_string($roleRow[0] ?? null)
                ? $roleRow[0]
                : null;
            $safeRoleName = $roleName === null
                ? null
                : json_encode(
                    $roleName,
                    JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP
                );
            error_log(
                "OCR registry failure database role at " . $stage . ": "
                . (is_string($safeRoleName) ? $safeRoleName : "unavailable")
            );
        } catch (Throwable $diagnosticException) {
            error_log("OCR registry failure database role at " . $stage . ": unavailable");
        }
    }
    error_log(
        "OCR source upload failed at " . $stage . " (" .
        ocr_storage_failure_diagnostic($exception) . ")."
    );
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Failed to save image for OCR."]);
    exit;
}

$conn->close();
echo json_encode([
    "success" => true,
    "message" => "Image uploaded successfully.",
    "filename" => $fileName,
    "file_name" => $fileName
]);
