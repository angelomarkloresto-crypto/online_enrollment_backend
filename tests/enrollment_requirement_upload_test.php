<?php

require_once __DIR__ . "/../config/supabase_storage.php";
require_once __DIR__ . "/../config/student_data_protection.php";

function assert_enrollment_upload(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

session_id(bin2hex(random_bytes(16)));
student_start_session();
$_SESSION = [];

$files = [
    "report_card_front" => "report_2d6c28b42ada07b894ff62cafbc01435.jpg",
    "report_card_back" => "report_bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.png",
    "birth_certificate" => "report_cccccccccccccccccccccccccccccccc.jpg",
    "good_moral" => "report_dddddddddddddddddddddddddddddddd.png"
];

foreach ($files as $filename) {
    $reference = ocr_expected_report_card_reference($filename);
    $storageCalled = false;
    ocr_upload_and_store_session_reference(
        $filename,
        $reference,
        static function () use (&$storageCalled, $reference): string {
            $storageCalled = true;
            return $reference;
        }
    );
    assert_enrollment_upload(
        $storageCalled && ocr_get_session_upload($filename) !== null,
        "A successful Storage write must retain its session-bound reference."
    );
}

$_SESSION["ocr_uploads"][$files["report_card_front"]]["created_at"] =
    time() - 1500;
assert_enrollment_upload(
    array_keys(ocr_pending_uploads_for_student_login(42)) === array_values($files),
    "All four anonymous requirement references must survive the login transition."
);
student_login_session(["student_id" => 42, "must_change_password" => 0]);
foreach ($files as $filename) {
    assert_enrollment_upload(
        ocr_get_student_session_upload($filename, 42) !== null,
        "Each retained requirement must be accessible to its authenticated owner."
    );
    assert_enrollment_upload(
        ocr_get_student_session_upload($filename, 43) === null,
        "Another student must not access the requirement reference."
    );
}
$_POST = ["report_card_front" => $files["report_card_front"]];
assert_enrollment_upload(
    ocr_get_student_session_upload($_POST["report_card_front"], 42) !== null,
    "The successful Front upload filename must remain resolvable for the enrollment submission."
);

$existingStudentFiles = [
    "report_card_front" => "report_75fffd55162a3f77678e1f166f3d4f28.jpg",
    "report_card_back" => "report_f61095b18a157eee3dec4a89e8c98643.jpg"
];
$_SESSION = ["student_id" => 11];
foreach ($existingStudentFiles as $filename) {
    $reference = ocr_expected_report_card_reference($filename);
    ocr_upload_and_store_session_reference(
        $filename,
        $reference,
        static fn(): string => $reference
    );
}
foreach ($existingStudentFiles as $filename) {
    assert_enrollment_upload(
        ocr_get_session_upload($filename) !== null,
        "OCR processing must resolve each report-card upload before re-authentication."
    );
}
session_write_close();
student_login_session(["student_id" => 11, "must_change_password" => 0]);
foreach ($existingStudentFiles as $filename) {
    assert_enrollment_upload(
        ocr_get_student_session_upload($filename, 11) !== null,
        "Existing-student Front and Back uploads must survive the login session rotation before submission."
    );
    assert_enrollment_upload(
        ocr_get_student_session_upload($filename, 12) === null,
        "A different student must not resolve an existing student's report-card upload."
    );
}
assert_enrollment_upload(
    ocr_get_student_session_upload("report_00000000000000000000000000000000.jpg", 11) === null,
    "Missing upload references must still be rejected."
);
$invalidFilename = "report_11111111111111111111111111111111.jpg";
$_SESSION["ocr_uploads"][$invalidFilename] = [
    "reference" => "supabase://student-documents/pending/11111111111111111111111111111111.jpg",
    "student_id" => 11,
    "created_at" => time()
];
assert_enrollment_upload(
    ocr_get_student_session_upload($invalidFilename, 11) === null,
    "A filename mapped to a non-OCR Storage reference must still be rejected."
);
student_login_session(["student_id" => 12, "must_change_password" => 0]);
assert_enrollment_upload(
    ocr_get_session_upload($existingStudentFiles["report_card_front"]) === null,
    "Re-authenticating as another student must not migrate the previous student's uploads."
);

$expiredFilename = "report_eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.jpg";
$_SESSION["student_id"] = 42;
$_SESSION["ocr_uploads"][$expiredFilename] = [
    "reference" => ocr_expected_report_card_reference($expiredFilename),
    "student_id" => 42,
    "created_at" => time() - OCR_SESSION_UPLOAD_TTL_SECONDS - 1
];
assert_enrollment_upload(
    ocr_get_student_session_upload($expiredFilename, 42) === null,
    "Expired requirement references must be rejected."
);

$productionIni = file_get_contents(__DIR__ . "/../docker/php-production.ini");
assert_enrollment_upload(
    is_string($productionIni)
        && preg_match(
            '/^\s*session\.gc_maxlifetime\s*=\s*(\d+)\s*$/m',
            $productionIni,
            $matches
        ) === 1
        && (int)$matches[1] >= OCR_SESSION_UPLOAD_TTL_SECONDS,
    "PHP session garbage collection must not remove upload registries before their TTL."
);

$gradeSevenFields = ocr_enrollment_requirement_fields(7);
$gradeEightFields = ocr_enrollment_requirement_fields(8);
assert_enrollment_upload(
    $gradeSevenFields["report_card_front"]["required"]
        && $gradeSevenFields["report_card_back"]["required"]
        && $gradeSevenFields["birth_certificate"]["required"]
        && !$gradeSevenFields["good_moral"]["required"]
        && !$gradeEightFields["birth_certificate"]["required"],
    "Report cards stay required, Grade 7 PSA stays required, and Good Moral stays optional."
);

$failedFilename = "report_ffffffffffffffffffffffffffffffff.jpg";
$failedReference = ocr_expected_report_card_reference($failedFilename);
$storageFailure = new SupabaseStorageHttpException(
    403,
    "access_denied",
    "Bearer secret-token; pending/private-document.jpg"
);
try {
    ocr_upload_and_store_session_reference(
        $failedFilename,
        $failedReference,
        static function () use ($storageFailure): string {
            throw $storageFailure;
        }
    );
    throw new RuntimeException("A failed Storage write must be propagated.");
} catch (SupabaseStorageHttpException $exception) {
    $diagnostic = ocr_storage_failure_diagnostic($exception);
    assert_enrollment_upload(
        $diagnostic === "storage_http_403_access_denied"
            && strpos($diagnostic, "secret-token") === false
            && strpos($diagnostic, "private-document") === false
            && ocr_get_session_upload($failedFilename) === null,
        "Storage failures must stay safe and must not create successful session references."
    );
}

$submitSource = file_get_contents(__DIR__ . "/../student/submit_enrollment.php");
assert_enrollment_upload(is_string($submitSource), "Could not read the enrollment submission endpoint.");
$scanSource = file_get_contents(__DIR__ . "/../ocr/scan_report_card.php");
assert_enrollment_upload(is_string($scanSource), "Could not read the OCR upload endpoint.");
assert_enrollment_upload(
    strpos($scanSource, '"message" => "Failed to save image for OCR."') !== false
        && strpos($scanSource, '$exception->getMessage()') === false
        && strpos($scanSource, '$cleanupException->getMessage()') === false,
    "OCR upload failures must return a generic client response and avoid logging exception messages."
);
$authPosition = strpos($submitSource, 'require_student_id_session($conn)');
$storagePosition = strpos($submitSource, 'supabase_storage_upload_file(');
$requirementsPosition = strpos($submitSource, 'INSERT INTO requirements');
$commitPosition = strpos($submitSource, '$conn->commit()');
$sourceCleanupPosition = strpos(
    $submitSource,
    'foreach ($enrollmentSourceReferences as $reference => $providedName)'
);
assert_enrollment_upload(
    $authPosition !== false
        && $storagePosition !== false
        && $requirementsPosition !== false
        && $commitPosition !== false
        && $sourceCleanupPosition !== false
        && $authPosition < $storagePosition
        && $storagePosition < $requirementsPosition
        && $requirementsPosition < $commitPosition
        && $storagePosition < $commitPosition
        && $commitPosition < $sourceCleanupPosition
        && strpos($submitSource, '$removeUploadedReferences();') < $sourceCleanupPosition,
    "Submission must authenticate, persist final files transactionally, retain temp files on failure, and consume them only after commit."
);
assert_enrollment_upload(
    strpos($submitSource, '"student-documents"') !== false,
    "Final enrollment files must be stored in the existing private documents bucket."
);
$bucketFailure = supabase_storage_error_diagnostic(json_encode([
    "statusCode" => "404",
    "error" => "Bucket not found",
    "message" => "Bucket not found"
]));
assert_enrollment_upload(
    $bucketFailure === [
        "code" => "bucket_not_found",
        "message" => "The Storage bucket was not found."
    ],
    "A missing enrollment bucket must produce a safe diagnostic."
);
assert_enrollment_upload(
    strpos($submitSource, 'catch (SupabaseStorageHttpException $exception)') !== false
        && strpos($submitSource, '" (bucket=student-documents, requirement="') !== false
        && strpos($submitSource, '$exception->httpStatus') !== false
        && strpos($submitSource, '$exception->diagnosticCode') !== false
        && strpos($submitSource, '$exception->diagnosticMessage') !== false
        && strpos($submitSource, '$exception->getMessage()') !== false,
    "Enrollment Storage failures must log safe status and sanitized diagnostics, then preserve failure handling."
);
assert_enrollment_upload(
    strpos($submitSource, '"enrollments/" . $enrollmentId . "/"') !== false
        && strpos($submitSource, '"-" . bin2hex(random_bytes(16))') !== false
        && $storagePosition < $requirementsPosition
        && $requirementsPosition < $commitPosition,
    "Successful enrollment document writes must retain the existing object path and transactional order."
);

session_write_close();
echo "Enrollment requirement upload tests passed." . PHP_EOL;
