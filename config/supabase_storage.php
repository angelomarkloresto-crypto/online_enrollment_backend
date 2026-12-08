<?php

const ENROLLMENT_STORAGE_BUCKETS = [
    "student-documents",
    "donation-receipts",
    "on-site-item-images",
    "section-qr-codes",
    "ocr-temp"
];

class SupabaseStorageException extends RuntimeException
{
    public string $diagnosticCode;

    public function __construct(string $diagnosticCode, string $message)
    {
        parent::__construct($message);
        $this->diagnosticCode = $diagnosticCode;
    }
}

final class SupabaseStorageConfigurationException extends SupabaseStorageException
{
    public function __construct(string $diagnosticCode)
    {
        parent::__construct($diagnosticCode, "Supabase Storage is not configured.");
    }
}

final class SupabaseStorageHttpException extends RuntimeException
{
    public int $httpStatus;
    public string $diagnosticCode;
    public string $diagnosticMessage;

    public function __construct(int $httpStatus, string $diagnosticCode, string $diagnosticMessage)
    {
        parent::__construct("Supabase Storage returned HTTP " . $httpStatus . ".");
        $this->httpStatus = $httpStatus;
        $this->diagnosticCode = $diagnosticCode;
        $this->diagnosticMessage = $diagnosticMessage;
    }
}

function supabase_storage_auth_headers(string $key): array
{
    if (strncmp($key, "eyJ", 3) === 0) {
        return [
            "Authorization: Bearer " . $key,
            "apikey: " . $key
        ];
    }
    if (strncmp($key, "sb_secret_", 10) === 0) {
        return ["apikey: " . $key];
    }

    throw new SupabaseStorageConfigurationException("unsupported_key_format");
}

function supabase_storage_select_api_key(?string $secretKey, ?string $serviceRoleKey): string
{
    $secretKey = trim($secretKey ?? "");
    if ($secretKey !== "") {
        return $secretKey;
    }

    $serviceRoleKey = trim($serviceRoleKey ?? "");
    if ($serviceRoleKey !== "") {
        return $serviceRoleKey;
    }

    throw new SupabaseStorageConfigurationException("missing_api_key");
}

function supabase_storage_configuration(): array
{
    $url = trim((string)getenv("SUPABASE_URL"));
    $secretKey = getenv("SUPABASE_SECRET_KEY");
    $serviceRoleKey = getenv("SUPABASE_SERVICE_ROLE_KEY");
    $key = supabase_storage_select_api_key(
        $secretKey === false ? null : $secretKey,
        $serviceRoleKey === false ? null : $serviceRoleKey
    );
    $parts = parse_url($url);
    if ($url === "") {
        throw new SupabaseStorageConfigurationException("missing_project_url");
    }
    if (!is_array($parts)
        || strtolower((string)($parts["scheme"] ?? "")) !== "https"
        || empty($parts["host"]) || isset($parts["user"]) || isset($parts["pass"])
        || isset($parts["query"]) || isset($parts["fragment"])) {
        throw new SupabaseStorageConfigurationException("invalid_project_url");
    }
    if (!function_exists("curl_init")) {
        throw new SupabaseStorageConfigurationException("curl_extension_unavailable");
    }

    return [
        "url" => rtrim($url, "/"),
        "auth_headers" => supabase_storage_auth_headers($key)
    ];
}

function supabase_storage_reference(string $bucket, string $objectPath): string
{
    if (!in_array($bucket, ENROLLMENT_STORAGE_BUCKETS, true)
        || preg_match('/\A[A-Za-z0-9._\/-]{1,400}\z/', $objectPath) !== 1) {
        throw new InvalidArgumentException("Invalid Supabase Storage object reference.");
    }
    foreach (explode("/", $objectPath) as $segment) {
        if ($segment === "" || $segment === "." || $segment === "..") {
            throw new InvalidArgumentException("Invalid Supabase Storage object reference.");
        }
    }

    return "supabase://" . $bucket . "/" . $objectPath;
}

