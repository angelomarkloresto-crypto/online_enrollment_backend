<?php

const OCR_SESSION_UPLOAD_TTL_SECONDS = 1800;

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
): void {
    if ($studentId < 1 || $previousSessionHash === null || $currentSessionHash === null) {
        return;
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
