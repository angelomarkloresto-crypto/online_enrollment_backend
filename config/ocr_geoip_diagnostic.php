<?php

function ocr_geoip_diagnostic_http_request(string $url, int $maxResponseBytes): array
{
    $handle = curl_init($url);
    if ($handle === false) {
        return ["curl_unavailable" => true];
    }

    $body = "";
    $responseTooLarge = false;
    $optionsSet = curl_setopt_array($handle, [
        CURLOPT_CONNECTTIMEOUT => 1,
        CURLOPT_TIMEOUT => 3,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function (
            $handle,
            string $chunk
        ) use (&$body, &$responseTooLarge, $maxResponseBytes): int {
            if (strlen($body) + strlen($chunk) > $maxResponseBytes) {
                $responseTooLarge = true;
                return 0;
            }

            $body .= $chunk;
            return strlen($chunk);
        }
    ]);
    if (!$optionsSet) {
        curl_close($handle);
        return ["diagnostic_skipped" => true];
    }

    $requestSucceeded = curl_exec($handle);
    $curlErrorNumber = curl_errno($handle);
    $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    curl_close($handle);

    if ($responseTooLarge) {
        return [
            "status" => $status,
            "invalid_response" => true
        ];
    }
    if ($requestSucceeded !== true) {
        return [
            "status" => $status,
            "transport_error" => $curlErrorNumber
        ];
    }

    return [
        "status" => $status,
        "body" => $body
    ];
}

function ocr_geoip_diagnostic_classify_response(
    mixed $response,
    string $format
): array {
    if (!is_array($response)) {
        return ["outcome" => "dns_or_connection_failure"];
    }
    if (($response["curl_unavailable"] ?? false) === true) {
        return ["outcome" => "curl_unavailable"];
    }
    if (($response["diagnostic_skipped"] ?? false) === true) {
        return ["outcome" => "diagnostic_skipped"];
    }
    if (array_key_exists("transport_error", $response)) {
        return ($response["transport_error"] ?? null) === 28
            ? ["outcome" => "timeout"]
            : ["outcome" => "dns_or_connection_failure"];
    }

    $status = $response["status"] ?? null;
    if (!is_int($status) || $status < 100 || $status > 599) {
        return ["outcome" => "invalid_response"];
    }
    if ($status < 200 || $status >= 300) {
        return [
            "outcome" => "http_failure",
            "http_status" => $status
        ];
    }
    if (($response["invalid_response"] ?? false) === true) {
        return ["outcome" => "invalid_response"];
    }

    $body = $response["body"] ?? null;
    $maxResponseBytes = $format === "json" ? 512 : 16;
    if (!is_string($body) || strlen($body) > $maxResponseBytes) {
        return ["outcome" => "invalid_response"];
    }

    if ($format === "json") {
        $data = json_decode($body, true);
        $countryCode = is_array($data)
            ? ($data["country_code"] ?? null)
            : null;
    } else {
        $countryCode = trim($body);
    }

    if (!is_string($countryCode)) {
        return ["outcome" => "invalid_response"];
    }
    $countryCode = strtoupper(trim($countryCode));
    if (preg_match('/^[A-Z]{2}$/D', $countryCode) !== 1) {
        return ["outcome" => "invalid_response"];
    }

    return [
        "outcome" => "country_lookup_success",
        "country_code" => $countryCode
    ];
}