function supabase_storage_parse_reference(string $reference): ?array
{
    if (!preg_match('/\Asupabase:\/\/([a-z0-9-]+)\/(.+)\z/', $reference, $match)) {
        return null;
    }
    try {
        supabase_storage_reference($match[1], $match[2]);
    } catch (InvalidArgumentException $exception) {
        return null;
    }

    return ["bucket" => $match[1], "path" => $match[2]];
}

function supabase_storage_reference_matches_location(
    string $reference,
    string $bucket,
    string $pathPrefix
): bool {
    $parsed = supabase_storage_parse_reference($reference);
    return $parsed !== null
        && $parsed["bucket"] === $bucket
        && strpos($parsed["path"], $pathPrefix) === 0;
}

function supabase_storage_error_diagnostic(string $responseBody): array
{
    $payload = json_decode($responseBody, true);
    $upstreamCodes = [];
    $upstreamMessages = [];
    if (is_array($payload)) {
        if (is_string($payload["code"] ?? null)) {
            $upstreamCodes[] = $payload["code"];
        }
        if (is_string($payload["error"] ?? null)) {
            $upstreamCodes[] = $payload["error"];
            $upstreamMessages[] = $payload["error"];
        } elseif (is_array($payload["error"] ?? null)) {
            if (is_string($payload["error"]["code"] ?? null)) {
                $upstreamCodes[] = $payload["error"]["code"];
            }
            if (is_string($payload["error"]["message"] ?? null)) {
                $upstreamMessages[] = $payload["error"]["message"];
            }
        }
        if (is_string($payload["message"] ?? null)) {
            $upstreamMessages[] = $payload["message"];
        }
    }

    $allowedDiagnostics = [
        "AccessDenied" => ["code" => "access_denied", "message" => "Storage access was denied."],
        "BucketNotFound" => ["code" => "bucket_not_found", "message" => "The Storage bucket was not found."],
        "DatabaseError" => ["code" => "storage_database_error", "message" => "Storage could not complete its database operation."],
        "EntityTooLarge" => ["code" => "object_too_large", "message" => "The object exceeds the Storage size limit."],
        "Bucket not found" => ["code" => "bucket_not_found", "message" => "The Storage bucket was not found."],
        "InvalidJWT" => ["code" => "invalid_storage_auth", "message" => "Storage rejected the service authentication."],
        "InvalidKey" => ["code" => "invalid_object_key", "message" => "Storage rejected the object key."],
        "InvalidMimeType" => ["code" => "invalid_mime_type", "message" => "Storage rejected the content type."],
        "Invalid key" => ["code" => "invalid_object_key", "message" => "Storage rejected the object key."],
        "Invalid MIME type" => ["code" => "invalid_mime_type", "message" => "Storage rejected the content type."],
        "InvalidRequest" => ["code" => "invalid_storage_request", "message" => "Storage rejected the request."],
        "KeyAlreadyExists" => ["code" => "object_already_exists", "message" => "The Storage object already exists."],
        "NoSuchBucket" => ["code" => "bucket_not_found", "message" => "The Storage bucket was not found."],
        "ResourceAlreadyExists" => ["code" => "object_already_exists", "message" => "The Storage object already exists."],
        "Unauthorized" => ["code" => "storage_unauthorized", "message" => "Storage rejected the service authentication."]
    ];

    foreach ($upstreamCodes as $upstreamCode) {
        if (isset($allowedDiagnostics[$upstreamCode])) {
            return $allowedDiagnostics[$upstreamCode];
        }
    }

    $allowedMessagePatterns = [
        '/\AInvalid key(?:\b|:)/i' => ["code" => "invalid_object_key", "message" => "Storage rejected the object key."],
        '/\A(?:Bucket not found|No such bucket)\b/i' => ["code" => "bucket_not_found", "message" => "The Storage bucket was not found."],
        '/\A(?:Invalid MIME type|Invalid content type)\b/i' => ["code" => "invalid_mime_type", "message" => "Storage rejected the content type."],
        '/\A(?:Entity too large|Payload too large)\b/i' => ["code" => "object_too_large", "message" => "The object exceeds the Storage size limit."],
        '/\A(?:Key already exists|Object already exists|Resource already exists)\b/i' => ["code" => "object_already_exists", "message" => "The Storage object already exists."]
    ];
    foreach ($upstreamMessages as $upstreamMessage) {
        foreach ($allowedMessagePatterns as $pattern => $diagnostic) {
            if (preg_match($pattern, $upstreamMessage) === 1) {
                return $diagnostic;
            }
        }
    }

    return [
        "code" => "unclassified_storage_error",
        "message" => "Storage rejected the request; upstream details were not logged."
    ];
}

