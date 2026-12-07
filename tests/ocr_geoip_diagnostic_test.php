<?php

require_once __DIR__ . "/../config/ocr_geoip_diagnostic.php";

function assert_ocr_geoip_diagnostic(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$validCountry = ocr_geoip_diagnostic_country_code(
    static fn(): array => ["status" => 200, "body" => "SG\n"]
);
assert_ocr_geoip_diagnostic(
    $validCountry === "SG",
    "A valid country response must normalize to its two-letter uppercase code."
);

$lowercaseCountry = ocr_geoip_diagnostic_country_code(
    static fn(): array => ["status" => 200, "body" => " us \n"]
);
assert_ocr_geoip_diagnostic(
    $lowercaseCountry === "US",
    "Whitespace and lowercase country responses must normalize safely."
);

$failureResponses = [
    null,
    [],
    ["status" => 503, "body" => "SG"],
    ["status" => 302, "body" => "SG"],
    ["status" => "200", "body" => "SG"],
    ["status" => 200, "body" => "Singapore"],
    ["status" => 200, "body" => "1.2.3.4"],
    ["status" => 200, "body" => "{\"country\":\"SG\"}"],
    ["status" => 200, "body" => "SG\n1.2.3.4"],
    ["status" => 200, "body" => str_repeat("S", 17)]
];
foreach ($failureResponses as $response) {
    $countryCode = ocr_geoip_diagnostic_country_code(
        static fn() => $response
    );
    assert_ocr_geoip_diagnostic(
        $countryCode === null,
        "HTTP errors and malformed or oversized responses must produce no country diagnostic."
    );
}

$timeout = ocr_geoip_diagnostic_country_code(
    static function (): never {
        throw new RuntimeException("simulated GeoIP timeout");
    }
);
assert_ocr_geoip_diagnostic(
    $timeout === null,
    "A GeoIP timeout must be ignored so the caller can continue OCR error handling."
);

$dnsFailure = ocr_geoip_diagnostic_country_code(
    static function (): never {
        throw new RuntimeException("simulated DNS lookup failure");
    }
);
assert_ocr_geoip_diagnostic(
    $dnsFailure === null,
    "A GeoIP DNS failure must be ignored so the caller can continue OCR error handling."
);

$unavailable = ocr_geoip_diagnostic_country_code(
    static fn() => null
);
assert_ocr_geoip_diagnostic(
    $unavailable === null,
    "An unavailable GeoIP service must produce no diagnostic and no blocking error."
);

$loggedLines = [];
$diagnosticRequestId = str_repeat("a", 16);
ocr_geoip_diagnostic_log_country(
    $diagnosticRequestId,
    "SG",
    static function (string $line) use (&$loggedLines): void {
        $loggedLines[] = $line;
    }
);
assert_ocr_geoip_diagnostic(
    $loggedLines === [
        "OCR outbound country diagnostic request_id="
            . $diagnosticRequestId
            . " country=SG"
    ],
    "The log must contain only the diagnostic ID and validated country."
);

ocr_geoip_diagnostic_log_country(
    $diagnosticRequestId,
    "1.2.3.4",
    static function (string $line) use (&$loggedLines): void {
        $loggedLines[] = $line;
    }
);
ocr_geoip_diagnostic_log_country(
    "invalid-request-id-with-sensitive-data",
    "SG",
    static function (string $line) use (&$loggedLines): void {
        $loggedLines[] = $line;
    }
);
assert_ocr_geoip_diagnostic(
    count($loggedLines) === 1,
    "Invalid country values and request IDs must never be logged."
);

$endpointSource = file_get_contents(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . "ocr" . DIRECTORY_SEPARATOR . "process_ocr.php"
);
$helperSource = file_get_contents(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . "config" . DIRECTORY_SEPARATOR . "ocr_geoip_diagnostic.php"
);
assert_ocr_geoip_diagnostic(
    is_string($endpointSource)
        && strpos($endpointSource, '$httpStatus === 400') !== false
        && strpos($endpointSource, '$providerStatus === "FAILED_PRECONDITION"') !== false
        && strpos($endpointSource, '$providerReason === "unsupported_location"') !== false
        && strpos($endpointSource, 'ocr_geoip_diagnostic_log_country($requestId, $countryCode)') !== false
        && is_string($helperSource)
        && strpos($helperSource, 'if (!function_exists("curl_init"))') !== false,
    "The temporary lookup must be guarded for cURL availability and run only for the confirmed location failure."
);

echo "OCR GeoIP diagnostic tests passed." . PHP_EOL;
