<?php

require_once __DIR__ . "/../config/supabase_storage.php";
require_once __DIR__ . "/../config/ocr_upload.php";

function assert_ocr_upload_pipeline(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$connection = new PDO("sqlite::memory:");
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->exec(
    "CREATE TABLE ocr_upload_references (
        filename VARCHAR(48) PRIMARY KEY,
        storage_reference VARCHAR(255) NOT NULL,
        student_id INTEGER NULL,
        session_id_hash CHAR(64) NOT NULL,
        created_at INTEGER NOT NULL
    )"
);
session_id(bin2hex(random_bytes(16)));
$_COOKIE[session_name()] = session_id();
ocr_capture_request_session_id();
$_SESSION = [];

$filename = "report_1234567890abcdef1234567890abcdef.jpg";
$reference = ocr_expected_report_card_reference($filename);
$phases = [];
ocr_upload_and_store_session_reference(
    $filename,
    $reference,
    static fn(): string => $reference,
    $connection,
    null,
    static function (string $phase) use (&$phases): void {
        $phases[] = $phase;
    }
);
$stored = $connection->query(
    "SELECT filename, storage_reference FROM ocr_upload_references"
)->fetch(PDO::FETCH_ASSOC);
assert_ocr_upload_pipeline(
    $phases === ["storage_request", "registry_rebind", "registry_persist", "session_registry"]
        && is_array($stored)
        && $stored["filename"] === $filename
        && $stored["storage_reference"] === $reference
        && ocr_get_session_upload($filename, $connection) !== null,
    "A successful Storage result must pass through durable registry persistence."
);

$failedPhases = [];
$storageFailure = new SupabaseStorageException(
    "curl_transport_error",
    "Bearer secret and private path"
);
try {
    ocr_upload_and_store_session_reference(
        "report_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg",
        "supabase://ocr-temp/pending/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg",
        static function () use ($storageFailure): string {
            throw $storageFailure;
        },
        $connection,
        null,
        static function (string $phase) use (&$failedPhases): void {
            $failedPhases[] = $phase;
        }
    );
    throw new RuntimeException("A failed Storage request must be propagated.");
} catch (SupabaseStorageException $exception) {
    assert_ocr_upload_pipeline(
        $failedPhases === ["storage_request"]
            && ocr_storage_failure_diagnostic($exception) === "storage_curl_transport_error"
            && strpos(ocr_storage_failure_diagnostic($exception), "secret") === false,
        "Storage failures must be isolated to the HTTP phase and safely classified."
    );
}

$missingTableConnection = new PDO("sqlite::memory:");
$GLOBALS["enrollment_request_session_id"] = bin2hex(random_bytes(16));
$databasePhases = [];
try {
    ocr_upload_and_store_session_reference(
        "report_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg",
        "supabase://ocr-temp/pending/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg",
        static fn(): string => "supabase://ocr-temp/pending/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg",
        $missingTableConnection,
        null,
        static function (string $phase) use (&$databasePhases): void {
            $databasePhases[] = $phase;
        }
    );
    throw new RuntimeException("A registry database failure must be propagated.");
} catch (PDOException $exception) {
    $diagnostic = ocr_storage_failure_diagnostic($exception);
    assert_ocr_upload_pipeline(
        $databasePhases === ["storage_request", "registry_rebind"]
            && strpos($diagnostic, "database_") === 0
            && strpos($diagnostic, "SQLSTATE") === false
            && strpos($diagnostic, "no such table") === false,
        "Database failures must identify their phase and safe SQLSTATE without logging query details."
    );
}

$runtimeFailure = new RuntimeException("Authorization: Bearer secret");
assert_ocr_upload_pipeline(
    ocr_storage_failure_diagnostic($runtimeFailure) === "unexpected_runtimeexception"
        && strpos(ocr_storage_failure_diagnostic($runtimeFailure), "secret") === false,
    "Unclassified exceptions must log only a sanitized exception type."
);

$scanSource = file_get_contents(__DIR__ . "/../ocr/scan_report_card.php");
assert_ocr_upload_pipeline(
    is_string($scanSource)
        && strpos(
            $scanSource,
            'in_array($stage, ["registry_rebind", "registry_persist"], true)'
        ) !== false
        && strpos($scanSource, '$conn->query("SELECT current_user")') !== false
        && strpos($scanSource, '"OCR registry failure database role at " . $stage') !== false,
    "Both registry failure stages must log only the current database role and stage."
);

echo "OCR upload pipeline and safe phase diagnostics tests passed.\n";
