<?php

function ocr_geoip_diagnostic_country_code(?callable $lookup = null): ?string
{
    if ($lookup === null) {
        $lookup = static function (): ?array {
            if (!function_exists("curl_init")) {
                return null;
            }

            $handle = curl_init("https://ipapi.co/country/");
            if ($handle === false) {
                return null;
            }

            $body = "";
            curl_setopt_array($handle, [
                CURLOPT_CONNECTTIMEOUT => 1,
                CURLOPT_TIMEOUT => 3,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > 16) {
                        return 0;
                    }

                    $body .= $chunk;
                    return strlen($chunk);
                }
            ]);

            $requestSucceeded = curl_exec($handle);
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            curl_close($handle);

            if ($requestSucceeded !== true) {
                return null;
            }

            return [
                "status" => $status,
                "body" => $body
            ];
        };
    }

    try {
        $response = $lookup();
    } catch (Throwable) {
        return null;
    }

    if (!is_array($response)
        || !is_int($response["status"] ?? null)
        || $response["status"] < 200
        || $response["status"] >= 300
        || !is_string($response["body"] ?? null)
        || strlen($response["body"]) > 16) {
        return null;
    }

    $countryCode = strtoupper(trim($response["body"]));
    return preg_match('/^[A-Z]{2}$/D', $countryCode) === 1
        ? $countryCode
        : null;
}

function ocr_geoip_diagnostic_log_country(
    string $requestId,
    string $countryCode,
    ?callable $logger = null
): void {
    if (preg_match('/^[a-f0-9]{16}$/D', $requestId) !== 1
        || preg_match('/^[A-Z]{2}$/D', $countryCode) !== 1) {
        return;
    }

    $logLine = "OCR outbound country diagnostic request_id=" . $requestId
        . " country=" . $countryCode;
    if ($logger === null) {
        error_log($logLine);
        return;
    }

    $logger($logLine);
}
