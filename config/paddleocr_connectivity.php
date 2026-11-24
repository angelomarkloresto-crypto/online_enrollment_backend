<?php

function paddleocr_connectivity_secret_is_strong(mixed $secret): bool
{
    return is_string($secret)
        && preg_match('/\A[a-f0-9]{64,128}\z/i', $secret) === 1;
}

function paddleocr_connectivity_authorization_header(
    array $server,
    array $headers = []
): ?string {
    foreach (["HTTP_AUTHORIZATION", "REDIRECT_HTTP_AUTHORIZATION"] as $key) {
        if (is_string($server[$key] ?? null)) {
            return $server[$key];
        }
    }

    foreach ($headers as $name => $value) {
        if (is_string($name)
            && strcasecmp($name, "Authorization") === 0
            && is_string($value)) {
            return $value;
        }
    }

    return null;
}

function paddleocr_connectivity_is_authorized(
    mixed $authorizationHeader,
    mixed $secret
): bool {
    if (!paddleocr_connectivity_secret_is_strong($secret)
        || !is_string($authorizationHeader)
        || preg_match('/\ABearer ([a-f0-9]{64,128})\z/i', $authorizationHeader, $matches) !== 1) {
        return false;
    }

    return hash_equals($secret, $matches[1]);
}

function paddleocr_connectivity_error_code(mixed $code): ?string
{
    $allowedCodes = [
        "CERT_HAS_EXPIRED",
        "DEPTH_ZERO_SELF_SIGNED_CERT",
        "DIAGNOSTIC_FAILED",
        "DIAGNOSTIC_NOT_CONFIGURED",
        "DIAGNOSTIC_TIMEOUT",
        "DIAGNOSTIC_UNAVAILABLE",
        "EAI_AGAIN",
        "ECONNABORTED",
        "ECONNREFUSED",
        "ECONNRESET",
        "DNS_FAILED",
        "ENODATA",
        "ENETUNREACH",
        "ENOTFOUND",
        "EHOSTUNREACH",
        "ETIMEDOUT",
        "ERR_NETWORK",
        "ERR_TLS_CERT_ALTNAME_INVALID",
        "INVALID_BASE_URL",
        "METHOD_NOT_ALLOWED",
        "OTHER",
        "PROBE_TIMEOUT",
        "TCP_FAILED",
        "UNAUTHORIZED",
        "UND_ERR_ABORTED",
        "UND_ERR_BODY_TIMEOUT",
        "UND_ERR_CONNECT_TIMEOUT",
        "UND_ERR_HEADERS_TIMEOUT",
        "UND_ERR_SOCKET",
        "UNABLE_TO_VERIFY_LEAF_SIGNATURE"
    ];

    return is_string($code) && in_array($code, $allowedCodes, true)
        ? $code
        : null;
}

function paddleocr_connectivity_child_environment(array $source): array
{
    $allowedVariables = [
        "PATH",
        "Path",
        "HOME",
        "TMPDIR",
        "TEMP",
        "TMP",
        "PADDLEOCR_BASE_URL",
        "HTTP_PROXY",
        "HTTPS_PROXY",
        "ALL_PROXY",
        "NO_PROXY",
        "http_proxy",
        "https_proxy",
        "all_proxy",
        "no_proxy",
        "NODE_EXTRA_CA_CERTS",
        "SSL_CERT_FILE",
        "SSL_CERT_DIR"
    ];
    $environment = [];
    foreach ($allowedVariables as $name) {
        if (is_string($source[$name] ?? null)) {
            $environment[$name] = $source[$name];
        }
    }

    $nodeOptions = $source["NODE_OPTIONS"] ?? "";
    if (($source["NODE_USE_ENV_PROXY"] ?? null) === "1"
        || (is_string($nodeOptions)
            && preg_match('/(?:^|\s)--use-env-proxy(?:\s|$)/', $nodeOptions) === 1)) {
        $environment["NODE_USE_ENV_PROXY"] = "1";
    }

    $environment["NODE_TLS_REJECT_UNAUTHORIZED"] = "1";
    return $environment;
}

function paddleocr_connectivity_safe_phase(mixed $phase): array
{
    if (!is_array($phase)
        || !in_array($phase["status"] ?? null, ["success", "failure", "skipped"], true)) {
        return ["status" => "failure", "error_code" => "OTHER"];
    }

    $status = $phase["status"];
    if ($status === "success") {
        return ["status" => "success", "error_code" => null];
    }

    $errorCode = paddleocr_connectivity_error_code($phase["error_code"] ?? null);
    if ($status === "skipped") {
        return in_array($errorCode, ["DNS_FAILED", "TCP_FAILED"], true)
            ? ["status" => "skipped", "error_code" => $errorCode]
            : ["status" => "failure", "error_code" => "OTHER"];
    }

    return [
        "status" => "failure",
        "error_code" => $errorCode ?? "OTHER"
    ];
}

function paddleocr_connectivity_safe_result(mixed $result): ?array
{
    if (!is_array($result)) {
        return null;
    }

    $nodeVersion = $result["node_version"] ?? null;
    if (!is_string($nodeVersion)
        || preg_match('/\Av\d+\.\d+\.\d+(?:-[a-zA-Z0-9.-]+)?\z/', $nodeVersion) !== 1) {
        return null;
    }

    $hostname = $result["destination_hostname"] ?? null;
    $dns = paddleocr_connectivity_safe_phase($result["dns"] ?? null);
    $tcp = paddleocr_connectivity_safe_phase($result["tcp"] ?? null);
    $tls = paddleocr_connectivity_safe_phase($result["tls"] ?? null);
    $fetchErrorCode = paddleocr_connectivity_error_code(
        $result["fetch_error_code"] ?? null
    );
    $isInvalidBaseUrl = $hostname === null
        && $fetchErrorCode === "INVALID_BASE_URL"
        && $dns["status"] === "failure"
        && $dns["error_code"] === "INVALID_BASE_URL"
        && $tcp["status"] === "failure"
        && $tcp["error_code"] === "INVALID_BASE_URL"
        && $tls["status"] === "failure"
        && $tls["error_code"] === "INVALID_BASE_URL";
    if ($hostname !== "paddleocr.aistudio-app.com" && !$isInvalidBaseUrl) {
        return null;
    }

    return [
        "node_version" => $nodeVersion,
        "destination_hostname" => $hostname,
        "proxy_variables_present" => ($result["proxy_variables_present"] ?? false) === true,
        "dns" => $dns,
        "tcp" => $tcp,
        "tls" => $tls,
        "http_status" => is_int($result["http_status"] ?? null)
            && $result["http_status"] >= 100
            && $result["http_status"] <= 599
                ? $result["http_status"]
                : null,
        "fetch_error_code" => $fetchErrorCode
    ];
}
