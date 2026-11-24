<?php

require_once __DIR__ . "/../config/ocr_upload.php";
require_once __DIR__ . "/../config/student_data_protection.php";

function assert_ocr_upload(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$filename = "report_0123456789abcdef0123456789abcdef.jpg";
$reference = "supabase://ocr-temp/pending/0123456789abcdef0123456789abcdef.jpg";

session_id(bin2hex(random_bytes(16)));
student_start_session();
assert_ocr_upload(
    session_status() === PHP_SESSION_ACTIVE,
    "OCR must be able to start a PHP session without a student login."
);

assert_ocr_upload(
    ocr_report_card_mime_extension("image/jpeg") === "jpg"
        && ocr_report_card_mime_extension("image/png") === "png"
        && ocr_report_card_mime_extension("image/gif") === null,
    "Only JPG and PNG report-card MIME types must be accepted."
);
assert_ocr_upload(
    ocr_validate_report_card_upload(null) === null
        && ocr_validate_report_card_upload(["error" => UPLOAD_ERR_NO_FILE]) === null,
    "Missing and invalid file uploads must be rejected."
);

$invalidFilePath = tempnam(sys_get_temp_dir(), "ocr-invalid-");
if ($invalidFilePath === false || file_put_contents($invalidFilePath, "not an uploaded image") === false) {
    throw new RuntimeException("Could not prepare the OCR upload test.");
}
try {
    assert_ocr_upload(
        ocr_validate_report_card_upload([
            "error" => UPLOAD_ERR_OK,
            "size" => filesize($invalidFilePath),
            "tmp_name" => $invalidFilePath
        ]) === null,
        "A non-uploaded file must be rejected."
    );
} finally {
    unlink($invalidFilePath);
}

assert_ocr_upload(
    ocr_normalize_report_card_filename(null) === null
        && ocr_normalize_report_card_filename("") === null
        && ocr_normalize_report_card_filename("../" . $filename) === null
        && ocr_normalize_report_card_filename("report_invalid.jpg") === null,
    "Missing, path-containing, and malformed filenames must be rejected."
);
assert_ocr_upload(
    ocr_normalize_report_card_filename($filename) === $filename,
    "A generated report-card filename must be accepted."
);

$_SESSION = [];
assert_ocr_upload(
    ocr_session_student_id() === null,
    "Anonymous OCR sessions must not require a student ID."
);
ocr_store_session_upload($filename, $reference);
$anonymousUpload = ocr_get_session_upload($filename);
assert_ocr_upload(
    is_array($anonymousUpload)
        && $anonymousUpload["reference"] === $reference
        && $anonymousUpload["student_id"] === null,
    "Anonymous sessions must be able to retrieve their own OCR upload."
);

$expiredFilename = "report_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg";
$otherBucketFilename = "report_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.png";
$_SESSION["ocr_uploads"][$expiredFilename] = [
    "reference" => "supabase://ocr-temp/pending/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg",
    "student_id" => null,
    "created_at" => time() - 1801
];
$_SESSION["ocr_uploads"][$otherBucketFilename] = [
    "reference" => "supabase://student-documents/pending/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.png",
    "student_id" => null,
    "created_at" => time()
];
$pendingUploads = ocr_pending_uploads_for_student_login(42);
assert_ocr_upload(
    array_keys($pendingUploads) === [$filename]
        && $pendingUploads[$filename]["student_id"] === 42,
    "Only fresh, correctly scoped anonymous OCR references may be rebound at login."
);

$anonymousSessionId = session_id();
$_SESSION["unrelated_session_value"] = "must not survive login";
student_login_session(["student_id" => 42, "must_change_password" => 0]);
$authenticatedUpload = ocr_get_session_upload($filename);
assert_ocr_upload(
    session_id() !== $anonymousSessionId
        && ocr_session_student_id() === 42
        && !isset($_SESSION["unrelated_session_value"])
        && is_array($authenticatedUpload)
        && $authenticatedUpload["student_id"] === 42,
    "Login must rotate the session, preserve only its pending OCR upload, and bind it to the student."
);
$_SESSION["ocr_uploads"][$filename] = [
    "reference" => $reference,
    "student_id" => 42,
    "created_at" => time()
];
student_login_session(["student_id" => 43, "must_change_password" => 0]);
assert_ocr_upload(
    ocr_get_session_upload($filename) === null,
    "A login by another student must not inherit an existing student's OCR upload."
);

$_SESSION = [
    "ocr_uploads" => [
        $filename => [
            "reference" => $reference,
            "student_id" => null,
            "created_at" => time() - 1801
        ]
    ]
];
assert_ocr_upload(
    ocr_get_session_upload($filename) === null,
    "Expired OCR uploads must be rejected."
);
session_write_close();

echo "Public OCR session tests passed." . PHP_EOL;
