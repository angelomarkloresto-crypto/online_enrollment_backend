<?php

function assert_cors_test(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function cors_test_request(string $url, string $method, array $headers = []): array
{
    $headerLines = [];
    foreach ($headers as $name => $value) {
        $headerLines[] = $name . ": " . $value;
    }
    $context = stream_context_create([
        "http" => [
            "method" => $method,
            "header" => implode("\r\n", $headerLines),
            "ignore_errors" => true,
            "timeout" => 3
        ]
    ]);
    $body = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header ?? [];
    $status = 0;
    foreach ($responseHeaders as $responseHeader) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $responseHeader, $match)) {
            $status = (int)$match[1];
            break;
        }
    }

    return ["status" => $status, "headers" => $responseHeaders, "body" => $body];
}

function cors_test_header(array $response, string $name): ?string
{
    foreach ($response["headers"] as $header) {
        if (stripos($header, $name . ":") === 0) {
            return trim(substr($header, strlen($name) + 1));
        }
    }
    return null;
}

$frontendOrigin = "https://online-enrollment-system-with-ai-ch.vercel.app";
$temporaryDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "enrollment-cors-" . bin2hex(random_bytes(6));
if (!mkdir($temporaryDirectory, 0700)) {
    throw new RuntimeException("Could not create temporary CORS test directory.");
}
$routerPath = $temporaryDirectory . DIRECTORY_SEPARATOR . "router.php";
$serverLog = $temporaryDirectory . DIRECTORY_SEPARATOR . "server.log";
$routerSource = "<?php\n"
    . "require_once " . var_export(dirname(__DIR__) . DIRECTORY_SEPARATOR . "config"
        . DIRECTORY_SEPARATOR . "cors.php", true) . ";\n"
    . "echo json_encode([\"success\" => true]);\n";
if (file_put_contents($routerPath, $routerSource) === false) {
    rmdir($temporaryDirectory);
    throw new RuntimeException("Could not create temporary CORS test router.");
}

$socket = stream_socket_server("tcp://127.0.0.1:0", $errorNumber, $errorMessage);
if ($socket === false) {
    unlink($routerPath);
    rmdir($temporaryDirectory);
    throw new RuntimeException("Could not reserve a local CORS test port.");
}
$address = stream_socket_get_name($socket, false);
fclose($socket);
$port = (int)substr(strrchr($address, ":"), 1);
$baseUrl = "http://127.0.0.1:" . $port;

putenv("APP_ENV=production");
putenv("CORS_ALLOWED_ORIGINS=https://other.example, " . $frontendOrigin . "/");
$logHandle = fopen($serverLog, "ab");
$descriptors = [
    0 => ["pipe", "r"],
    1 => $logHandle,
    2 => $logHandle
];
$process = proc_open(
    [PHP_BINARY, "-S", "127.0.0.1:" . $port, "-t", $temporaryDirectory, $routerPath],
    $descriptors,
    $pipes,
    null,
    null,
    ["bypass_shell" => true]
);
if (!is_resource($process)) {
    fclose($logHandle);
    unlink($routerPath);
    unlink($serverLog);
    rmdir($temporaryDirectory);
    throw new RuntimeException("Could not start the local CORS test server.");
}

try {
    fclose($pipes[0]);
    $ready = false;
    for ($attempt = 0; $attempt < 30; $attempt++) {
        $probe = cors_test_request($baseUrl . "/ready", "GET");
        if ($probe["status"] === 200) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    assert_cors_test($ready, "The local CORS test server did not start.");

    $allowed = cors_test_request($baseUrl . "/admin/check_admin_exists.php", "GET", [
        "Origin" => $frontendOrigin
    ]);
    assert_cors_test($allowed["status"] === 200, "An allowed origin GET request should be accepted.");
    assert_cors_test(
        cors_test_header($allowed, "Access-Control-Allow-Origin") === $frontendOrigin,
        "The allowed response must return the exact frontend origin."
    );
    assert_cors_test(
        cors_test_header($allowed, "Access-Control-Allow-Credentials") === "true",
        "The allowed response must permit credentialed requests."
    );

    $preflight = cors_test_request($baseUrl . "/admin/admin_register.php", "OPTIONS", [
        "Origin" => $frontendOrigin,
        "Access-Control-Request-Method" => "POST",
        "Access-Control-Request-Headers" => "content-type, authorization, x-requested-with"
    ]);
    assert_cors_test($preflight["status"] === 204, "An allowed preflight should return HTTP 204.");
    assert_cors_test(
        cors_test_header($preflight, "Access-Control-Allow-Origin") === $frontendOrigin,
        "The preflight must return the exact allowed origin."
    );
    assert_cors_test(
        cors_test_header($preflight, "Access-Control-Allow-Credentials") === "true",
        "The preflight must allow credentials."
    );
    assert_cors_test(
        strpos((string)cors_test_header($preflight, "Access-Control-Allow-Methods"), "POST") !== false,
        "The preflight must allow POST."
    );
    assert_cors_test(
        strpos((string)cors_test_header($preflight, "Access-Control-Allow-Headers"), "Authorization") !== false,
        "The preflight must allow the Authorization header."
    );

    $rejected = cors_test_request($baseUrl . "/admin/check_admin_exists.php", "GET", [
        "Origin" => "https://unconfigured.example"
    ]);
    assert_cors_test($rejected["status"] === 403, "An unconfigured origin must be rejected.");
    assert_cors_test(
        cors_test_header($rejected, "Access-Control-Allow-Origin") === null,
        "A rejected origin must not receive an allow-origin header."
    );

    $badHeader = cors_test_request($baseUrl . "/admin/admin_register.php", "OPTIONS", [
        "Origin" => $frontendOrigin,
        "Access-Control-Request-Method" => "POST",
        "Access-Control-Request-Headers" => "x-unapproved-header"
    ]);
    assert_cors_test($badHeader["status"] === 403, "A preflight requesting an unsupported header must be rejected.");

    $badMethod = cors_test_request($baseUrl . "/admin/admin_register.php", "OPTIONS", [
        "Origin" => $frontendOrigin,
        "Access-Control-Request-Method" => "DELETE"
    ]);
    assert_cors_test($badMethod["status"] === 403, "A preflight requesting an unsupported method must be rejected.");

    echo "CORS tests passed: allowed origin, credentialed requests, preflight, rejected origin, method, and header.\n";
} finally {
    proc_terminate($process);
    proc_close($process);
    fclose($logHandle);
    putenv("APP_ENV");
    putenv("CORS_ALLOWED_ORIGINS");
    unlink($routerPath);
    unlink($serverLog);
    rmdir($temporaryDirectory);
}
