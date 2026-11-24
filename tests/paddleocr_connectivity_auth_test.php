<?php

require_once __DIR__ . "/../config/paddleocr_connectivity.php";

function assert_paddleocr_connectivity(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$secret = str_repeat("a7", 32);
assert_paddleocr_connectivity(
    paddleocr_connectivity_secret_is_strong($secret),
    "A 256-bit hexadecimal diagnostic secret must be accepted."
);
assert_paddleocr_connectivity(
    !paddleocr_connectivity_secret_is_strong("short-secret")
        && !paddleocr_connectivity_secret_is_strong(" " . $secret),
    "Weak or whitespace-padded diagnostic secrets must be rejected."
);
assert_paddleocr_connectivity(
    !paddleocr_connectivity_is_authorized(null, $secret)
        && !paddleocr_connectivity_is_authorized("Bearer " . str_repeat("b7", 32), $secret)
        && !paddleocr_connectivity_is_authorized("Basic " . $secret, $secret)
        && paddleocr_connectivity_is_authorized("Bearer " . $secret, $secret),
    "Only the exact matching Bearer credential must authorize the diagnostic."
);
assert_paddleocr_connectivity(
    paddleocr_connectivity_authorization_header(
        ["REDIRECT_HTTP_AUTHORIZATION" => "Bearer " . $secret]
    ) === "Bearer " . $secret
        && paddleocr_connectivity_authorization_header(
            [],
            ["authorization" => "Bearer " . $secret]
        ) === "Bearer " . $secret,
    "Authorization must be read safely across Apache header conventions."
);

$childEnvironment = paddleocr_connectivity_child_environment([
    "PATH" => "safe-path",
    "PADDLEOCR_BASE_URL" => "https://paddleocr.aistudio-app.com",
    "HTTPS_PROXY" => "http://proxy.invalid",
    "NODE_OPTIONS" => "--use-env-proxy",
    "NODE_TLS_REJECT_UNAUTHORIZED" => "0",
    "PADDLEOCR_ACCESS_TOKEN" => "fixture-token",
    "PADDLEOCR_CONNECTIVITY_DIAGNOSTIC_SECRET" => $secret,
    "DATABASE_URL" => "fixture-database-credential"
]);
assert_paddleocr_connectivity(
    $childEnvironment["PATH"] === "safe-path"
        && $childEnvironment["HTTPS_PROXY"] === "http://proxy.invalid"
        && $childEnvironment["NODE_USE_ENV_PROXY"] === "1"
        && $childEnvironment["NODE_TLS_REJECT_UNAUTHORIZED"] === "1"
        && !isset($childEnvironment["PADDLEOCR_ACCESS_TOKEN"])
        && !isset($childEnvironment["PADDLEOCR_CONNECTIVITY_DIAGNOSTIC_SECRET"])
        && !isset($childEnvironment["DATABASE_URL"])
        && !isset($childEnvironment["NODE_OPTIONS"]),
    "Only required non-secret networking variables must reach the Node probe."
);

$untrusted = [
    "node_version" => "v24.1.0",
    "destination_hostname" => "paddleocr.aistudio-app.com",
    "proxy_variables_present" => true,
    "dns" => ["status" => "failure", "error_code" => "ENOTFOUND"],
    "tcp" => ["status" => "success", "error_code" => null],
    "tls" => ["status" => "failure", "error_code" => "provider response body with fixture-token"],
    "http_status" => 200,
    "fetch_error_code" => "fixture-token",
    "raw_body" => "fixture-token and document text"
];
$safe = paddleocr_connectivity_safe_result($untrusted);
assert_paddleocr_connectivity(
    is_array($safe)
        && $safe["dns"]["error_code"] === "ENOTFOUND"
        && $safe["tls"]["error_code"] === "OTHER"
        && $safe["fetch_error_code"] === null
        && !array_key_exists("raw_body", $safe)
        && strpos(json_encode($safe), "fixture-token") === false,
    "The endpoint output must contain only the documented sanitized fields."
);

$invalidBaseUrlResult = [
    "node_version" => "v24.1.0",
    "destination_hostname" => null,
    "proxy_variables_present" => false,
    "dns" => ["status" => "failure", "error_code" => "INVALID_BASE_URL"],
    "tcp" => ["status" => "failure", "error_code" => "INVALID_BASE_URL"],
    "tls" => ["status" => "failure", "error_code" => "INVALID_BASE_URL"],
    "http_status" => null,
    "fetch_error_code" => "INVALID_BASE_URL"
];
$safeInvalidBaseUrl = paddleocr_connectivity_safe_result($invalidBaseUrlResult);
assert_paddleocr_connectivity(
    is_array($safeInvalidBaseUrl)
        && $safeInvalidBaseUrl["destination_hostname"] === null
        && $safeInvalidBaseUrl["fetch_error_code"] === "INVALID_BASE_URL"
        && paddleocr_connectivity_safe_result(array_merge(
            $untrusted,
            ["destination_hostname" => "127.0.0.1"]
        )) === null
        && paddleocr_connectivity_safe_result(array_merge(
            $untrusted,
            ["destination_hostname" => "example.com"]
        )) === null,
    "Only the fixed PaddleOCR hostname or a sanitized invalid-base-URL result may be returned."
);

assert_paddleocr_connectivity(
    paddleocr_connectivity_safe_phase([
        "status" => "skipped",
        "error_code" => "DNS_FAILED"
    ]) === ["status" => "skipped", "error_code" => "DNS_FAILED"]
        && paddleocr_connectivity_safe_phase([
            "status" => "skipped",
            "error_code" => "untrusted diagnostic detail"
        ]) === ["status" => "failure", "error_code" => "OTHER"],
    "Skipped network phases must preserve only documented dependency-failure codes."
);

echo "PaddleOCR connectivity authentication tests passed." . PHP_EOL;