function supabase_storage_request(string $method, string $bucket, string $objectPath, ?string $body = null, ?string $mime = null): array
{
    if (!in_array($method, ["POST", "GET", "DELETE"], true)) {
        throw new InvalidArgumentException("Unsupported Supabase Storage operation.");
    }
    $configuration = supabase_storage_configuration();
    $reference = supabase_storage_reference($bucket, $objectPath);
    $parsed = supabase_storage_parse_reference($reference);
    $encodedPath = implode("/", array_map("rawurlencode", explode("/", $parsed["path"])));
    $bucketUrl = $configuration["url"] . "/storage/v1/object/"
        . rawurlencode($parsed["bucket"]);
    $url = $method === "DELETE" ? $bucketUrl : $bucketUrl . "/" . $encodedPath;
    $headers = array_merge($configuration["auth_headers"], ["Accept: */*"]);
    if ($method === "POST") {
        $headers[] = "Content-Type: " . ($mime ?: "application/octet-stream");
        $headers[] = "x-upsert: false";
    } elseif ($method === "DELETE") {
        $headers[] = "Content-Type: application/json";
        $body = json_encode(["prefixes" => [$parsed["path"]]], JSON_THROW_ON_ERROR);
    }

    $curl = curl_init($url);
    if ($curl === false) {
        throw new SupabaseStorageException(
            "curl_initialization_failed",
            "Supabase Storage request could not be initialized."
        );
    }
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS
    ];
    if ($method === "POST" || $method === "DELETE") {
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    if (!curl_setopt_array($curl, $options)) {
        curl_close($curl);
        throw new SupabaseStorageException(
            "curl_configuration_failed",
            "Supabase Storage request could not be configured."
        );
    }
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlErrorNumber = curl_errno($curl);
    curl_close($curl);

    if (!is_string($response) || $curlErrorNumber !== 0) {
        throw new SupabaseStorageException(
            "curl_transport_error",
            "Supabase Storage request failed (cURL error " . $curlErrorNumber . ")."
        );
    }
    if ($method === "DELETE" && $status === 404) {
        return ["status" => $status, "body" => ""];
    }
    if (($method === "POST" && !in_array($status, [200, 201], true))
        || ($method === "GET" && $status !== 200)
        || ($method === "DELETE" && !in_array($status, [200, 204], true))) {
        $diagnostic = supabase_storage_error_diagnostic($response);
        throw new SupabaseStorageHttpException(
            $status,
            $diagnostic["code"],
            $diagnostic["message"]
        );
    }

    return ["status" => $status, "body" => $response];
}

