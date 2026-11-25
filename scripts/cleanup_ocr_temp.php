<?php

require_once __DIR__ . "/../config/supabase_storage.php";

const OCR_TEMP_CLEANUP_BUCKET = "ocr-temp";
const OCR_TEMP_CLEANUP_PREFIX = "pending/";
const OCR_TEMP_CLEANUP_RETENTION_SECONDS = 86400;
const OCR_TEMP_CLEANUP_PAGE_SIZE = 100;

final class OcrTempCleanupException extends RuntimeException
{
    public string $category;
    public int $eligibleCount;
    public int $deletedCount;

    public function __construct(
        string $category,
        int $eligibleCount = 0,
        int $deletedCount = 0
    ) {
        parent::__construct($category);
        $this->category = $category;
        $this->eligibleCount = $eligibleCount;
        $this->deletedCount = $deletedCount;
    }
}

function ocr_temp_cleanup_parse_timestamp(mixed $timestamp): ?DateTimeImmutable
{
    if (!is_string($timestamp)
        || preg_match(
            '/\A(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})\z/',
            $timestamp,
            $matches
        ) !== 1) {
        return null;
    }

    $fraction = str_pad($matches[2] ?? "", 6, "0");
    $timezone = $matches[3] === "Z" ? "+00:00" : $matches[3];
    $normalized = $matches[1] . "." . $fraction . $timezone;
    $parsed = DateTimeImmutable::createFromFormat(
        "!Y-m-d\TH:i:s.uP",
        $normalized
    );
    $errors = DateTimeImmutable::getLastErrors();
    if ($parsed === false
        || ($errors !== false
            && ($errors["warning_count"] > 0 || $errors["error_count"] > 0))) {
        return null;
    }

    return $parsed->setTimezone(new DateTimeZone("UTC"));
}

function ocr_temp_cleanup_object_path(mixed $name): ?string
{
    if (!is_string($name) || $name === "") {
        return null;
    }

    if (strpos($name, OCR_TEMP_CLEANUP_PREFIX) === 0) {
        $name = substr($name, strlen(OCR_TEMP_CLEANUP_PREFIX));
    }
    if (strpos($name, "/") !== false
        || preg_match('/\Areport_[a-f0-9]{32}\.(jpg|png)\z/i', $name) !== 1) {
        return null;
    }

    return OCR_TEMP_CLEANUP_PREFIX . $name;
}

function ocr_temp_cleanup_is_list(array $items): bool
{
    $index = 0;
    foreach ($items as $key => $_item) {
        if ($key !== $index) {
            return false;
        }
        $index++;
    }
    return true;
}

function ocr_temp_cleanup_error_category(Throwable $exception, string $fallback): string
{
    if ($exception instanceof OcrTempCleanupException) {
        return $exception->category;
    }
    if ($exception instanceof SupabaseStorageHttpException) {
        $diagnosticCode = $exception->diagnosticCode;
        if (preg_match('/\A[a-z0-9_]+\z/', $diagnosticCode) !== 1) {
            $diagnosticCode = "unclassified_storage_error";
        }
        return "storage_http_" . $exception->httpStatus . "_" . $diagnosticCode;
    }
    if ($exception instanceof SupabaseStorageException) {
        $diagnosticCode = $exception->diagnosticCode;
        if (preg_match('/\A[a-z0-9_]+\z/', $diagnosticCode) === 1) {
            return "storage_" . $diagnosticCode;
        }
    }

    return $fallback;
}

function ocr_temp_cleanup_list_storage_page(
    array $configuration,
    string $prefix,
    int $limit,
    int $offset
): array {
    if ($prefix !== OCR_TEMP_CLEANUP_PREFIX || $limit < 1 || $offset < 0) {
        throw new OcrTempCleanupException("invalid_list_request");
    }

    $url = $configuration["url"] . "/storage/v1/object/list/"
        . rawurlencode(OCR_TEMP_CLEANUP_BUCKET);
    $requestBody = json_encode([
        "prefix" => OCR_TEMP_CLEANUP_PREFIX,
        "limit" => $limit,
        "offset" => $offset,
        "sortBy" => [
            "column" => "created_at",
            "order" => "asc"
        ]
    ], JSON_THROW_ON_ERROR);
    $headers = array_merge(
        $configuration["auth_headers"],
        ["Accept: application/json", "Content-Type: application/json"]
    );
    $curl = curl_init($url);
    if ($curl === false) {
        throw new OcrTempCleanupException("storage_list_initialization_failed");
    }

    $options = [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $requestBody,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS
    ];
    if (!curl_setopt_array($curl, $options)) {
        curl_close($curl);
        throw new OcrTempCleanupException("storage_list_configuration_failed");
    }

    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlErrorNumber = curl_errno($curl);
    curl_close($curl);

    if (!is_string($response) || $curlErrorNumber !== 0) {
        throw new OcrTempCleanupException("storage_list_transport_failed");
    }
    if ($status !== 200) {
        $diagnostic = supabase_storage_error_diagnostic($response);
        throw new OcrTempCleanupException(
            "storage_http_" . $status . "_" . $diagnostic["code"]
        );
    }

    try {
        $items = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        throw new OcrTempCleanupException("storage_list_invalid_json");
    }
    if (!is_array($items) || !ocr_temp_cleanup_is_list($items)) {
        throw new OcrTempCleanupException("storage_list_invalid_response");
    }

    return $items;
}

function ocr_temp_cleanup_delete_storage_object(string $objectPath): void
{
    if (ocr_temp_cleanup_object_path($objectPath) !== $objectPath) {
        throw new OcrTempCleanupException("invalid_object_path");
    }

    $reference = supabase_storage_reference(
        OCR_TEMP_CLEANUP_BUCKET,
        $objectPath
    );
    try {
        supabase_storage_delete($reference);
    } catch (Throwable $exception) {
        throw new OcrTempCleanupException(
            ocr_temp_cleanup_error_category($exception, "storage_delete_failed")
        );
    }
}

