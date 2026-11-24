<?php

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
    if ($createdAt === false || $createdAt > time() || $createdAt < time() - 1800) {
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
            || !array_key_exists("student_id", $upload)
            || $upload["student_id"] !== null
            || ocr_get_session_upload($filename) === null) {
            continue;
        }

        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $token = substr($filename, 7, 32);
        $expectedReference = "supabase://ocr-temp/pending/" . $token . "." . $extension;
        if ($upload["reference"] !== $expectedReference) {
            continue;
        }

        $upload["student_id"] = $studentId;
        $pendingUploads[$filename] = $upload;
    }

    return $pendingUploads;
}
