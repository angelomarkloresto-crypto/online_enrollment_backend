<?php

const OCR_SESSION_UPLOAD_TTL_SECONDS = 1800;
const OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC_SESSION_KEY = "ocr_upload_ownership_migration_diagnostic";

function ocr_upload_ownership_diagnostic_gate_matches(?string $appEnv, ?string $diagnosticFlag): bool
{
    return $appEnv === "production" && $diagnosticFlag === "1";
}

function ocr_upload_ownership_diagnostic_enabled(): bool
{
    $appEnv = getenv("APP_ENV");
    $diagnosticFlag = getenv("OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC");
    return ocr_upload_ownership_diagnostic_gate_matches(
        $appEnv === false ? null : $appEnv,
        $diagnosticFlag === false ? null : $diagnosticFlag
    );
}

function ocr_upload_ownership_diagnostic_migration_state(): ?array
{
    $state = $_SESSION[OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC_SESSION_KEY] ?? null;
    if (!is_array($state)) {
        return null;
    }

    $outcomeCodes = [
        "AGGREGATE_ROWS_UPDATED_WITH_ELIGIBLE_UPLOADS_PRESENT",
        "AGGREGATE_ROWS_UPDATED_WITHOUT_ELIGIBLE_UPLOADS",
        "AGGREGATE_ELIGIBLE_UPLOADS_NOT_UPDATED",
        "AGGREGATE_UPDATE_SKIPPED",
        "AGGREGATE_UPDATE_FAILED",
        "NO_AGGREGATE_ELIGIBLE_UPLOADS_OR_ROWS_UPDATED"
    ];
    $outcomeCode = $state["aggregate_outcome_code"] ?? null;
    return [
        "available" => true,
        "aggregate_eligible_uploads_found" => is_bool($state["aggregate_eligible_uploads_found"] ?? null)
            ? $state["aggregate_eligible_uploads_found"]
            : null,
        "aggregate_registry_rows_updated" => is_bool($state["aggregate_registry_rows_updated"] ?? null)
            ? $state["aggregate_registry_rows_updated"]
            : null,
        "aggregate_update_completed" => is_bool($state["aggregate_update_completed"] ?? null)
            ? $state["aggregate_update_completed"]
            : null,
        "aggregate_outcome_code" => is_string($outcomeCode) && in_array($outcomeCode, $outcomeCodes, true)
            ? $outcomeCode
            : "UNAVAILABLE"
    ];
}

function ocr_store_upload_ownership_diagnostic_migration_state(
    bool $aggregateEligibleUploadsFound,
    ?bool $aggregateRegistryRowsUpdated,
    bool $aggregateUpdateCompleted,
    string $aggregateOutcomeCode
): void {
    if (!ocr_upload_ownership_diagnostic_enabled()) {
        return;
    }

    $allowedOutcomeCodes = [
        "AGGREGATE_ROWS_UPDATED_WITH_ELIGIBLE_UPLOADS_PRESENT",
        "AGGREGATE_ROWS_UPDATED_WITHOUT_ELIGIBLE_UPLOADS",
        "AGGREGATE_ELIGIBLE_UPLOADS_NOT_UPDATED",
        "AGGREGATE_UPDATE_SKIPPED",
        "AGGREGATE_UPDATE_FAILED",
        "NO_AGGREGATE_ELIGIBLE_UPLOADS_OR_ROWS_UPDATED"
    ];
    $_SESSION[OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC_SESSION_KEY] = [
        "aggregate_eligible_uploads_found" => $aggregateEligibleUploadsFound,
        "aggregate_registry_rows_updated" => $aggregateRegistryRowsUpdated,
        "aggregate_update_completed" => $aggregateUpdateCompleted,
        "aggregate_outcome_code" => in_array($aggregateOutcomeCode, $allowedOutcomeCodes, true)
            ? $aggregateOutcomeCode
            : "AGGREGATE_UPDATE_SKIPPED"
    ];
}

function ocr_clear_upload_ownership_diagnostic_migration_state(): void
{
    unset($_SESSION[OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC_SESSION_KEY]);
}

function ocr_upload_ownership_diagnostic_empty_observations(): array
{
    return [
        "lookup_outcome" => "unresolved",
        "diagnostic_database_read_succeeded" => null,
        "durable_row_found" => null,
        "durable_absence_reason" => null,
        "durable_timestamp_valid" => null,
        "durable_reference_age_valid" => null,
        "durable_reference_expired" => null,
        "durable_timestamp_future" => null,
        "durable_session_owner_match" => null,
        "durable_student_owner_match" => null,
        "durable_student_owner_unassigned" => null,
        "durable_expected_reference_match" => null,
        "durable_document_type_match" => null,
        "durable_ownership_eligible" => null,
        "durable_lookup_result" => null,
        "session_cache_entry_present" => null,
        "session_cache_entry_valid" => null,
        "session_cache_entry_in_current_session" => null,
        "session_cache_owner_match" => null,
        "session_cache_timestamp_valid" => null,
        "session_cache_age_valid" => null,
        "session_cache_expected_reference_match" => null,
        "session_fallback_lookup_result" => null,
        "final_reference_resolved" => null,
        "final_ownership_check_passed" => null,
        "final_failure_reason_code" => "UNAVAILABLE",
        "migration_diagnostic_available" => null,
        "aggregate_eligible_uploads_found" => null,
        "aggregate_registry_rows_updated" => null,
        "aggregate_update_completed" => null,
        "aggregate_outcome_code" => "UNAVAILABLE",
        "specific_reference_migration_verified" => false,
        "specific_reference_migration_reason" => "NOT_CORRELATED_WITH_LOGIN_MIGRATION"
    ];
}