function supabase_storage_normalize_signed_url(
    string $signedUrl,
    string $projectUrl,
    string $reference
): string {
    $parsedReference = supabase_storage_parse_reference($reference);
    if ($parsedReference === null
        || $parsedReference["bucket"] !== "ocr-temp"
        || preg_match('/\Apending\/[a-f0-9]{32}\.(jpg|png)\z/i', $parsedReference["path"]) !== 1) {
        throw new InvalidArgumentException("Invalid OCR Storage reference.");
    }

    $projectParts = parse_url($projectUrl);
    if (!is_array($projectParts)
        || strtolower((string)($projectParts["scheme"] ?? "")) !== "https"
        || empty($projectParts["host"])
        || isset($projectParts["user"])
        || isset($projectParts["pass"])
        || isset($projectParts["query"])
        || isset($projectParts["fragment"])) {
        throw new InvalidArgumentException("Invalid Supabase project URL.");
    }

    $signedParts = parse_url($signedUrl);
    if (!is_array($signedParts)) {
        throw new SupabaseStorageException(
            "signed_url_invalid_response",
            "Supabase Storage returned an invalid signed URL."
        );
    }
    if (isset($signedParts["scheme"]) || isset($signedParts["host"])) {
        $signedOriginMatches =
            strtolower((string)($signedParts["scheme"] ?? "")) === "https"
            && strtolower((string)($signedParts["host"] ?? ""))
                === strtolower((string)$projectParts["host"])
            && ($signedParts["port"] ?? null) === ($projectParts["port"] ?? null);
        if (!$signedOriginMatches) {
            throw new SupabaseStorageException(
                "signed_url_invalid_response",
                "Supabase Storage returned an invalid signed URL."
            );
        }
        $normalizedUrl = $signedUrl;
    } elseif (str_starts_with($signedUrl, "/storage/v1/object/sign/")) {
        $normalizedUrl = rtrim($projectUrl, "/") . $signedUrl;
    } elseif (str_starts_with($signedUrl, "/object/sign/")) {
        $normalizedUrl = rtrim($projectUrl, "/") . "/storage/v1" . $signedUrl;
    } else {
        throw new SupabaseStorageException(
            "signed_url_invalid_response",
            "Supabase Storage returned an invalid signed URL."
        );
    }

    $normalizedParts = parse_url($normalizedUrl);
    $encodedPath = implode("/", array_map(
        "rawurlencode",
        explode("/", $parsedReference["path"])
    ));
    $expectedPath = "/storage/v1/object/sign/ocr-temp/" . $encodedPath;
    $query = [];
    parse_str((string)($normalizedParts["query"] ?? ""), $query);
    if (!is_array($normalizedParts)
        || strtolower((string)($normalizedParts["scheme"] ?? "")) !== "https"
        || strtolower((string)($normalizedParts["host"] ?? ""))
            !== strtolower((string)$projectParts["host"])
        || ($normalizedParts["port"] ?? null) !== ($projectParts["port"] ?? null)
        || isset($normalizedParts["user"])
        || isset($normalizedParts["pass"])
        || isset($normalizedParts["fragment"])
        || ($normalizedParts["path"] ?? null) !== $expectedPath
        || array_keys($query) !== ["token"]
        || !is_string($query["token"])
        || $query["token"] === ""
        || strlen($query["token"]) > 8192) {
        throw new SupabaseStorageException(
            "signed_url_invalid_response",
            "Supabase Storage returned an invalid signed URL."
        );
    }

    return $normalizedUrl;
}

