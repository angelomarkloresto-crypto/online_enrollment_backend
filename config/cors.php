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

if (!defined("ENROLLMENT_CORS_HEADERS_SENT")) {
    define("ENROLLMENT_CORS_HEADERS_SENT", true);
    $configuredOrigins = getenv("CORS_ALLOWED_ORIGINS");
    $configuredOrigins = $configuredOrigins === false ? "" : trim($configuredOrigins);
    $allowedOrigins = $configuredOrigins === ""
        ? (getenv("APP_ENV") === "production" ? [] : ["http://localhost:5173"])
        : array_values(array_filter(array_map("trim", explode(",", $configuredOrigins))));
    $allowedOrigins = array_values(array_filter($allowedOrigins, static function ($candidate) {
        $parts = parse_url($candidate);
        if (!is_array($parts)
            || !in_array(strtolower((string)($parts["scheme"] ?? "")), ["http", "https"], true)
            || empty($parts["host"])
            || isset($parts["user"]) || isset($parts["pass"])
            || isset($parts["query"]) || isset($parts["fragment"])
            || isset($parts["path"]) && $parts["path"] !== "") {
            return false;
        }
        $canonical = strtolower($parts["scheme"]) . "://" . strtolower($parts["host"])
            . (isset($parts["port"]) ? ":" . $parts["port"] : "");
        return $candidate === $canonical;
    }));
    $origin = (string)($_SERVER["HTTP_ORIGIN"] ?? "");
    if ($origin !== "" && !in_array($origin, $allowedOrigins, true)) {
        http_response_code(403);
        header("Content-Type: application/json");
        echo json_encode(["success" => false, "message" => "Origin is not allowed."]);
        exit;
    }
    if ($origin !== "" && in_array($origin, $allowedOrigins, true)) {
        header("Access-Control-Allow-Origin: " . $origin);
        header("Vary: Origin");
        header("Access-Control-Allow-Credentials: true");
        header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
        header("Access-Control-Allow-Headers: Content-Type, Authorization");
    }
    header("Content-Type: application/json");
}

// Handle browser preflight request
if (($_SERVER["REQUEST_METHOD"] ?? "") === "OPTIONS") {
    http_response_code(204);
    exit();
}