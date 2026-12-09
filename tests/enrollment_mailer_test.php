<?php

require_once __DIR__ . "/../config/enrollment_mailer.php";

final class EnrollmentMailerTestDouble
{
    public string $Host = "";
    public bool $SMTPAuth = false;
    public string $Username = "";
    public string $Password = "";
    public string $SMTPSecure = "";
    public int $Port = 0;
    public int $Timeout = 0;
    public string $CharSet = "";
    public string $Subject = "";
    public string $Body = "";
    public string $AltBody = "";
    public bool $html = false;
    public array $from = [];
    public array $recipients = [];
    public string $exceptionMessage = "";
    public bool $sendResult = true;
    public bool $smtpMode = false;

    public function isSMTP(): void
    {
        $this->smtpMode = true;
    }

    public function setFrom(string $email, string $name): void
    {
        $this->from = [$email, $name];
    }

    public function addAddress(string $email): void
    {
        $this->recipients[] = $email;
    }

    public function isHTML(bool $isHtml): void
    {
        $this->html = $isHtml;
    }

    public function send(): bool
    {
        if ($this->exceptionMessage !== "") {
            throw new RuntimeException($this->exceptionMessage);
        }
        return $this->sendResult;
    }
}

function assert_enrollment_mailer(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException("FAIL: " . $message);
    }
}

function set_enrollment_mailer_environment(array $values): void
{
    foreach ($values as $name => $value) {
        putenv($value === null ? $name : $name . "=" . $value);
    }
}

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
$originalEnvironment = [];
foreach ($environmentNames as $environmentName) {
    $originalEnvironment[$environmentName] = getenv($environmentName);
}
$originalErrorLog = ini_get("error_log");
$testLogPath = tempnam(sys_get_temp_dir(), "enrollment-mailer-test-");
if ($testLogPath === false) {
    throw new RuntimeException("Could not create the temporary test log.");
}
$exitCode = 0;

