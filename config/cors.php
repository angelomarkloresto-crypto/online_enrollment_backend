<?php
/**
 * cors.php
 * Location: backend-online-enrollment/config/cors.php
 *
 * Include this at the very top of every PHP endpoint file.
 * It handles CORS headers + JSON content type in one place.
 *
 * Usage:
 *   include "../config/cors.php";   <- from admin/ or staff/ or student/
 *   include "../../config/cors.php"; <- from subfolders like student/timetable/
 */

if (!function_exists("enrollment_cors_normalize_origin")) {
    function enrollment_cors_normalize_origin(string $origin): ?string
    {
        $origin = trim($origin);
        if (strlen($origin) >= 2
            && (($origin[0] === '"' && substr($origin, -1) === '"')
                || ($origin[0] === "'" && substr($origin, -1) === "'"))) {
            $origin = trim(substr($origin, 1, -1));
        }

        $parts = parse_url($origin);
        if (!is_array($parts)
            || !in_array(strtolower((string)($parts["scheme"] ?? "")), ["http", "https"], true)
            || empty($parts["host"])
            || isset($parts["user"]) || isset($parts["pass"])
            || isset($parts["query"]) || isset($parts["fragment"])
            || (isset($parts["path"]) && $parts["path"] !== "" && $parts["path"] !== "/")) {
            return null;
        }

        $scheme = strtolower($parts["scheme"]);
        $host = strtolower($parts["host"]);
        $port = isset($parts["port"]) ? (int)$parts["port"] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }
        if (($scheme === "http" && $port === 80) || ($scheme === "https" && $port === 443)) {
            $port = null;
        }

        return $scheme . "://" . $host . ($port === null ? "" : ":" . $port);
    }

    function enrollment_cors_allowed_origins(): array
    {
        $configuredOrigins = getenv("CORS_ALLOWED_ORIGINS");
        $configuredOrigins = $configuredOrigins === false ? "" : trim($configuredOrigins);
        if ($configuredOrigins === "") {
            return strtolower(trim((string)getenv("APP_ENV"))) === "production"
                ? []
                : ["http://localhost:5173"];
        }

        $allowedOrigins = [];
        foreach (explode(",", $configuredOrigins) as $candidate) {
            $normalized = enrollment_cors_normalize_origin($candidate);
            if ($normalized !== null) {
                $allowedOrigins[$normalized] = $normalized;
            }
        }
        return array_values($allowedOrigins);
    }
}

if (!defined("ENROLLMENT_CORS_HEADERS_SENT")) {
    define("ENROLLMENT_CORS_HEADERS_SENT", true);
    $allowedOrigins = enrollment_cors_allowed_origins();
    $origin = (string)($_SERVER["HTTP_ORIGIN"] ?? "");
    $normalizedOrigin = $origin === "" ? null : enrollment_cors_normalize_origin($origin);
    $originAllowed = $normalizedOrigin !== null && in_array($normalizedOrigin, $allowedOrigins, true);
    if ($origin !== "" && !$originAllowed) {
        http_response_code(403);
        header("Content-Type: application/json");
        echo json_encode(["success" => false, "message" => "Origin is not allowed."]);
        exit;
    }
    if ($originAllowed) {
        header("Access-Control-Allow-Origin: " . $normalizedOrigin);
        header("Vary: Origin");
        header("Access-Control-Allow-Credentials: true");
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
        header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With");
    }
    header("Content-Type: application/json");
}

// Handle browser preflight request
if (($_SERVER["REQUEST_METHOD"] ?? "") === "OPTIONS") {
    $requestedMethod = strtoupper(trim((string)($_SERVER["HTTP_ACCESS_CONTROL_REQUEST_METHOD"] ?? "")));
    $allowedMethods = ["GET", "POST"];
    if ($requestedMethod !== "" && !in_array($requestedMethod, $allowedMethods, true)) {
        http_response_code(403);
        exit;
    }

    $allowedHeaders = ["content-type", "authorization", "x-requested-with"];
    $requestedHeaders = trim((string)($_SERVER["HTTP_ACCESS_CONTROL_REQUEST_HEADERS"] ?? ""));
    if ($requestedHeaders !== "") {
        foreach (explode(",", $requestedHeaders) as $requestedHeader) {
            if (!in_array(strtolower(trim($requestedHeader)), $allowedHeaders, true)) {
                http_response_code(403);
                exit;
            }
        }
    }

    http_response_code(204);
    exit();
}