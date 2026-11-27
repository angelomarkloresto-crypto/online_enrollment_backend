<?php

require_once __DIR__ . "/../config/student_data_protection.php";

function assert_ocr_upload_ownership_diagnostic(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function diagnostic_filename(int $number): string
{
    return "report_" . str_pad(dechex($number), 32, "0", STR_PAD_LEFT) . ".jpg";
}

function insert_diagnostic_upload(
    PDO $connection,
    string $filename,
    string $reference,
    $studentId,
    string $sessionHash,
    $createdAt
): void {
    $statement = $connection->prepare(
        "INSERT INTO ocr_upload_references
            (filename, storage_reference, student_id, session_id_hash, created_at)
         VALUES (?, ?, ?, ?, ?)"
    );
    $statement->execute([$filename, $reference, $studentId, $sessionHash, $createdAt]);
}

function configure_diagnostic_session(string $sessionId, int $studentId = 42): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id($sessionId);
    $_COOKIE[session_name()] = $sessionId;
    unset($GLOBALS["enrollment_request_session_id"]);
    $_SESSION = ["student_id" => $studentId];
    ocr_capture_request_session_id();
}

function create_anonymous_diagnostic_session(?array $upload = null): string
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    session_id("");
    unset($_COOKIE[session_name()]);
    unset($GLOBALS["enrollment_request_session_id"]);
    $_SESSION = [];
    student_start_session();
    $sessionId = session_id();
    if ($upload !== null) {
        $_SESSION["ocr_uploads"][$upload["filename"]] = [
            "reference" => $upload["reference"],
            "student_id" => null,
            "created_at" => time()
        ];
    }
    session_write_close();
    return $sessionId;
}

class FailingOwnershipDiagnosticReadPdo extends PDO
{
    private PDO $inner;

    public function __construct(PDO $inner)
    {
        $this->inner = $inner;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (strpos($query, "SELECT storage_reference, student_id, session_id_hash, created_at") === 0) {
            throw new RuntimeException("Diagnostic read failed.");
        }
        return $this->inner->prepare($query, $options);
    }
}

class FailingAuthoritativeUploadLookupPdo extends PDO
{
    private PDO $inner;
    private Throwable $failure;

    public function __construct(PDO $inner, Throwable $failure)
    {
        $this->inner = $inner;
        $this->failure = $failure;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (strpos($query, "SELECT storage_reference AS reference,") === 0) {
            throw $this->failure;
        }
        return $this->inner->prepare($query, $options);
    }
}

class FailingMigrationUpdatePdo extends PDO
{
    private PDO $inner;

    public function __construct(PDO $inner)
    {
        $this->inner = $inner;
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (strpos($query, "UPDATE ocr_upload_references") === 0) {
            throw new RuntimeException("Migration update preparation failed.");
        }
        return $this->inner->prepare($query, $options);
    }
}

function read_ownership_diagnostic_events(string $logPath): array
{
    if (!is_file($logPath)) {
        return [];
    }

    $log = file_get_contents($logPath);
    if (!is_string($log)) {
        throw new RuntimeException("Could not read the isolated diagnostic log.");
    }
    preg_match_all(
        '/OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC (\\{[^\\r\\n]*\\})/',
        $log,
        $matches
    );
    $events = [];
    foreach ($matches[1] as $json) {
        $event = json_decode($json, true);
        if (!is_array($event)) {
            throw new RuntimeException("The captured diagnostic event was not valid JSON.");
        }
        $events[] = $event;
    }
    return $events;
}

function clear_ownership_diagnostic_log(string $logPath): void
{
    if (file_put_contents($logPath, "") === false) {
        throw new RuntimeException("Could not clear the isolated diagnostic log.");
    }
}

$originalAppEnv = getenv("APP_ENV");
$originalDiagnosticFlag = getenv("OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC");
$originalSessionSavePath = ini_get("session.save_path");
$originalErrorLog = ini_get("error_log");
$originalSessionStatus = session_status();
$originalSessionId = session_id();
$originalSessionData = $_SESSION ?? [];
$originalCookies = $_COOKIE;
$hadOriginalRequestSessionId = array_key_exists("enrollment_request_session_id", $GLOBALS);
$originalRequestSessionId = $GLOBALS["enrollment_request_session_id"] ?? null;
$sessionDirectory = sys_get_temp_dir()
    . DIRECTORY_SEPARATOR
    . "ocr-ownership-diagnostic-"
    . bin2hex(random_bytes(8));
$diagnosticLogPath = $sessionDirectory . DIRECTORY_SEPARATOR . "diagnostic.log";
$sessionIds = [];
$sessionPathChanged = false;
$errorLogChanged = false;
$testPassed = false;

