<?php

require_once __DIR__ . "/../config/ocr_geoip_diagnostic.php";

function assert_ocr_geoip_diagnostic(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$diagnosticRequestId = str_repeat("a", 16);
$sensitiveMarker = "fixture-secret-ip-key-and-student-data";
$sensitiveFallbackFixture = [
    "ip" => "203.0.113.9",
    "country_code" => "SG",
    "name" => "TEST_STUDENT_NAME",
    "lrn" => "TEST_LRN_123456789012",
    "phone" => "+639171234567",
    "email" => "test.student@example.invalid",
    "api_key" => "TEST_API_KEY",
    "authorization" => "Bearer TEST_TOKEN"
];
$resultCases = [
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["status" => 200, "body" => "SG\n"]
        ),
        "outcome" => "country_lookup_success",
        "country_code" => "SG"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["status" => 200, "body" => " us \n"]
        ),
        "outcome" => "country_lookup_success",
        "country_code" => "US"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(null, false),
        "outcome" => "curl_unavailable"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["transport_error" => 6]
        ),
        "outcome" => "dns_or_connection_failure"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["transport_error" => 7]
        ),
        "outcome" => "dns_or_connection_failure"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["transport_error" => 28]
        ),
        "outcome" => "timeout"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["status" => 503, "body" => "Service unavailable"]
        ),
        "outcome" => "http_failure"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => [
                "status" => 503,
                "invalid_response" => true
            ]
        ),
        "outcome" => "http_failure"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["status" => 302, "body" => "SG"]
        ),
        "outcome" => "http_failure"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["status" => 200, "body" => "Singapore"]
        ),
        "outcome" => "invalid_response"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["status" => 200, "body" => "1.2.3.4"]
        ),
        "outcome" => "invalid_response"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["status" => 200, "body" => "{\"country\":\"SG\"}"]
        ),
        "outcome" => "invalid_response"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static fn(): array => ["status" => 200, "body" => str_repeat("S", 17)]
        ),
        "outcome" => "invalid_response"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(static fn() => null),
        "outcome" => "dns_or_connection_failure"
    ],
    [
        "result" => ocr_geoip_diagnostic_lookup(
            static function () use ($sensitiveMarker): never {
                throw new RuntimeException($sensitiveMarker);
            }
        ),
        "outcome" => "diagnostic_skipped"
    ]
];

$loggedLines = [];
foreach ($resultCases as $case) {
    assert_ocr_geoip_diagnostic(
        $case["result"]["outcome"] === $case["outcome"],
        "GeoIP result must map to the expected safe diagnostic outcome."
    );
    if (isset($case["country_code"])) {
        assert_ocr_geoip_diagnostic(
            ($case["result"]["country_code"] ?? null) === $case["country_code"],
            "A successful result must retain only the normalized country code."
        );
    }

    ocr_geoip_diagnostic_log_result(
        $diagnosticRequestId,
        $case["result"],
        static function (string $line) use (&$loggedLines): void {
            $loggedLines[] = $line;
        }
    );
}

assert_ocr_geoip_diagnostic(
    count($loggedLines) === count($resultCases),
    "Every GeoIP outcome must emit one diagnostic line."
);
foreach ($loggedLines as $index => $line) {
    assert_ocr_geoip_diagnostic(
        strpos($line, "request_id=" . $diagnosticRequestId) !== false
            && strpos($line, "outcome=" . $resultCases[$index]["outcome"]) !== false
            && (
                $resultCases[$index]["outcome"] !== "http_failure"
                || preg_match('/http_status=(503|302)/', $line) === 1
            )
            && strpos($line, $sensitiveMarker) === false
            && strpos($line, "1.2.3.4") === false
            && strpos($line, "Service unavailable") === false,
        "Diagnostic logs must contain the request ID and safe outcome, never raw values."
    );
}
assert_ocr_geoip_diagnostic(
    strpos($loggedLines[0], "country=SG") !== false
        && strpos($loggedLines[0], "body=") === false,
    "Success logs may include only the validated country code."
);

$fallbackSuccessResult = ocr_geoip_diagnostic_lookup(
    static fn(): array => [
        "status" => 429,
        "body" => $sensitiveMarker
    ],
    null,
    static fn(): array => [
        "status" => 200,
        "body" => json_encode($sensitiveFallbackFixture)
    ]
);
$fallbackSuccessLog = "";
ocr_geoip_diagnostic_log_result(
    $diagnosticRequestId,
    $fallbackSuccessResult,
    static function (string $line) use (&$fallbackSuccessLog): void {
        $fallbackSuccessLog = $line;
    }
);
assert_ocr_geoip_diagnostic(
    ($fallbackSuccessResult["outcome"] ?? null) === "country_lookup_success"
        && ($fallbackSuccessResult["country_code"] ?? null) === "SG"
        && ($fallbackSuccessResult["primary_http_status"] ?? null) === 429
        && strpos($fallbackSuccessLog, "outcome=country_lookup_success") !== false
        && strpos($fallbackSuccessLog, "country=SG primary_http_status=429") !== false,
    "The ipwho.is fallback must recover a country code and retain the primary HTTP status."
);
foreach ($sensitiveFallbackFixture as $key => $value) {
    if ($key === "country_code") {
        continue;
    }
    assert_ocr_geoip_diagnostic(
        strpos($fallbackSuccessLog, (string)$value) === false,
        "Fallback success logs must exclude response fields other than the country code."
    );
}
assert_ocr_geoip_diagnostic(
    strpos($fallbackSuccessLog, $sensitiveMarker) === false
        && strpos($fallbackSuccessLog, "body=") === false,
    "Fallback success logs must exclude primary provider bodies."
);