function ocr_temp_cleanup_run(
    callable $listPage,
    callable $deleteObject,
    bool $deleteEnabled,
    DateTimeImmutable $now,
    int $pageSize = OCR_TEMP_CLEANUP_PAGE_SIZE
): array {
    if ($pageSize < 1) {
        throw new InvalidArgumentException("The Storage page size must be positive.");
    }

    $cutoff = $now->setTimezone(new DateTimeZone("UTC"))
        ->modify("-" . OCR_TEMP_CLEANUP_RETENTION_SECONDS . " seconds");
    $eligiblePaths = [];
    $rejectedCount = 0;
    $offset = 0;

    while (true) {
        try {
            $items = $listPage(OCR_TEMP_CLEANUP_PREFIX, $pageSize, $offset);
        } catch (Throwable $exception) {
            throw new OcrTempCleanupException(
                ocr_temp_cleanup_error_category($exception, "storage_list_failed")
            );
        }
        if (!is_array($items)
            || !ocr_temp_cleanup_is_list($items)
            || count($items) > $pageSize) {
            throw new OcrTempCleanupException("storage_list_invalid_response");
        }

        foreach ($items as $item) {
            if (!is_array($item)) {
                $rejectedCount++;
                continue;
            }

            $objectPath = ocr_temp_cleanup_object_path($item["name"] ?? null);
            $createdAt = ocr_temp_cleanup_parse_timestamp($item["created_at"] ?? null);
            if ($objectPath === null || $createdAt === null) {
                $rejectedCount++;
                continue;
            }
            if ($createdAt < $cutoff) {
                $eligiblePaths[$objectPath] = true;
            }
        }

        $pageCount = count($items);
        if ($pageCount === 0 || $pageCount < $pageSize) {
            break;
        }
        $offset += $pageCount;
    }

    $eligibleCount = count($eligiblePaths);
    if (!$deleteEnabled) {
        return [
            "eligible" => $eligibleCount,
            "rejected" => $rejectedCount,
            "deleted" => 0
        ];
    }

    $deletedCount = 0;
    foreach (array_keys($eligiblePaths) as $objectPath) {
        try {
            $deleteObject($objectPath);
        } catch (Throwable $exception) {
            throw new OcrTempCleanupException(
                ocr_temp_cleanup_error_category($exception, "storage_delete_failed"),
                $eligibleCount,
                $deletedCount
            );
        }
        $deletedCount++;
    }

    return [
        "eligible" => $eligibleCount,
        "rejected" => $rejectedCount,
        "deleted" => $deletedCount
    ];
}

function ocr_temp_cleanup_parse_arguments(array $arguments): bool
{
    if ($arguments === []) {
        return false;
    }
    if ($arguments === ["--delete"]) {
        return true;
    }
    throw new InvalidArgumentException("Unsupported command-line argument.");
}

function ocr_temp_cleanup_main(array $arguments): int
{
    try {
        $deleteEnabled = ocr_temp_cleanup_parse_arguments($arguments);
    } catch (InvalidArgumentException $exception) {
        fwrite(STDERR, "Usage: php scripts/cleanup_ocr_temp.php [--delete]" . PHP_EOL);
        return 2;
    }

    $mode = $deleteEnabled ? "DELETE" : "DRY RUN";
    fwrite(STDOUT, "OCR temporary cleanup started (mode: " . $mode . ")." . PHP_EOL);

    try {
        $configuration = supabase_storage_configuration();
        $listPage = static function (string $prefix, int $limit, int $offset) use ($configuration): array {
            return ocr_temp_cleanup_list_storage_page(
                $configuration,
                $prefix,
                $limit,
                $offset
            );
        };
        $deleteObject = static function (string $objectPath): void {
            ocr_temp_cleanup_delete_storage_object($objectPath);
        };
        $result = ocr_temp_cleanup_run(
            $listPage,
            $deleteObject,
            $deleteEnabled,
            new DateTimeImmutable("now", new DateTimeZone("UTC"))
        );
    } catch (Throwable $exception) {
        $category = ocr_temp_cleanup_error_category($exception, "cleanup_failed");
        if ($exception instanceof OcrTempCleanupException
            && $exception->eligibleCount > 0) {
            fwrite(
                STDERR,
                "OCR temporary cleanup failed (" . $category . "); deleted "
                    . $exception->deletedCount . " of "
                    . $exception->eligibleCount
                    . " eligible object(s). No successful cleanup is reported."
                    . PHP_EOL
            );
        } else {
            fwrite(
                STDERR,
                "OCR temporary cleanup failed (" . $category
                    . "). No successful cleanup is reported." . PHP_EOL
            );
        }
        return 1;
    }

    fwrite(
        STDOUT,
        "Eligible objects older than 24 hours: " . $result["eligible"]
            . "; rejected entries: " . $result["rejected"] . "." . PHP_EOL
    );
    if ($deleteEnabled) {
        fwrite(
            STDOUT,
            "Cleanup completed; deleted " . $result["deleted"] . " object(s)."
                . PHP_EOL
        );
    } else {
        fwrite(STDOUT, "Dry run complete; no objects were deleted." . PHP_EOL);
    }

    return 0;
}

if (PHP_SAPI === "cli"
    && isset($_SERVER["SCRIPT_FILENAME"])
    && realpath($_SERVER["SCRIPT_FILENAME"]) === __FILE__) {
    exit(ocr_temp_cleanup_main(array_slice($argv, 1)));
}
