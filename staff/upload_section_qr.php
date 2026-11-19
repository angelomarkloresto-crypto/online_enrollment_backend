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
try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException("Could not start the QR update.");
    }
    $stmt = $conn->prepare("SELECT adviser_qr FROM sections WHERE section_id = ? FOR UPDATE");
    if (!$stmt) {
        throw new RuntimeException("Could not prepare the section lookup.");
    }
    $stmt->bind_param("i", $sectionId);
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

    $objectPath = "sections/" . $sectionId . "/" . bin2hex(random_bytes(16))
        . "." . $allowedTypes[$mime];
    $newReference = supabase_storage_upload_file(
        "section-qr-codes",
        $objectPath,
        $file["tmp_name"],
        $mime,
        5 * 1024 * 1024
    );
    $update = $conn->prepare(
        "UPDATE sections SET adviser_qr = ?, qr_updated_at = CURRENT_TIMESTAMP WHERE section_id = ?"
    );
    if (!$update) {
        throw new RuntimeException("Could not prepare the QR update.");
    }
    $update->bind_param("si", $newReference, $sectionId);
    if (!$update->execute() || $update->affected_rows !== 1) {
        $update->close();
        throw new RuntimeException("Could not save the QR reference.");
    }
    $update->close();
    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit the QR update.");
    }
} catch (Throwable $exception) {
    $conn->rollback();
    if ($newReference !== null) {
        try {
            supabase_storage_delete($newReference);
        } catch (Throwable $cleanupException) {
            error_log("Failed to remove an unreferenced QR image after an update failure.");
        }
    }
    error_log("Section QR update failed: " . get_class($exception));
    http_response_code(500);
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
