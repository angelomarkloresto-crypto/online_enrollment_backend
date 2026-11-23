<?php

const ENROLLMENT_STORAGE_BUCKETS = [
    "student-documents",
    "donation-receipts",
    "on-site-item-images",
    "section-qr-codes",
    "ocr-temp"
];

function supabase_storage_configuration(): array
{
    $url = trim((string)getenv("SUPABASE_URL"));
    $key = trim((string)getenv("SUPABASE_SERVICE_ROLE_KEY"));
    $parts = parse_url($url);
    if ($url === "" || $key === "" || !is_array($parts)
        || strtolower((string)($parts["scheme"] ?? "")) !== "https"
        || empty($parts["host"]) || isset($parts["user"]) || isset($parts["pass"])
        || isset($parts["query"]) || isset($parts["fragment"])
        || !function_exists("curl_init")) {
        throw new RuntimeException("Supabase Storage is not configured.");
    }

    return ["url" => rtrim($url, "/"), "key" => $key];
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
    $headers = [
        "Authorization: Bearer " . $configuration["key"],
        "apikey: " . $configuration["key"],
        "Accept: */*"
    ];
    if ($method === "POST") {
        $headers[] = "Content-Type: " . ($mime ?: "application/octet-stream");
        $headers[] = "x-upsert: false";
    } elseif ($method === "DELETE") {
        $headers[] = "Content-Type: application/json";
        $body = json_encode(["prefixes" => [$parsed["path"]]], JSON_THROW_ON_ERROR);
    }

    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException("Supabase Storage request could not be initialized.");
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
    curl_setopt_array($curl, $options);
    $response = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlErrorNumber = curl_errno($curl);
    curl_close($curl);

    if (!is_string($response) || $curlErrorNumber !== 0) {
        throw new RuntimeException(
            "Supabase Storage request failed (cURL error " . $curlErrorNumber . ")."
        );
    }
    if ($method === "DELETE" && $status === 404) {
        return ["status" => $status, "body" => ""];
    }
    if (($method === "POST" && !in_array($status, [200, 201], true))
        || ($method === "GET" && $status !== 200)
        || ($method === "DELETE" && !in_array($status, [200, 204], true))) {
        throw new RuntimeException("Supabase Storage returned HTTP " . $status . ".");
    }

    return ["status" => $status, "body" => $response];
}

function supabase_storage_upload_file(string $bucket, string $objectPath, string $filePath, string $mime, int $maxBytes): string
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        throw new RuntimeException("Upload source file is unavailable.");
    }
    $size = filesize($filePath);
    if ($size === false || $size < 1 || $size > $maxBytes) {
        throw new RuntimeException("Upload source file has an invalid size.");
    }
    $body = file_get_contents($filePath);
    if (!is_string($body)) {
        throw new RuntimeException("Upload source file could not be read.");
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
