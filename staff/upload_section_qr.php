<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/staff_auth.php";
require_once "../config/supabase_storage.php";

header("Content-Type: application/json");
staff_start_session();
require_active_staff($conn);
session_write_close();

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Invalid request."]);
    $conn->close();
    exit;
}

$sectionId = filter_var($_POST["section_id"] ?? null, FILTER_VALIDATE_INT);
$file = $_FILES["qr_code"] ?? null;
if (!$sectionId || $sectionId < 1 || !is_array($file)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Section and QR Code image are required."]);
    $conn->close();
    exit;
}
if (($file["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
    || ($file["size"] ?? 0) < 1 || $file["size"] > 5 * 1024 * 1024
    || !is_uploaded_file((string)($file["tmp_name"] ?? ""))) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Upload must be a valid image no larger than 5MB."]);
    $conn->close();
    exit;
}

$imageInfo = @getimagesize($file["tmp_name"]);
$allowedTypes = [
    "image/jpeg" => "jpg",
    "image/png" => "png",
    "image/gif" => "gif",
    "image/webp" => "webp"
];
$mime = $imageInfo["mime"] ?? "";
if ($imageInfo === false || !isset($allowedTypes[$mime])) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Upload must be a JPG, PNG, GIF, or WEBP image."]);
    $conn->close();
    exit;
}

$newReference = null;
$stage = "transaction_start";
$transactionStarted = false;
try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException("Could not start the QR update.");
    }
    $transactionStarted = true;
    $stage = "section_lookup_prepare";
    $stmt = $conn->prepare("SELECT adviser_qr FROM sections WHERE section_id = ? FOR UPDATE");
    if (!$stmt) {
        throw new RuntimeException("Could not prepare the section lookup.");
    }
    $stmt->bind_param("i", $sectionId);
    $stage = "section_lookup";
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not load the section.");
    }
    $section = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$section) {
        $conn->rollback();
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Section not found."]);
        $conn->close();
        exit;
    }

    $stage = "object_path_generation";
    $objectPath = "sections/" . $sectionId . "/" . bin2hex(random_bytes(16))
        . "." . $allowedTypes[$mime];
    $stage = "storage_upload";
    $newReference = supabase_storage_upload_file(
        "section-qr-codes",
        $objectPath,
        $file["tmp_name"],
        $mime,
        5 * 1024 * 1024
    );
    $stage = "database_reference_prepare";
    $update = $conn->prepare(
        "UPDATE sections SET adviser_qr = ?, qr_updated_at = CURRENT_TIMESTAMP WHERE section_id = ?"
    );
    if (!$update) {
        throw new RuntimeException("Could not prepare the QR update.");
    }
    $update->bind_param("si", $newReference, $sectionId);
    $stage = "database_reference_update";
    if (!$update->execute() || $update->affected_rows !== 1) {
        $update->close();
        throw new RuntimeException("Could not save the QR reference.");
    }
    $update->close();
    $stage = "database_commit";
    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit the QR update.");
    }
    $transactionStarted = false;
} catch (Throwable $exception) {
    $clientStatus = 500;
    $upstreamHttpStatus = null;
    $curlErrorNumber = null;
    $storageErrorCode = null;
    $storageErrorMessage = null;
    $exceptionMessage = $exception->getMessage();
    $failureCategory = "unexpected_failure";
    if ($stage === "storage_upload") {
        $failureCategory = "unexpected_storage_failure";
        if ($exception instanceof SupabaseStorageConfigurationException) {
            $failureCategory = $exception->diagnosticCode;
            $clientStatus = 503;
        } elseif ($exception instanceof SupabaseStorageException) {
            $failureCategory = $exception->diagnosticCode;
            $clientStatus = 502;
        } elseif ($exception instanceof SupabaseStorageHttpException) {
            $failureCategory = "upstream_http_error";
            $clientStatus = 502;
        } elseif ($exception instanceof InvalidArgumentException) {
            $failureCategory = "invalid_storage_request";
        } elseif (strpos($exceptionMessage, "Supabase Storage") === 0) {
            $failureCategory = "unclassified_storage_failure";
            $clientStatus = 502;
        }
        if ($exception instanceof SupabaseStorageHttpException) {
            $upstreamHttpStatus = $exception->httpStatus;
            $storageErrorCode = $exception->diagnosticCode;
            $storageErrorMessage = $exception->diagnosticMessage;
        } elseif (preg_match('/Supabase Storage returned HTTP ([1-5][0-9]{2})\./', $exceptionMessage, $matches)) {
            $upstreamHttpStatus = (int)$matches[1];
        }
        if (preg_match('/cURL error ([0-9]+)\./', $exceptionMessage, $matches)) {
            $curlErrorNumber = (int)$matches[1];
        }
    }

    $diagnostic = "Section QR update failed at " . $stage
        . " (category=" . $failureCategory . ", exception=" . get_class($exception);
    if ($upstreamHttpStatus !== null) {
        $diagnostic .= ", upstream HTTP " . $upstreamHttpStatus;
    }
    if ($storageErrorCode !== null) {
        $diagnostic .= ", Supabase error " . $storageErrorCode . ": " . $storageErrorMessage;
    }
    if ($curlErrorNumber !== null) {
        $diagnostic .= ", cURL error " . $curlErrorNumber;
    }
    error_log($diagnostic . ").");

    if ($transactionStarted) {
        try {
            if (!$conn->rollback()) {
                error_log("Section QR transaction rollback failed.");
            }
        } catch (Throwable $rollbackException) {
            error_log("Section QR transaction rollback failed (" . get_class($rollbackException) . ").");
        }
    }
    if ($newReference !== null) {
        try {
            supabase_storage_delete($newReference);
        } catch (Throwable $cleanupException) {
            error_log("Section QR cleanup failed after an update failure (" . get_class($cleanupException) . ").");
        }
    }
    http_response_code($clientStatus);
    echo json_encode(["success" => false, "message" => "Could not save the section QR image."]);
    $conn->close();
    exit;
}

$oldReference = (string)($section["adviser_qr"] ?? "");
if ($oldReference !== "" && $oldReference !== $newReference
    && ($oldParsed = supabase_storage_parse_reference($oldReference)) !== null
    && $oldParsed["bucket"] === "section-qr-codes") {
    try {
        supabase_storage_delete($oldReference);
    } catch (Throwable $exception) {
        error_log("Replaced section QR image could not be removed from Supabase Storage.");
    }
}

$conn->close();
echo json_encode([
    "success" => true,
    "message" => $oldReference !== "" ? "QR code replaced successfully." : "QR code uploaded successfully.",
    "data" => [
        "section_id" => $sectionId,
        "qr_code" => $newReference,
        "qr_code_url" => "staff/get_section_qr.php?section_id=" . $sectionId . "&image=1",
        "updated_at" => date("Y-m-d H:i:s")
    ]
]);
