<?php

function assert_section_qr_access(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$upload = file_get_contents(__DIR__ . "/../staff/upload_section_qr.php");
$staffImage = file_get_contents(__DIR__ . "/../staff/get_section_qr.php");
$studentImage = file_get_contents(__DIR__ . "/../student/get_section_qr.php");
$storage = file_get_contents(__DIR__ . "/../config/supabase_storage.php");

assert_section_qr_access(
    is_string($upload) && is_string($staffImage)
        && is_string($studentImage) && is_string($storage),
    "Section QR source files could not be read."
);

assert_section_qr_access(
    strpos($upload, 'supabase_storage_upload_file(') !== false
        && strpos($upload, '"section-qr-codes"') !== false
        && strpos($upload, '"sections/" . $sectionId . "/"') !== false
        && strpos($upload, 'UPDATE sections SET adviser_qr = ?') !== false,
    "QR uploads must persist a private Storage reference on the matching section."
);

assert_section_qr_access(
    strpos($staffImage, 'require_active_staff($conn);') !== false
        && strpos($staffImage, 'supabase_storage_reference_matches_location(') !== false
        && strpos($staffImage, 'supabase_storage_download($reference)') !== false,
    "Staff image retrieval must require active staff and validate the section's storage path."
);

assert_section_qr_access(
    strpos($studentImage, 'include "../config/cors.php";') !== false
        && strpos($studentImage, '$studentId = require_student_id_session($conn);') !== false
        && strpos($studentImage, 'INNER JOIN sections s ON s.section_id = e.section_id') !== false
        && strpos($studentImage, 'WHERE e.student_id = ?') !== false
        && strpos($studentImage, '$stmt->bind_param("i", $studentId);') !== false
        && strpos($studentImage, 'if ($data["enrollment_status"] !== "Approved")') !== false
        && strpos($studentImage, 'supabase_storage_reference_matches_location(') !== false
        && strpos($studentImage, 'supabase_storage_download($reference)') !== false,
    "Student image retrieval must be cross-origin readable only for the authenticated student's approved section."
);

assert_section_qr_access(
    strpos($staffImage, 'header("Content-Type: " . $mime);') !== false
        && strpos($studentImage, 'header("Content-Type: " . $mime);') !== false
        && strpos($storage, '"section-qr-codes"') !== false,
    "Both image endpoints must return validated image bytes from the configured private QR bucket."
);

echo "Section QR access regression checks passed." . PHP_EOL;