try {
    ini_set("error_log", $testLogPath);
    set_enrollment_mailer_environment([
        "SMTP_HOST" => "smtp.gmail.com",
        "SMTP_PORT" => "587",
        "SMTP_USERNAME" => "sender@example.test",
        "SMTP_PASSWORD" => "fake-app-password",
        "SMTP_FROM_EMAIL" => "sender@example.test",
        "SMTP_FROM_NAME" => "Gogon High School",
        "EMAIL_SCHOOL_NAME" => "Gogon High School"
    ]);

    set_enrollment_mailer_environment([
        "SMTP_HOST" => null,
        "SMTP_PORT" => null,
        "SMTP_USERNAME" => null,
        "SMTP_PASSWORD" => null,
        "SMTP_ENCRYPTION" => null,
        "SMTP_FROM_EMAIL" => null,
        "SMTP_FROM_NAME" => null,
        "EMAIL_SCHOOL_NAME" => null
    ]);
    $privateConfiguration = enrollment_email_smtp_configuration([
        "host" => "smtp.gmail.com",
        "port" => 465,
        "username" => "sender@example.test",
        "password" => "fake-app-password",
        "encryption" => "ssl",
        "from_address" => "sender@example.test",
        "from_name" => "Gogon High School",
        "school_name" => "Gogon High School"
    ]);
    assert_enrollment_mailer(
        $privateConfiguration["host"] === "smtp.gmail.com"
            && $privateConfiguration["port"] === 465
            && $privateConfiguration["encryption"] === "ssl"
            && $privateConfiguration["from_address"] === "sender@example.test",
        "Private SMTP configuration must map Gmail SSL settings without exposing credentials."
    );

    set_enrollment_mailer_environment([
        "SMTP_HOST" => "smtp.gmail.com",
        "SMTP_PORT" => "587",
        "SMTP_USERNAME" => "sender@example.test",
        "SMTP_PASSWORD" => "fake-app-password",
        "SMTP_ENCRYPTION" => null,
        "SMTP_FROM_EMAIL" => "sender@example.test",
        "SMTP_FROM_NAME" => "Gogon High School",
        "EMAIL_SCHOOL_NAME" => "Gogon High School"
    ]);

    $messageData = [
        "student_name" => "Test Student",
        "lrn" => "123456789012",
        "email" => "student@example.test",
        "grade_level" => 11,
        "section_name" => "Test Section"
    ];

    $mailer = new EnrollmentMailerTestDouble();
    $sent = send_enrollment_approval_email(
        $messageData,
        static function () use ($mailer): EnrollmentMailerTestDouble {
            return $mailer;
        }
    );
    assert_enrollment_mailer(
        $sent["sent"]
            && $mailer->smtpMode
            && $mailer->Host === "smtp.gmail.com"
            && $mailer->Port === 587
            && $mailer->SMTPAuth
            && $mailer->Username === "sender@example.test"
            && $mailer->Password === "fake-app-password"
            && $mailer->SMTPSecure === "tls"
            && $mailer->Timeout === 30
            && $mailer->CharSet === "UTF-8"
            && $mailer->from === ["sender@example.test", "Gogon High School"]
            && $mailer->recipients === ["student@example.test"]
            && $mailer->html
            && strpos($mailer->Subject, "Enrollment Confirmation") !== false
            && strpos($mailer->Body, "Enrollment Status:</strong> Approved") !== false
            && strpos($mailer->AltBody, "Grade Level: 11") !== false,
        "Valid SMTP configuration must send the existing confirmation through STARTTLS."
    );

    set_enrollment_mailer_environment([
        "SMTP_PORT" => "465",
        "SMTP_ENCRYPTION" => "ssl"
    ]);
    $sslMailer = new EnrollmentMailerTestDouble();
    $sslSent = send_enrollment_approval_email(
        $messageData,
        static function () use ($sslMailer): EnrollmentMailerTestDouble {
            return $sslMailer;
        }
    );
    assert_enrollment_mailer(
        $sslSent["sent"]
            && $sslMailer->Host === "smtp.gmail.com"
            && $sslMailer->Port === 465
            && $sslMailer->SMTPSecure === "ssl"
            && $sslMailer->from === ["sender@example.test", "Gogon High School"]
            && $sslMailer->recipients === ["student@example.test"],
        "Valid Gmail port 465 configuration must send through implicit SSL to the configured recipient."
    );

    set_enrollment_mailer_environment([
        "SMTP_PORT" => "465",
        "SMTP_ENCRYPTION" => "tls"
    ]);
    $invalidTransportMailerFactoryCalls = 0;
    $invalidTransport = send_enrollment_approval_email(
        $messageData,
        static function () use (&$invalidTransportMailerFactoryCalls): EnrollmentMailerTestDouble {
            $invalidTransportMailerFactoryCalls++;
            return new EnrollmentMailerTestDouble();
        }
    );
    assert_enrollment_mailer(
        !$invalidTransport["sent"]
            && $invalidTransport["failure_code"] === "invalid_smtp_configuration"
            && $invalidTransportMailerFactoryCalls === 0,
        "Mismatched Gmail port and encryption must fail before PHPMailer initialization."
    );
    set_enrollment_mailer_environment([
        "SMTP_PORT" => "587",
        "SMTP_ENCRYPTION" => null
    ]);

    $mailerFactoryCalls = 0;
    set_enrollment_mailer_environment(["SMTP_PASSWORD" => null]);
    $missingConfiguration = send_enrollment_approval_email(
        $messageData,
        static function () use (&$mailerFactoryCalls): EnrollmentMailerTestDouble {
            $mailerFactoryCalls++;
            return new EnrollmentMailerTestDouble();
        }
    );
    assert_enrollment_mailer(
        !$missingConfiguration["sent"]
            && $missingConfiguration["stage"] === "configuration"
            && $missingConfiguration["failure_code"] === "invalid_smtp_configuration"
            && $mailerFactoryCalls === 0,
        "Missing SMTP credentials must fail safely before initializing PHPMailer."
    );
    set_enrollment_mailer_environment(["SMTP_PASSWORD" => "fake-app-password"]);

    $invalidRecipient = send_enrollment_approval_email(
        array_merge($messageData, ["email" => "not-an-email"]),
        static function () use (&$mailerFactoryCalls): EnrollmentMailerTestDouble {
            $mailerFactoryCalls++;
            return new EnrollmentMailerTestDouble();
        }
    );
    assert_enrollment_mailer(
        !$invalidRecipient["sent"]
            && $invalidRecipient["skipped"]
            && $mailerFactoryCalls === 0,
        "Invalid recipients must be skipped without initializing PHPMailer."
    );

    $authenticationMailer = new EnrollmentMailerTestDouble();
    $authenticationMailer->exceptionMessage =
        "SMTP Error: Could not authenticate using student@example.test password=fake-app-password.";
    $authenticationFailure = attempt_enrollment_approval_email(
        $messageData,
        static function () use ($authenticationMailer): EnrollmentMailerTestDouble {
            return $authenticationMailer;
        }
    );
    assert_enrollment_mailer(
        !$authenticationFailure["sent"]
            && $authenticationFailure["stage"] === "smtp"
            && $authenticationFailure["failure_code"] === "smtp_authentication_failed",
        "SMTP authentication exceptions must return a categorized failure."
    );

    $connectionMailer = new EnrollmentMailerTestDouble();
    $connectionMailer->exceptionMessage = "SMTP connect() failed. connection refused.";
    $connectionFailure = attempt_enrollment_approval_email(
        $messageData,
        static function () use ($connectionMailer): EnrollmentMailerTestDouble {
            return $connectionMailer;
        }
    );
    assert_enrollment_mailer(
        !$connectionFailure["sent"]
            && $connectionFailure["stage"] === "smtp"
            && $connectionFailure["failure_code"] === "smtp_connection_failed",
        "SMTP connection exceptions must return a categorized failure."
    );

    $genericExceptionMailer = new EnrollmentMailerTestDouble();
    $genericExceptionMailer->exceptionMessage =
        "Unexpected issue for Test Student student@example.test LRN 123456789012 password=fake-app-password.";
    $genericFailure = attempt_enrollment_approval_email(
        $messageData,
        static function () use ($genericExceptionMailer): EnrollmentMailerTestDouble {
            return $genericExceptionMailer;
        }
    );
    $logContents = file_get_contents($testLogPath);
    assert_enrollment_mailer(
        !$genericFailure["sent"]
            && $genericFailure["failure_code"] === "smtp_send_failed"
            && strpos($genericFailure["error"], "student@example.test") === false
            && is_string($logContents)
            && strpos($logContents, "smtp_authentication_failed") !== false
            && strpos($logContents, "smtp_connection_failed") !== false
            && strpos($logContents, "Test Student") === false
            && strpos($logContents, "student@example.test") === false
            && strpos($logContents, "123456789012") === false
            && strpos($logContents, "fake-app-password") === false,
        "SMTP exceptions must log useful categories without student or credential data."
    );

    $failedMailer = new EnrollmentMailerTestDouble();
    $failedMailer->sendResult = false;
    $returnedFailure = send_enrollment_approval_email(
        $messageData,
        static function () use ($failedMailer): EnrollmentMailerTestDouble {
            return $failedMailer;
        }
    );
    assert_enrollment_mailer(
        !$returnedFailure["sent"]
            && $returnedFailure["failure_code"] === "smtp_send_failed",
        "A false PHPMailer send result must be treated as a delivery failure."
    );

    $approvalSource = file_get_contents(__DIR__ . "/../staff/approve_enrollment.php");
    $retrySource = file_get_contents(__DIR__ . "/../staff/retry_enrollment_confirmation.php");
    $mailerSource = file_get_contents(__DIR__ . "/../config/enrollment_mailer.php");
    $composerManifest = json_decode(
        (string)file_get_contents(__DIR__ . "/../composer.json"),
        true
    );
    $dockerSource = file_get_contents(__DIR__ . "/../Dockerfile");
    $approvalPendingCheck = strpos($approvalSource, '$enrollment["enrollment_status"] !== "Pending"');
    $approvalEmailAttempt = strpos($approvalSource, 'attempt_enrollment_approval_email(');
    $retryFailedCheck = strpos($retrySource, '$emailRecord["status"] !== "Failed"');
    $retryClaim = strpos($retrySource, "WHERE email_log_id = ? AND status = 'Failed'");
    $retryEmailAttempt = strpos($retrySource, 'attempt_enrollment_approval_email(');
    assert_enrollment_mailer(
        is_string($approvalSource)
            && is_string($retrySource)
            && is_string($mailerSource)
            && is_array($composerManifest)
            && is_string($dockerSource)
            && isset($composerManifest["require"]["phpmailer/phpmailer"])
            && strpos($mailerSource, 'vendor/autoload.php') !== false
            && strpos($mailerSource, '"SMTP_HOST"') !== false
            && strpos($mailerSource, 'SMTPAuth = true') !== false
            && strpos($mailerSource, '$mailer->SMTPSecure = $smtpEncryption') !== false
            && $approvalPendingCheck !== false
            && $approvalEmailAttempt !== false
            && $approvalPendingCheck < $approvalEmailAttempt
            && strpos($approvalSource, '$conn->commit()') < strpos($approvalSource, 'attempt_enrollment_approval_email(')
            && strpos(substr($approvalSource, strpos($approvalSource, 'attempt_enrollment_approval_email('), 1200), '$conn->rollback()') === false
            && strpos($approvalSource, '"approval_status" => "Approved"') !== false
            && strpos($retrySource, "email_log.email_type = 'enrollment_approval'") !== false
            && strpos($retrySource, '$emailRecord["enrollment_status"] !== "Approved"') !== false
            && $retryFailedCheck !== false
            && $retryClaim !== false
            && $retryEmailAttempt !== false
            && strpos($retrySource, '"email" => $emailRecord["recipient_email"]') !== false
            && $retryFailedCheck < $retryClaim
            && $retryClaim < $retryEmailAttempt
            && strpos($retrySource, "SET status = 'Pending', error_details = NULL") !== false
            && strpos($retrySource, '$conn->commit()') < $retryEmailAttempt
            && strpos($retrySource, 'attempt_count = attempt_count + 1') !== false
            && strpos($retrySource, 'WHERE email_log_id = ? AND status = \'Pending\'') !== false,
        "Approval ordering, recipient snapshot use, duplicate-send protection, and failed-only transactional retry must remain intact."
    );

    echo "Enrollment mailer tests passed.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
    $exitCode = 1;
} finally {
    foreach ($originalEnvironment as $environmentName => $value) {
        putenv($value === false ? $environmentName : $environmentName . "=" . $value);
    }
    ini_set("error_log", (string)$originalErrorLog);
    if (is_file($testLogPath)) {
        unlink($testLogPath);
    }
}

exit($exitCode);
