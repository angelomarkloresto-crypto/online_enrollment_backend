<?php

require_once __DIR__ . "/student_phone.php";
require_once __DIR__ . "/ocr_upload.php";

function student_data_keys(): array
{
    static $keys = null;
    if ($keys !== null) {
        return $keys;
    }

    $encryptionKeyValue = getenv("STUDENT_DATA_ENCRYPTION_KEY_B64");
    $lookupKeyValue = getenv("STUDENT_DATA_LOOKUP_KEY_B64");
    if ($encryptionKeyValue !== false || $lookupKeyValue !== false) {
        if ($encryptionKeyValue === false || $lookupKeyValue === false) {
            throw new RuntimeException("Both student data key environment variables are required.");
        }
    } else {
        $configuredPath = getenv("STUDENT_DATA_KEYS_FILE");
        if ($configuredPath === false || trim($configuredPath) === "") {
            throw new RuntimeException("Student data keys are not configured.");
        }

        $resolvedPath = realpath($configuredPath);
        if ($resolvedPath === false || !is_file($resolvedPath) || !is_readable($resolvedPath)) {
            throw new RuntimeException("Student data keys could not be loaded.");
        }

        $documentRoot = realpath((string)($_SERVER["DOCUMENT_ROOT"] ?? ""));
        if ($documentRoot !== false) {
            $rootPrefix = rtrim(str_replace("\\", "/", $documentRoot), "/") . "/";
            $keyPath = str_replace("\\", "/", $resolvedPath);
            if (stripos($keyPath, $rootPrefix) === 0) {
                throw new RuntimeException("Student data keys must be outside the public web root.");
            }
        }

        $configuration = require $resolvedPath;
        if (!is_array($configuration)) {
            throw new RuntimeException("Student data key configuration is invalid.");
        }
        $encryptionKeyValue = $configuration["encryption_key_b64"] ?? "";
        $lookupKeyValue = $configuration["lookup_key_b64"] ?? "";
    }

    $encryptionKey = base64_decode((string)$encryptionKeyValue, true);
    $lookupKey = base64_decode((string)$lookupKeyValue, true);
    if ($encryptionKey === false || strlen($encryptionKey) !== 32
        || $lookupKey === false || strlen($lookupKey) !== 32
        || hash_equals($encryptionKey, $lookupKey)) {
        throw new RuntimeException("Student data keys must be distinct 32-byte keys encoded as base64.");
    }

    $keys = [
        "encryption" => $encryptionKey,
        "lookup" => $lookupKey
    ];
    return $keys;
}

function ensure_student_data_protection_ready(): void
{
    try {
        student_data_keys();
    } catch (Throwable $exception) {
        error_log("Student data protection configuration error: " . $exception->getMessage());
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Student data protection is not configured."]);
        exit;
    }
}

function normalize_student_lrn(string $lrn): ?string
{
    $normalized = trim($lrn);
    return $normalized === "" ? null : $normalized;
}

function normalize_student_email(string $email): ?string
{
    $email = strtolower(trim($email));
    if ($email === "" || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return null;
    }

    $separator = strrpos($email, "@");
    if ($separator === false) {
        return null;
    }

    $local = substr($email, 0, $separator);
    $domain = substr($email, $separator + 1);
    if ($domain === "googlemail.com" || $domain === "gmail.com") {
        $domain = "gmail.com";
        $plus = strpos($local, "+");
        if ($plus !== false) {
            $local = substr($local, 0, $plus);
        }
        $local = str_replace(".", "", $local);
        if ($local === "") {
            return null;
        }
    }

    $normalized = $local . "@" . $domain;
    return filter_var($normalized, FILTER_VALIDATE_EMAIL) === false ? null : $normalized;
}

function student_lookup_digest(string $field, string $normalizedValue): string
{
    if (!in_array($field, ["lrn", "cellphone_no", "email"], true)) {
        throw new InvalidArgumentException("Unsupported student lookup field.");
    }

    return hash_hmac(
        "sha256",
        "student-lookup:" . $field . ":" . $normalizedValue,
        student_data_keys()["lookup"],
        true
    );
}

function encrypt_student_value(string $field, string $value): array
{
    if (!in_array($field, ["lrn", "cellphone_no", "email"], true)) {
        throw new InvalidArgumentException("Unsupported student encryption field.");
    }

    $nonce = random_bytes(12);
    $tag = "";
    $ciphertext = openssl_encrypt(
        $value,
        "aes-256-gcm",
        student_data_keys()["encryption"],
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        "students:" . $field . ":v1",
        16
    );
    if ($ciphertext === false || strlen($tag) !== 16) {
        throw new RuntimeException("Student data encryption failed.");
    }

    return [
        "ciphertext" => $ciphertext,
        "nonce" => $nonce,
        "tag" => $tag
    ];
}