function supabase_storage_create_signed_url(
    string $reference,
    int $expiresInSeconds = 180
): string {
    $parsedReference = supabase_storage_parse_reference($reference);
    if ($parsedReference === null
        || $parsedReference["bucket"] !== "ocr-temp"
        || preg_match('/\Apending\/[a-f0-9]{32}\.(jpg|png)\z/i', $parsedReference["path"]) !== 1
        || $expiresInSeconds < 30
        || $expiresInSeconds > 300) {
        throw new InvalidArgumentException("Invalid OCR signed URL request.");
    }

    $configuration = supabase_storage_configuration();
    $encodedPath = implode("/", array_map(
        "rawurlencode",
        explode("/", $parsedReference["path"])
    ));
    $url = $configuration["url"]
        . "/storage/v1/object/sign/ocr-temp/"
        . $encodedPath;
    $headers = array_merge(
        $configuration["auth_headers"],
        [
            "Accept: application/json",
            "Content-Type: application/json"
        ]
    );
    $requestBody = json_encode(
        ["expiresIn" => $expiresInSeconds],
        JSON_THROW_ON_ERROR
    );
    $curl = curl_init($url);
    if ($curl === false) {
        throw new SupabaseStorageException(
            "curl_initialization_failed",
            "Supabase Storage signed URL request could not be initialized."
        );
    }

    $options = [
        CURLOPT_CUSTOMREQUEST => "POST",
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => $requestBody,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2
    ];
    if (!curl_setopt_array($curl, $options)) {
        curl_close($curl);
        throw new SupabaseStorageException(
            "curl_configuration_failed",
            "Supabase Storage signed URL request could not be configured."
        );
    }

    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlErrorNumber = curl_errno($curl);
    curl_close($curl);
    if (!is_string($response) || $curlErrorNumber !== 0 || strlen($response) > 16384) {
        throw new SupabaseStorageException(
            "signed_url_request_failed",
            "Supabase Storage signed URL request failed."
        );
    }
    if ($status !== 200) {
        $diagnostic = supabase_storage_error_diagnostic($response);
        throw new SupabaseStorageHttpException(
            $status,
            $diagnostic["code"],
            $diagnostic["message"]
        );
    }

    $payload = json_decode($response, true);
    if (!is_array($payload) || !is_string($payload["signedURL"] ?? null)) {
        throw new SupabaseStorageException(
            "signed_url_invalid_response",
            "Supabase Storage returned an invalid signed URL response."
        );
    }

    return supabase_storage_normalize_signed_url(
        $payload["signedURL"],
        $configuration["url"],
        $reference
    );
}

function supabase_storage_upload_file(string $bucket, string $objectPath, string $filePath, string $mime, int $maxBytes): string
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        throw new SupabaseStorageException("upload_source_unavailable", "Upload source file is unavailable.");
    }
    $size = filesize($filePath);
    if ($size === false || $size < 1 || $size > $maxBytes) {
        throw new SupabaseStorageException("upload_source_invalid_size", "Upload source file has an invalid size.");
    }
    $body = file_get_contents($filePath);
    if (!is_string($body)) {
        throw new SupabaseStorageException("upload_source_read_failed", "Upload source file could not be read.");
    }

    supabase_storage_request("POST", $bucket, $objectPath, $body, $mime);
    return supabase_storage_reference($bucket, $objectPath);
}

function supabase_storage_download(string $reference): string
{
    $parsed = supabase_storage_parse_reference($reference);
    if ($parsed === null) {
        throw new InvalidArgumentException("Invalid Supabase Storage object reference.");
    }
    return supabase_storage_request("GET", $parsed["bucket"], $parsed["path"])["body"];
}

function supabase_storage_delete(string $reference): void
{
    $parsed = supabase_storage_parse_reference($reference);
    if ($parsed === null) {
        throw new InvalidArgumentException("Invalid Supabase Storage object reference.");
    }
    supabase_storage_request("DELETE", $parsed["bucket"], $parsed["path"]);
}

function supabase_storage_download_to_temp_file(string $reference, string $suffix): string
{
    if (preg_match('/\A\.[a-z0-9]{1,8}\z/i', $suffix) !== 1) {
        throw new InvalidArgumentException("Invalid temporary file extension.");
    }
    $path = tempnam(sys_get_temp_dir(), "enrollment-");
    if ($path === false) {
        throw new RuntimeException("A temporary file could not be created.");
    }
    chmod($path, 0600);
    try {
        $contents = supabase_storage_download($reference);
        if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
            throw new RuntimeException("A temporary file could not be written.");
        }
    } catch (Throwable $exception) {
        @unlink($path);
        throw $exception;
    }
    $target = $path . $suffix;
    if (!rename($path, $target)) {
        @unlink($path);
        throw new RuntimeException("A temporary file could not be prepared.");
    }
    chmod($target, 0600);
    return $target;
}
