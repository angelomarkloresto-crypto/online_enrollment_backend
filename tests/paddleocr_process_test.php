<?php

require_once __DIR__ . "/../config/paddleocr_process.php";
require_once __DIR__ . "/../config/paddleocr.php";

function assert_paddleocr_process(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$nodeExecutable = getenv("NODE_BINARY");
if (!is_string($nodeExecutable) || trim($nodeExecutable) === "") {
    $nodeExecutable = PHP_OS_FAMILY === "Windows" ? "node.exe" : "node";
}
$environment = getenv();
assert_paddleocr_process(is_array($environment), "The inherited process environment must be available.");

$runFixture = static function (string $source, int $timeout = 5) use (
    $nodeExecutable,
    $environment
): array {
    return paddleocr_execute_node_process(
        [$nodeExecutable, "--input-type=commonjs", "-e", $source],
        $environment,
        __DIR__,
        $timeout
    );
};

$success = $runFixture(
    'process.stdout.write(JSON.stringify({success:true,pages:[{text:"synthetic OCR output"}],text:"synthetic OCR output"}));'
);
$successResult = paddleocr_evaluate_node_process($success);
assert_paddleocr_process(
    $successResult["success"] === true
        && $successResult["payload"]["text"] === "synthetic OCR output"
        && $success["stdout_bytes"] === strlen($success["stdout"])
        && json_decode(trim($success["stdout"]), true)["success"] === true,
    "Valid Node JSON must be captured and accepted."
);

$largeStderr = $runFixture(
    'process.stderr.write("x".repeat(131072));process.stdout.write(JSON.stringify({success:true,pages:[{text:"text"}],text:"text"}));'
);
assert_paddleocr_process(
    paddleocr_evaluate_node_process($largeStderr)["success"] === true,
    "Large stderr output must not block capture of stdout."
);

$empty = $runFixture('process.stderr.write("non-structured diagnostic\n");');
assert_paddleocr_process(
    paddleocr_evaluate_node_process($empty)["category"] === "empty_stdout",
    "Empty stdout must be classified as failure."
);

$invalidJson = $runFixture('process.stdout.write("not-json");');
assert_paddleocr_process(
    paddleocr_evaluate_node_process($invalidJson)["category"] === "invalid_json",
    "Non-JSON stdout must be rejected."
);

$nonzeroExit = $runFixture(
    'process.stdout.write(JSON.stringify({success:true,pages:[{text:"text"}],text:"text"}));process.exitCode=7;'
);
assert_paddleocr_process(
    paddleocr_evaluate_node_process($nonzeroExit)["category"] === "process_exit_nonzero"
        && $nonzeroExit["exit_code"] === 7,
    "A non-zero child exit must not be reported as OCR success."
);

$startupFailure = paddleocr_execute_node_process(
    ["paddleocr-missing-node-runtime-" . bin2hex(random_bytes(6)) . ".exe"],
    $environment,
    __DIR__,
    2
);
assert_paddleocr_process(
    paddleocr_evaluate_node_process($startupFailure)["category"] === "process_start_failed",
    "A missing Node executable must be classified as startup failure."
);

$timeout = $runFixture("setTimeout(() => {}, 10000);", 1);
$timeoutEvaluation = paddleocr_evaluate_node_process($timeout);
assert_paddleocr_process(
    $timeoutEvaluation["category"] === "process_timeout"
        && $timeoutEvaluation["timeout_kind"] === "process_timeout",
    "A child exceeding the timeout must be terminated and rejected."
);

$rawMarker = "fixture-sensitive-error-marker";
$apiFailure = $runFixture(
    'process.stderr.write("PADDLEOCR_DIAG:upstream_api_error\n' . $rawMarker
    . '\n");process.stdout.write(JSON.stringify({success:false,message:"PaddleOCR request failed.",error_category:"upstream_api_error"}));process.exitCode=1;'
);
$apiFailureResult = paddleocr_evaluate_node_process($apiFailure);
assert_paddleocr_process(
    $apiFailureResult["success"] === false
        && $apiFailureResult["category"] === "upstream_api_error"
        && strpos(json_encode($apiFailureResult), $rawMarker) === false
        && $apiFailure["stderr_category"] === "upstream_api_error",
    "API failures must retain only a safe category, not raw stderr."
);

$geminiFailure = $runFixture(
    'process.stderr.write("GEMINI_DIAG:api_key_missing\n");process.stdout.write(JSON.stringify({success:false,message:"Gemini OCR request failed.",error_category:"api_key_missing"}));process.exitCode=1;'
);
$geminiFailureResult = paddleocr_evaluate_node_process($geminiFailure);
assert_paddleocr_process(
    $geminiFailureResult["success"] === false
        && $geminiFailureResult["category"] === "api_key_missing"
        && $geminiFailure["stderr_category"] === "api_key_missing"
        && paddleocr_safe_error_category("unsupported_image_format") === "unsupported_image_format",
    "The PHP process bridge must accept only allowlisted Gemini OCR failure categories."
);

$proxyConfigurationPayload = json_encode([
    "success" => false,
    "message" => "Gemini OCR request failed.",
    "error_category" => "configuration_error",
    "http_status" => 503,
    "proxy_error_message" => "SUPABASE_URL_MISSING"
]);
$proxyConfigurationExecution = $runFixture(
    'process.stderr.write("GEMINI_DIAG:configuration_error\n");'
    . 'process.stdout.write(' . json_encode($proxyConfigurationPayload) . ');'
    . "process.exitCode=1;"
);
$proxyConfigurationEvaluation = paddleocr_evaluate_node_process(
    $proxyConfigurationExecution
);
assert_paddleocr_process(
    $proxyConfigurationEvaluation["category"] === "configuration_error"
        && $proxyConfigurationEvaluation["http_status"] === 503
        && $proxyConfigurationEvaluation["proxy_error_message"] === "SUPABASE_URL_MISSING",
    "A Vercel 503 configuration failure must retain its safe category, HTTP status, and message."
);

$invalidPayload = [
    "started" => true,
    "timed_out" => false,
    "exit_code" => 0,
    "stdout" => '{"success":true}',
    "stdout_bytes" => 15,
    "stderr_category" => null,
    "failure_category" => null
];
assert_paddleocr_process(
    paddleocr_evaluate_node_process($invalidPayload)["category"] === "invalid_ocr_result",
    "A JSON success flag without the required OCR output fields must be rejected."
);

$safeFailurePayload = [
    "success" => false,
    "message" => "PaddleOCR request failed.",
    "error_category" => "authentication_error",
    "http_status" => 403,
    "provider_code" => 12004,
    "provider_status" => "PERMISSION_DENIED",
    "provider_reason" => null,
    "network_code" => "UND_ERR_SOCKET",
    "timeout_kind" => "request_timeout",
    "request_phase" => "job_submission",
    "retry_count" => 1,
    "network_error_name" => "TypeError",
    "network_error_code" => null,
    "network_error_message" => "fetch failed",
    "network_cause_name" => "SocketError",
    "network_cause_code" => "UND_ERR_SOCKET",
    "network_cause_message" => "other side closed"
];
$safeFailureExecution = [
    "started" => true,
    "timed_out" => false,
    "exit_code" => 1,
    "stdout" => json_encode($safeFailurePayload),
    "stdout_bytes" => strlen(json_encode($safeFailurePayload)),
    "stderr_category" => "authentication_error",
    "failure_category" => null
];
$safeFailureEvaluation = paddleocr_evaluate_node_process($safeFailureExecution);
assert_paddleocr_process(
    $safeFailureEvaluation["category"] === "authentication_error"
        && $safeFailureEvaluation["http_status"] === 403
        && $safeFailureEvaluation["provider_code"] === 12004
            && $safeFailureEvaluation["provider_status"] === "PERMISSION_DENIED"
            && $safeFailureEvaluation["provider_reason"] === null
        && $safeFailureEvaluation["network_code"] === "UND_ERR_SOCKET"
        && $safeFailureEvaluation["network_error_name"] === "TypeError"
        && $safeFailureEvaluation["network_error_code"] === null
        && $safeFailureEvaluation["network_error_message"] === "fetch failed"
        && $safeFailureEvaluation["network_cause_name"] === "SocketError"
        && $safeFailureEvaluation["network_cause_code"] === "UND_ERR_SOCKET"
        && $safeFailureEvaluation["network_cause_message"] === "other side closed"
        && $safeFailureEvaluation["timeout_kind"] === "request_timeout"
        && $safeFailureEvaluation["request_phase"] === "job_submission"
        && $safeFailureEvaluation["retry_count"] === 1,
    "Only validated upstream diagnostics must pass through the PHP evaluator."
);

$preconditionPayload = $safeFailurePayload;
$preconditionPayload["http_status"] = 400;
$preconditionPayload["provider_code"] = 400;
$preconditionPayload["provider_status"] = "FAILED_PRECONDITION";
$preconditionPayload["provider_reason"] = "unsupported_location";
$preconditionPayload["error_category"] = "invalid_request";
$preconditionExecution = $safeFailureExecution;
$preconditionExecution["stdout"] = json_encode($preconditionPayload);
$preconditionExecution["stdout_bytes"] = strlen($preconditionExecution["stdout"]);
$preconditionEvaluation = paddleocr_evaluate_node_process($preconditionExecution);
assert_paddleocr_process(
    $preconditionEvaluation["category"] === "invalid_request"
        && $preconditionEvaluation["http_status"] === 400
        && $preconditionEvaluation["provider_status"] === "FAILED_PRECONDITION"
        && $preconditionEvaluation["provider_reason"] === "unsupported_location",
    "The PHP log path must pass through only an allowlisted precondition classification."
);

$unsafeFailurePayload = $safeFailurePayload;
$unsafeFailurePayload["http_status"] = 999;
$unsafeFailurePayload["provider_code"] = "secret-token-value";
$unsafeFailurePayload["provider_status"] = "JAMIE_Q_SAMPLE";
$unsafeFailurePayload["provider_reason"] =
    "student name Jamie Q Sample LRN 123456789012";
$unsafeFailurePayload["provider_message"] =
    "report card: Grade 8 average 91.25; student name: Jamie Q Sample; "
    . "LRN=123456789012; phone=+639171234567; email=student@example.test; "
    . "API key=AIzaSyDUMMY123456789012345678901234567890; "
    . "Bearer fixture-token; malformed provider message";
$unsafeFailurePayload["proxy_error_message"] =
    "student name Jamie Sample; signed URL " . $rawMarker;
$unsafeFailurePayload["network_code"] = "raw provider failure response";
$unsafeFailurePayload["network_error_name"] = "Bearer secret-token-value";
$unsafeFailurePayload["network_error_code"] = "raw provider failure response";
$unsafeFailurePayload["network_error_message"] = "uploaded document content";
$unsafeFailurePayload["network_cause_name"] = "https://private-host.invalid";
$unsafeFailurePayload["network_cause_code"] = "Authorization: secret";
$unsafeFailurePayload["network_cause_message"] = "document secret";
$unsafeFailurePayload["timeout_kind"] = "raw provider failure detail";
$unsafeFailurePayload["request_phase"] = "https://private-host.invalid";
$unsafeFailurePayload["retry_count"] = -1;
$unsafeFailureExecution = $safeFailureExecution;
$unsafeFailureExecution["stdout"] = json_encode($unsafeFailurePayload);
$unsafeFailureExecution["stdout_bytes"] = strlen($unsafeFailureExecution["stdout"]);
$unsafeFailureEvaluation = paddleocr_evaluate_node_process($unsafeFailureExecution);
$unsafeFailureEvaluationJson = json_encode($unsafeFailureEvaluation);
$privateProviderValues = [
    "Grade 8 average 91.25",
    "Jamie Q Sample",
    "JAMIE_Q_SAMPLE",
    "student name Jamie Q Sample LRN 123456789012",
    "123456789012",
    "+639171234567",
    "student@example.test",
    "AIzaSyDUMMY123456789012345678901234567890",
    "fixture-token",
    "malformed provider message"
];
$providerTextAbsent = is_string($unsafeFailureEvaluationJson)
    && !array_key_exists("provider_message", $unsafeFailureEvaluation);
foreach ($privateProviderValues as $privateValue) {
    $providerTextAbsent = $providerTextAbsent
        && strpos($unsafeFailureEvaluationJson, $privateValue) === false;
}
assert_paddleocr_process(
    $unsafeFailureEvaluation["http_status"] === null
        && $unsafeFailureEvaluation["provider_code"] === null
        && $unsafeFailureEvaluation["provider_status"] === null
        && $unsafeFailureEvaluation["provider_reason"] === null
        && $unsafeFailureEvaluation["network_code"] === null
        && $unsafeFailureEvaluation["network_error_name"] === null
        && $unsafeFailureEvaluation["network_error_code"] === null
        && $unsafeFailureEvaluation["network_error_message"] === null
        && $unsafeFailureEvaluation["network_cause_name"] === null
        && $unsafeFailureEvaluation["network_cause_code"] === null
        && $unsafeFailureEvaluation["network_cause_message"] === null
        && $unsafeFailureEvaluation["timeout_kind"] === null
        && $unsafeFailureEvaluation["request_phase"] === null
        && $unsafeFailureEvaluation["retry_count"] === null
        && $unsafeFailureEvaluation["proxy_error_message"] === null
        && $providerTextAbsent,
    "Untrusted provider text must be dropped before diagnostics reach the server log path."
);

$processSource = file_get_contents(
    dirname(__DIR__) . DIRECTORY_SEPARATOR . "ocr" . DIRECTORY_SEPARATOR . "process_ocr.php"
);
assert_paddleocr_process(
    is_string($processSource)
        && strpos($processSource, "provider_message") === false
        && strpos($processSource, 'proxy_error_message="') !== false
        && strpos($processSource, '"configuration_error"') !== false
        && strpos($processSource, 'paddleocr_public_error_message($category),') !== false
        && strpos($processSource, '["request_id" => $requestId]') !== false
        && paddleocr_public_error_message("configuration_error")
            === "OCR service is not configured. Please contact support."
        && paddleocr_public_error_message("invalid_request")
            === "OCR service could not process the image. Please try again later.",
    "The endpoint must keep provider messages out of logs and preserve its fixed public error response."
);

$tokenEnvironment = paddleocr_child_process_environment(
    $environment,
    "fixture-child-token"
);
$tokenEnvironment["PADDLEOCR_TEST_EXPECTED"] = "fixture-child-token";
$tokenScript = 'process.exit(process.env.PADDLEOCR_ACCESS_TOKEN === process.env.PADDLEOCR_TEST_EXPECTED ? 0 : 1);';
$tokenCommand = [$nodeExecutable, "--input-type=commonjs", "-e", $tokenScript];
assert_paddleocr_process(
    !in_array("fixture-child-token", $tokenCommand, true)
        && strpos(implode(" ", $tokenCommand), "fixture-child-token") === false
        && $tokenEnvironment["PADDLEOCR_ACCESS_TOKEN"] === "fixture-child-token",
    "The token must be present in the child environment and absent from command arguments."
);

$runnerEnvironment = $environment;
unset($runnerEnvironment["GEMINI_API_KEY"], $runnerEnvironment["GEMINI_MODEL"]);
$runnerExecution = paddleocr_execute_node_process(
    [$nodeExecutable, __DIR__ . "/../ocr/run_ocr.mjs", "synthetic-image.jpg"],
    $runnerEnvironment,
    dirname(__DIR__),
    5
);
$runnerEvaluation = paddleocr_evaluate_node_process($runnerExecution);
$runnerPayload = json_decode(trim($runnerExecution["stdout"]), true);
assert_paddleocr_process(
    $runnerEvaluation["success"] === false
        && $runnerEvaluation["category"] === "api_key_missing"
        && is_array($runnerPayload)
        && ($runnerPayload["error_category"] ?? null) === "api_key_missing"
        && substr_count(trim($runnerExecution["stdout"]), "\n") === 0
        && $runnerExecution["stderr_category"] === "api_key_missing",
    "The real Gemini runner must emit one safe JSON failure without contacting the provider when its key is missing."
);

echo "PaddleOCR process tests passed." . PHP_EOL;