function ocr_upload_ownership_diagnostic_observations_for_lookup_exception(?array $migrationState): array
{
    $observations = ocr_upload_ownership_diagnostic_empty_observations();
    $observations["lookup_outcome"] = "exception";
    $observations["final_failure_reason_code"] = "DURABLE_LOOKUP_EXCEPTION";
    $observations["final_reference_resolved"] = null;
    $observations["final_ownership_check_passed"] = null;
    if ($migrationState !== null) {
        $observations["migration_diagnostic_available"] = true;
        $observations["aggregate_eligible_uploads_found"] = $migrationState["aggregate_eligible_uploads_found"];
        $observations["aggregate_registry_rows_updated"] = $migrationState["aggregate_registry_rows_updated"];
        $observations["aggregate_update_completed"] = $migrationState["aggregate_update_completed"];
        $observations["aggregate_outcome_code"] = $migrationState["aggregate_outcome_code"];
    } else {
        $observations["migration_diagnostic_available"] = false;
    }
    return $observations;
}

function ocr_upload_ownership_diagnostic_collect(
    string $filename,
    int $studentId,
    PDO $connection,
    ?array $migrationState = null
): array {
    $observations = ocr_upload_ownership_diagnostic_empty_observations();
    $observations["final_reference_resolved"] = false;
    $observations["final_ownership_check_passed"] = false;
    $observations["migration_diagnostic_available"] = $migrationState !== null;
    if ($migrationState !== null) {
        $observations["aggregate_eligible_uploads_found"] = $migrationState["aggregate_eligible_uploads_found"];
        $observations["aggregate_registry_rows_updated"] = $migrationState["aggregate_registry_rows_updated"];
        $observations["aggregate_update_completed"] = $migrationState["aggregate_update_completed"];
        $observations["aggregate_outcome_code"] = $migrationState["aggregate_outcome_code"];
    }

    $now = time();
    $currentStudentId = ocr_session_student_id();
    $sessionUploads = $_SESSION["ocr_uploads"] ?? null;
    $cacheEntryPresent = is_array($sessionUploads) && array_key_exists($filename, $sessionUploads);
    $cacheEntry = $cacheEntryPresent ? $sessionUploads[$filename] : null;
    $cacheHasRequiredShape = is_array($cacheEntry)
        && array_key_exists("student_id", $cacheEntry)
        && is_string($cacheEntry["reference"] ?? null)
        && $cacheEntry["reference"] !== "";
    $cacheCreatedAt = $cacheHasRequiredShape
        ? filter_var($cacheEntry["created_at"] ?? null, FILTER_VALIDATE_INT)
        : false;
    $cacheTimestampValid = $cacheCreatedAt !== false && $cacheCreatedAt <= $now;
    $cacheAgeValid = $cacheTimestampValid
        && $cacheCreatedAt >= $now - OCR_SESSION_UPLOAD_TTL_SECONDS;
    $cacheRawStudentId = $cacheHasRequiredShape ? $cacheEntry["student_id"] : null;
    $cacheStudentId = $cacheHasRequiredShape && $cacheRawStudentId !== null
        ? filter_var($cacheEntry["student_id"], FILTER_VALIDATE_INT)
        : null;
    $cacheStudentIdValid = $cacheHasRequiredShape
        && ($cacheRawStudentId === null || ($cacheStudentId !== false && $cacheStudentId > 0));
    $cacheOwnerMatch = $cacheEntryPresent && $cacheHasRequiredShape && $cacheRawStudentId !== null
        ? ($cacheStudentIdValid && $currentStudentId !== null && $cacheStudentId === $currentStudentId)
        : null;
    $cacheEntryValid = $cacheHasRequiredShape
        && $cacheTimestampValid
        && $cacheAgeValid
        && $cacheStudentIdValid
        && ($cacheRawStudentId === null || $cacheOwnerMatch === true);
    $expectedReference = ocr_expected_report_card_reference($filename);
    $cacheExpectedReferenceMatch = $cacheHasRequiredShape
        && $expectedReference !== null
        && $cacheEntry["reference"] === $expectedReference;

    $observations["session_cache_entry_present"] = $cacheEntryPresent;
    $observations["session_cache_entry_in_current_session"] = $cacheEntryPresent;
    $observations["session_cache_entry_valid"] = $cacheEntryValid;
    $observations["session_cache_owner_match"] = $cacheOwnerMatch;
    $observations["session_cache_timestamp_valid"] = $cacheHasRequiredShape
        ? $cacheTimestampValid
        : false;
    $observations["session_cache_age_valid"] = $cacheHasRequiredShape
        ? $cacheAgeValid
        : false;
    $observations["session_cache_expected_reference_match"] = $cacheHasRequiredShape
        ? $cacheExpectedReferenceMatch
        : false;

    try {
        $statement = $connection->prepare(
            "SELECT storage_reference, student_id, session_id_hash, created_at
             FROM ocr_upload_references
             WHERE filename = ?
             LIMIT 1"
        );
        if (!$statement || !$statement->execute([$filename])) {
            throw new RuntimeException("The OCR ownership diagnostic read failed.");
        }
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        $statement->closeCursor();
    } catch (Throwable $exception) {
        $observations["diagnostic_database_read_succeeded"] = false;
        $observations["final_failure_reason_code"] = "DIAGNOSTIC_READ_UNAVAILABLE";
        return $observations;
    }

    $observations["diagnostic_database_read_succeeded"] = true;
    $observations["durable_row_found"] = is_array($row);
    if (!is_array($row)) {
        $observations["durable_absence_reason"] = "indeterminate";
        $observations["durable_lookup_result"] = false;
        $observations["session_fallback_lookup_result"] = $cacheEntryValid;
        $observations["final_failure_reason_code"] = $cacheEntryPresent
            ? ocr_upload_ownership_diagnostic_cache_failure_reason(
                $cacheHasRequiredShape,
                $cacheTimestampValid,
                $cacheAgeValid,
                $cacheStudentIdValid,
                $cacheOwnerMatch,
                $cacheStudentId,
                $cacheExpectedReferenceMatch
            )
            : "DURABLE_ROW_ABSENT_INDETERMINATE";
        return $observations;
    }

    $observations["durable_absence_reason"] = "not_applicable";
    $createdAt = filter_var($row["created_at"] ?? null, FILTER_VALIDATE_INT);
    $timestampValid = $createdAt !== false && $createdAt >= 0;
    $timestampFuture = $timestampValid && $createdAt > $now;
    $timestampExpired = $timestampValid
        && $createdAt < $now - OCR_SESSION_UPLOAD_TTL_SECONDS;
    $ageValid = $timestampValid && !$timestampFuture && !$timestampExpired;
    $storedSessionHash = $row["session_id_hash"] ?? null;
    $currentSessionHash = ocr_session_owner_hash();
    $sessionOwnerMatch = is_string($storedSessionHash)
        && preg_match('/\A[a-f0-9]{64}\z/', $storedSessionHash) === 1
        && is_string($currentSessionHash)
        && preg_match('/\A[a-f0-9]{64}\z/', $currentSessionHash) === 1
        && hash_equals($storedSessionHash, $currentSessionHash);
    $rawStudentId = $row["student_id"] ?? null;
    $storedStudentId = $rawStudentId === null
        ? null
        : filter_var($rawStudentId, FILTER_VALIDATE_INT);
    $studentIdValid = $rawStudentId === null
        || ($storedStudentId !== false && $storedStudentId > 0);
    $studentOwnerMatch = $storedStudentId !== null
        && $storedStudentId !== false
        && $storedStudentId === $studentId;
    $expectedReferenceMatch = $expectedReference !== null
        && is_string($row["storage_reference"] ?? null)
        && $row["storage_reference"] === $expectedReference;
    $studentOwnerConsistent = $rawStudentId === null
        || ($studentIdValid
            && ($currentStudentId === null || $storedStudentId === $currentStudentId));
    $ownerPredicateMatch = $sessionOwnerMatch || $studentOwnerMatch;
    $durableLookupResult = $ageValid
        && $ownerPredicateMatch
        && $expectedReferenceMatch
        && $studentIdValid
        && $studentOwnerConsistent;

    $observations["durable_timestamp_valid"] = $timestampValid;
    $observations["durable_reference_age_valid"] = $ageValid;
    $observations["durable_reference_expired"] = $timestampExpired;
    $observations["durable_timestamp_future"] = $timestampFuture;
    $observations["durable_session_owner_match"] = $sessionOwnerMatch;
    $observations["durable_student_owner_match"] = $studentOwnerMatch;
    $observations["durable_student_owner_unassigned"] = $rawStudentId === null;
    $observations["durable_expected_reference_match"] = $expectedReferenceMatch;
    $observations["durable_document_type_match"] = null;
    $observations["durable_ownership_eligible"] = $durableLookupResult
        && $studentOwnerMatch;
    $observations["durable_lookup_result"] = $durableLookupResult;
    $observations["session_fallback_lookup_result"] = $durableLookupResult
        ? null
        : $cacheEntryValid;

    if (!$timestampValid) {
        $reasonCode = "DURABLE_TIMESTAMP_INVALID";
    } elseif ($timestampFuture) {
        $reasonCode = "DURABLE_TIMESTAMP_FUTURE";
    } elseif ($timestampExpired) {
        $reasonCode = "DURABLE_REFERENCE_EXPIRED";
    } elseif (!$expectedReferenceMatch) {
        $reasonCode = "DURABLE_EXPECTED_REFERENCE_MISMATCH";
    } elseif (!$studentIdValid) {
        $reasonCode = "DURABLE_STUDENT_OWNER_INVALID";
    } elseif ($rawStudentId !== null && !$studentOwnerMatch) {
        $reasonCode = "DURABLE_STUDENT_OWNER_MISMATCH";
    } elseif (!$ownerPredicateMatch) {
        $reasonCode = "DURABLE_OWNER_MISMATCH";
    } elseif ($rawStudentId === null && $durableLookupResult) {
        $reasonCode = "DURABLE_STUDENT_OWNER_UNASSIGNED";
    } elseif ($durableLookupResult && $studentOwnerMatch) {
        $reasonCode = "UNCLASSIFIED_LOOKUP_FAILURE";
    } elseif ($cacheEntryPresent && !$cacheEntryValid) {
        $reasonCode = ocr_upload_ownership_diagnostic_cache_failure_reason(
            $cacheHasRequiredShape,
            $cacheTimestampValid,
            $cacheAgeValid,
            $cacheStudentIdValid,
            $cacheOwnerMatch,
            $cacheStudentId,
            $cacheExpectedReferenceMatch
        );
    } elseif (!$cacheEntryPresent) {
        $reasonCode = "SESSION_CACHE_MISSING";
    } else {
        $reasonCode = "UNCLASSIFIED_LOOKUP_FAILURE";
    }
    $observations["final_failure_reason_code"] = $reasonCode;
    return $observations;
}