function decrypt_student_value(string $field, string $ciphertext, string $nonce, string $tag): string
{
    if (!in_array($field, ["lrn", "cellphone_no", "email"], true)
        || strlen($nonce) !== 12 || strlen($tag) !== 16) {
        throw new RuntimeException("Student data encryption metadata is invalid.");
    }

    $value = openssl_decrypt(
        $ciphertext,
        "aes-256-gcm",
        student_data_keys()["encryption"],
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        "students:" . $field . ":v1"
    );
    if ($value === false) {
        throw new RuntimeException("Student data authentication failed.");
    }
    return $value;
}

function encrypted_student_identity(string $lrn, string $phone, ?string $email): array
{
    $normalizedLrn = normalize_student_lrn($lrn);
    $normalizedPhone = normalize_student_phone_number($phone);
    $normalizedEmail = $email === null ? null : normalize_student_email($email);
    if ($normalizedLrn === null || $normalizedPhone === null
        || ($email !== null && $normalizedEmail === null)) {
        throw new InvalidArgumentException("Student identity values are invalid.");
    }

    $lrnEncrypted = encrypt_student_value("lrn", $lrn);
    $phoneEncrypted = encrypt_student_value("cellphone_no", $normalizedPhone);
    $emailEncrypted = $normalizedEmail === null
        ? null
        : encrypt_student_value("email", $email);

    return [
        "lrn_ciphertext" => $lrnEncrypted["ciphertext"],
        "lrn_nonce" => $lrnEncrypted["nonce"],
        "lrn_tag" => $lrnEncrypted["tag"],
        "lrn_lookup" => student_lookup_digest("lrn", $normalizedLrn),
        "cellphone_ciphertext" => $phoneEncrypted["ciphertext"],
        "cellphone_nonce" => $phoneEncrypted["nonce"],
        "cellphone_tag" => $phoneEncrypted["tag"],
        "cellphone_lookup" => student_lookup_digest("cellphone_no", $normalizedPhone),
        "email_ciphertext" => $emailEncrypted["ciphertext"] ?? null,
        "email_nonce" => $emailEncrypted["nonce"] ?? null,
        "email_tag" => $emailEncrypted["tag"] ?? null,
        "email_lookup" => $normalizedEmail === null
            ? null
            : student_lookup_digest("email", $normalizedEmail)
    ];
}

function student_bind_values(EnrollmentPdoStatement $stmt, array &$values): bool
{
    $types = "";
    foreach ($values as $value) {
        $types .= is_int($value) ? "i" : (is_float($value) ? "d" : "s");
    }

    $parameters = [&$types];
    foreach ($values as $index => &$value) {
        $parameters[] = &$value;
    }
    unset($value);
    return call_user_func_array([$stmt, "bind_param"], $parameters);
}

function decrypt_student_identity(array $row): array
{
    $lrn = decrypt_student_value(
        "lrn",
        (string)($row["lrn_ciphertext"] ?? ""),
        (string)($row["lrn_nonce"] ?? ""),
        (string)($row["lrn_tag"] ?? "")
    );
    $phone = decrypt_student_value(
        "cellphone_no",
        (string)($row["cellphone_ciphertext"] ?? ""),
        (string)($row["cellphone_nonce"] ?? ""),
        (string)($row["cellphone_tag"] ?? "")
    );
    $email = null;
    if (($row["email_ciphertext"] ?? null) !== null) {
        $email = decrypt_student_value(
            "email",
            (string)$row["email_ciphertext"],
            (string)$row["email_nonce"],
            (string)$row["email_tag"]
        );
    }

    $row["lrn"] = $lrn;
    $row["cellphone_no"] = $phone;
    $row["email"] = $email;
    return $row;
}

function student_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        ocr_capture_request_session_id();
        return;
    }

    ini_set("session.use_strict_mode", "1");
    ini_set("session.use_only_cookies", "1");
    $production = getenv("APP_ENV") === "production";
    session_set_cookie_params([
        "lifetime" => 0,
        "path" => "/",
        "secure" => $production || (!empty($_SERVER["HTTPS"]) && strtolower((string)$_SERVER["HTTPS"]) !== "off"),
        "httponly" => true,
        "samesite" => $production ? "None" : "Strict"
    ]);
    session_start();
    ocr_capture_request_session_id();
}

