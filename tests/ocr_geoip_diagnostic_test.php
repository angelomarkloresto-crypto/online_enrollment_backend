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