$fallbackFailureResult = ocr_geoip_diagnostic_lookup(
    static fn(): array => [
        "status" => 429,
        "body" => $sensitiveMarker
    ],
    null,
    static fn(): array => [
        "status" => 503,
        "body" => json_encode([
            "ip" => "203.0.113.9",
            "country_code" => "upstream unavailable",
            "error" => $sensitiveMarker
        ])
    ]
);
$fallbackFailureLog = "";
ocr_geoip_diagnostic_log_result(
    $diagnosticRequestId,
    $fallbackFailureResult,
    static function (string $line) use (&$fallbackFailureLog): void {
        $fallbackFailureLog = $line;
    }
);
assert_ocr_geoip_diagnostic(
    ($fallbackFailureResult["outcome"] ?? null) === "http_failure"
        && ($fallbackFailureResult["http_status"] ?? null) === 429
        && ($fallbackFailureResult["fallback_http_status"] ?? null) === 503
        && strpos(
            $fallbackFailureLog,
            "outcome=http_failure http_status=429 fallback_http_status=503 fallback_outcome=http_failure"
        ) !== false
        && strpos($fallbackFailureLog, $sensitiveMarker) === false
        && strpos($fallbackFailureLog, "203.0.113.9") === false
        && strpos($fallbackFailureLog, "upstream unavailable") === false,
    "Fallback failure must expose only numeric statuses and allowlisted classifications."
);

$lookupCalls = 0;
$skipLogs = [];
$lookup = static function () use (&$lookupCalls): array {
    $lookupCalls++;
    return ["status" => 200, "body" => "SG"];
};
$logger = static function (string $line) use (&$skipLogs): void {
    $skipLogs[] = $line;
};

ocr_geoip_diagnostic_for_provider_failure(
    $diagnosticRequestId,
    400,
    "FAILED_PRECONDITION",
    "precondition_unclassified",
    $lookup,
    $logger
);
assert_ocr_geoip_diagnostic(
    $lookupCalls === 0
        && count($skipLogs) === 1
        && strpos($skipLogs[0], "outcome=diagnostic_skipped") !== false,
    "A non-location FAILED_PRECONDITION must log skipped without calling GeoIP."
);

ocr_geoip_diagnostic_for_provider_failure(
    $diagnosticRequestId,
    403,
    "FAILED_PRECONDITION",
    "unsupported_location",
    $lookup,
    $logger
);
ocr_geoip_diagnostic_for_provider_failure(
    $diagnosticRequestId,
    400,
    "INVALID_ARGUMENT",
    "unsupported_location",
    $lookup,
    $logger
);
ocr_geoip_diagnostic_for_provider_failure(
    $diagnosticRequestId,
    400,
    "FAILED_PRECONDITION",
    "unsupported_location",
    $lookup,
    $logger
);
assert_ocr_geoip_diagnostic(
    $lookupCalls === 1
        && count($skipLogs) === 4
        && strpos($skipLogs[1], "outcome=diagnostic_skipped") !== false
        && strpos($skipLogs[2], "outcome=diagnostic_skipped") !== false
        && strpos($skipLogs[3], "outcome=country_lookup_success country=SG") !== false,
    "GeoIP lookup must run only for HTTP 400 FAILED_PRECONDITION unsupported_location."
);

ocr_geoip_diagnostic_for_provider_failure(
    $diagnosticRequestId,
    null,
    null,
    null,
    $lookup,
    $logger
);
assert_ocr_geoip_diagnostic(
    $lookupCalls === 1
        && count($skipLogs) === 4,
    "No diagnostic outcome should be logged if no provider response exists."
);

$endpointSource = file_get_contents(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . "ocr" . DIRECTORY_SEPARATOR . "process_ocr.php"
);
$helperSource = file_get_contents(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . "config" . DIRECTORY_SEPARATOR . "ocr_geoip_diagnostic.php"
);
assert_ocr_geoip_diagnostic(
    is_string($endpointSource)
        && strpos($endpointSource, 'ocr_geoip_diagnostic_for_provider_failure(') !== false
        && is_string($helperSource)
        && strpos($helperSource, 'function_exists("curl_init")') !== false,
    "The endpoint must call the guarded diagnostic dispatcher."
);

echo "OCR GeoIP diagnostic tests passed." . PHP_EOL;
