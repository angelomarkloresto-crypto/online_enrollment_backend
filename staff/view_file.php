<?php
include "../config/cors.php";
error_reporting(0);
ini_set("display_errors", "0");

require_once "../config/db.php";
require_once "../config/staff_auth.php";
require_once "../config/supabase_storage.php";
staff_start_session();
require_active_staff($conn);
session_write_close();

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    $conn->close();
    exit;
}

$enrollmentId = filter_var($_GET["enrollment_id"] ?? null, FILTER_VALIDATE_INT);
$fileType = isset($_GET["file"]) && is_string($_GET["file"])
    ? trim($_GET["file"])
    : "";
$allowedFiles = [
    "report_card_front" => ["column" => "report_card_front", "directory" => "report_card"],
    "report_card_back" => ["column" => "report_card_back", "directory" => "report_card"],
    "birth_certificate" => ["column" => "psa_birth_certificate", "directory" => "psa"],
    "psa_birth_certificate" => ["column" => "psa_birth_certificate", "directory" => "psa"],
    "good_moral" => ["column" => "good_moral", "directory" => "good_moral"],
    "certificate_of_transfer" => ["column" => "certificate_of_transfer", "directory" => "transfer_certificate"]
];

if (!$enrollmentId || $enrollmentId < 1 || !isset($allowedFiles[$fileType])) {
    http_response_code(400);
    $conn->close();
    exit;
}

$fileConfiguration = $allowedFiles[$fileType];
$stmt = $conn->prepare(
    "SELECT r." . $fileConfiguration["column"] . " AS file_path
     FROM requirements r
     INNER JOIN enrollments e ON e.enrollment_id = r.enrollment_id
     WHERE e.enrollment_id = ?
     ORDER BY r.requirement_id DESC
     LIMIT 1"
);
if (!$stmt) {
    error_log("Staff requirement file lookup prepare failed: " . $conn->error);
    http_response_code(500);
    $conn->close();
    exit;
}
$stmt->bind_param("i", $enrollmentId);
if (!$stmt->execute()) {
    error_log("Staff requirement file lookup failed: " . $stmt->error);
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

$storedPath = (string)$row["file_path"];
try {
    $reference = supabase_storage_parse_reference($storedPath);
    if ($reference !== null) {
        if ($reference["bucket"] !== "student-documents"
            || strpos($reference["path"], "enrollments/" . $enrollmentId . "/") !== 0) {
            http_response_code(404);
            exit;
        }
        $contents = supabase_storage_download($storedPath);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        $size = strlen($contents);
    } else {
        $backendDirectory = dirname(__DIR__);
        $enrollmentDirectory = realpath(
            $backendDirectory . DIRECTORY_SEPARATOR . "uploads"
                . DIRECTORY_SEPARATOR . "enrollments"
                . DIRECTORY_SEPARATOR . $enrollmentId
        );
        $legacyDirectory = realpath(
            $backendDirectory . DIRECTORY_SEPARATOR . "uploads"
                . DIRECTORY_SEPARATOR . $fileConfiguration["directory"]
        );
        $filePath = realpath($storedPath);
        if ($filePath === false) {
            $filePath = realpath($backendDirectory . DIRECTORY_SEPARATOR . $storedPath);
        }
        if ($filePath === false && basename($storedPath) === $storedPath && $legacyDirectory !== false) {
            $filePath = realpath($legacyDirectory . DIRECTORY_SEPARATOR . $storedPath);
        }
        if ($filePath === false || !is_file($filePath)) {
            http_response_code(404);
            exit;
        }
        $normalizedFilePath = str_replace("\\", "/", $filePath);
        $insideAllowedDirectory = false;
        foreach (array_filter([$enrollmentDirectory, $legacyDirectory]) as $allowedDirectory) {
            $directoryPrefix = rtrim(str_replace("\\", "/", $allowedDirectory), "/") . "/";
            if (stripos($normalizedFilePath, $directoryPrefix) === 0) {
                $insideAllowedDirectory = true;
                break;
            }
        }
        if (!$insideAllowedDirectory) {
            http_response_code(404);
            exit;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime = $finfo === false ? false : finfo_file($finfo, $filePath);
        if ($finfo !== false) {
            finfo_close($finfo);
        }
        $contents = $mime === false ? false : file_get_contents($filePath);
        $size = filesize($filePath);
    }
    if (!is_string($contents) || !in_array(
        $mime,
        ["image/jpeg", "image/png", "image/webp", "application/pdf"],
        true
    )) {
        http_response_code(415);
        exit;
    }
    $safeName = $fileType . "." . ($mime === "application/pdf" ? "pdf" : "image");
    header("Content-Type: " . $mime);
    header("Content-Length: " . $size);
    header("Content-Disposition: inline; filename=\"" . $safeName . "\"");
    header("Cache-Control: private, no-store");
    header("X-Content-Type-Options: nosniff");
    echo $contents;
} catch (Throwable $exception) {
    error_log("Staff requirement file retrieval failed: " . get_class($exception));
    http_response_code(502);
}
exit;
?>
