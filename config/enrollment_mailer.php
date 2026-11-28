<?php

function enrollment_email_failure_result(string $stage, string $code, string $message): array
{
    return [
        "sent" => false,
        "skipped" => false,
        "stage" => $stage,
        "failure_code" => $code,
        "error" => $message
    ];
}

function enrollment_email_sanitize_diagnostic(string $message): string
{
    $message = preg_replace(
        '/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i',
        "[redacted-email]",
        $message
    ) ?? "";
    $message = preg_replace('/\b\d{12}\b/', "[redacted-id]", $message) ?? "";
    $message = preg_replace('/\b(?:Bearer|Basic)\s+\S+/i', "[redacted-auth]", $message) ?? "";
    $message = preg_replace(
        '/\b(?:api[_-]?key|token|password|secret)\s*[:=]\s*\S+/i',
        "[redacted-secret]",
        $message
    ) ?? "";
    $message = preg_replace('/[\r\n\t]+/', " ", $message) ?? "";
    return substr(trim($message), 0, 240);
}

function enrollment_email_log_failure(array $result): void
{
    $stage = preg_replace('/[^a-z0-9_-]/i', "_", (string)($result["stage"] ?? "mailer"));
    $code = preg_replace('/[^a-z0-9_.-]/i', "_", (string)($result["failure_code"] ?? "unknown"));
    $detail = enrollment_email_sanitize_diagnostic((string)($result["error"] ?? ""));
    error_log(
        "Enrollment confirmation email failed (stage=" . $stage
        . ", category=" . $code
        . ($detail === "" ? "" : ", detail=" . $detail)
        . ")."
    );
}

function attempt_enrollment_approval_email(array $data, ?callable $mailer = null): array
{
    try {
        $result = $mailer === null
            ? send_enrollment_approval_email($data)
            : $mailer($data);
    } catch (Throwable $exception) {
        $result = enrollment_email_failure_result(
            "mailer",
            "exception_" . strtolower((new ReflectionClass($exception))->getShortName()),
            "Mailer threw " . get_class($exception) . "."
        );
    }

    if (!is_array($result)) {
        $result = enrollment_email_failure_result(
            "mailer",
            "invalid_result",
            "Mailer returned an invalid result."
        );
    }
    if (!empty($result["sent"])) {
        return ["sent" => true, "skipped" => false, "error" => null];
    }
    if (!empty($result["skipped"])) {
        return ["sent" => false, "skipped" => true, "error" => null];
    }

    $failure = enrollment_email_failure_result(
        (string)($result["stage"] ?? "mailer"),
        (string)($result["failure_code"] ?? "returned_failure"),
        (string)($result["error"] ?? "Mailer returned a failure result.")
    );
    $failure["error"] = enrollment_email_sanitize_diagnostic($failure["error"]);
    enrollment_email_log_failure($failure);
    return $failure;
}

function send_enrollment_approval_email(array $data, ?callable $httpTransport = null): array
{
    $recipientEmail = trim((string)($data["email"] ?? ""));
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return ["sent" => false, "skipped" => true, "error" => null];
    }

    $apiKey = trim((string)getenv("EMAIL_API_KEY"));
    $fromAddress = trim((string)getenv("EMAIL_FROM_ADDRESS"));
    $fromName = trim((string)getenv("EMAIL_FROM_NAME"));
    $schoolNameRaw = (string)getenv("EMAIL_SCHOOL_NAME");
    $schoolName = trim($schoolNameRaw);
    if ($apiKey === "" || !filter_var($fromAddress, FILTER_VALIDATE_EMAIL)
        || $fromName === "" || preg_match('/[\r\n]/', $fromName)
        || preg_match('/[\r\n]/', $schoolNameRaw)) {
        return enrollment_email_failure_result(
            "configuration",
            "invalid_configuration",
            "Email provider configuration is missing or invalid."
        );
    }
    if ($schoolName === "") {
        $schoolName = "Gogon High School";
    }

    if ($httpTransport === null && !function_exists("curl_init")) {
        return enrollment_email_failure_result(
            "transport",
            "curl_unavailable",
            "HTTPS email delivery is unavailable."
        );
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
        return enrollment_email_failure_result(
            "payload",
            "json_encoding_failed",
            "The confirmation email could not be prepared."
        );
    }

    if ($httpTransport !== null) {
        $delivery = $httpTransport("https://api.resend.com/emails", $payload, $apiKey);
        if (!is_array($delivery)) {
            return enrollment_email_failure_result(
                "transport",
                "invalid_transport_result",
                "The email provider transport returned an invalid result."
            );
        }
        $response = $delivery["response"] ?? null;
        $status = (int)($delivery["status"] ?? 0);
        $curlErrorNumber = (int)($delivery["curl_error_number"] ?? 0);
        $curlError = (string)($delivery["curl_error"] ?? "");
    } else {
        $curl = curl_init("https://api.resend.com/emails");
        if ($curl === false) {
            return enrollment_email_failure_result(
                "transport",
                "curl_init_failed",
                "HTTPS email delivery could not be initialized."
            );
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
        $curlError = curl_error($curl);
        curl_close($curl);
    }

    if (!is_string($response) || $curlErrorNumber !== 0) {
        $safeTransportError = enrollment_email_sanitize_diagnostic($curlError);
        return enrollment_email_failure_result(
            "transport",
            $curlErrorNumber > 0 ? "curl_error_" . $curlErrorNumber : "empty_provider_response",
            "The HTTPS email provider could not be reached."
                . ($safeTransportError === "" ? "" : " " . $safeTransportError)
        );
    }
    if ($status < 200 || $status >= 300) {
        $providerError = json_decode($response, true);
        $providerCategory = is_array($providerError)
            ? (string)($providerError["name"] ?? $providerError["type"] ?? "")
            : "";
        if (preg_match('/\A[a-z0-9_.-]{1,60}\z/i', $providerCategory) !== 1) {
            $providerCategory = "unspecified";
        }
        return enrollment_email_failure_result(
            "provider",
            "http_" . $status . "_" . $providerCategory,
            "The email provider rejected the confirmation email (HTTP " . $status
                . ", category " . $providerCategory . ")."
        );
    }

    $providerResponse = json_decode($response, true);
    if (json_last_error() !== JSON_ERROR_NONE
        || !is_array($providerResponse)
        || !isset($providerResponse["id"])
        || !is_string($providerResponse["id"])
        || trim($providerResponse["id"]) === "") {
        return enrollment_email_failure_result(
            "provider",
            "invalid_success_response",
            "The email provider returned an invalid success response."
        );
    }

    return ["sent" => true, "error" => null];
}
