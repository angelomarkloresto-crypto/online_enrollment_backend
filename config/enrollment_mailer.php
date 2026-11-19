<?php

function send_enrollment_approval_email(array $data): array
{
    $recipientEmail = trim((string)($data["email"] ?? ""));
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return ["sent" => false, "skipped" => true, "error" => null];
    }

    $apiKey = trim((string)getenv("EMAIL_API_KEY"));
    $fromAddress = trim((string)getenv("EMAIL_FROM_ADDRESS"));
    $fromName = trim((string)getenv("EMAIL_FROM_NAME"));
    $schoolName = trim((string)getenv("EMAIL_SCHOOL_NAME"));
    if ($apiKey === "" || !filter_var($fromAddress, FILTER_VALIDATE_EMAIL)
        || $fromName === "" || preg_match('/[\r\n]/', $fromName)) {
        return ["sent" => false, "error" => "Email API configuration is missing or invalid."];
    }
    if ($schoolName === "") {
        $schoolName = "Gogon High School";
    }
    if (!function_exists("curl_init")) {
        return ["sent" => false, "error" => "HTTPS email delivery is unavailable."];
    }

    $escape = static function ($value): string {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
    };
    $studentName = (string)($data["student_name"] ?? "");
    $lrn = (string)($data["lrn"] ?? "");
    $gradeLevel = (string)($data["grade_level"] ?? "");
    $sectionName = trim((string)($data["section_name"] ?? ""));
    $sectionText = $sectionName === "" ? "" : "Section: " . $sectionName . "\n";
    $sectionHtml = $sectionName === ""
        ? ""
        : "<li><strong>Section:</strong> " . $escape($sectionName) . "</li>";

    $html = "<!doctype html><html><body>"
        . "<p>Dear " . $escape($studentName) . ",</p>"
        . "<p>Congratulations! Your enrollment application has been approved.</p>"
        . "<p><strong>Enrollment Details:</strong></p><ul>"
        . "<li><strong>Student Name:</strong> " . $escape($studentName) . "</li>"
        . "<li><strong>LRN:</strong> " . $escape($lrn) . "</li>"
        . "<li><strong>Grade Level:</strong> " . $escape($gradeLevel) . "</li>"
        . $sectionHtml
        . "<li><strong>Enrollment Status:</strong> Approved</li></ul>"
        . "<p>Please log in to your student portal to review your enrollment information and follow any remaining school requirements.</p>"
        . "<p>Please bring the required hard-copy documents to the school according to the school's instructions, including the PSA/birth certificate and other applicable documents.</p>"
        . "<p>Thank you for choosing " . $escape($schoolName) . ".</p>"
        . "<p>Sincerely,<br>" . $escape($schoolName) . " Administration</p>"
        . "</body></html>";
    $text = "Dear " . $studentName . ",\n\n"
        . "Congratulations! Your enrollment application has been approved.\n\n"
        . "Enrollment Details:\n"
        . "Student Name: " . $studentName . "\n"
        . "LRN: " . $lrn . "\n"
        . "Grade Level: " . $gradeLevel . "\n"
        . $sectionText
        . "Enrollment Status: Approved\n\n"
        . "Please log in to your student portal to review your enrollment information and follow any remaining school requirements.\n\n"
        . "Please bring the required hard-copy documents to the school according to the school's instructions, including the PSA/birth certificate and other applicable documents.\n\n"
        . "Thank you for choosing " . $schoolName . ".\n\n"
        . "Sincerely,\n" . $schoolName . " Administration";

    try {
        $payload = json_encode([
            "from" => $fromName . " <" . $fromAddress . ">",
            "to" => [$recipientEmail],
            "subject" => "Enrollment Confirmation - " . $schoolName,
            "html" => $html,
            "text" => $text
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        return ["sent" => false, "error" => "The confirmation email could not be prepared."];
    }

    $curl = curl_init("https://api.resend.com/emails");
    if ($curl === false) {
        return ["sent" => false, "error" => "HTTPS email delivery could not be initialized."];
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            "Authorization: Bearer " . $apiKey,
            "Content-Type: application/json",
            "Accept: application/json"
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS
    ]);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlErrorNumber = curl_errno($curl);
    curl_close($curl);

    if (!is_string($response) || $curlErrorNumber !== 0) {
        return ["sent" => false, "error" => "The HTTPS email provider could not be reached."];
    }
    if ($status < 200 || $status >= 300) {
        error_log("Enrollment email API returned HTTP " . $status . ".");
        return ["sent" => false, "error" => "The email provider rejected the confirmation email."];
    }
    return ["sent" => true, "error" => null];
}
