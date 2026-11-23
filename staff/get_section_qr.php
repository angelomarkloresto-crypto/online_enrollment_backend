<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/staff_auth.php";
require_once "../config/supabase_storage.php";

staff_start_session();
require_active_staff($conn);
session_write_close();

$sectionId = filter_var($_GET["section_id"] ?? null, FILTER_VALIDATE_INT);
if (!$sectionId || $sectionId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Section ID is required."]);
    $conn->close();
    exit;
}
$stmt = $conn->prepare(
    "SELECT section_id, grade_level, strand_id, section_name, adviser_name, adviser_qr, qr_updated_at
     FROM sections WHERE section_id = ? LIMIT 1"
);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section QR details."]);
    $conn->close();
    exit;
}
$stmt->bind_param("i", $sectionId);
if (!$stmt->execute()) {
    $stmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section QR details."]);
    $conn->close();
    exit;
}
$section = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$section) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Section not found."]);
    $conn->close();
    exit;
}
if (empty($section["adviser_qr"])) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "No QR Code uploaded for this section."]);
    $conn->close();
    exit;
}

$imageUrl = "staff/get_section_qr.php?section_id=" . $sectionId . "&image=1";
if (($_GET["image"] ?? "") === "1") {
    $conn->close();
    try {
        $reference = (string)$section["adviser_qr"];
        if (!supabase_storage_reference_matches_location(
            $reference,
            "section-qr-codes",
            "sections/" . $sectionId . "/"
        )) {
            http_response_code(404);
            exit;
        }
        $contents = supabase_storage_download($reference);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (!in_array($mime, ["image/jpeg", "image/png", "image/gif", "image/webp"], true)) {
            http_response_code(415);
            exit;
        }
        header("Content-Type: " . $mime);
        header("Content-Length: " . strlen($contents));
        header("Content-Disposition: inline; filename=\"section-qr-" . $sectionId . "\"");
        header("Cache-Control: private, no-store");
        header("X-Content-Type-Options: nosniff");
        echo $contents;
    } catch (Throwable $exception) {
        error_log("Section QR image retrieval failed: " . get_class($exception));
        http_response_code(502);
    }
    exit;
}

$conn->close();
echo json_encode([
    "success" => true,
    "data" => [
        "section_id" => $section["section_id"],
        "grade_level" => $section["grade_level"],
        "strand_id" => $section["strand_id"],
        "section_name" => $section["section_name"],
        "adviser_name" => $section["adviser_name"],
        "qr_code" => $section["adviser_qr"],
        "qr_code_url" => $imageUrl,
        "updated_at" => $section["qr_updated_at"]
    ]
]);
