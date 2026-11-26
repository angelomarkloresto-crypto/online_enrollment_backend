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

function ocr_get_session_upload(string $filename): ?array
{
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

function ocr_get_student_session_upload(string $filename, int $studentId): ?array
{
    if ($studentId < 1 || ocr_session_student_id() !== $studentId) {
        return null;
    }

    $upload = ocr_get_session_upload($filename);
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
    callable $upload
): void {
    if (ocr_expected_report_card_reference($filename) !== $reference) {
        throw new InvalidArgumentException("Invalid OCR upload reference.");
    }

    $storedReference = $upload();
    if (!is_string($storedReference) || $storedReference !== $reference) {
        throw new RuntimeException("OCR Storage did not confirm the expected object.");
    }

    ocr_store_session_upload($filename, $storedReference);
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

    return "unexpected_error";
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

function ocr_pending_uploads_for_student_login(int $studentId): array
{
    if ($studentId < 1) {
        return [];
    }

    $sessionUploads = $_SESSION["ocr_uploads"] ?? null;
    if (!is_array($sessionUploads)) {
        return [];
    }

    $pendingUploads = [];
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
        if (ocr_get_session_upload($filename) === null) {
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