function student_login_session(array $student, ?PDO $connection = null): void
{
    student_start_session();
    $diagnosticEnabled = ocr_upload_ownership_diagnostic_enabled();
    if ($diagnosticEnabled) {
        ocr_clear_upload_ownership_diagnostic_migration_state();
    }

    $studentId = (int)$student["student_id"];
    $previousSessionHash = ocr_session_owner_hash();
    $pendingOcrUploads = ocr_pending_uploads_for_student_login(
        $studentId,
        $connection,
        $previousSessionHash
    );
    $_SESSION = [];
    session_regenerate_id(true);
    $_SESSION["student_id"] = $studentId;
    $_SESSION["must_change_password"] = (int)$student["must_change_password"];
    if ($pendingOcrUploads !== []) {
        $_SESSION["ocr_uploads"] = $pendingOcrUploads;
    }

    $aggregateEligibleUploadsFound = $pendingOcrUploads !== [];
    if ($connection !== null) {
        try {
            $updatedRows = ocr_migrate_durable_uploads_to_student(
                $connection,
                $studentId,
                $previousSessionHash,
                ocr_session_owner_hash(session_id())
            );
            if ($diagnosticEnabled) {
                $aggregateRegistryRowsUpdated = $updatedRows === null
                    ? null
                    : $updatedRows > 0;
                if ($updatedRows === null) {
                    $aggregateOutcomeCode = "AGGREGATE_UPDATE_SKIPPED";
                } elseif ($updatedRows > 0 && $aggregateEligibleUploadsFound) {
                    $aggregateOutcomeCode = "AGGREGATE_ROWS_UPDATED_WITH_ELIGIBLE_UPLOADS_PRESENT";
                } elseif ($updatedRows > 0) {
                    $aggregateOutcomeCode = "AGGREGATE_ROWS_UPDATED_WITHOUT_ELIGIBLE_UPLOADS";
                } elseif ($aggregateEligibleUploadsFound) {
                    $aggregateOutcomeCode = "AGGREGATE_ELIGIBLE_UPLOADS_NOT_UPDATED";
                } else {
                    $aggregateOutcomeCode = "NO_AGGREGATE_ELIGIBLE_UPLOADS_OR_ROWS_UPDATED";
                }
                ocr_store_upload_ownership_diagnostic_migration_state(
                    $aggregateEligibleUploadsFound,
                    $aggregateRegistryRowsUpdated,
                    $updatedRows !== null,
                    $aggregateOutcomeCode
                );
            }
        } catch (Throwable $exception) {
            if ($diagnosticEnabled) {
                ocr_store_upload_ownership_diagnostic_migration_state(
                    $aggregateEligibleUploadsFound,
                    null,
                    false,
                    "AGGREGATE_UPDATE_FAILED"
                );
            }
            throw $exception;
        }
    } elseif ($diagnosticEnabled) {
        ocr_store_upload_ownership_diagnostic_migration_state(
            $aggregateEligibleUploadsFound,
            null,
            false,
            "AGGREGATE_UPDATE_SKIPPED"
        );
    }
}

function require_student_session(EnrollmentPdoConnection $conn, bool $allowPasswordChange = false): array
{
    ensure_student_data_protection_ready();
    student_start_session();
    $studentId = filter_var($_SESSION["student_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$studentId || $studentId < 1) {
        http_response_code(401);
        echo json_encode(["success" => false, "message" => "Student login is required."]);
        exit;
    }

    $stmt = $conn->prepare(
        "SELECT student_id, must_change_password, lrn_ciphertext, lrn_nonce, lrn_tag,
                cellphone_ciphertext, cellphone_nonce, cellphone_tag,
                email_ciphertext, email_nonce, email_tag
         FROM students
         WHERE student_id = ?
         LIMIT 1"
    );
    if (!$stmt) {
        error_log("Student session lookup prepare failed: " . $conn->error);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Student session could not be verified."]);
        exit;
    }
    $stmt->bind_param("i", $studentId);
    if (!$stmt->execute()) {
        error_log("Student session lookup failed: " . $stmt->error);
        $stmt->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Student session could not be verified."]);
        exit;
    }
    $student = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$student) {
        $_SESSION = [];
        session_destroy();
        http_response_code(401);
        echo json_encode(["success" => false, "message" => "Student login is required."]);
        exit;
    }
    if ((int)$student["must_change_password"] === 1 && !$allowPasswordChange) {
        http_response_code(403);
        echo json_encode([
            "success" => false,
            "must_change_password" => true,
            "message" => "Change your password before continuing."
        ]);
        exit;
    }

    try {
        return decrypt_student_identity($student);
    } catch (Throwable $exception) {
        error_log("Student session identity decryption failed: " . $exception->getMessage());
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Student session could not be verified."]);
        exit;
    }
}

function require_student_id_session(EnrollmentPdoConnection $conn, bool $allowPasswordChange = false): int
{
    return (int)require_student_session($conn, $allowPasswordChange)["student_id"];
}