if (!mkdir($sessionDirectory) && !is_dir($sessionDirectory)) {
    throw new RuntimeException("Could not create an isolated diagnostic session directory.");
}

try {
    putenv("APP_ENV=production");
    putenv("OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC=1");
    assert_ocr_upload_ownership_diagnostic(
        ocr_upload_ownership_diagnostic_gate_matches("production", "1"),
        "Both exact production gate values must enable the diagnostic."
    );
    assert_ocr_upload_ownership_diagnostic(
        !ocr_upload_ownership_diagnostic_gate_matches("local", "1"),
        "A non-production environment must disable the diagnostic."
    );
    assert_ocr_upload_ownership_diagnostic(
        !ocr_upload_ownership_diagnostic_gate_matches("production", null),
        "A missing diagnostic flag must disable the diagnostic."
    );
    assert_ocr_upload_ownership_diagnostic(
        !ocr_upload_ownership_diagnostic_gate_matches("production", "true")
            && !ocr_upload_ownership_diagnostic_gate_matches("production", "01"),
        "Only the exact diagnostic flag value 1 may enable the diagnostic."
    );
    assert_ocr_upload_ownership_diagnostic(
        ocr_upload_ownership_diagnostic_enabled(),
        "The runtime gate must use APP_ENV and the exact diagnostic flag."
    );

    $connection = new PDO("sqlite::memory:");
    $connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $connection->exec(
        "CREATE TABLE ocr_upload_references (
            filename VARCHAR(48) PRIMARY KEY,
            storage_reference VARCHAR(255) NOT NULL,
            student_id INTEGER NULL,
            session_id_hash CHAR(64) NOT NULL,
            created_at
        )"
    );

    $currentSessionId = bin2hex(random_bytes(16));
    $sessionIds[] = $currentSessionId;
    configure_diagnostic_session($currentSessionId);
    $currentSessionHash = ocr_session_owner_hash();
    $expectedFilename = diagnostic_filename(1);
    $expectedReference = ocr_expected_report_card_reference($expectedFilename);

    $missingObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $expectedFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $missingObservations["durable_row_found"] === false
            && $missingObservations["durable_absence_reason"] === "indeterminate"
            && $missingObservations["final_failure_reason_code"] === "DURABLE_ROW_ABSENT_INDETERMINATE",
        "An absent durable row must remain historically indeterminate."
    );
    assert_ocr_upload_ownership_diagnostic(
        ocr_get_student_session_upload($expectedFilename, 42, $connection) === null,
        "A missing durable row and session entry must continue to fail lookup."
    );

    $expiredFilename = diagnostic_filename(2);
    insert_diagnostic_upload(
        $connection,
        $expiredFilename,
        ocr_expected_report_card_reference($expiredFilename),
        42,
        $currentSessionHash,
        time() - OCR_SESSION_UPLOAD_TTL_SECONDS - 1
    );
    $expiredObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $expiredFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $expiredObservations["durable_row_found"] === true
            && $expiredObservations["durable_timestamp_valid"] === true
            && $expiredObservations["durable_reference_expired"] === true
            && $expiredObservations["durable_reference_age_valid"] === false,
        "An existing expired reference must be identified from its timestamp."
    );

    $invalidTimestampFilename = diagnostic_filename(3);
    insert_diagnostic_upload(
        $connection,
        $invalidTimestampFilename,
        ocr_expected_report_card_reference($invalidTimestampFilename),
        42,
        $currentSessionHash,
        "not-an-integer"
    );
    $invalidTimestampObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $invalidTimestampFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $invalidTimestampObservations["durable_row_found"] === true
            && $invalidTimestampObservations["durable_timestamp_valid"] === false
            && $invalidTimestampObservations["durable_reference_age_valid"] === false
            && $invalidTimestampObservations["final_failure_reason_code"] === "DURABLE_TIMESTAMP_INVALID",
        "A malformed timestamp must be distinguished from an expired timestamp."
    );

    $studentOwnedFilename = diagnostic_filename(4);
    insert_diagnostic_upload(
        $connection,
        $studentOwnedFilename,
        ocr_expected_report_card_reference($studentOwnedFilename),
        42,
        hash("sha256", "different-original-session"),
        time()
    );
    $studentOwnedObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $studentOwnedFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $studentOwnedObservations["durable_session_owner_match"] === false
            && $studentOwnedObservations["durable_student_owner_match"] === true
            && $studentOwnedObservations["durable_lookup_result"] === true
            && $studentOwnedObservations["durable_ownership_eligible"] === true
            && ocr_get_student_session_upload($studentOwnedFilename, 42, $connection) !== null,
        "Student ownership must remain sufficient when the original session hash differs."
    );

    $wrongStudentFilename = diagnostic_filename(5);
    insert_diagnostic_upload(
        $connection,
        $wrongStudentFilename,
        ocr_expected_report_card_reference($wrongStudentFilename),
        43,
        hash("sha256", "another-session"),
        time()
    );
    $wrongStudentObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $wrongStudentFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $wrongStudentObservations["durable_session_owner_match"] === false
            && $wrongStudentObservations["durable_student_owner_match"] === false
            && $wrongStudentObservations["durable_lookup_result"] === false
            && $wrongStudentObservations["final_failure_reason_code"] === "DURABLE_STUDENT_OWNER_MISMATCH"
            && ocr_get_student_session_upload($wrongStudentFilename, 42, $connection) === null,
        "A different student owner must be distinguishable from a session mismatch."
    );

    $wrongReferenceFilename = diagnostic_filename(6);
    insert_diagnostic_upload(
        $connection,
        $wrongReferenceFilename,
        "supabase://ocr-temp/pending/not-the-expected-reference.jpg",
        42,
        $currentSessionHash,
        time()
    );
    $wrongReferenceObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $wrongReferenceFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $wrongReferenceObservations["durable_expected_reference_match"] === false
            && $wrongReferenceObservations["durable_lookup_result"] === false
            && $wrongReferenceObservations["final_failure_reason_code"] === "DURABLE_EXPECTED_REFERENCE_MISMATCH",
        "A mismatching stored reference must be identified without logging its value."
    );

    $wrongCacheOwnerFilename = diagnostic_filename(7);
    $_SESSION["ocr_uploads"][$wrongCacheOwnerFilename] = [
        "reference" => ocr_expected_report_card_reference($wrongCacheOwnerFilename),
        "student_id" => 43,
        "created_at" => time()
    ];
    $wrongCacheOwnerObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $wrongCacheOwnerFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $wrongCacheOwnerObservations["session_cache_entry_present"] === true
            && $wrongCacheOwnerObservations["session_cache_entry_in_current_session"] === true
            && $wrongCacheOwnerObservations["session_cache_entry_valid"] === false
            && $wrongCacheOwnerObservations["session_cache_owner_match"] === false
            && $wrongCacheOwnerObservations["session_fallback_lookup_result"] === false,
        "Session-cache presence must be separated from an invalid student owner."
    );

    $expiredCacheFilename = diagnostic_filename(8);
    $_SESSION["ocr_uploads"][$expiredCacheFilename] = [
        "reference" => ocr_expected_report_card_reference($expiredCacheFilename),
        "student_id" => 42,
        "created_at" => time() - OCR_SESSION_UPLOAD_TTL_SECONDS - 1
    ];
    $expiredCacheObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $expiredCacheFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $expiredCacheObservations["session_cache_entry_present"] === true
            && $expiredCacheObservations["session_cache_timestamp_valid"] === true
            && $expiredCacheObservations["session_cache_age_valid"] === false
            && $expiredCacheObservations["session_cache_entry_valid"] === false
            && $expiredCacheObservations["final_failure_reason_code"] === "SESSION_CACHE_ENTRY_EXPIRED",
        "An expired session-cache entry must be distinguishable from a missing entry."
    );

    $cacheReferenceMismatchFilename = diagnostic_filename(9);
    $_SESSION["ocr_uploads"][$cacheReferenceMismatchFilename] = [
        "reference" => "supabase://ocr-temp/pending/not-the-expected-reference.jpg",
        "student_id" => 42,
        "created_at" => time()
    ];
    $cacheReferenceMismatchObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $cacheReferenceMismatchFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $cacheReferenceMismatchObservations["session_cache_entry_present"] === true
            && $cacheReferenceMismatchObservations["session_cache_entry_valid"] === true
            && $cacheReferenceMismatchObservations["session_fallback_lookup_result"] === true
            && $cacheReferenceMismatchObservations["session_cache_expected_reference_match"] === false
            && $cacheReferenceMismatchObservations["final_failure_reason_code"] === "SESSION_CACHE_EXPECTED_REFERENCE_MISMATCH",
        "A cache fallback can pass its generic lookup checks but fail final reference validation."
    );
    assert_ocr_upload_ownership_diagnostic(
        ocr_get_student_session_upload($cacheReferenceMismatchFilename, 42, $connection) === null,
        "The existing final ownership/reference check must still reject a bad cache reference."
    );

    $validCacheFilename = diagnostic_filename(10);
    $_SESSION["ocr_uploads"][$validCacheFilename] = [
        "reference" => ocr_expected_report_card_reference($validCacheFilename),
        "student_id" => 42,
        "created_at" => time()
    ];
    assert_ocr_upload_ownership_diagnostic(
        ocr_get_student_session_upload($validCacheFilename, 42, $connection) !== null,
        "A valid PHP session-cache fallback must continue to resolve successfully."
    );

    $failingProbe = new FailingOwnershipDiagnosticReadPdo($connection);
    $probeFailureFilename = diagnostic_filename(11);
    $lookupBeforeProbe = ocr_get_student_session_upload($probeFailureFilename, 42, $failingProbe);
    $probeFailureObservations = ocr_upload_ownership_diagnostic_collect_safely(
        $probeFailureFilename,
        42,
        $failingProbe
    );
    $lookupAfterProbe = ocr_get_student_session_upload($probeFailureFilename, 42, $failingProbe);
    assert_ocr_upload_ownership_diagnostic(
        $lookupBeforeProbe === null
            && $lookupAfterProbe === null
            && $probeFailureObservations["diagnostic_database_read_succeeded"] === false
            && $probeFailureObservations["final_failure_reason_code"] === "DIAGNOSTIC_READ_UNAVAILABLE",
        "A failed diagnostic-only read must not change the authoritative lookup result."
    );

    $missingTableConnection = new PDO("sqlite::memory:");
    $originalLookupThrew = false;
    try {
        ocr_get_student_session_upload(diagnostic_filename(12), 42, $missingTableConnection);
    } catch (Throwable $exception) {
        $originalLookupThrew = true;
    }
    assert_ocr_upload_ownership_diagnostic(
        $originalLookupThrew,
        "An original database lookup exception must remain an exception, not become a null result."
    );

    if (ini_set("error_log", $diagnosticLogPath) === false) {
        throw new RuntimeException("Could not configure the isolated diagnostic log.");
    }
    $errorLogChanged = true;

    $sensitiveValues = [
        "filename" => "report_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg",
        "student_id" => 987654,
        "student_name" => "Private Diagnostic Name",
        "reference" => "supabase://private-bucket/private-object.jpg",
        "session_id" => "private-session-id",
        "session_hash" => str_repeat("b", 64),
        "file_path" => "C:\\private\\student\\document.jpg",
        "exception_message" => "PRIVATE_EXCEPTION_SENTINEL"
    ];
    $safeEventObservations = array_merge(
        $missingObservations,
        $sensitiveValues,
        [
            "final_failure_reason_code" => "DURABLE_ROW_ABSENT_INDETERMINATE",
            "specific_reference_migration_verified" => true
        ]
    );
    $safeEvent = ocr_upload_ownership_diagnostic_event($safeEventObservations);
    $safeEventJson = json_encode($safeEvent, JSON_UNESCAPED_SLASHES);
    assert_ocr_upload_ownership_diagnostic(
        is_string($safeEventJson)
            && strpos($safeEventJson, "Private Diagnostic Name") === false
            && strpos($safeEventJson, "987654") === false
            && strpos($safeEventJson, "report_aaaaaaaa") === false
            && strpos($safeEventJson, "supabase://") === false
            && strpos($safeEventJson, "private-session-id") === false
            && strpos($safeEventJson, str_repeat("b", 64)) === false
            && strpos($safeEventJson, $sensitiveValues["file_path"]) === false
            && strpos($safeEventJson, "PRIVATE_EXCEPTION_SENTINEL") === false
            && $safeEvent["specific_reference_migration_verified"] === false
            && $safeEvent["specific_reference_migration_reason"] === "NOT_CORRELATED_WITH_LOGIN_MIGRATION",
        "The event serializer must whitelist fields and never verify aggregate migration for a specific reference."
    );

    $allowedEventKeys = [
        "diagnostic_version",
        "phase",
        "failed_field",
        "diagnostic_database_read_succeeded",
        "durable_row_found",
        "durable_timestamp_valid",
        "durable_reference_age_valid",
        "durable_reference_expired",
        "durable_timestamp_future",
        "durable_session_owner_match",
        "durable_student_owner_match",
        "durable_student_owner_unassigned",
        "durable_expected_reference_match",
        "durable_document_type_match",
        "durable_ownership_eligible",
        "durable_lookup_result",
        "session_cache_entry_present",
        "session_cache_entry_valid",
        "session_cache_entry_in_current_session",
        "session_cache_owner_match",
        "session_cache_timestamp_valid",
        "session_cache_age_valid",
        "session_cache_expected_reference_match",
        "session_fallback_lookup_result",
        "final_reference_resolved",
        "final_ownership_check_passed",
        "migration_diagnostic_available",
        "aggregate_eligible_uploads_found",
        "aggregate_registry_rows_updated",
        "aggregate_update_completed",
        "durable_absence_reason",
        "lookup_outcome",
        "final_failure_reason_code",
        "aggregate_outcome_code",
        "specific_reference_migration_verified",
        "specific_reference_migration_reason"
    ];
    assert_ocr_upload_ownership_diagnostic(
        array_diff(array_keys($safeEvent), $allowedEventKeys) === []
            && array_diff($allowedEventKeys, array_keys($safeEvent)) === [],
        "The event schema must contain exactly the reviewed allowlisted fields."
    );

    $setDiagnosticEnvironment = static function (?string $appEnv, ?string $diagnosticFlag): void {
        if ($appEnv === null) {
            putenv("APP_ENV");
        } else {
            putenv("APP_ENV=" . $appEnv);
        }
        if ($diagnosticFlag === null) {
            putenv("OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC");
        } else {
            putenv("OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC=" . $diagnosticFlag);
        }
    };

    $setDiagnosticEnvironment("production", "1");
    clear_ownership_diagnostic_log($diagnosticLogPath);
    ocr_upload_ownership_diagnostic_log($safeEventObservations);
    $enabledLog = file_get_contents($diagnosticLogPath);
    $enabledEvents = read_ownership_diagnostic_events($diagnosticLogPath);
    assert_ocr_upload_ownership_diagnostic(
        is_string($enabledLog)
            && strpos($enabledLog, "OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC ") !== false
            && count($enabledEvents) === 1
            && $enabledEvents[0]["failed_field"] === "report_card_back"
            && array_diff(array_keys($enabledEvents[0]), $allowedEventKeys) === []
            && array_diff($allowedEventKeys, array_keys($enabledEvents[0])) === []
            && $enabledEvents[0]["specific_reference_migration_verified"] === false,
        "The exact production gate must emit one fixed, allowlisted diagnostic event."
    );
    foreach ($sensitiveValues as $sensitiveValue) {
        assert_ocr_upload_ownership_diagnostic(
            strpos($enabledLog, (string)$sensitiveValue) === false,
            "The emitted log must not contain injected sensitive values."
        );
    }

    $disabledGateCases = [
        ["production", null],
        ["production", "0"],
        ["production", "true"],
        ["production", "01"],
        ["local", "1"],
        [null, "1"],
        ["Production", "1"]
    ];
    foreach ($disabledGateCases as $gateCase) {
        clear_ownership_diagnostic_log($diagnosticLogPath);
        $setDiagnosticEnvironment($gateCase[0], $gateCase[1]);
        ocr_upload_ownership_diagnostic_log($safeEventObservations);
        assert_ocr_upload_ownership_diagnostic(
            read_ownership_diagnostic_events($diagnosticLogPath) === [],
            "Missing, malformed, disabled, or non-production settings must emit no diagnostic."
        );
    }

    $setDiagnosticEnvironment("production", "1");
    clear_ownership_diagnostic_log($diagnosticLogPath);
    $endpointSource = file_get_contents(__DIR__ . "/../student/submit_enrollment.php");
    assert_ocr_upload_ownership_diagnostic(
        is_string($endpointSource)
            && strpos($endpointSource, "ocr_lookup_enrollment_document_for_submission(") !== false
            && strpos($endpointSource, '$documentLookupResult["missing_response"]') !== false,
        "The endpoint must use the tested lookup and missing-response seam."
    );
    $failedBackFilename = diagnostic_filename(20);
    $failedBackResult = ocr_lookup_enrollment_document_for_submission(
        "report_card_back",
        $failedBackFilename,
        42,
        $connection
    );
    $failedBackResponse = $failedBackResult["missing_response"];
    $failedBackEvents = read_ownership_diagnostic_events($diagnosticLogPath);
    assert_ocr_upload_ownership_diagnostic(
        $failedBackResult["upload"] === null
            && is_array($failedBackResponse)
            && $failedBackResponse["status"] === 400
            && json_encode($failedBackResponse["payload"])
                === '{"success":false,"message":"Report card back is missing. Please re-upload."}'
            && count($failedBackEvents) === 1
            && $failedBackEvents[0]["lookup_outcome"] === "unresolved"
            && $failedBackEvents[0]["final_failure_reason_code"] === "DURABLE_ROW_ABSENT_INDETERMINATE",
        "The endpoint lookup seam must diagnose a null back lookup while preserving the original 400 response."
    );

    clear_ownership_diagnostic_log($diagnosticLogPath);
    $setDiagnosticEnvironment("production", "0");
    $disabledBackResult = ocr_lookup_enrollment_document_for_submission(
        "report_card_back",
        diagnostic_filename(24),
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $disabledBackResult["upload"] === null
            && read_ownership_diagnostic_events($diagnosticLogPath) === [],
        "A disabled diagnostic flag must not emit an event for a null back lookup."
    );
    $setDiagnosticEnvironment("production", "1");

    clear_ownership_diagnostic_log($diagnosticLogPath);
    $unrelatedResult = ocr_lookup_enrollment_document_for_submission(
        "report_card_front",
        diagnostic_filename(21),
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        $unrelatedResult["upload"] === null
            && $unrelatedResult["missing_response"]["status"] === 400
            && read_ownership_diagnostic_events($diagnosticLogPath) === [],
        "An unrelated document failure must not emit the ownership diagnostic."
    );

    clear_ownership_diagnostic_log($diagnosticLogPath);
    $successfulBackResult = ocr_lookup_enrollment_document_for_submission(
        "report_card_back",
        $studentOwnedFilename,
        42,
        $connection
    );
    assert_ocr_upload_ownership_diagnostic(
        is_array($successfulBackResult["upload"])
            && $successfulBackResult["missing_response"] === null
            && read_ownership_diagnostic_events($diagnosticLogPath) === [],
        "A successful back-reference lookup must not emit a diagnostic event."
    );

    clear_ownership_diagnostic_log($diagnosticLogPath);
    $privateLookupException = new RuntimeException("PRIVATE_EXCEPTION_SENTINEL");
    $failingAuthoritativeLookup = new FailingAuthoritativeUploadLookupPdo(
        $connection,
        $privateLookupException
    );
    $caughtLookupException = null;
    try {
        ocr_lookup_enrollment_document_for_submission(
            "report_card_back",
            diagnostic_filename(22),
            42,
            $failingAuthoritativeLookup
        );
    } catch (Throwable $exception) {
        $caughtLookupException = $exception;
    }
    $exceptionLog = file_get_contents($diagnosticLogPath);
    $exceptionEvents = read_ownership_diagnostic_events($diagnosticLogPath);
    assert_ocr_upload_ownership_diagnostic(
        $caughtLookupException === $privateLookupException
            && is_string($exceptionLog)
            && strpos($exceptionLog, "PRIVATE_EXCEPTION_SENTINEL") === false
            && count($exceptionEvents) === 1
            && $exceptionEvents[0]["lookup_outcome"] === "exception"
            && $exceptionEvents[0]["final_failure_reason_code"] === "DURABLE_LOOKUP_EXCEPTION",
        "An authoritative lookup exception must be rethrown unchanged and logged without its message."
    );

    clear_ownership_diagnostic_log($diagnosticLogPath);
    $setDiagnosticEnvironment("production", "0");
    $disabledLookupException = new RuntimeException("PRIVATE_DISABLED_EXCEPTION_SENTINEL");
    $failingDisabledLookup = new FailingAuthoritativeUploadLookupPdo(
        $connection,
        $disabledLookupException
    );
    $caughtDisabledException = null;
    try {
        ocr_lookup_enrollment_document_for_submission(
            "report_card_back",
            diagnostic_filename(23),
            42,
            $failingDisabledLookup
        );
    } catch (Throwable $exception) {
        $caughtDisabledException = $exception;
    }
    $disabledExceptionLog = file_get_contents($diagnosticLogPath);
    assert_ocr_upload_ownership_diagnostic(
        $caughtDisabledException === $disabledLookupException
            && is_string($disabledExceptionLog)
            && strpos($disabledExceptionLog, "OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC ") === false
            && strpos($disabledExceptionLog, "PRIVATE_DISABLED_EXCEPTION_SENTINEL") === false,
        "A disabled gate must preserve the exception without emitting diagnostic details."
    );

    $setDiagnosticEnvironment("production", "1");
    clear_ownership_diagnostic_log($diagnosticLogPath);
    assert_ocr_upload_ownership_diagnostic(
        ocr_missing_enrollment_document_response("report_card_back")["status"] === 400
            && json_encode(
                ocr_missing_enrollment_document_response("report_card_back")["payload"]
            ) === '{"success":false,"message":"Report card back is missing. Please re-upload."}',
        "The existing report-card-back HTTP status and JSON body must remain unchanged."
    );

    /*
     * This exercises the exact lookup/diagnostic seam used by the endpoint, not
     * the web server's HTTP handling or PHP's display_errors configuration.
     */
    $originalSessionSavePath = ini_get("session.save_path");
    if (ini_set("session.save_path", $sessionDirectory) === false) {
        throw new RuntimeException("Could not configure the isolated session directory.");
    }
    $sessionPathChanged = true;

    $noEligibleSessionId = create_anonymous_diagnostic_session();
    $sessionIds[] = $noEligibleSessionId;
    $_COOKIE[session_name()] = $noEligibleSessionId;
    unset($GLOBALS["enrollment_request_session_id"]);
    student_login_session(["student_id" => 42, "must_change_password" => 0], $connection);
    $sessionIds[] = session_id();
    $noEligibleMigration = ocr_upload_ownership_diagnostic_migration_state();
    assert_ocr_upload_ownership_diagnostic(
        $noEligibleMigration["available"] === true
            && $noEligibleMigration["aggregate_eligible_uploads_found"] === false
            && $noEligibleMigration["aggregate_registry_rows_updated"] === false
            && $noEligibleMigration["aggregate_update_completed"] === true
            && $noEligibleMigration["aggregate_outcome_code"] === "NO_AGGREGATE_ELIGIBLE_UPLOADS_OR_ROWS_UPDATED",
        "Completed migration observations must be explicitly aggregate and report zero updates."
    );

    $failedMigrationSessionId = create_anonymous_diagnostic_session();
    $sessionIds[] = $failedMigrationSessionId;
    $_COOKIE[session_name()] = $failedMigrationSessionId;
    unset($GLOBALS["enrollment_request_session_id"]);
    $failedMigration = new FailingMigrationUpdatePdo($connection);
    $migrationExceptionCaught = false;
    try {
        student_login_session(["student_id" => 42, "must_change_password" => 0], $failedMigration);
    } catch (RuntimeException $exception) {
        $migrationExceptionCaught = true;
    }
    $failedMigrationState = ocr_upload_ownership_diagnostic_migration_state();
    $sessionIds[] = session_id();
    assert_ocr_upload_ownership_diagnostic(
        $migrationExceptionCaught
            && $failedMigrationState["aggregate_registry_rows_updated"] === null
            && $failedMigrationState["aggregate_update_completed"] === false
            && $failedMigrationState["aggregate_outcome_code"] === "AGGREGATE_UPDATE_FAILED"
            && !array_key_exists("attempted_updates", $failedMigrationState),
        "A migration exception must not claim SQL execution or any specific row update."
    );

    $eligibleButUnpersistedFilename = diagnostic_filename(13);
    $eligibleButUnpersistedSessionId = create_anonymous_diagnostic_session([
        "filename" => $eligibleButUnpersistedFilename,
        "reference" => ocr_expected_report_card_reference($eligibleButUnpersistedFilename)
    ]);
    $sessionIds[] = $eligibleButUnpersistedSessionId;
    $_COOKIE[session_name()] = $eligibleButUnpersistedSessionId;
    unset($GLOBALS["enrollment_request_session_id"]);
    student_login_session(["student_id" => 42, "must_change_password" => 0], $connection);
    $sessionIds[] = session_id();
    $eligibleNoUpdateMigration = ocr_upload_ownership_diagnostic_migration_state();
    assert_ocr_upload_ownership_diagnostic(
        $eligibleNoUpdateMigration["aggregate_eligible_uploads_found"] === true
            && $eligibleNoUpdateMigration["aggregate_registry_rows_updated"] === false
            && $eligibleNoUpdateMigration["aggregate_update_completed"] === true
            && $eligibleNoUpdateMigration["aggregate_outcome_code"] === "AGGREGATE_ELIGIBLE_UPLOADS_NOT_UPDATED",
        "Eligible cached references with no durable rows must report aggregate zero updates."
    );

    $migratedFilename = diagnostic_filename(14);
    $migratedReference = ocr_expected_report_card_reference($migratedFilename);
    $migratingSessionId = create_anonymous_diagnostic_session([
        "filename" => $migratedFilename,
        "reference" => $migratedReference
    ]);
    $sessionIds[] = $migratingSessionId;
    insert_diagnostic_upload(
        $connection,
        $migratedFilename,
        $migratedReference,
        null,
        hash("sha256", $migratingSessionId),
        time()
    );
    $_COOKIE[session_name()] = $migratingSessionId;
    unset($GLOBALS["enrollment_request_session_id"]);
    student_login_session(["student_id" => 42, "must_change_password" => 0], $connection);
    $sessionIds[] = session_id();
    $successfulMigration = ocr_upload_ownership_diagnostic_migration_state();
    $migratedRecord = $connection->prepare(
        "SELECT student_id, session_id_hash FROM ocr_upload_references WHERE filename = ?"
    );
    $migratedRecord->execute([$migratedFilename]);
    $migratedRow = $migratedRecord->fetch(PDO::FETCH_ASSOC);
    assert_ocr_upload_ownership_diagnostic(
        $successfulMigration["aggregate_eligible_uploads_found"] === true
            && $successfulMigration["aggregate_registry_rows_updated"] === true
            && $successfulMigration["aggregate_update_completed"] === true
            && $successfulMigration["aggregate_outcome_code"] === "AGGREGATE_ROWS_UPDATED_WITH_ELIGIBLE_UPLOADS_PRESENT"
            && is_array($migratedRow)
            && (int)$migratedRow["student_id"] === 42
            && $migratedRow["session_id_hash"] === hash("sha256", session_id()),
        "Aggregate migration observations must survive session regeneration and match the row transition."
    );
    $aggregateMigrationEvent = ocr_upload_ownership_diagnostic_event(
        ocr_upload_ownership_diagnostic_observations_for_lookup_exception($successfulMigration)
    );
    assert_ocr_upload_ownership_diagnostic(
        $aggregateMigrationEvent["aggregate_registry_rows_updated"] === true
            && $aggregateMigrationEvent["specific_reference_migration_verified"] === false
            && $aggregateMigrationEvent["specific_reference_migration_reason"] === "NOT_CORRELATED_WITH_LOGIN_MIGRATION",
        "Aggregate migration success must never verify an individual failed reference."
    );

    $connection->prepare(
        "DELETE FROM ocr_upload_references WHERE filename = ?"
    )->execute([$migratedFilename]);
    $_SESSION["ocr_uploads"] = [];
    $_COOKIE[session_name()] = session_id();
    unset($GLOBALS["enrollment_request_session_id"]);
    student_login_session(["student_id" => 42, "must_change_password" => 0], $connection);
    $sessionIds[] = session_id();
    $freshMigration = ocr_upload_ownership_diagnostic_migration_state();
    assert_ocr_upload_ownership_diagnostic(
        $freshMigration["aggregate_eligible_uploads_found"] === false
            && $freshMigration["aggregate_registry_rows_updated"] === false
            && $freshMigration["aggregate_outcome_code"] === "NO_AGGREGATE_ELIGIBLE_UPLOADS_OR_ROWS_UPDATED",
        "A later login must replace, not reuse, previous migration observations."
    );

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    $testPassed = true;
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if ($sessionPathChanged && is_string($originalSessionSavePath)) {
        ini_set("session.save_path", $originalSessionSavePath);
    }
    if ($errorLogChanged && is_string($originalErrorLog)) {
        ini_set("error_log", $originalErrorLog);
    }
    if ($originalAppEnv === false) {
        putenv("APP_ENV");
    } else {
        putenv("APP_ENV=" . $originalAppEnv);
    }
    if ($originalDiagnosticFlag === false) {
        putenv("OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC");
    } else {
        putenv("OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC=" . $originalDiagnosticFlag);
    }
    foreach (array_unique($sessionIds) as $sessionId) {
        $sessionFile = $sessionDirectory . DIRECTORY_SEPARATOR . "sess_" . $sessionId;
        if (is_file($sessionFile)) {
            unlink($sessionFile);
        }
    }
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_id($originalSessionId);
    }
    $_SESSION = $originalSessionData;
    $_COOKIE = $originalCookies;
    if ($hadOriginalRequestSessionId) {
        $GLOBALS["enrollment_request_session_id"] = $originalRequestSessionId;
    } else {
        unset($GLOBALS["enrollment_request_session_id"]);
    }
    if (is_file($diagnosticLogPath)) {
        unlink($diagnosticLogPath);
    }
    if (is_dir($sessionDirectory)) {
        rmdir($sessionDirectory);
    }
}

if ($testPassed) {
    $restoredAppEnv = getenv("APP_ENV");
    $restoredDiagnosticFlag = getenv("OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC");
    assert_ocr_upload_ownership_diagnostic(
        ($originalAppEnv === false
            ? $restoredAppEnv === false
            : $restoredAppEnv === $originalAppEnv)
            && ($originalDiagnosticFlag === false
                ? $restoredDiagnosticFlag === false
                : $restoredDiagnosticFlag === $originalDiagnosticFlag)
            && ini_get("session.save_path") === $originalSessionSavePath
            && ini_get("error_log") === $originalErrorLog
            && session_status() === $originalSessionStatus
            && session_id() === $originalSessionId
            && $_SESSION === $originalSessionData
            && $_COOKIE === $originalCookies
            && (array_key_exists("enrollment_request_session_id", $GLOBALS) === $hadOriginalRequestSessionId)
            && (!$hadOriginalRequestSessionId
                || $GLOBALS["enrollment_request_session_id"] === $originalRequestSessionId)
            && !is_dir($sessionDirectory),
        "The test must restore environment, session, logger, and temporary directory state."
    );
    echo "OCR upload ownership diagnostic tests passed.\n";
}
