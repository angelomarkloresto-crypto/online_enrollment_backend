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

function enrollment_email_exception_failure(Throwable $exception): array
{
    $message = strtolower($exception->getMessage());
    if (preg_match('/authenticat|authentication|535|5\.7\.8/', $message) === 1) {
        return enrollment_email_failure_result(
            "smtp",
            "smtp_authentication_failed",
            "Gmail SMTP authentication failed."
        );
    }
    if (preg_match(
        '/could not connect|connect\(\) failed|connection timed out|connection refused|network is unreachable/',
        $message
    ) === 1) {
        return enrollment_email_failure_result(
            "smtp",
            "smtp_connection_failed",
            "Could not connect to Gmail SMTP."
        );
    }
    return enrollment_email_failure_result(
        "smtp",
        "smtp_send_failed",
        "Gmail SMTP could not send the confirmation email."
    );
}

function enrollment_email_smtp_configuration(?array $privateConfiguration = null): array
{
    $environmentNames = [
        "SMTP_HOST",
        "SMTP_PORT",
        "SMTP_USERNAME",
        "SMTP_PASSWORD",
        "SMTP_ENCRYPTION",
        "SMTP_FROM_EMAIL",
        "SMTP_FROM_NAME",
        "EMAIL_SCHOOL_NAME"
    ];
    $hasEnvironmentConfiguration = false;
    foreach ($environmentNames as $environmentName) {
        $environmentValue = getenv($environmentName);
        if ($environmentValue !== false && trim($environmentValue) !== "") {
            $hasEnvironmentConfiguration = true;
            break;
        }
    }

    if ($hasEnvironmentConfiguration) {
        $privateConfiguration = [];
        foreach ($environmentNames as $environmentName) {
            $privateConfiguration[$environmentName] = getenv($environmentName) ?: "";
        }
        return [
            "host" => trim((string)$privateConfiguration["SMTP_HOST"]),
            "port" => filter_var(trim((string)$privateConfiguration["SMTP_PORT"]), FILTER_VALIDATE_INT),
            "username" => trim((string)$privateConfiguration["SMTP_USERNAME"]),
            "password" => (string)$privateConfiguration["SMTP_PASSWORD"],
            "encryption" => strtolower(trim((string)$privateConfiguration["SMTP_ENCRYPTION"])),
            "from_address" => trim((string)$privateConfiguration["SMTP_FROM_EMAIL"]),
            "from_name" => (string)$privateConfiguration["SMTP_FROM_NAME"],
            "school_name" => (string)$privateConfiguration["EMAIL_SCHOOL_NAME"]
        ];
    }

    if ($privateConfiguration === null) {
        $configurationPath = __DIR__ . "/private-config/smtp-config.php";
        $loadedConfiguration = is_file($configurationPath)
            ? require $configurationPath
            : [];
        $privateConfiguration = is_array($loadedConfiguration) ? $loadedConfiguration : [];
    }

    return [
        "host" => trim((string)($privateConfiguration["host"] ?? "")),
        "port" => filter_var(trim((string)($privateConfiguration["port"] ?? "")), FILTER_VALIDATE_INT),
        "username" => trim((string)($privateConfiguration["username"] ?? "")),
        "password" => (string)($privateConfiguration["password"] ?? ""),
        "encryption" => strtolower(trim((string)($privateConfiguration["encryption"] ?? ""))),
        "from_address" => trim((string)($privateConfiguration["from_address"] ?? "")),
        "from_name" => (string)($privateConfiguration["from_name"] ?? ""),
        "school_name" => (string)($privateConfiguration["school_name"] ?? "")
    ];
}

