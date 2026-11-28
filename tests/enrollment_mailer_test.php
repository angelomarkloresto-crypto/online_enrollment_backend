<?php

require_once __DIR__ . "/../config/enrollment_mailer.php";

function assert_enrollment_mailer(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: " . $message . PHP_EOL);
        exit(1);
    }
}

$environmentNames = [
    "EMAIL_API_KEY",
    "EMAIL_FROM_ADDRESS",
    "EMAIL_FROM_NAME",
    "EMAIL_SCHOOL_NAME"
];
$originalEnvironment = [];
foreach ($environmentNames as $environmentName) {
    $originalEnvironment[$environmentName] = getenv($environmentName);
}

try {
    putenv("EMAIL_API_KEY=unit-test-api-key");
    putenv("EMAIL_FROM_ADDRESS=school@example.test");
    putenv("EMAIL_FROM_NAME=Gogon High School");
    putenv("EMAIL_SCHOOL_NAME=Gogon High School");

    $messageData = [
        "student_name" => "Test Student",
        "lrn" => "123456789012",
        "email" => "student@example.test",
        "grade_level" => 11,
        "section_name" => "Test Section"
    ];
    foreach ([200, 201, 202] as $successStatus) {
        $transportCalls = 0;
        $sent = send_enrollment_approval_email(
            $messageData,
            static function (string $url, string $payload, string $apiKey) use (
                &$transportCalls,
                $successStatus
            ): array {
                $transportCalls++;
                $decoded = json_decode($payload, true);
                assert_enrollment_mailer(
                    $url === "https://api.resend.com/emails"
                        && is_array($decoded)
                        && $decoded["to"] === ["student@example.test"]
                        && strpos($decoded["html"], "Enrollment Status:</strong> Approved") !== false
                        && strpos($decoded["text"], "Grade Level: 11") !== false,
                    "The production mailer builds the existing confirmation for the student's stored address."
                );
                return ["response" => '{"id":"test-message"}', "status" => $successStatus];
            }
        );
        assert_enrollment_mailer(
            $sent["sent"] && empty($sent["skipped"]) && $transportCalls === 1,
            "A successful HTTP " . $successStatus . " response with an email ID must report the email as sent."
        );
    }

    foreach ([
        ["response" => "", "description" => "empty"],
        ["response" => "{malformed", "description" => "malformed JSON"],
        ["response" => '{"message":"accepted"}', "description" => "missing email ID"],
        ["response" => '{"id":""}', "description" => "empty email ID"],
        [
            "response" => '{"message":"provider-private-body"}',
            "description" => "provider body without an email ID"
        ]
    ] as $invalidSuccessResponse) {
        $invalidSuccess = send_enrollment_approval_email(
            $messageData,
            static function () use ($invalidSuccessResponse): array {
                return ["response" => $invalidSuccessResponse["response"], "status" => 200];
            }
        );
        assert_enrollment_mailer(
            !$invalidSuccess["sent"]
                && $invalidSuccess["stage"] === "provider"
                && $invalidSuccess["failure_code"] === "invalid_success_response"
                && ($invalidSuccessResponse["response"] === ""
                    || strpos($invalidSuccess["error"], $invalidSuccessResponse["response"]) === false),
            "An HTTP 200 response with " . $invalidSuccessResponse["description"]
                . " must fail without exposing the provider response."
        );
    }

    $providerFailure = attempt_enrollment_approval_email(
        $messageData,
        static function (): array {
            return [
                "sent" => false,
                "stage" => "provider",
                "failure_code" => "http_422_validation_error",
                "error" => "Provider rejected student@example.test."
            ];
        }
    );
    assert_enrollment_mailer(
        !$providerFailure["sent"]
            && !$providerFailure["skipped"]
            && strpos($providerFailure["error"], "student@example.test") === false,
        "A mailer failure must be reported and recipient addresses must be redacted."
    );

    $mailerException = attempt_enrollment_approval_email(
        $messageData,
        static function (): array {
            throw new RuntimeException("Failure for student@example.test and Bearer unit-secret.");
        }
    );
    assert_enrollment_mailer(
        !$mailerException["sent"]
            && !$mailerException["skipped"]
            && $mailerException["failure_code"] === "exception_runtimeexception"
            && strpos($mailerException["error"], "student@example.test") === false
            && strpos($mailerException["error"], "unit-secret") === false,
        "A thrown mailer exception must become a sanitized failure result."
    );

    $transportException = attempt_enrollment_approval_email(
        $messageData,
        static function (array $data): array {
            return send_enrollment_approval_email(
                $data,
                static function (): array {
                    throw new RuntimeException("Transport failed for student@example.test.");
                }
            );
        }
    );
    assert_enrollment_mailer(
        !$transportException["sent"]
            && !$transportException["skipped"]
            && strpos($transportException["error"], "student@example.test") === false,
        "A transport exception must not escape the post-approval mail attempt."
    );

    $providerHttpFailure = attempt_enrollment_approval_email(
        $messageData,
        static function (array $data): array {
            return send_enrollment_approval_email(
                $data,
                static function (): array {
                    return [
                        "response" => json_encode([
                            "name" => "validation_error",
                            "message" => "Invalid request for student@example.test."
                        ]),
                        "status" => 422
                    ];
                }
            );
        }
    );
    assert_enrollment_mailer(
        !$providerHttpFailure["sent"]
            && $providerHttpFailure["failure_code"] === "http_422_validation_error"
            && strpos($providerHttpFailure["error"], "student@example.test") === false,
        "Provider HTTP failures must retain a safe status/category without logging response PII."
    );

    $invalidRecipientCalls = 0;
    $invalidRecipient = send_enrollment_approval_email(
        array_merge($messageData, ["email" => "not-an-email"]),
        static function () use (&$invalidRecipientCalls): array {
            $invalidRecipientCalls++;
            return ["response" => "{}", "status" => 202];
        }
    );
    assert_enrollment_mailer(
        !$invalidRecipient["sent"]
            && $invalidRecipient["skipped"]
            && $invalidRecipientCalls === 0,
        "An invalid recipient must be skipped without contacting the provider."
    );

    putenv("EMAIL_API_KEY");
    $missingConfiguration = send_enrollment_approval_email(
        $messageData,
        static function (): array {
            throw new RuntimeException("Transport must not run with missing configuration.");
        }
    );
    assert_enrollment_mailer(
        !$missingConfiguration["sent"]
            && $missingConfiguration["failure_code"] === "invalid_configuration",
        "Missing provider configuration must produce a clear internal failure result."
    );
    putenv("EMAIL_API_KEY=unit-test-api-key");

    putenv("EMAIL_SCHOOL_NAME=Gogon High School\r\nInjected");
    $schoolNameTransportCalls = 0;
    $invalidSchoolName = send_enrollment_approval_email(
        $messageData,
        static function () use (&$schoolNameTransportCalls): array {
            $schoolNameTransportCalls++;
            return ["response" => '{"id":"should-not-send"}', "status" => 200];
        }
    );
    assert_enrollment_mailer(
        !$invalidSchoolName["sent"]
            && $invalidSchoolName["stage"] === "configuration"
            && $invalidSchoolName["failure_code"] === "invalid_configuration"
            && $schoolNameTransportCalls === 0,
        "A school name containing CR/LF must fail safely before contacting the provider."
    );
    putenv("EMAIL_SCHOOL_NAME=Gogon High School");

    $approvalSource = file_get_contents(__DIR__ . "/../staff/approve_enrollment.php");
    $retrySource = file_get_contents(__DIR__ . "/../staff/retry_enrollment_confirmation.php");
    $mailerSource = file_get_contents(__DIR__ . "/../config/enrollment_mailer.php");
    $renderSource = file_get_contents(__DIR__ . "/../RENDER_DEPLOYMENT.md");
    $dockerSource = file_get_contents(__DIR__ . "/../Dockerfile");
    $commitPosition = strpos($approvalSource, 'if (!$conn->commit())');
    $mailAttemptPosition = strpos($approvalSource, "attempt_enrollment_approval_email(");
    $alreadyApprovedPosition = strpos($approvalSource, 'if ($enrollment["enrollment_status"] !== "Pending")');
    $emailStatusPosition = strpos($approvalSource, '$emailStatus = $mailResult["sent"]');
    $emailStatusUpdatePosition = strpos($approvalSource, '$updateEmailLog = $conn->prepare(');
    assert_enrollment_mailer(
        is_string($approvalSource)
            && is_string($retrySource)
            && is_string($mailerSource)
            && is_string($renderSource)
            && is_string($dockerSource)
            && strpos($approvalSource, 'require_once __DIR__ . "/../config/enrollment_mailer.php";') !== false
            && strpos($retrySource, 'require_once __DIR__ . "/../config/enrollment_mailer.php";') !== false
            && strpos($mailerSource, 'getenv("EMAIL_API_KEY")') !== false
            && strpos($mailerSource, 'getenv("EMAIL_FROM_ADDRESS")') !== false
            && strpos($mailerSource, 'getenv("EMAIL_FROM_NAME")') !== false
            && strpos($renderSource, '`EMAIL_API_KEY`, `EMAIL_FROM_ADDRESS`, `EMAIL_FROM_NAME`') !== false
            && strpos($dockerSource, "docker-php-ext-install curl") !== false
            && $commitPosition !== false
            && $mailAttemptPosition !== false
            && $commitPosition < $mailAttemptPosition
            && $alreadyApprovedPosition !== false
            && $alreadyApprovedPosition < $mailAttemptPosition
            && $emailStatusPosition !== false
            && $emailStatusUpdatePosition !== false
            && $mailAttemptPosition < $emailStatusPosition
            && $emailStatusPosition < $emailStatusUpdatePosition
            && strpos(substr($approvalSource, $mailAttemptPosition), '$conn->rollback()') === false
            && strpos($approvalSource, "SET status = ?") !== false
            && strpos($approvalSource, '"email_ciphertext"') !== false
            && strpos($approvalSource, 'decrypt_student_value(') !== false
            && strpos($approvalSource, '"email",') !== false
            && strpos($approvalSource, '"approval_status" => "Approved"') !== false
            && strpos($approvalSource, '"enrollment_status" => "Pending"') === false,
        "Approval must commit before email, avoid duplicate sends, and keep approval separate from mail status."
    );

    echo "Enrollment mailer tests passed.\n";
} finally {
    foreach ($originalEnvironment as $environmentName => $value) {
        if ($value === false) {
            putenv($environmentName);
        } else {
            putenv($environmentName . "=" . $value);
        }
    }
}
