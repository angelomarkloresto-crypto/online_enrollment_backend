<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/supabase_storage.php";

header("X-Content-Type-Options: nosniff");
require_admin_session($conn);
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    exit;
}

$enrollmentId = filter_var($_GET["enrollment_id"] ?? null, FILTER_VALIDATE_INT);
$type = (string)($_GET["type"] ?? "");
$download = ($_GET["download"] ?? "") === "1";
$fileColumns = [
    "report_card_front" => "report_card_front",
    "report_card_back" => "report_card_back",
    "psa_birth_certificate" => "psa_birth_certificate",
    "good_moral" => "good_moral",
    "certificate_of_transfer" => "certificate_of_transfer"
];
if (!$enrollmentId || $enrollmentId < 1 || !isset($fileColumns[$type])) {
    http_response_code(400);
    exit;
}

$column = $fileColumns[$type];
$legacyDirectories = [
    "report_card_front" => "report_card",
    "report_card_back" => "report_card",
    "psa_birth_certificate" => "psa",
    "good_moral" => "good_moral",
    "certificate_of_transfer" => "transfer_certificate"
];
$stmt = $conn->prepare(
    "SELECT r." . $column . " AS file_path
     FROM requirements r
     INNER JOIN enrollments e ON e.enrollment_id = r.enrollment_id
     WHERE e.enrollment_id = ?
     LIMIT 1"
);
if (!$stmt) {
    error_log("Admin requirement file lookup prepare failed: " . $conn->error);
    http_response_code(500);
    exit;
}
$stmt->bind_param("i", $enrollmentId);
if (!$stmt->execute()) {
    error_log("Admin requirement file lookup failed: " . $stmt->error);
    $stmt->close();
    http_response_code(500);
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
        $enrollmentDirectory = realpath(
            dirname(__DIR__) . DIRECTORY_SEPARATOR . "uploads"
                . DIRECTORY_SEPARATOR . "enrollments"
                . DIRECTORY_SEPARATOR . $enrollmentId
        );
        $legacyDirectory = realpath(
            dirname(__DIR__) . DIRECTORY_SEPARATOR . "uploads"
                . DIRECTORY_SEPARATOR . $legacyDirectories[$type]
        );
        $filePath = realpath($storedPath);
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

    if (!is_string($contents)
        || !in_array($mime, ["image/jpeg", "image/png", "image/webp", "application/pdf"], true)) {
        http_response_code(415);
        exit;
    }
    $safeName = $type . "." . ($mime === "application/pdf" ? "pdf" : "image");
    header("Content-Type: " . $mime);
    header("Content-Length: " . $size);
    header("Content-Disposition: " . ($download ? "attachment" : "inline") . "; filename=\"" . $safeName . "\"");
    header("Cache-Control: private, no-store");
    header("X-Content-Type-Options: nosniff");
    echo $contents;
} catch (Throwable $exception) {
    error_log("Admin requirement file retrieval failed: " . get_class($exception));
    http_response_code(502);
}
exit;
?>