function attempt_enrollment_approval_email(array $data, ?callable $mailerFactory = null): array
{
    try {
        $result = send_enrollment_approval_email($data, $mailerFactory);
    } catch (Throwable $exception) {
        $result = enrollment_email_exception_failure($exception);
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

function send_enrollment_approval_email(array $data, ?callable $mailerFactory = null): array
{
    $recipientEmail = trim((string)($data["email"] ?? ""));
    if (!filter_var($recipientEmail, FILTER_VALIDATE_EMAIL)) {
        return ["sent" => false, "skipped" => true, "error" => null];
    }

    $smtpConfiguration = enrollment_email_smtp_configuration();
    $smtpHost = $smtpConfiguration["host"];
    $smtpPort = $smtpConfiguration["port"];
    $smtpUsername = $smtpConfiguration["username"];
    $smtpPassword = preg_replace('/\s+/', "", $smtpConfiguration["password"]) ?? "";
    $smtpEncryption = $smtpConfiguration["encryption"];
    $fromEmail = $smtpConfiguration["from_address"];
    $fromNameRaw = $smtpConfiguration["from_name"];
    $fromName = trim($fromNameRaw);
    $schoolNameRaw = $smtpConfiguration["school_name"];
    $schoolName = trim($schoolNameRaw);

    if ($schoolName === "") {
        $schoolName = "Gogon High School";
    }
    if ($fromName === "") {
        $fromName = $schoolName;
    }
    if ($smtpEncryption === "") {
        $smtpEncryption = $smtpPort === 465 ? "ssl" : ($smtpPort === 587 ? "tls" : "");
    }
    $validSmtpTransport = ($smtpPort === 465 && $smtpEncryption === "ssl")
        || ($smtpPort === 587 && in_array($smtpEncryption, ["tls", "starttls"], true));
    if ($smtpHost !== "smtp.gmail.com" || !$validSmtpTransport
        || !filter_var($smtpUsername, FILTER_VALIDATE_EMAIL)
        || $smtpPassword === ""
        || !filter_var($fromEmail, FILTER_VALIDATE_EMAIL)
        || $fromName === ""
        || preg_match('/[\r\n]/', $fromNameRaw)
        || preg_match('/[\r\n]/', $schoolNameRaw)) {
        return enrollment_email_failure_result(
            "configuration",
            "invalid_smtp_configuration",
            "Gmail SMTP configuration is missing or invalid."
        );
    }

    if ($mailerFactory === null) {
        $autoloadPath = __DIR__ . "/../vendor/autoload.php";
        if (!is_file($autoloadPath)) {
            return enrollment_email_failure_result(
                "dependency",
                "phpmailer_unavailable",
                "The PHPMailer dependency is unavailable."
            );
        }
        require_once $autoloadPath;
        if (!class_exists(\PHPMailer\PHPMailer\PHPMailer::class)) {
            return enrollment_email_failure_result(
                "dependency",
                "phpmailer_unavailable",
                "The PHPMailer dependency is unavailable."
            );
        }
        $mailer = new \PHPMailer\PHPMailer\PHPMailer(true);
    } else {
        $mailer = $mailerFactory();
    }

    if (!is_object($mailer)) {
        return enrollment_email_failure_result(
            "mailer",
            "invalid_mailer",
            "The SMTP mailer could not be initialized."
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

    $mailer->isSMTP();
    $mailer->Host = $smtpHost;
    $mailer->SMTPAuth = true;
    $mailer->Username = $smtpUsername;
    $mailer->Password = $smtpPassword;
    $mailer->SMTPSecure = $smtpEncryption === "starttls" ? "tls" : $smtpEncryption;
    $mailer->Port = $smtpPort;
    $mailer->Timeout = 30;
    $mailer->CharSet = "UTF-8";
    $mailer->setFrom($fromEmail, $fromName);
    $mailer->addAddress($recipientEmail);
    $mailer->isHTML(true);
    $mailer->Subject = "Enrollment Confirmation - " . $schoolName;
    $mailer->Body = $html;
    $mailer->AltBody = $text;

    if (!$mailer->send()) {
        return enrollment_email_failure_result(
            "smtp",
            "smtp_send_failed",
            "Gmail SMTP could not send the confirmation email."
        );
    }
    return ["sent" => true, "skipped" => false, "error" => null];
}
