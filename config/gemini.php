<?php

function gemini_normalize_api_key(mixed $apiKey): ?string
{
    if (!is_string($apiKey)) {
        return null;
    }

    $apiKey = trim($apiKey);
    return $apiKey === "" ? null : $apiKey;
}

function gemini_load_api_key(): ?string
{
    return gemini_normalize_api_key(getenv("GEMINI_API_KEY"));
}

function gemini_ocr_proxy_configuration(
    mixed $proxyUrl,
    mixed $sharedSecret
): ?array {
    $proxyUrl = is_string($proxyUrl) ? trim($proxyUrl) : "";
    $sharedSecret = is_string($sharedSecret) ? trim($sharedSecret) : "";
    if ($proxyUrl === "" && $sharedSecret === "") {
        return null;
    }
    if ($proxyUrl === ""
        || strlen($sharedSecret) < 32
        || preg_match('/\A[A-Za-z0-9._~-]{32,256}\z/', $sharedSecret) !== 1) {
        throw new InvalidArgumentException("The Gemini OCR proxy is not configured correctly.");
    }

    $parts = parse_url($proxyUrl);
    if (!is_array($parts)
        || strtolower((string)($parts["scheme"] ?? "")) !== "https"
        || empty($parts["host"])
        || isset($parts["user"])
        || isset($parts["pass"])
        || isset($parts["query"])
        || isset($parts["fragment"])
        || ($parts["path"] ?? null) !== "/api/gemini-ocr-proxy") {
        throw new InvalidArgumentException("The Gemini OCR proxy is not configured correctly.");
    }

    return [
        "url" => $proxyUrl,
        "secret" => $sharedSecret
    ];
}

function gemini_child_process_environment(array $environment, string $apiKey): array
{
    $apiKey = gemini_normalize_api_key($apiKey);
    if ($apiKey === null) {
        throw new InvalidArgumentException("A Gemini API key is required.");
    }

    $environment["GEMINI_API_KEY"] = $apiKey;
    return $environment;
}

function gemini_merge_report_card_fields(array $extractedData, array $candidates): array
{
    foreach (["first_name", "middle_name", "last_name"] as $field) {
        if (($extractedData[$field] ?? null) !== null) {
            continue;
        }

        $value = $candidates[$field] ?? null;
        if (!is_string($value)) {
            continue;
        }

        $value = trim($value, " \t\n\r\0\x0B:,-");
        if (
            $value !== ""
            && !preg_match('/^(first|middle|last|extension)\s+name$/i', $value)
            && preg_match("/^[\p{L}\p{M}][\p{L}\p{M} .'-]*$/u", $value)
        ) {
            $extractedData[$field] = $value;
        }
    }

    if (($extractedData["suffix"] ?? null) === null) {
        $suffix = trim((string)($candidates["suffix"] ?? ""), " .\t\n\r\0\x0B");
        foreach (["Jr.", "Sr.", "II", "III", "IV"] as $supportedSuffix) {
            if (strcasecmp($suffix, rtrim($supportedSuffix, ".")) === 0) {
                $extractedData["suffix"] = $supportedSuffix;
                break;
            }
        }
    }

    if (($extractedData["lrn"] ?? null) === null) {
        $lrn = $candidates["lrn"] ?? null;
        if (is_string($lrn)) {
            $digits = preg_replace('/\D+/', '', $lrn);
            if (is_string($digits) && preg_match('/^\d{12}$/', $digits)) {
                $extractedData["lrn"] = $digits;
            }
        }
    }

    if (($extractedData["average_grade"] ?? null) === null) {
        $average = $candidates["average_grade"] ?? null;
        if (
            is_string($average)
            && preg_match('/^(?:100(?:\.0+)?|(?:[1-9]?\d)(?:\.\d+)?)$/', trim($average))
            && (float)$average >= 0
            && (float)$average <= 100
        ) {
            $extractedData["average_grade"] = trim($average);
        }
    }

    return $extractedData;
}