function ocr_upload_ownership_diagnostic_collect_safely(
    string $filename,
    int $studentId,
    PDO $connection,
    ?array $migrationState = null
): array {
    try {
        return ocr_upload_ownership_diagnostic_collect(
            $filename,
            $studentId,
            $connection,
            $migrationState
        );
    } catch (Throwable $exception) {
        $observations = ocr_upload_ownership_diagnostic_empty_observations();
        $observations["diagnostic_database_read_succeeded"] = false;
        $observations["final_reference_resolved"] = false;
        $observations["final_ownership_check_passed"] = false;
        $observations["final_failure_reason_code"] = "DIAGNOSTIC_READ_UNAVAILABLE";
        $observations["migration_diagnostic_available"] = $migrationState !== null;
        if ($migrationState !== null) {
            $observations["aggregate_eligible_uploads_found"] = $migrationState["aggregate_eligible_uploads_found"];
            $observations["aggregate_registry_rows_updated"] = $migrationState["aggregate_registry_rows_updated"];
            $observations["aggregate_update_completed"] = $migrationState["aggregate_update_completed"];
            $observations["aggregate_outcome_code"] = $migrationState["aggregate_outcome_code"];
        }
        return $observations;
    }
}

function ocr_upload_ownership_diagnostic_cache_failure_reason(
    bool $hasRequiredShape,
    bool $timestampValid,
    bool $ageValid,
    bool $studentIdValid,
    ?bool $ownerMatch,
    $studentId,
    bool $expectedReferenceMatch
): string {
    if (!$hasRequiredShape) {
        return "SESSION_CACHE_ENTRY_INVALID";
    }
    if (!$timestampValid) {
        return "SESSION_CACHE_TIMESTAMP_INVALID";
    }
    if (!$ageValid) {
        return "SESSION_CACHE_ENTRY_EXPIRED";
    }
    if (!$studentIdValid) {
        return "SESSION_CACHE_STUDENT_OWNER_INVALID";
    }
    if ($studentId !== null && $ownerMatch !== true) {
        return "SESSION_CACHE_STUDENT_OWNER_MISMATCH";
    }
    if ($studentId === null) {
        return "SESSION_CACHE_STUDENT_OWNER_UNASSIGNED";
    }
    if (!$expectedReferenceMatch) {
        return "SESSION_CACHE_EXPECTED_REFERENCE_MISMATCH";
    }
    return "UNCLASSIFIED_LOOKUP_FAILURE";
}

