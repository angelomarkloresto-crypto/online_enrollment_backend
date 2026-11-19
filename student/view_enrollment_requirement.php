<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/supabase_storage.php";

header("X-Content-Type-Options: nosniff");
$studentId = require_student_id_session($conn);
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    $conn->close();
    exit;
}

$enrollmentId = filter_var($_GET["enrollment_id"] ?? null, FILTER_VALIDATE_INT);
$type = (string)($_GET["type"] ?? "");
$columns = [
    "report_card_front" => "report_card_front",
    "report_card_back" => "report_card_back",
    "psa_birth_certificate" => "psa_birth_certificate",
    "good_moral" => "good_moral",
    "certificate_of_transfer" => "certificate_of_transfer"
];
if (!$enrollmentId || $enrollmentId < 1 || !isset($columns[$type])) {
    http_response_code(400);
    $conn->close();
    exit;
}

$stmt = $conn->prepare(
    "SELECT r." . $columns[$type] . " AS file_path
     FROM requirements r
     INNER JOIN enrollments e ON e.enrollment_id = r.enrollment_id
     WHERE e.enrollment_id = ? AND e.student_id = ?
     ORDER BY r.uploaded_at DESC, r.requirement_id DESC
     LIMIT 1"
);
if (!$stmt) {
    http_response_code(500);
    $conn->close();
    exit;
}
$stmt->bind_param("ii", $enrollmentId, $studentId);
if (!$stmt->execute()) {
    $stmt->close();
    http_response_code(500);
    $conn->close();
    exit;
}
$row = $stmt->get_result()->fetch_assoc();
$stmt->close();
$conn->close();
if (!$row || empty($row["file_path"])) {
    http_response_code(404);
    exit;
}

try {
    $reference = (string)$row["file_path"];
    $parsed = supabase_storage_parse_reference($reference);
    if ($parsed === null || $parsed["bucket"] !== "student-documents"
        || strpos($parsed["path"], "enrollments/" . $enrollmentId . "/") !== 0) {
        http_response_code(404);
        exit;
    }
    $contents = supabase_storage_download($reference);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
    if (!in_array($mime, ["image/jpeg", "image/png", "image/webp", "application/pdf"], true)) {
        http_response_code(415);
        exit;
    }
    $download = ($_GET["download"] ?? "") === "1";
    $extension = $mime === "application/pdf" ? "pdf" : "image";
    header("Content-Type: " . $mime);
    header("Content-Length: " . strlen($contents));
    header("Content-Disposition: " . ($download ? "attachment" : "inline")
        . "; filename=\"" . $type . "." . $extension . "\"");
    header("Cache-Control: private, no-store");
    echo $contents;
} catch (Throwable $exception) {
    error_log("Student requirement retrieval failed: " . get_class($exception));
    http_response_code(502);
}
