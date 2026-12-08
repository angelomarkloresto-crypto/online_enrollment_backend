<?php
// Allow time for the Gemini request and OCR extraction.
set_time_limit(1260);
// File: ocr/process_ocr.php

include_once __DIR__ . "/../config/cors.php";
require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/student_data_protection.php";
require_once __DIR__ . "/../config/supabase_storage.php";
require_once __DIR__ . "/../config/ocr_upload.php";
require_once __DIR__ . "/../config/gemini.php";
require_once __DIR__ . "/../config/paddleocr_process.php";
// TEMPORARY: Remove after the Render outbound-location investigation.
require_once __DIR__ . "/../config/ocr_geoip_diagnostic.php";

header("Content-Type: application/json; charset=UTF-8");

$ocrTempFiles = [];
register_shutdown_function(static function () use (&$ocrTempFiles): void {
    foreach ($ocrTempFiles as $path) {
        if (is_file($path)) {
            @unlink($path);
        }
    }
});

function respond($success, $message, $extra = [])
{
    echo json_encode(
        array_merge([
            "success" => $success,
            "message" => $message
        ], $extra),
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function getOcrTableRows($text)
{
    $html = preg_replace_callback(
        '/^\s*\|(.+)\|\s*$/m',
        function ($matches) {
            $cells = array_map("trim", explode("|", trim($matches[1])));
            $isSeparator = count($cells) > 0;

            foreach ($cells as $cell) {
                if (!preg_match('/^:?-{3,}:?$/', $cell)) {
                    $isSeparator = false;
                    break;
                }
            }

            if ($isSeparator) {
                return "";
            }

            $row = "<table><tr>";
            foreach ($cells as $cell) {
                $cell = preg_replace('/\*\*|__|~~|`/', "", $cell);
                $row .= "<td>" . htmlspecialchars(
                    $cell,
                    ENT_QUOTES | ENT_SUBSTITUTE,
                    "UTF-8"
                ) . "</td>";
            }

            return $row . "</tr></table>";
        },
        $text
    );

    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    if (!$dom->loadHTML('<?xml encoding="UTF-8">' . $html)) {
        libxml_clear_errors();
        return [];
    }

    $xpath = new DOMXPath($dom);
    $rows = [];
    foreach ($xpath->query("//tr") as $row) {
        $cells = [];
        foreach ($xpath->query("./td | ./th", $row) as $cell) {
            $cells[] = trim(preg_replace('/\s+/u', ' ', $cell->textContent));
        }
        if ($cells) {
            $rows[] = $cells;
        }
    }

    libxml_clear_errors();
    return $rows;
}

function getOcrFieldValue($rows, $labelPattern)
{
    foreach ($rows as $rowIndex => $cells) {
        foreach ($cells as $cellIndex => $cell) {
            if (!preg_match($labelPattern, $cell, $labelMatch, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $labelEnd = $labelMatch[0][1] + strlen($labelMatch[0][0]);
            $inlineValue = trim(substr($cell, $labelEnd), " \t\n\r\0\x0B:：-");
            if ($inlineValue !== "") {
                return $inlineValue;
            }

            for ($nextCell = $cellIndex + 1; $nextCell < count($cells); $nextCell++) {
                if (trim($cells[$nextCell]) !== "") {
                    return trim($cells[$nextCell]);
                }
            }

            if (isset($rows[$rowIndex + 1]) && count($rows[$rowIndex + 1]) === 1) {
                return trim($rows[$rowIndex + 1][0]);
            }
        }
    }

    return null;
}

function getOcrName($value)
{
    if (!is_string($value)) {
        return null;
    }

    $value = trim($value, " \t\n\r\0\x0B:,-");
    if (
        $value === "" ||
        preg_match('/^(first|middle|last|extension)\s+name$/i', $value) ||
        !preg_match("/^[\p{L}\p{M}][\p{L}\p{M} .'-]*$/u", $value)
    ) {
        return null;
    }

    return $value;
}

function extractSegmentedOcrName($rows, &$data)
{
    foreach ($rows as $rowIndex => $cells) {
        $indexes = [];
        foreach ($cells as $index => $cell) {
            $header = strtolower(trim($cell, " \t\n\r\0\x0B:"));
            if (preg_match('/^(?:first|first name)$/', $header)) {
                $indexes["first_name"] = $index;
            } elseif (preg_match('/^(?:middle|middle name)$/', $header)) {
                $indexes["middle_name"] = $index;
            } elseif (preg_match('/^(?:last|last name)$/', $header)) {
                $indexes["last_name"] = $index;
            } elseif (preg_match('/^(?:suffix|extension|extension name)$/', $header)) {
                $indexes["suffix"] = $index;
            }
        }

        if (
            !isset($indexes["first_name"], $indexes["middle_name"], $indexes["last_name"]) ||
            !isset($rows[$rowIndex + 1])
        ) {
            continue;
        }

        foreach ($indexes as $field => $index) {
            $value = $rows[$rowIndex + 1][$index] ?? "";
            if ($field === "suffix") {
                $suffix = normalizeOcrSuffix($value);
                if ($suffix !== null) {
                    $data["suffix"] = $suffix;
                }
            } else {
                $name = getOcrName($value);
                if ($name !== null) {
                    $data[$field] = $name;
                }
            }
        }
        return;
    }
}

function normalizeOcrSuffix($value)
{
    $value = trim((string) $value, " .\t\n\r\0\x0B");
    foreach (["Jr.", "Sr.", "II", "III", "IV"] as $suffix) {
        if (strcasecmp($value, rtrim($suffix, ".")) === 0) {
            return $suffix;
        }
    }
    return null;
}

function normalizeOcrLrn($value)
{
    if (!is_string($value)) {
        return null;
    }

    $digits = preg_replace('/\D+/', '', $value);
    return is_string($digits) && preg_match('/^\d{12}$/', $digits)
        ? $digits
        : null;
}

function getReceiptOcrLines($text)
{
    $text = preg_replace(
        '/<\s*br\b[^>]*>|<\/(?:p|div|tr|td|th|li|h[1-6])\s*>/iu',
        "\n",
        $text
    );
    $text = html_entity_decode(
        strip_tags((string) $text),
        ENT_QUOTES | ENT_HTML5,
        "UTF-8"
    );
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/\s*\|\s*/u', "\n", $text);

    $lines = [];
    foreach (preg_split('/\n+/u', (string) $text) as $line) {
        $line = trim($line, " \t\n\r\0\x0B|:");
        if ($line !== "") {
            $lines[] = preg_replace('/\s+/u', ' ', $line);
        }
    }

    return $lines;
}

function findReceiptDateTime($lines, $startIndex = 0, $endIndex = null)
{
    $month = '(?:Jan(?:uary)?|Feb(?:ruary)?|Mar(?:ch)?|Apr(?:il)?|May|June?|July?|Aug(?:ust)?|Sep(?:tember)?|Oct(?:ober)?|Nov(?:ember)?|Dec(?:ember)?)';
    $patterns = [
        '/\b' . $month . '\.?\s+\d{1,2},?\s+\d{4}[,\s]+\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?\b/iu',
        '/\b\d{1,2}\s+' . $month . '\.?\s+\d{4}[,\s]+\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?\b/iu',
        '/\b\d{4}[-\/.]\d{1,2}[-\/.]\d{1,2}[,\s]+\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?\b/u',
        '/\b\d{1,2}[-\/.]\d{1,2}[-\/.]\d{2,4}[,\s]+\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?\b/u'
    ];

    $endIndex = $endIndex ?? count($lines);
    for ($index = $startIndex; $index < $endIndex; $index++) {
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $lines[$index], $match, PREG_OFFSET_CAPTURE)) {
                $value = trim($match[0][0]);
                $timestamp = strtotime($value);
                return [
                    "raw" => $value,
                    "datetime" => $timestamp === false
                        ? null
                        : date("Y-m-d H:i:s", $timestamp),
                    "line_index" => $index,
                    "offset" => $match[0][1]
                ];
            }
        }
    }

    return null;
}

function extractGcashReceiptData($text)
{
    $lines = getReceiptOcrLines((string) $text);
    $data = [
        "sender_name" => null,
        "sender_gcash_number" => null,
        "amount" => null,
        "reference_number" => null,
        "reference_number_raw" => null,
        "transaction_datetime" => null,
        "transaction_datetime_raw" => null
    ];

    $phoneLineIndex = null;
    $phoneMatch = null;
    foreach ($lines as $index => $line) {
        if (!preg_match(
            '/(?<!\d)(?:\+?63[\s().-]*9|09)(?:[\s().-]*\d){9}(?![\s().-]*\d)/u',
            $line,
            $phoneMatch,
            PREG_OFFSET_CAPTURE
        )) {
            continue;
        }

        $phone = trim($phoneMatch[0][0], " \t\n\r\0\x0B.,;");
        $digits = preg_replace('/\D+/', '', $phone);
        if (
            !preg_match('/^(?:09\d{9}|639\d{9})$/', $digits)
        ) {
            $phoneMatch = null;
            continue;
        }

        $data["sender_gcash_number"] = $phone;
        $phoneLineIndex = $index;
        break;
    }

    if ($phoneLineIndex !== null && $phoneMatch !== null) {
        $sameLineName = trim(substr(
            $lines[$phoneLineIndex],
            0,
            $phoneMatch[0][1]
        ), " \t\n\r\0\x0B|:-");
        $nameCandidates = [];
        if ($sameLineName !== "") {
            $nameCandidates[] = $sameLineName;
        }

        for ($index = $phoneLineIndex - 1; $index >= max(0, $phoneLineIndex - 3); $index--) {
            $nameCandidates[] = trim($lines[$index], " \t\n\r\0\x0B|:");
        }

        foreach ($nameCandidates as $candidate) {
            if (
                preg_match('/\p{L}/u', $candidate) &&
                !preg_match('/\d/u', $candidate) &&
                preg_match('/^[\p{L}\p{M}\s\p{P}\p{S}]+$/u', $candidate) &&
                !preg_match('/^(?:express\s+send|payment|sent\s+via\s+gcash|gcash)$/iu', $candidate)
            ) {
                $data["sender_name"] = $candidate;
                break;
            }
        }
    }

    $amountLabels = [
        '/\btotal\s+amount\s+sent\b/iu',
        '/\bamount\s+sent\b/iu',
        '/\bamount\b/iu'
    ];
    $amountPattern = '/(?:₱|PHP|P)?\s*((?:(?:\d{1,3}(?:,\d{3})+)|\d+)(?:\.\d{1,2})?)/iu';
    foreach ($amountLabels as $labelPattern) {
        foreach ($lines as $index => $line) {
            if (!preg_match($labelPattern, $line, $labelMatch, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $valueText = trim(substr(
                $line,
                $labelMatch[0][1] + strlen($labelMatch[0][0])
            ), " \t\n\r\0\x0B:：#-|");
            if (
                $valueText === "" &&
                isset($lines[$index + 1])
            ) {
                $valueText = $lines[$index + 1];
            }

            if (preg_match($amountPattern, $valueText, $amountMatch)) {
                $amount = (float) str_replace(",", "", $amountMatch[1]);
                if ($amount > 0 && $amount <= 99999999.99) {
                    $data["amount"] = number_format($amount, 2, ".", "");
                    break 2;
                }
            }
        }
    }

    $referenceLabelPattern = '/\bref(?:erence)?\s*(?:no\.?|number)(?=\s|[:#-]|$)/iu';
    $referenceLineIndex = null;
    foreach ($lines as $index => $line) {
        if (!preg_match(
            $referenceLabelPattern,
            $line,
            $labelMatch,
            PREG_OFFSET_CAPTURE
        )) {
            continue;
        }

        $referenceLineIndex = $index;
        $valueText = trim(substr(
            $line,
            $labelMatch[0][1] + strlen($labelMatch[0][0])
        ), " \t\n\r\0\x0B:：#-|");
        if ($valueText === "" && isset($lines[$index + 1])) {
            $valueText = $lines[$index + 1];
        }

        $dateInValue = findReceiptDateTime([$valueText]);
        if ($dateInValue !== null) {
            $valueText = substr($valueText, 0, $dateInValue["offset"]);
        }

        $valueText = preg_replace('/\b(?:QRPH|Invoice)\b.*$/iu', "", $valueText);
        $valueText = trim($valueText, " \t\n\r\0\x0B:：#-|,;");
        if (
            $valueText !== "" &&
            preg_match('/^[\p{L}\p{N}\s-]{5,100}$/u', $valueText) &&
            preg_match('/\d/u', $valueText)
        ) {
            $data["reference_number_raw"] = $valueText;
            $data["reference_number"] = strtoupper(
                preg_replace('/\s+/u', '', $valueText)
            );
        }
        break;
    }

    if ($referenceLineIndex !== null) {
        $dateStart = max(0, $referenceLineIndex - 1);
        $dateEnd = min(count($lines), $referenceLineIndex + 4);
        $date = findReceiptDateTime($lines, $dateStart, $dateEnd);
    } else {
        $date = null;
    }

    if ($date !== null) {
        $data["transaction_datetime_raw"] = $date["raw"];
        $data["transaction_datetime"] = $date["datetime"];
    }

    $hasGcashReceiptLabel = preg_match(
        '/\b(?:gcash|express\s+send)\b/iu',
        implode("\n", $lines)
    ) === 1;
    $isReceipt = $hasGcashReceiptLabel
        && $data["amount"] !== null
        && $data["reference_number"] !== null;

    return [
        "is_gcash_receipt" => $isReceipt,
        "data" => $data
    ];
}

// Accept JSON or regular POST data.
student_start_session();
$input = json_decode(file_get_contents("php://input"), true);

$filename = null;

if (is_array($input) && isset($input["filename"])) {
    $filename = $input["filename"];
} elseif (isset($_POST["filename"])) {
    $filename = $_POST["filename"];
}

if (!is_string($filename) || trim($filename) === "") {
    http_response_code(400);
    respond(false, "Filename is required.");
}

$normalizedFilename = ocr_normalize_report_card_filename($filename);
if ($normalizedFilename === null) {
    http_response_code(400);
    respond(false, "Invalid filename.");
}
$filename = $normalizedFilename;

$upload = ocr_get_session_upload($filename, $conn);
if ($upload === null) {
    http_response_code(404);
    respond(false, "Uploaded image was not found or has expired.");
}
ocr_rebind_durable_upload_session(
    $conn,
    ocr_session_owner_hash(),
    ocr_session_owner_hash(session_id())
);
session_write_close();
$conn->close();
$reference = (string)$upload["reference"];
if (supabase_storage_parse_reference($reference) === null
    || $reference !== ocr_expected_report_card_reference($filename)) {
    respond(false, "Uploaded image reference is invalid.");
}

// Locate the existing Node.js OCR bridge.
$scriptPath = realpath(
    __DIR__ . DIRECTORY_SEPARATOR . "run_ocr.mjs"
);

if ($scriptPath === false || !is_file($scriptPath)) {
    respond(false, "OCR script is unavailable.");
}

try {
    $proxyConfiguration = gemini_ocr_proxy_configuration(
        getenv("GEMINI_OCR_PROXY_URL"),
        getenv("GEMINI_OCR_PROXY_SECRET")
    );
} catch (InvalidArgumentException $exception) {
    http_response_code(503);
    respond(false, "OCR service is not configured. Please contact support.");
}
$usingVercelOcrProxy = $proxyConfiguration !== null;
$realImagePath = null;
$signedImageUrl = null;

if ($usingVercelOcrProxy) {
    try {
        $signedImageUrl = supabase_storage_create_signed_url($reference, 180);
    } catch (Throwable $exception) {
        error_log("OCR signed image reference creation failed: " . get_class($exception));
        http_response_code(503);
        respond(false, "Uploaded image could not be securely retrieved.");
    }
} else {
    try {
        $realImagePath = supabase_storage_download_to_temp_file(
            $reference,
            "." . strtolower(pathinfo($filename, PATHINFO_EXTENSION))
        );
        $ocrTempFiles[] = $realImagePath;
    } catch (Throwable $exception) {
        error_log("OCR source retrieval failed: " . get_class($exception));
        respond(false, "Uploaded image could not be retrieved.");
    }
}

$apiKey = null;
if (!$usingVercelOcrProxy) {
    $apiKey = gemini_load_api_key();
    if ($apiKey === null) {
        http_response_code(503);
        respond(false, "OCR service is not configured. Please contact support.");
    }
}

$nodeExecutable = getenv("NODE_BINARY");
if (!is_string($nodeExecutable) || trim($nodeExecutable) === "") {
    $nodeExecutable = "node";
}

// Preserve the process environment and pass the API key only to the Node child.
$environment = getenv();

if (!is_array($environment)) {
    respond(false, "OCR service could not be started.");
}

unset(
    $environment["PADDLEOCR_ACCESS_TOKEN"],
    $environment["PADDLEOCR_BASE_URL"],
    $environment["GEMINI_CONNECTIVITY_TEST_SECRET"],
    $environment["GEMINI_OCR_IMAGE_URL"],
    $environment["GEMINI_OCR_PROXY_URL"],
    $environment["GEMINI_OCR_PROXY_SECRET"]
);
if ($usingVercelOcrProxy) {
    unset($environment["GEMINI_API_KEY"]);
    $environment["GEMINI_OCR_PROXY_URL"] = $proxyConfiguration["url"];
    $environment["GEMINI_OCR_PROXY_SECRET"] = $proxyConfiguration["secret"];
    $environment["GEMINI_OCR_IMAGE_URL"] = $signedImageUrl;
} else {
    $environment = gemini_child_process_environment($environment, $apiKey);
}

// Execute Node.js without passing the secret in the command string.
$command = [
    $nodeExecutable,
    $scriptPath
];
if (!$usingVercelOcrProxy) {
    $command[] = $realImagePath;
}

$requestId = bin2hex(random_bytes(8));
$execution = paddleocr_execute_node_process(
    $command,
    $environment,
    dirname($scriptPath),
    90
);
unset($environment["GEMINI_OCR_IMAGE_URL"]);

$evaluation = paddleocr_evaluate_node_process($execution);
if (!$evaluation["success"]) {
    $category = $evaluation["category"];
    if (($execution["timed_out"] ?? false) === true) {
        $stage = "process_timeout";
    } elseif (($execution["started"] ?? false) !== true
        || $category === "process_start_failed") {
        $stage = "process_start";
    } elseif (in_array($category, [
        "stderr_capture_failed",
        "stdout_read_failed",
        "stdout_too_large",
        "process_status_failed",
        "process_io_failed"
    ], true)) {
        $stage = "process_capture";
    } elseif (in_array($category, [
        "authentication_error",
        "api_key_missing",
        "configuration_error",
        "invalid_request",
        "unsupported_image_format",
        "job_failed",
        "network_error",
        "provider_error",
        "rate_limited",
        "upstream_api_error",
        "upstream_timeout",
        "invalid_provider_response"
    ], true)) {
        $stage = "upstream_request";
    } elseif ($category === "sdk_initialization_failed") {
        $stage = "sdk_initialization";
    } else {
        $stage = "result_validation";
    }
    $exitCode = $execution["exit_code"] ?? null;
    $exitCodeLabel = is_int($exitCode) ? (string)$exitCode : "unknown";
    $stdoutBytes = is_int($execution["stdout_bytes"] ?? null)
        ? $execution["stdout_bytes"]
        : 0;
    $httpStatus = $evaluation["http_status"] ?? null;
    $providerCode = $evaluation["provider_code"] ?? null;
    $providerStatus = $evaluation["provider_status"] ?? null;
    $providerReason = paddleocr_safe_provider_reason(
        $evaluation["provider_reason"] ?? null
    );
    $proxyErrorMessage = paddleocr_safe_proxy_error_message(
        $evaluation["proxy_error_message"] ?? null
    );
    if (!$usingVercelOcrProxy) {
        ocr_geoip_diagnostic_for_provider_failure(
            $requestId,
            $httpStatus,
            $providerStatus,
            $providerReason
        );
    }
    $networkCode = $evaluation["network_code"] ?? null;
    $timeoutKind = paddleocr_safe_timeout_kind(
        $evaluation["timeout_kind"] ?? null
    );
    $requestPhase = $evaluation["request_phase"] ?? null;
    $retryCount = $evaluation["retry_count"] ?? null;
    error_log(
        "Gemini OCR failure request_id=" . $requestId
        . " stage=" . $stage
        . " exit_code=" . $exitCodeLabel
        . " stdout_bytes=" . $stdoutBytes
        . " category=" . $category
        . " http_status=" . (is_int($httpStatus) ? (string)$httpStatus : "none")
        . " provider_code=" . (is_int($providerCode) ? (string)$providerCode : "none")
        . " provider_status=" . (is_string($providerStatus) ? $providerStatus : "none")
        . " provider_reason=" . ($providerReason ?? "none")
        . " proxy_error_message=" . ($proxyErrorMessage ?? "none")
        . " provider_route=" . ($usingVercelOcrProxy ? "vercel_proxy" : "render_direct")
        . " network_code=" . (is_string($networkCode) ? $networkCode : "none")
        . " network_error_name=" . ($evaluation["network_error_name"] ?? "none")
        . " network_error_code=" . ($evaluation["network_error_code"] ?? "none")
        . " network_error_message=" . ($evaluation["network_error_message"] ?? "none")
        . " network_cause_name=" . ($evaluation["network_cause_name"] ?? "none")
        . " network_cause_code=" . ($evaluation["network_cause_code"] ?? "none")
        . " network_cause_message=" . ($evaluation["network_cause_message"] ?? "none")
        . " timeout_kind=" . ($timeoutKind ?? "none")
        . " request_phase=" . (is_string($requestPhase) ? $requestPhase : "none")
        . " retry_count=" . (is_int($retryCount) ? (string)$retryCount : "none")
    );
    if (in_array($category, ["process_timeout", "upstream_timeout"], true)) {
        http_response_code(504);
    } elseif (in_array($category, [
        "api_key_missing",
        "configuration_error",
        "rate_limited"
    ], true)) {
        http_response_code(503);
    } elseif (in_array($category, ["invalid_request", "unsupported_image_format"], true)) {
        http_response_code(400);
    } else {
        http_response_code(502);
    }
    respond(
        false,
        paddleocr_public_error_message($category),
        ["request_id" => $requestId]
    );
}
$result = $evaluation["payload"];

// Return the extracted OCR text to the frontend.

$text = $result["text"] ?? "";

// Identify the document using OCR text.
// This is screening only, not proof of authenticity.
$plainText = html_entity_decode(
    strip_tags($text),
    ENT_QUOTES | ENT_HTML5,
    "UTF-8"
);

$normalizedText = strtolower(
    preg_replace('/\s+/u', ' ', trim($plainText)) ?? $plainText
);

$receiptExtraction = extractGcashReceiptData($text);
$documentType = "unknown";
$hasStrongBirthIndicator =
    strpos($normalizedText, "national statistic") !== false ||
    strpos($normalizedText, "philippine statistic") !== false;
$hasFallbackBirthIndicator =
    strpos($normalizedText, "certificate of live birth") !== false ||
    strpos($normalizedText, "birth certificate") !== false;
$hasGoodMoralTitle =
    strpos($normalizedText, "certificate of good moral") !== false;

if (
    $hasStrongBirthIndicator ||
    $hasFallbackBirthIndicator
) {
    $documentType = "birth_certificate";
} elseif (
    $hasGoodMoralTitle
) {
    $documentType = "good_moral";
} elseif (
    strpos($normalizedText, "report on rating") !== false ||
    strpos($normalizedText, "general average") !== false ||
    strpos($normalizedText, "school year") !== false ||
    strpos($normalizedText, "learner reference number") !== false
) {
    $documentType = "report_card";
}
if ($receiptExtraction["is_gcash_receipt"]) {
    $documentType = "gcash_receipt";
}

$verification = [
    "birth_certificate" => null,
    "good_moral" => null
];
if ($documentType === "birth_certificate") {
    $keywordStatus = $hasStrongBirthIndicator
        ? "Passed"
        : ($hasFallbackBirthIndicator ? "Needs Review" : "Failed");
    $verification["birth_certificate"] = [
        "status" => $keywordStatus === "Passed" ? "Needs Review" : $keywordStatus,
        "keyword_status" => $keywordStatus,
        "name_match_status" => "Needs Review",
        "message" => $keywordStatus === "Passed"
            ? "Strong birth-certificate wording detected; compare the student name with the report card."
            : ($keywordStatus === "Needs Review"
                ? "Only a fallback birth-certificate title was detected; staff review is needed."
                : "Birth-certificate wording was not detected.")
    ];
}
if ($documentType === "good_moral") {
    $verification["good_moral"] = [
        "status" => $hasGoodMoralTitle ? "Passed" : "Needs Review",
        "message" => $hasGoodMoralTitle
            ? "Good Moral certificate title detected. Staff must still review the document."
            : "Good Moral certificate title was not detected; staff review is needed."
    ];
}

// Default to null when a field cannot be extracted reliably.
$extractedData = [
    "first_name" => null,
    "middle_name" => null,
    "last_name" => null,
    "suffix" => null,
    "date_of_birth" => null,
    "sex" => null,
    "lrn" => null,
    "father_name" => null,
    "mother_maiden_name" => null,
    "average_grade" => null,
    "sender_name" => $receiptExtraction["data"]["sender_name"],
    "sender_gcash_number" => $receiptExtraction["data"]["sender_gcash_number"],
    "amount" => $receiptExtraction["data"]["amount"],
    "reference_number" => $receiptExtraction["data"]["reference_number"],
    "reference_number_raw" => $receiptExtraction["data"]["reference_number_raw"],
    "transaction_datetime" => $receiptExtraction["data"]["transaction_datetime"],
    "transaction_datetime_raw" => $receiptExtraction["data"]["transaction_datetime_raw"]
];

$ocrRows = getOcrTableRows($text);
$requiresReview = true;

if ($documentType === "birth_certificate") {
    extractSegmentedOcrName($ocrRows, $extractedData);

    foreach ([
        "first_name" => '/\bfirst(?:\s+name)?\b/iu',
        "middle_name" => '/\bmiddle(?:\s+name)?\b/iu',
        "last_name" => '/\blast(?:\s+name)?\b/iu'
    ] as $field => $pattern) {
        if ($extractedData[$field] === null) {
            $extractedData[$field] = getOcrName(
                getOcrFieldValue($ocrRows, $pattern)
            );
        }
    }

    $birthLrn = getOcrFieldValue(
        $ocrRows,
        '/(?:learner\s+reference\s+(?:number|no\.?)|L\s*\.?\s*R\s*\.?\s*N\.?(?!\p{L}))/iu'
    );
    if (is_string($birthLrn) && preg_match('/^\s*(\d{12})\s*$/', $birthLrn, $lrnMatch)) {
        $extractedData["lrn"] = $lrnMatch[1];
    }

    $extractedData["father_name"] = getOcrName(
        getOcrFieldValue(
            $ocrRows,
            '/(?:father(?:\'s)?\s+name|name\s+of\s+father)/iu'
        )
    );
    $extractedData["mother_maiden_name"] = getOcrName(
        getOcrFieldValue(
            $ocrRows,
            '/(?:mother(?:\'s)?\s+maiden\s+name|maiden\s+name\s+of\s+mother)/iu'
        )
    );

    // Parse name cells from the OCR HTML table.
    libxml_use_internal_errors(true);

    $dom = new DOMDocument();

    if ($dom->loadHTML('<?xml encoding="UTF-8">' . $text)) {
        $rows = $dom->getElementsByTagName("tr");

        for ($i = 0; $i < $rows->length - 1; $i++) {
            $rowText = strtolower(
                preg_replace(
                    '/\s+/',
                    ' ',
                    trim($rows->item($i)->textContent)
                )
            );

            if (
                strpos($rowText, "1. name") !== false &&
                strpos($rowText, "first") !== false &&
                strpos($rowText, "middle") !== false &&
                strpos($rowText, "last") !== false
            ) {
                $nextRow = $rows->item($i + 1);
                $cells = $nextRow->getElementsByTagName("td");

                if ($cells->length >= 3) {
                    $extractedData["first_name"] =
                        getOcrName(trim($cells->item(0)->textContent))
                        ?? $extractedData["first_name"];

                    $extractedData["middle_name"] =
                        getOcrName(trim($cells->item(1)->textContent))
                        ?? $extractedData["middle_name"];

                    $extractedData["last_name"] =
                        getOcrName(trim($cells->item(2)->textContent))
                        ?? $extractedData["last_name"];

                    if ($cells->length >= 4) {
                        $extractedData["suffix"] =
                            normalizeOcrSuffix($cells->item(3)->textContent);
                    }
                }

                break;
            }
        }
    }

    if ($extractedData["suffix"] === null) {
        $extractedData["suffix"] = normalizeOcrSuffix(
            getOcrFieldValue(
                $ocrRows,
                '/(?:suffix|extension(?:\s+name)?)/iu'
            )
        );
    }

    libxml_clear_errors();

    // Extract a date from the birth-date table cell.
    $dateFound = false;

    if (isset($dom) && $dom instanceof DOMDocument) {
        $xpath = new DOMXPath($dom);

        $rows = $xpath->query("//tr");

        foreach ($rows as $row) {
            $rowText = preg_replace(
                '/\s+/',
                ' ',
                trim($row->textContent)
            );

            if (
                preg_match(
                    '/DATE OF BIRTH/i',
                    $rowText
                )
            ) {
                // Check this row and the following rows because
                // the OCR output may place the date in a nearby cell.
                $candidateRows = [$row];

                $next = $row->nextSibling;

                while ($next !== null) {
                    if (
                        $next instanceof DOMElement &&
                        strtolower($next->tagName) === "tr"
                    ) {
                        $candidateRows[] = $next;
                        break;
                    }

                    $next = $next->nextSibling;
                }

                foreach ($candidateRows as $candidateRow) {
                    $candidateText = html_entity_decode(
                        $candidateRow->textContent,
                        ENT_QUOTES | ENT_HTML5,
                        "UTF-8"
                    );

                    if (
                        preg_match(
                            '/\b(\d{1,2}\s+(?:January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{4})\b/i',
                            $candidateText,
                            $dateMatch
                        )
                    ) {
                        $date = DateTime::createFromFormat(
                            '!j F Y',
                            $dateMatch[1]
                        );

                        if (
                            $date !== false &&
                            $date->format('j F Y') === $dateMatch[1]
                        ) {
                            $extractedData["date_of_birth"] =
                                $date->format("Y-m-d");

                            $dateFound = true;
                            break 2;
                        }
                    }
                }
            }
        }
    }

    if (!$dateFound) {
        $dateText = getOcrFieldValue(
            $ocrRows,
            '/date\s+of\s+birth/iu'
        );
        if (is_string($dateText)) {
            foreach ([
                '!j F Y',
                '!F j, Y',
                '!Y-m-d'
            ] as $dateFormat) {
                $date = DateTime::createFromFormat($dateFormat, trim($dateText));
                $errors = DateTime::getLastErrors();
                if (
                    $date !== false &&
                    ($errors === false || ($errors["warning_count"] === 0 && $errors["error_count"] === 0))
                ) {
                    $extractedData["date_of_birth"] = $date->format("Y-m-d");
                    $dateFound = true;
                    break;
                }
            }
        }

        if (!$dateFound) {
            $extractedData["date_of_birth"] = null;
        }
    }
}


if ($documentType === "report_card") {
    extractSegmentedOcrName($ocrRows, $extractedData);

    foreach ([
        "first_name" => '/\bfirst(?:\s+name)?\b/iu',
        "middle_name" => '/\bmiddle(?:\s+name)?\b/iu',
        "last_name" => '/\blast(?:\s+name)?\b/iu'
    ] as $field => $pattern) {
        if ($extractedData[$field] === null) {
            $extractedData[$field] = getOcrName(
                getOcrFieldValue($ocrRows, $pattern)
            );
        }
    }

    $reportCardLrn = getOcrFieldValue(
        $ocrRows,
        '/(?:learner\s+reference\s+(?:number|no\.?)|L\s*\.?\s*R\s*\.?\s*N\.?(?!\p{L}))/iu'
    );
    if (
        is_string($reportCardLrn) &&
        ($normalizedLrn = normalizeOcrLrn($reportCardLrn)) !== null
    ) {
        $extractedData["lrn"] = $normalizedLrn;
    }

    $extractedData["suffix"] = normalizeOcrSuffix(
        getOcrFieldValue(
            $ocrRows,
            '/(?:suffix|extension(?:\s+name)?)/iu'
        )
    );

    libxml_use_internal_errors(true);

    /*
     * Extract a valid average from a semester's HTML section.
     * Only use a row explicitly labeled General Average or Average Grade.
     */
    $extractSemesterAverage = function ($sectionHtml) {
        $sectionHtml = preg_replace_callback(
            '/^\s*\|(.+)\|\s*$/m',
            function ($matches) {
                $cells = array_map(
                    "trim",
                    explode("|", trim($matches[1]))
                );

                $isSeparator = count($cells) > 0;

                foreach ($cells as $cell) {
                    if (!preg_match('/^:?-{3,}:?$/', $cell)) {
                        $isSeparator = false;
                        break;
                    }
                }

                if ($isSeparator) {
                    return "";
                }

                $row = "<tr>";

                foreach ($cells as $cell) {
                    $cell = preg_replace('/\*\*|__|~~|`/', "", $cell);
                    $row .= "<td>"
                        . htmlspecialchars(
                            $cell,
                            ENT_QUOTES | ENT_SUBSTITUTE,
                            "UTF-8"
                        )
                        . "</td>";
                }

                return $row . "</tr>";
            },
            $sectionHtml
        );

        $dom = new DOMDocument();

        if (!$dom->loadHTML('<?xml encoding="UTF-8">' . $sectionHtml)) {
            libxml_clear_errors();
            return null;
        }

        $xpath = new DOMXPath($dom);
        $rows = $xpath->query("//tr");

        foreach ($rows as $row) {
            $cells = $xpath->query("./td | ./th", $row);

            if ($cells->length === 0) {
                continue;
            }

            foreach ($cells as $index => $cell) {
                $label = trim(
                    preg_replace('/\s+/', ' ', $cell->textContent)
                );

                if (
                    !preg_match(
                        '/\bgeneral\s+average\b|\baverage\s+grade\b/i',
                        $label
                    )
                ) {
                    continue;
                }

                // Case 1: The average is in a cell after the label.
                for ($j = $index + 1; $j < $cells->length; $j++) {
                    $value = trim($cells->item($j)->textContent);

                    if (
                        preg_match(
                            '/^\s*(100(?:\.0+)?|(?:[1-9]?\d)(?:\.\d+)?)\s*$/',
                            $value,
                            $gradeMatch
                        )
                    ) {
                        $grade = (float) $gradeMatch[1];

                        if ($grade >= 0 && $grade <= 100) {
                            return $gradeMatch[1];
                        }
                    }
                }

                // Case 2: The label and number are in the same cell.
                if (
                    preg_match(
                        '/(?:general\s+average|average\s+grade)[^0-9]{0,40}(100(?:\.0+)?|(?:[1-9]?\d)(?:\.\d+)?)/i',
                        $label,
                        $gradeMatch
                    )
                ) {
                    $grade = (float) $gradeMatch[1];

                    if ($grade >= 0 && $grade <= 100) {
                        return $gradeMatch[1];
                    }
                }
            }
        }

        libxml_clear_errors();
        return null;
    };

    $firstSemesterAverage = null;
    $secondSemesterAverage = null;

    /*
     * Separate the OCR output using its semester headings.
     * The average must be extracted from the matching semester section.
     */
    preg_match_all(
        '/(?:<div\b[^>]*>\s*)?(First|Second)\s+Semester(?:\s*<\/div>)?/i',
        $text,
        $semesterMatches,
        PREG_OFFSET_CAPTURE | PREG_SET_ORDER
    );

    $headingCount = count($semesterMatches);

    for ($i = 0; $i < $headingCount; $i++) {
        $semesterName = strtolower($semesterMatches[$i][1][0]);

        $sectionStart =
            $semesterMatches[$i][0][1] +
            strlen($semesterMatches[$i][0][0]);

        $sectionEnd = ($i + 1 < $headingCount)
            ? $semesterMatches[$i + 1][0][1]
            : strlen($text);

        $sectionHtml = substr(
            $text,
            $sectionStart,
            $sectionEnd - $sectionStart
        );

        $average = $extractSemesterAverage($sectionHtml);

        if ($semesterName === "first" && $firstSemesterAverage === null) {
            $firstSemesterAverage = $average;
        } elseif (
            $semesterName === "second" &&
            $secondSemesterAverage === null
        ) {
            $secondSemesterAverage = $average;
        }
    }

    if ($extractedData["lrn"] === null) {
        $labeledLrnPattern =
            '/(?:learner\s+reference\s+(?:number|no\.?)|L\s*\.?\s*R\s*\.?\s*N\.?(?!\p{L}))\s*[:#-]?\s*((?:\d[\s-]*){12})/iu';
        if (
            preg_match($labeledLrnPattern, $plainText, $lrnMatch) &&
            ($normalizedLrn = normalizeOcrLrn($lrnMatch[1])) !== null
        ) {
            $extractedData["lrn"] = $normalizedLrn;
        }
    }


    /*
     * If the OCR output has no semester headings,
     * try extracting an explicitly labeled average from the full document.
     */
    if ($headingCount === 0) {
        $firstSemesterAverage = $extractSemesterAverage($text);
    }

    // Prefer the Second Semester; otherwise fall back to the First.
    if ($secondSemesterAverage !== null) {
        $extractedData["average_grade"] = $secondSemesterAverage;
    } elseif ($firstSemesterAverage !== null) {
        $extractedData["average_grade"] = $firstSemesterAverage;
    } else {
        $extractedData["average_grade"] = null;
    }

    $extractedData = gemini_merge_report_card_fields(
        $extractedData,
        is_array($result["structured_data"] ?? null)
            ? $result["structured_data"]
            : []
    );

    libxml_clear_errors();
}



/*
 * Finalize the OCR result.
 * This endpoint identifies the likely document type and extracts
 * candidate fields; staff review is still required.
 */

respond(true, "OCR completed successfully.", [
    "document_type" => $documentType,
    "extracted_data" => $extractedData,
    "average" => $extractedData["average_grade"],
    "receipt_data" => $receiptExtraction["data"],
    "requires_review" => $requiresReview,
    "verification" => $verification,
    "text" => $text,
    "pages" => $result["pages"] ?? []
]);