function ocr_upload_ownership_diagnostic_event(array $observations): array
{
    $event = [
        "diagnostic_version" => 1,
        "phase" => "submit",
        "failed_field" => "report_card_back"
    ];
    $booleanFields = [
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
        "aggregate_update_completed"
    ];
    foreach ($booleanFields as $field) {
        $value = $observations[$field] ?? null;
        $event[$field] = is_bool($value) ? $value : null;
    }

    $absenceReason = $observations["durable_absence_reason"] ?? null;
    $event["durable_absence_reason"] = in_array($absenceReason, ["indeterminate", "not_applicable"], true)
        ? $absenceReason
        : null;
    $lookupOutcome = $observations["lookup_outcome"] ?? null;
    $event["lookup_outcome"] = in_array($lookupOutcome, ["unresolved", "exception"], true)
        ? $lookupOutcome
        : "unresolved";
    $reasonCodes = [
        "DIAGNOSTIC_READ_UNAVAILABLE",
        "DURABLE_LOOKUP_EXCEPTION",
        "DURABLE_ROW_ABSENT_INDETERMINATE",
        "DURABLE_TIMESTAMP_INVALID",
        "DURABLE_TIMESTAMP_FUTURE",
        "DURABLE_REFERENCE_EXPIRED",
        "DURABLE_EXPECTED_REFERENCE_MISMATCH",
        "DURABLE_STUDENT_OWNER_INVALID",
        "DURABLE_STUDENT_OWNER_MISMATCH",
        "DURABLE_OWNER_MISMATCH",
        "DURABLE_STUDENT_OWNER_UNASSIGNED",
        "SESSION_CACHE_ENTRY_INVALID",
        "SESSION_CACHE_TIMESTAMP_INVALID",
        "SESSION_CACHE_ENTRY_EXPIRED",
        "SESSION_CACHE_STUDENT_OWNER_INVALID",
        "SESSION_CACHE_STUDENT_OWNER_MISMATCH",
        "SESSION_CACHE_STUDENT_OWNER_UNASSIGNED",
        "SESSION_CACHE_EXPECTED_REFERENCE_MISMATCH",
        "SESSION_CACHE_MISSING",
        "UNCLASSIFIED_LOOKUP_FAILURE",
        "UNAVAILABLE"
    ];
    $reasonCode = $observations["final_failure_reason_code"] ?? null;
    $event["final_failure_reason_code"] = is_string($reasonCode)
        && in_array($reasonCode, $reasonCodes, true)
        ? $reasonCode
        : "UNAVAILABLE";
    $migrationOutcomeCodes = [
        "AGGREGATE_ROWS_UPDATED_WITH_ELIGIBLE_UPLOADS_PRESENT",
        "AGGREGATE_ROWS_UPDATED_WITHOUT_ELIGIBLE_UPLOADS",
        "AGGREGATE_ELIGIBLE_UPLOADS_NOT_UPDATED",
        "AGGREGATE_UPDATE_SKIPPED",
        "AGGREGATE_UPDATE_FAILED",
        "NO_AGGREGATE_ELIGIBLE_UPLOADS_OR_ROWS_UPDATED",
        "UNAVAILABLE"
    ];
    $migrationOutcome = $observations["aggregate_outcome_code"] ?? null;
    $event["aggregate_outcome_code"] = is_string($migrationOutcome)
        && in_array($migrationOutcome, $migrationOutcomeCodes, true)
        ? $migrationOutcome
        : "UNAVAILABLE";
    $event["specific_reference_migration_verified"] = false;
    $event["specific_reference_migration_reason"] = "NOT_CORRELATED_WITH_LOGIN_MIGRATION";
    return $event;
}

