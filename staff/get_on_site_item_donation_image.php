<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/on_site_helpers.php";
require_once "../config/supabase_storage.php";

on_site_require_staff($conn);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$donationId = filter_var($_GET["item_donation_id"] ?? null, FILTER_VALIDATE_INT);
if (!$donationId || $donationId < 1) {
    http_response_code(400);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "A valid item_donation_id is required."]);
    $conn->close();
    exit;
}

$stmt = $conn->prepare(
    "SELECT item_image
     FROM on_site_item_donations
     WHERE item_donation_id = ?
     LIMIT 1"
);
if (!$stmt) {
    http_response_code(500);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "Could not load the item image."]);
    $conn->close();
    exit;
}
$stmt->bind_param("i", $donationId);
if (!$stmt->execute()) {
    http_response_code(500);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "Could not load the item image."]);
    $stmt->close();
    $conn->close();
    exit;
}
$result = $stmt->get_result();
$record = $result->fetch_assoc();
$stmt->close();
$conn->close();

if (!$record) {
    http_response_code(404);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "Item image not found."]);
    exit;
}

$reference = (string)($record["item_image"] ?? "");
try {
    $parsed = supabase_storage_parse_reference($reference);
    if ($parsed === null || $parsed["bucket"] !== "on-site-item-images"
        || strpos($parsed["path"], "items/") !== 0) {
        http_response_code(404);
        exit;
    }
    $contents = supabase_storage_download($reference);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
    if (strlen($contents) > 5 * 1024 * 1024
        || !in_array($mime, ["image/jpeg", "image/png", "image/webp"], true)) {
        http_response_code(415);
        exit;
    }
    header("Content-Type: " . $mime);
    header("Content-Length: " . strlen($contents));
    header("Content-Disposition: inline; filename=\"item-donation-" . $donationId . "\"");
    header("Cache-Control: private, no-store");
    header("X-Content-Type-Options: nosniff");
    echo $contents;
} catch (Throwable $exception) {
    error_log("On-site item image retrieval failed: " . get_class($exception));
    http_response_code(502);
}
?>
