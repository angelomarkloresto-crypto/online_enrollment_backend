<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/staff_auth.php";
require_once "../config/supabase_storage.php";

staff_start_session();
require_active_staff($conn);
session_write_close();

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}
$donationId = filter_var($_GET["donation_id"] ?? null, FILTER_VALIDATE_INT);
if (!$donationId || $donationId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid donation_id is required."]);
    $conn->close();
    exit;
}
$stmt = $conn->prepare(
    "SELECT receipt_image FROM donation_records WHERE donation_id = ? LIMIT 1"
);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the donation receipt."]);
    $conn->close();
    exit;
}
$stmt->bind_param("i", $donationId);
if (!$stmt->execute()) {
    $stmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load the donation receipt."]);
    $conn->close();
    exit;
}
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
$conn->close();
if (!$row || empty($row["receipt_image"])) {
    http_response_code(404);
    exit;
}

try {
    $reference = (string)$row["receipt_image"];
    $parsed = supabase_storage_parse_reference($reference);
    if ($parsed === null || $parsed["bucket"] !== "donation-receipts"
        || strpos($parsed["path"], "donations/") !== 0) {
        http_response_code(404);
        exit;
    }
    $contents = supabase_storage_download($reference);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
    if (strlen($contents) > 8 * 1024 * 1024
        || !in_array($mime, ["image/jpeg", "image/png", "image/webp"], true)) {
        http_response_code(415);
        exit;
    }
    header("Content-Type: " . $mime);
    header("Content-Length: " . strlen($contents));
    header("Content-Disposition: inline; filename=\"donation-receipt-" . $donationId . "\"");
    header("Cache-Control: private, no-store");
    header("X-Content-Type-Options: nosniff");
    echo $contents;
} catch (Throwable $exception) {
    error_log("Donation receipt retrieval failed: " . get_class($exception));
    http_response_code(502);
}