function ocr_geoip_diagnostic_lookup(
    ?callable $lookup = null,
    ?bool $curlAvailable = null,
    ?callable $fallbackLookup = null
): array {
    if ($curlAvailable === null) {
        $curlAvailable = function_exists("curl_init");
    }
    if (!$curlAvailable) {
        return ["outcome" => "curl_unavailable"];
    }

    $useDefaultProvider = $lookup === null;
    if ($useDefaultProvider) {
        $lookup = static fn(): array => ocr_geoip_diagnostic_http_request(
            "https://ipapi.co/country/",
            16
        );
    }
    if ($useDefaultProvider && $fallbackLookup === null) {
        $fallbackLookup = static fn(): array => ocr_geoip_diagnostic_http_request(
            "https://ipwho.is/?fields=country_code",
            512
        );
    }

    try {
        $primaryResult = ocr_geoip_diagnostic_classify_response(
            $lookup(),
            "text"
        );
    } catch (Throwable) {
        return ["outcome" => "diagnostic_skipped"];
    }

    if (($primaryResult["outcome"] ?? null) !== "http_failure") {
        return $primaryResult;
    }
    if ($fallbackLookup === null) {
        return $primaryResult;
    }

    try {
        $fallbackResult = ocr_geoip_diagnostic_classify_response(
            $fallbackLookup(),
            "json"
        );
    } catch (Throwable) {
        $fallbackResult = ["outcome" => "diagnostic_skipped"];
    }

    if (($fallbackResult["outcome"] ?? null) === "country_lookup_success") {
        $fallbackResult["primary_http_status"] = $primaryResult["http_status"];
        return $fallbackResult;
    }

    $primaryResult["fallback_outcome"] = $fallbackResult["outcome"] ?? "invalid_response";
    if (($fallbackResult["outcome"] ?? null) === "http_failure") {
        $primaryResult["fallback_http_status"] = $fallbackResult["http_status"] ?? null;
    }
    return $primaryResult;
}

function ocr_geoip_diagnostic_log_result(
    string $requestId,
    array $result,
    ?callable $logger = null
): void {
    if (preg_match('/^[a-f0-9]{16}$/D', $requestId) !== 1) {
        return;
    }

    $allowedOutcomes = [
        "country_lookup_success",
        "curl_unavailable",
        "dns_or_connection_failure",
        "timeout",
        "http_failure",
        "invalid_response",
        "diagnostic_skipped"
    ];
    $outcome = $result["outcome"] ?? null;
    if (!is_string($outcome) || !in_array($outcome, $allowedOutcomes, true)) {
        $outcome = "invalid_response";
    }

    $logLine = "OCR outbound country diagnostic request_id=" . $requestId
        . " outcome=" . $outcome;
    if ($outcome === "country_lookup_success") {
        $countryCode = $result["country_code"] ?? null;
        if (!is_string($countryCode)
            || preg_match('/^[A-Z]{2}$/D', $countryCode) !== 1) {
            $logLine = "OCR outbound country diagnostic request_id=" . $requestId
                . " outcome=invalid_response";
        } else {
            $logLine .= " country=" . $countryCode;
        }
        $primaryHttpStatus = $result["primary_http_status"] ?? null;
        if (is_int($primaryHttpStatus)
            && $primaryHttpStatus >= 100
            && $primaryHttpStatus <= 599) {
            $logLine .= " primary_http_status=" . $primaryHttpStatus;
        }
    }
    if ($outcome === "http_failure") {
        $httpStatus = $result["http_status"] ?? null;
        if (is_int($httpStatus) && $httpStatus >= 100 && $httpStatus <= 599) {
            $logLine .= " http_status=" . $httpStatus;
        }
        $fallbackHttpStatus = $result["fallback_http_status"] ?? null;
        if (is_int($fallbackHttpStatus)
            && $fallbackHttpStatus >= 100
            && $fallbackHttpStatus <= 599) {
            $logLine .= " fallback_http_status=" . $fallbackHttpStatus;
        }
        $fallbackOutcome = $result["fallback_outcome"] ?? null;
        if (is_string($fallbackOutcome)
            && in_array($fallbackOutcome, $allowedOutcomes, true)) {
            $logLine .= " fallback_outcome=" . $fallbackOutcome;
        }
    }

    if ($logger === null) {
        error_log($logLine);
        return;
    }
    $logger($logLine);
}

function ocr_geoip_diagnostic_for_provider_failure(
    string $requestId,
    mixed $httpStatus,
    mixed $providerStatus,
    mixed $providerReason,
    ?callable $lookup = null,
    ?callable $logger = null,
    ?bool $curlAvailable = null
): void {
    if (
        $httpStatus !== 400
        || $providerStatus !== "FAILED_PRECONDITION"
        || $providerReason !== "unsupported_location"
    ) {
        if ($httpStatus !== null || $providerStatus !== null || $providerReason !== null) {
            ocr_geoip_diagnostic_log_result(
                $requestId,
                ["outcome" => "diagnostic_skipped"],
                $logger
            );
        }
        return;
    }

    ocr_geoip_diagnostic_log_result(
        $requestId,
        ocr_geoip_diagnostic_lookup($lookup, $curlAvailable),
        $logger
    );
}
