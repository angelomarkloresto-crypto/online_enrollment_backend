<?php

require_once __DIR__ . "/../config/paddleocr_connectivity.php";
require_once __DIR__ . "/../config/paddleocr.php";
require_once __DIR__ . "/../config/paddleocr_process.php";

header("Content-Type: application/json; charset=UTF-8");
header("Cache-Control: no-store, private");
header("X-Content-Type-Options: nosniff");

function paddleocr_connectivity_respond(int $status, array $payload): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER["REQUEST_METHOD"] ?? "") !== "POST") {
    header("Allow: POST");
    paddleocr_connectivity_respond(405, ["error_code" => "METHOD_NOT_ALLOWED"]);
}

$secret = getenv("PADDLEOCR_CONNECTIVITY_DIAGNOSTIC_SECRET");
if (!paddleocr_connectivity_secret_is_strong($secret)) {
    paddleocr_connectivity_respond(503, [
        "error_code" => "DIAGNOSTIC_NOT_CONFIGURED"
    ]);
}

$requestHeaders = function_exists("getallheaders") ? getallheaders() : [];
$authorizationHeader = paddleocr_connectivity_authorization_header(
    $_SERVER,
    is_array($requestHeaders) ? $requestHeaders : []
);
if (!paddleocr_connectivity_is_authorized($authorizationHeader, $secret)) {
    paddleocr_connectivity_respond(401, ["error_code" => "UNAUTHORIZED"]);
}

$contentLength = $_SERVER["CONTENT_LENGTH"] ?? "0";
if ((is_string($contentLength) && ctype_digit($contentLength) && (int)$contentLength > 0)
    || !empty($_SERVER["HTTP_TRANSFER_ENCODING"])) {
    paddleocr_connectivity_respond(400, ["error_code" => "DIAGNOSTIC_FAILED"]);
}

$scriptPath = realpath(__DIR__ . "/paddleocr_connectivity_probe.mjs");
if ($scriptPath === false || !is_file($scriptPath)) {
    paddleocr_connectivity_respond(503, [
        "error_code" => "DIAGNOSTIC_UNAVAILABLE"
    ]);
}

$accessToken = paddleocr_load_access_token();
$nodeExecutable = getenv("NODE_BINARY");
if (!is_string($nodeExecutable) || trim($nodeExecutable) === "") {
    $nodeExecutable = "node";
}

$sourceEnvironment = getenv();
$childEnvironment = paddleocr_connectivity_child_environment(
    is_array($sourceEnvironment) ? $sourceEnvironment : [],
    $accessToken
);

try {
    $executeNodeProcess = "paddleocr_execute_node_process";
    $execution = $executeNodeProcess(
        [$nodeExecutable, $scriptPath],
        $childEnvironment,
        __DIR__,
        15
    );
} catch (Throwable $exception) {
    paddleocr_connectivity_respond(502, [
        "error_code" => "DIAGNOSTIC_UNAVAILABLE"
    ]);
}

if (($execution["timed_out"] ?? false) === true) {
    paddleocr_connectivity_respond(504, [
        "error_code" => "DIAGNOSTIC_TIMEOUT"
    ]);
}
if (($execution["started"] ?? false) !== true
    || ($execution["failure_category"] ?? null) !== null
    || ($execution["exit_code"] ?? null) !== 0
    || !is_string($execution["stdout"] ?? null)) {
    paddleocr_connectivity_respond(502, [
        "error_code" => "DIAGNOSTIC_UNAVAILABLE"
    ]);
}

$result = json_decode(trim($execution["stdout"]), true);
$safeResult = paddleocr_connectivity_safe_result($result);
if ($safeResult === null) {
    paddleocr_connectivity_respond(502, [
        "error_code" => "DIAGNOSTIC_FAILED"
    ]);
}

paddleocr_connectivity_respond(200, $safeResult);