function ocr_upload_ownership_diagnostic_log(array $observations): void
{
    if (!ocr_upload_ownership_diagnostic_enabled()) {
        return;
    }

    $event = ocr_upload_ownership_diagnostic_event($observations);
    $json = json_encode($event, JSON_UNESCAPED_SLASHES);
    error_log(
        "OCR_UPLOAD_OWNERSHIP_DIAGNOSTIC "
        . (is_string($json) ? $json : "{\"diagnostic_version\":1,\"phase\":\"submit\",\"failed_field\":\"report_card_back\",\"final_failure_reason_code\":\"UNAVAILABLE\"}")
    );
}

function ocr_report_card_mime_extension(mixed $mime): ?string
{
    $allowedTypes = [
        "image/jpeg" => "jpg",
        "image/png" => "png"
    ];
    return is_string($mime) ? ($allowedTypes[$mime] ?? null) : null;
}

function ocr_validate_report_card_upload(mixed $file): ?array
{
    if (!is_array($file)
        || ($file["error"] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK
        || !isset($file["size"], $file["tmp_name"])
        || !is_int($file["size"])
        || $file["size"] < 1
        || $file["size"] > 10 * 1024 * 1024
        || !is_string($file["tmp_name"])
        || !is_uploaded_file($file["tmp_name"])) {
        return null;
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    if ($finfo === false) {
        return null;
    }
    $mime = finfo_file($finfo, $file["tmp_name"]);
    finfo_close($finfo);

    $extension = ocr_report_card_mime_extension($mime);
    return $extension === null ? null : [
        "mime" => $mime,
        "extension" => $extension
    ];
}

function ocr_normalize_report_card_filename(mixed $filename): ?string
{
    if (!is_string($filename)
        || $filename === ""
        || basename($filename) !== $filename
        || preg_match('/\Areport_[a-f0-9]{32}\.(jpg|png)\z/i', $filename) !== 1) {
        return null;
    }
    return $filename;
}

function ocr_expected_report_card_reference(mixed $filename): ?string
{
    $normalizedFilename = ocr_normalize_report_card_filename($filename);
    if ($normalizedFilename === null) {
        return null;
    }

    $token = substr($normalizedFilename, 7, 32);
    $extension = strtolower(pathinfo($normalizedFilename, PATHINFO_EXTENSION));
    return "supabase://ocr-temp/pending/" . $token . "." . $extension;
}

function ocr_session_student_id(): ?int
{
    $studentId = filter_var($_SESSION["student_id"] ?? null, FILTER_VALIDATE_INT);
    return $studentId !== false && $studentId > 0 ? (int)$studentId : null;
}

function ocr_capture_request_session_id(): void
{
    if (array_key_exists("enrollment_request_session_id", $GLOBALS)) {
        return;
    }

    $cookieId = $_COOKIE[session_name()] ?? null;
    if (is_string($cookieId) && preg_match('/\A[A-Za-z0-9,-]{1,256}\z/', $cookieId) === 1) {
        $GLOBALS["enrollment_request_session_id"] = $cookieId;
        return;
    }

    $sessionId = session_id();
    $GLOBALS["enrollment_request_session_id"] = $sessionId !== "" ? $sessionId : null;
}

function ocr_session_owner_hash(?string $sessionId = null): ?string
{
    if ($sessionId === null) {
        $sessionId = $GLOBALS["enrollment_request_session_id"] ?? session_id();
    }
    if (!is_string($sessionId)
        || preg_match('/\A[A-Za-z0-9,-]{1,256}\z/', $sessionId) !== 1) {
        return null;
    }

    return hash("sha256", $sessionId);
}

function ocr_store_session_upload(string $filename, string $reference): void
{
    if (!isset($_SESSION["ocr_uploads"]) || !is_array($_SESSION["ocr_uploads"])) {
        $_SESSION["ocr_uploads"] = [];
    }
    $_SESSION["ocr_uploads"][$filename] = [
        "reference" => $reference,
        "student_id" => ocr_session_student_id(),
        "created_at" => time()
    ];
}

function ocr_store_durable_upload(
    PDO $connection,
    string $filename,
    string $reference,
    ?int $studentId,
    ?string $sessionHash = null
): void {
    if (ocr_expected_report_card_reference($filename) !== $reference
        || ($studentId !== null && $studentId < 1)) {
        throw new InvalidArgumentException("Invalid OCR upload ownership or reference.");
    }
    if ($studentId !== null) {
        $student = $connection->prepare(
            "SELECT 1 FROM students WHERE student_id = ? LIMIT 1"
        );
        if (!$student || !$student->execute([$studentId])) {
            throw new RuntimeException("The OCR upload student could not be verified.");
        }
        $studentExists = $student->fetchColumn() !== false;
        $student->closeCursor();
        if (!$studentExists) {
            error_log(
                "OCR upload session references a missing student; keeping the upload session-owned."
            );
            $studentId = null;
        }
    }
    $sessionHash = $sessionHash ?? ocr_session_owner_hash(session_id());
    if ($sessionHash === null || preg_match('/\A[a-f0-9]{64}\z/', $sessionHash) !== 1) {
        throw new RuntimeException("The OCR upload session could not be identified.");
    }

    $prune = $connection->prepare(
        "DELETE FROM ocr_upload_references WHERE created_at < ?"
    );
    if (!$prune || !$prune->execute([time() - OCR_SESSION_UPLOAD_TTL_SECONDS])) {
        throw new RuntimeException("Expired OCR upload references could not be cleared.");
    }

    $insert = $connection->prepare(
        "INSERT INTO ocr_upload_references
            (filename, storage_reference, student_id, session_id_hash, created_at)
         VALUES (?, ?, ?, ?, ?)"
    );
    if (!$insert || !$insert->execute([
        $filename,
        $reference,
        $studentId,
        $sessionHash,
        time()
    ])) {
        throw new RuntimeException("The OCR upload reference could not be saved.");
    }
}

function ocr_rebind_durable_upload_session(
    PDO $connection,
    ?string $previousSessionHash,
    ?string $currentSessionHash
): void {
    if ($previousSessionHash === null
        || $currentSessionHash === null
        || $previousSessionHash === $currentSessionHash
        || preg_match('/\A[a-f0-9]{64}\z/', $previousSessionHash) !== 1
        || preg_match('/\A[a-f0-9]{64}\z/', $currentSessionHash) !== 1) {
        return;
    }

    $statement = $connection->prepare(
        "UPDATE ocr_upload_references
         SET session_id_hash = ?
         WHERE session_id_hash = ?
           AND created_at >= ? AND created_at <= ?"
    );
    if (!$statement || !$statement->execute([
        $currentSessionHash,
        $previousSessionHash,
        time() - OCR_SESSION_UPLOAD_TTL_SECONDS,
        time()
    ])) {
        throw new RuntimeException("OCR upload references could not follow the active session.");
    }
}

function ocr_get_durable_upload(
    PDO $connection,
    string $filename,
    ?int $studentId,
    ?string $sessionHash
): ?array {
    if (ocr_normalize_report_card_filename($filename) !== $filename) {
        return null;
    }

    $owners = [];
    $parameters = [
        $filename,
        time() - OCR_SESSION_UPLOAD_TTL_SECONDS,
        time()
    ];
    if ($sessionHash !== null && preg_match('/\A[a-f0-9]{64}\z/', $sessionHash) === 1) {
        $owners[] = "session_id_hash = ?";
        $parameters[] = $sessionHash;
    }
    if ($studentId !== null && $studentId > 0) {
        $owners[] = "student_id = ?";
        $parameters[] = $studentId;
    }
    if ($owners === []) {
        return null;
    }

    $statement = $connection->prepare(
        "SELECT storage_reference AS reference, student_id, session_id_hash, created_at
         FROM ocr_upload_references
         WHERE filename = ? AND created_at >= ? AND created_at <= ?
           AND (" . implode(" OR ", $owners) . ")
         LIMIT 1"
    );
    if (!$statement || !$statement->execute($parameters)) {
        throw new RuntimeException("The OCR upload reference could not be checked.");
    }
    $upload = $statement->fetch(PDO::FETCH_ASSOC);
    $statement->closeCursor();
    if (!is_array($upload)) {
        return null;
    }

    $expectedReference = ocr_expected_report_card_reference($filename);
    $createdAt = filter_var($upload["created_at"] ?? null, FILTER_VALIDATE_INT);
    $uploadStudentId = $upload["student_id"] === null
        ? null
        : filter_var($upload["student_id"], FILTER_VALIDATE_INT);
    if ($expectedReference === null
        || ($upload["reference"] ?? null) !== $expectedReference
        || $createdAt === false
        || $createdAt > time()
        || $createdAt < time() - OCR_SESSION_UPLOAD_TTL_SECONDS
        || ($upload["student_id"] !== null && ($uploadStudentId === false || $uploadStudentId < 1))
        || ($uploadStudentId !== null
            && ocr_session_student_id() !== null
            && ocr_session_student_id() !== (int)$uploadStudentId)) {
        return null;
    }

    return [
        "reference" => $expectedReference,
        "student_id" => $uploadStudentId === null ? null : (int)$uploadStudentId,
        "created_at" => (int)$createdAt
    ];
}

function ocr_get_session_upload(
    string $filename,
    ?PDO $connection = null,
    ?string $sessionHash = null
): ?array
{
    if ($connection !== null) {
        $durableUpload = ocr_get_durable_upload(
            $connection,
            $filename,
            ocr_session_student_id(),
            $sessionHash ?? ocr_session_owner_hash()
        );
        if ($durableUpload !== null) {
            return $durableUpload;
        }
    }

    $upload = $_SESSION["ocr_uploads"][$filename] ?? null;
    if (!is_array($upload)
        || !array_key_exists("student_id", $upload)
        || !is_string($upload["reference"] ?? null)
        || $upload["reference"] === "") {
        return null;
    }

    $createdAt = filter_var($upload["created_at"] ?? null, FILTER_VALIDATE_INT);
    if (
        $createdAt === false
        || $createdAt > time()
        || $createdAt < time() - OCR_SESSION_UPLOAD_TTL_SECONDS
    ) {
        return null;
    }

    $uploadStudentId = $upload["student_id"];
    if ($uploadStudentId !== null) {
        $uploadStudentId = filter_var($uploadStudentId, FILTER_VALIDATE_INT);
        if ($uploadStudentId === false
            || $uploadStudentId < 1
            || ocr_session_student_id() !== (int)$uploadStudentId) {
            return null;
        }
    }

    return $upload;
}

function ocr_get_student_session_upload(
    string $filename,
    int $studentId,
    ?PDO $connection = null
): ?array
{
    if ($studentId < 1 || ocr_session_student_id() !== $studentId) {
        return null;
    }

    $upload = ocr_get_session_upload($filename, $connection);
    if ($upload === null || $upload["student_id"] === null) {
        return null;
    }

    $uploadStudentId = filter_var($upload["student_id"], FILTER_VALIDATE_INT);
    $expectedReference = ocr_expected_report_card_reference($filename);
    if ($uploadStudentId === false
        || $uploadStudentId !== $studentId
        || $expectedReference === null
        || $upload["reference"] !== $expectedReference) {
        return null;
    }

    return $upload;
}

function ocr_upload_and_store_session_reference(
    string $filename,
    string $reference,
    callable $upload,
    ?PDO $connection = null,
    ?string $sessionHash = null,
    ?callable $phaseReporter = null
): void {
    if (ocr_expected_report_card_reference($filename) !== $reference) {
        throw new InvalidArgumentException("Invalid OCR upload reference.");
    }

    if ($phaseReporter !== null) {
        $phaseReporter("storage_request");
    }
    $storedReference = $upload();
    if (!is_string($storedReference) || $storedReference !== $reference) {
        throw new RuntimeException("OCR Storage did not confirm the expected object.");
    }

    if ($connection !== null) {
        if ($phaseReporter !== null) {
            $phaseReporter("registry_rebind");
        }
        ocr_rebind_durable_upload_session(
            $connection,
            ocr_session_owner_hash(),
            ocr_session_owner_hash(session_id())
        );
        if ($phaseReporter !== null) {
            $phaseReporter("registry_persist");
        }
        ocr_store_durable_upload(
            $connection,
            $filename,
            $storedReference,
            ocr_session_student_id(),
            $sessionHash
        );
    }
    if ($phaseReporter !== null) {
        $phaseReporter("session_registry");
    }
    ocr_store_session_upload($filename, $storedReference);
}

function ocr_migrate_durable_uploads_to_student(
    PDO $connection,
    int $studentId,
    ?string $previousSessionHash,
    ?string $currentSessionHash
): ?int {
    if ($studentId < 1 || $previousSessionHash === null || $currentSessionHash === null) {
        return null;
    }
    $statement = $connection->prepare(
        "UPDATE ocr_upload_references
         SET student_id = ?, session_id_hash = ?
         WHERE session_id_hash = ?
           AND created_at >= ? AND created_at <= ?
           AND (student_id IS NULL OR student_id = ?)"
    );
    if (!$statement || !$statement->execute([
        $studentId,
        $currentSessionHash,
        $previousSessionHash,
        time() - OCR_SESSION_UPLOAD_TTL_SECONDS,
        time(),
        $studentId
    ])) {
        throw new RuntimeException("OCR upload references could not be migrated to the student.");
    }
    $updatedRows = $statement->rowCount();
    return $updatedRows;
}

function ocr_delete_student_upload_reference(
    PDO $connection,
    string $filename,
    string $reference,
    int $studentId
): void {
    $statement = $connection->prepare(
        "DELETE FROM ocr_upload_references
         WHERE filename = ? AND storage_reference = ? AND student_id = ?"
    );
    if (!$statement || !$statement->execute([$filename, $reference, $studentId])) {
        throw new RuntimeException("The consumed OCR upload reference could not be removed.");
    }
}

function ocr_storage_failure_diagnostic(Throwable $exception): string
{
    if (class_exists("SupabaseStorageHttpException", false)
        && $exception instanceof SupabaseStorageHttpException) {
        $code = $exception->diagnosticCode;
        if (preg_match('/\A[a-z0-9_]{1,64}\z/', $code) !== 1) {
            $code = "unclassified_storage_error";
        }
        $status = $exception->httpStatus >= 100 && $exception->httpStatus <= 599
            ? $exception->httpStatus
            : 0;
        return "storage_http_" . $status . "_" . $code;
    }

    if (class_exists("SupabaseStorageException", false)
        && $exception instanceof SupabaseStorageException) {
        $code = $exception->diagnosticCode;
        return preg_match('/\A[a-z0-9_]{1,64}\z/', $code) === 1
            ? "storage_" . $code
            : "storage_error";
    }

    if ($exception instanceof PDOException) {
        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();
        return is_string($sqlState) && preg_match('/\A[A-Z0-9]{5}\z/i', $sqlState) === 1
            ? "database_sqlstate_" . strtolower($sqlState)
            : "database_error";
    }

    $className = get_class($exception);
    $separator = strrpos($className, "\\");
    $shortName = $separator === false ? $className : substr($className, $separator + 1);
    $safeClass = strtolower(preg_replace('/[^a-zA-Z0-9_]/', "_", $shortName) ?? "");
    return $safeClass === "" ? "unexpected_error" : "unexpected_" . substr($safeClass, 0, 48);
}

function ocr_enrollment_requirement_fields(int $gradeLevel): array
{
    return [
        "report_card_front" => ["required" => true, "type" => "report_card_front"],
        "report_card_back" => ["required" => true, "type" => "report_card_back"],
        "birth_certificate" => [
            "required" => $gradeLevel === 7,
            "type" => "birth_certificate"
        ],
        "good_moral" => ["required" => false, "type" => "good_moral"],
        "certificate_of_transfer" => [
            "required" => false,
            "type" => "certificate_of_transfer"
        ]
    ];
}

function ocr_missing_enrollment_document_response(string $field): array
{
    return [
        "status" => 400,
        "payload" => [
            "success" => false,
            "message" => ucfirst(str_replace("_", " ", $field)) . " is missing. Please re-upload."
        ]
    ];
}

function ocr_lookup_enrollment_document_for_submission(
    string $field,
    string $filename,
    int $studentId,
    PDO $connection
): array {
    $diagnosticEnabled = ocr_upload_ownership_diagnostic_enabled();

    if ($diagnosticEnabled && $field === "report_card_back") {
        try {
            $upload = ocr_get_student_session_upload($filename, $studentId, $connection);
        } catch (Throwable $exception) {
            ocr_upload_ownership_diagnostic_log(
                ocr_upload_ownership_diagnostic_observations_for_lookup_exception(
                    ocr_upload_ownership_diagnostic_migration_state()
                )
            );
            ocr_clear_upload_ownership_diagnostic_migration_state();
            throw $exception;
        }
    } else {
        $upload = ocr_get_student_session_upload($filename, $studentId, $connection);
    }

    if ($upload === null) {
        if ($diagnosticEnabled && $field === "report_card_back") {
            ocr_upload_ownership_diagnostic_log(
                ocr_upload_ownership_diagnostic_collect_safely(
                    $filename,
                    $studentId,
                    $connection,
                    ocr_upload_ownership_diagnostic_migration_state()
                )
            );
            ocr_clear_upload_ownership_diagnostic_migration_state();
        } else {
            error_log(
                "Enrollment document lookup failed: phase=submit reason=reference_not_resolved_for_authenticated_student field="
                . $field
            );
        }
    }

    return [
        "upload" => $upload,
        "missing_response" => $upload === null
            ? ocr_missing_enrollment_document_response($field)
            : null
    ];
}

function ocr_pending_uploads_for_student_login(
    int $studentId,
    ?PDO $connection = null,
    ?string $sessionHash = null
): array
{
    if ($studentId < 1) {
        return [];
    }

    $pendingUploads = [];
    $sessionHash = $sessionHash ?? ocr_session_owner_hash();
    if ($connection !== null
        && $sessionHash !== null
        && preg_match('/\A[a-f0-9]{64}\z/', $sessionHash) === 1) {
        $statement = $connection->prepare(
            "SELECT filename, storage_reference AS reference, student_id, created_at
             FROM ocr_upload_references
             WHERE session_id_hash = ?
               AND created_at >= ? AND created_at <= ?
               AND (student_id IS NULL OR student_id = ?)"
        );
        if (!$statement || !$statement->execute([
            $sessionHash,
            time() - OCR_SESSION_UPLOAD_TTL_SECONDS,
            time(),
            $studentId
        ])) {
            throw new RuntimeException("Pending OCR uploads could not be loaded.");
        }
        while (($upload = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($upload)) {
                continue;
            }
            $filename = $upload["filename"] ?? null;
            $expectedReference = ocr_expected_report_card_reference($filename);
            $createdAt = filter_var($upload["created_at"] ?? null, FILTER_VALIDATE_INT);
            if (!is_string($filename)
                || $expectedReference === null
                || ($upload["reference"] ?? null) !== $expectedReference
                || $createdAt === false
                || $createdAt > time()
                || $createdAt < time() - OCR_SESSION_UPLOAD_TTL_SECONDS) {
                continue;
            }
            $uploadStudentId = $upload["student_id"] === null
                ? null
                : filter_var($upload["student_id"], FILTER_VALIDATE_INT);
            if ($upload["student_id"] !== null
                && ($uploadStudentId === false || $uploadStudentId !== $studentId)) {
                continue;
            }

            $pendingUploads[$filename] = [
                "reference" => $expectedReference,
                "student_id" => $studentId,
                "created_at" => (int)$createdAt
            ];
        }
        $statement->closeCursor();
    }

    $sessionUploads = $_SESSION["ocr_uploads"] ?? null;
    if (!is_array($sessionUploads)) {
        return $pendingUploads;
    }

    foreach ($sessionUploads as $filename => $upload) {
        if (!is_string($filename)
            || ocr_normalize_report_card_filename($filename) !== $filename
            || !is_array($upload)
            || !array_key_exists("student_id", $upload)) {
            continue;
        }

        $uploadStudentId = $upload["student_id"] ?? null;
        if ($uploadStudentId !== null) {
            $uploadStudentId = filter_var($uploadStudentId, FILTER_VALIDATE_INT);
        }
        if ($upload["student_id"] !== null
            && ($uploadStudentId === false || $uploadStudentId !== $studentId)) {
            continue;
        }
        if (ocr_get_session_upload($filename, $connection, $sessionHash) === null) {
            continue;
        }

        $expectedReference = ocr_expected_report_card_reference($filename);
        if ($expectedReference === null || $upload["reference"] !== $expectedReference) {
            continue;
        }

        $upload["student_id"] = $studentId;
        $pendingUploads[$filename] = $upload;
    }

    return $pendingUploads;
}
