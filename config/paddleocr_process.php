<?php

function paddleocr_safe_error_category(mixed $category): ?string
{
    $allowedCategories = [
        "empty_stdout",
        "authentication_error",
        "api_key_missing",
        "configuration_error",
        "invalid_json",
        "invalid_ocr_result",
        "invalid_provider_response",
        "invalid_request",
        "job_failed",
        "network_error",
        "ocr_execution_failed",
        "process_exit_nonzero",
        "process_io_failed",
        "process_start_failed",
        "process_status_failed",
        "process_timeout",
        "runner_output_failed",
        "sdk_close_failed",
        "sdk_initialization_failed",
        "stderr_capture_failed",
        "stdout_read_failed",
        "stdout_too_large",
        "token_missing",
        "upstream_api_error",
        "upstream_timeout",
        "provider_error",
        "rate_limited",
        "unsupported_image_format"
    ];

    return is_string($category) && in_array($category, $allowedCategories, true)
        ? $category
        : null;
}

function paddleocr_safe_http_status(mixed $status): ?int
{
    return is_int($status) && $status >= 100 && $status <= 599
        ? $status
        : null;
}

function paddleocr_safe_provider_code(mixed $code): ?int
{
    if (is_string($code) && preg_match('/^[0-9]{1,9}$/', $code)) {
        $code = (int)$code;
    }

    return is_int($code) && $code > 0 && $code <= 999999999
        ? $code
        : null;
}

function paddleocr_safe_provider_status(mixed $status): ?string
{
    $allowedStatuses = [
        "ABORTED",
        "ALREADY_EXISTS",
        "CANCELLED",
        "DATA_LOSS",
        "DEADLINE_EXCEEDED",
        "FAILED_PRECONDITION",
        "INTERNAL",
        "INVALID_ARGUMENT",
        "NOT_FOUND",
        "OUT_OF_RANGE",
        "PERMISSION_DENIED",
        "RESOURCE_EXHAUSTED",
        "UNAUTHENTICATED",
        "UNAVAILABLE",
        "UNIMPLEMENTED",
        "UNKNOWN"
    ];

    return is_string($status) && in_array($status, $allowedStatuses, true)
        ? $status
        : null;
}

function paddleocr_safe_provider_reason(mixed $reason): ?string
{
    $allowedReasons = [
        "precondition_unclassified",
        "unsupported_location"
    ];

    return is_string($reason) && in_array($reason, $allowedReasons, true)
        ? $reason
        : null;
}

function paddleocr_safe_network_code(mixed $code): ?string
{
    $allowedCodes = [
        "CERT_HAS_EXPIRED",
        "ECONNABORTED",
        "ECONNREFUSED",
        "ECONNRESET",
        "EAI_AGAIN",
        "EHOSTUNREACH",
        "ENETUNREACH",
        "ENOTFOUND",
        "EPIPE",
        "ETIMEDOUT",
        "ERR_NETWORK",
        "ERR_TLS_CERT_ALTNAME_INVALID",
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

function paddleocr_safe_error_name(mixed $name): ?string
{
    return is_string($name)
        && preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $name) === 1
            ? $name
            : null;
}

function paddleocr_safe_error_message(mixed $message): ?string
{
    $allowedMessages = [
        "fetch failed",
        "other side closed",
        "socket hang up",
        "connect timeout error",
        "headers timeout error",
        "body timeout error",
        "certificate has expired",
        "self-signed certificate",
        "unable to verify the first certificate",
        "TLS connection ended before establishment",
        "connect ECONNRESET",
        "connect ECONNREFUSED",
        "connect ETIMEDOUT",
        "connect EPIPE",
        "read ECONNRESET",
        "read ECONNREFUSED",
        "read ETIMEDOUT",
        "read EPIPE",
        "write ECONNRESET",
        "write ECONNREFUSED",
        "write ETIMEDOUT",
        "write EPIPE",
        "getaddrinfo EAI_AGAIN",
        "getaddrinfo ENODATA",
        "getaddrinfo ENOTFOUND",
        "unrecognized network failure"
    ];

    return is_string($message) && in_array($message, $allowedMessages, true)
        ? $message
        : null;
}

function paddleocr_safe_proxy_error_message(mixed $message): ?string
{
    $allowedMessages = [
        "GEMINI_API_KEY_MISSING",
        "GEMINI_PROVIDER_FAILURE",
        "GEMINI_RATE_LIMITED",
        "GEMINI_RESPONSE_INVALID",
        "OCR_IMAGE_UNSUPPORTED",
        "OCR_PROXY_CONFIGURATION_ERROR",
        "OCR_PROXY_FAILURE",
        "OCR_REQUEST_INVALID",
        "PROXY_AUTHENTICATION_FAILED",
        "PROXY_SECRET_MISSING_OR_INVALID",
        "SUPABASE_URL_MISSING",
        "UPSTREAM_NETWORK_FAILURE",
        "UPSTREAM_REQUEST_TIMEOUT"
    ];

    return is_string($message) && in_array($message, $allowedMessages, true)
        ? $message
        : null;
}

function paddleocr_safe_request_phase(mixed $phase): ?string
{
    $allowedPhases = [
        "job_submission",
        "job_poll",
        "result_download",
        "other_request"
    ];

    return is_string($phase) && in_array($phase, $allowedPhases, true)
        ? $phase
        : null;
}

function paddleocr_safe_timeout_kind(mixed $kind): ?string
{
    $allowedKinds = [
        "connection_timeout",
        "network_timeout",
        "poll_timeout",
        "process_timeout",
        "request_timeout"
    ];

    return is_string($kind) && in_array($kind, $allowedKinds, true)
        ? $kind
        : null;
}

function paddleocr_node_failure_diagnostics(array $payload): array
{
    return [
        "http_status" => paddleocr_safe_http_status(
            $payload["http_status"] ?? null
        ),
        "provider_code" => paddleocr_safe_provider_code(
            $payload["provider_code"] ?? null
        ),
        "provider_status" => paddleocr_safe_provider_status(
            $payload["provider_status"] ?? null
        ),
        "provider_reason" => paddleocr_safe_provider_reason(
            $payload["provider_reason"] ?? null
        ),
        "proxy_error_message" => paddleocr_safe_proxy_error_message(
            $payload["proxy_error_message"] ?? null
        ),
        "network_code" => paddleocr_safe_network_code(
            $payload["network_code"] ?? null
        ),
        "network_error_name" => paddleocr_safe_error_name(
            $payload["network_error_name"] ?? null
        ),
        "network_error_code" => paddleocr_safe_network_code(
            $payload["network_error_code"] ?? null
        ),
        "network_error_message" => paddleocr_safe_error_message(
            $payload["network_error_message"] ?? null
        ),
        "network_cause_name" => paddleocr_safe_error_name(
            $payload["network_cause_name"] ?? null
        ),
        "network_cause_code" => paddleocr_safe_network_code(
            $payload["network_cause_code"] ?? null
        ),
        "network_cause_message" => paddleocr_safe_error_message(
            $payload["network_cause_message"] ?? null
        ),
        "timeout_kind" => paddleocr_safe_timeout_kind(
            $payload["timeout_kind"] ?? null
        ),
        "request_phase" => paddleocr_safe_request_phase(
            $payload["request_phase"] ?? null
        ),
        "retry_count" => is_int($payload["retry_count"] ?? null)
            && $payload["retry_count"] >= 0
            && $payload["retry_count"] <= 100
                ? $payload["retry_count"]
                : null
    ];
}

function paddleocr_child_stderr_category(string $stderrPath): ?string
{
    $stream = @fopen($stderrPath, "rb");
    if ($stream === false) {
        return null;
    }

    $diagnostic = fread($stream, 8192);
    fclose($stream);
    if (!is_string($diagnostic)
        || !preg_match('/^(?:PADDLEOCR|GEMINI)_DIAG:([a-z0-9_]+)$/m', $diagnostic, $matches)) {
        return null;
    }

    return paddleocr_safe_error_category($matches[1]);
}

function paddleocr_stop_child_process($process, ?int &$exitCode): void
{
    @proc_terminate($process);
    $terminationDeadline = microtime(true) + 1.0;

    do {
        $status = @proc_get_status($process);
        if (!is_array($status)) {
            break;
        }
        if (!$status["running"]) {
            paddleocr_capture_child_exit_code($status, $exitCode);
            return;
        }
        usleep(10000);
    } while (microtime(true) < $terminationDeadline);

    @proc_terminate($process, 9);
}

function paddleocr_capture_child_exit_code(array $status, ?int &$exitCode): void
{
    if (is_int($status["exitcode"] ?? null) && $status["exitcode"] >= 0) {
        $exitCode = $status["exitcode"];
    } elseif (($status["signaled"] ?? false) === true
        && is_int($status["termsig"] ?? null)
        && $status["termsig"] > 0) {
        $exitCode = 128 + $status["termsig"];
    }
}

function paddleocr_execute_node_process(
    array $command,
    array $environment,
    string $workingDirectory,
    int $timeoutSeconds = 960
): array {
    $stdoutPath = tempnam(sys_get_temp_dir(), "paddleocr-stdout-");
    if ($stdoutPath === false) {
        return [
            "started" => false,
            "timed_out" => false,
            "exit_code" => null,
            "stdout" => "",
            "stdout_bytes" => 0,
            "stderr_category" => null,
            "failure_category" => "stdout_read_failed"
        ];
    }

    $stderrPath = tempnam(sys_get_temp_dir(), "paddleocr-stderr-");
    if ($stderrPath === false) {
        unlink($stdoutPath);
        return [
            "started" => false,
            "timed_out" => false,
            "exit_code" => null,
            "stdout" => "",
            "stdout_bytes" => 0,
            "stderr_category" => null,
            "failure_category" => "stderr_capture_failed"
        ];
    }

    $descriptors = [
        0 => ["pipe", "r"],
        1 => ["file", $stdoutPath, "w"],
        2 => ["file", $stderrPath, "w"]
    ];
    try {
        $process = @proc_open(
            $command,
            $descriptors,
            $pipes,
            $workingDirectory,
            $environment
        );
    } catch (Throwable $exception) {
        $process = false;
    }
    if (!is_resource($process)) {
        $stderrCategory = paddleocr_child_stderr_category($stderrPath);
        unlink($stdoutPath);
        unlink($stderrPath);
        return [
            "started" => false,
            "timed_out" => false,
            "exit_code" => null,
            "stdout" => "",
            "stdout_bytes" => 0,
            "stderr_category" => $stderrCategory,
            "failure_category" => "process_start_failed"
        ];
    }

    $observedExitCode = null;
    $timedOut = false;
    $failureCategory = null;
    $stdoutLimit = 8 * 1024 * 1024;
    $deadline = microtime(true) + max(1, $timeoutSeconds);

    try {
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }
        while (true) {
            $status = @proc_get_status($process);
            if (!is_array($status)) {
                $failureCategory = "process_status_failed";
                paddleocr_stop_child_process($process, $observedExitCode);
                break;
            }
            if (!$status["running"]) {
                paddleocr_capture_child_exit_code($status, $observedExitCode);
                break;
            }

            clearstatcache(true, $stdoutPath);
            $currentOutputSize = @filesize($stdoutPath);
            if (!is_int($currentOutputSize)) {
                $failureCategory = "stdout_read_failed";
                paddleocr_stop_child_process($process, $observedExitCode);
                break;
            }
            if ($currentOutputSize > $stdoutLimit) {
                $failureCategory = "stdout_too_large";
                paddleocr_stop_child_process($process, $observedExitCode);
                break;
            }
            if (microtime(true) >= $deadline) {
                $timedOut = true;
                paddleocr_stop_child_process($process, $observedExitCode);
                break;
            }

            usleep(10000);
        }
    } catch (Throwable $exception) {
        $failureCategory = "process_io_failed";
        paddleocr_stop_child_process($process, $observedExitCode);
    } finally {
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        $status = @proc_get_status($process);
        if (is_array($status) && $status["running"]) {
            paddleocr_stop_child_process($process, $observedExitCode);
        } elseif (is_array($status)
            && !$status["running"]) {
            paddleocr_capture_child_exit_code($status, $observedExitCode);
        }

        $closedExitCode = @proc_close($process);
        if (($observedExitCode === null || $observedExitCode < 0)
            && is_int($closedExitCode)) {
            $observedExitCode = $closedExitCode;
        }
    }

    clearstatcache(true, $stdoutPath);
    $stdoutBytes = @filesize($stdoutPath);
    if (!is_int($stdoutBytes)) {
        $stdoutBytes = 0;
        $failureCategory ??= "stdout_read_failed";
    }
    $stdout = "";
    if ($stdoutBytes <= $stdoutLimit) {
        $capturedOutput = @file_get_contents($stdoutPath);
        if (is_string($capturedOutput)) {
            $stdout = $capturedOutput;
        } else {
            $failureCategory ??= "stdout_read_failed";
        }
    } else {
        $failureCategory ??= "stdout_too_large";
    }

    $stderrCategory = paddleocr_child_stderr_category($stderrPath);
    unlink($stdoutPath);
    unlink($stderrPath);

    return [
        "started" => true,
        "timed_out" => $timedOut,
        "exit_code" => $observedExitCode,
        "stdout" => $stdout,
        "stdout_bytes" => $stdoutBytes,
        "stderr_category" => $stderrCategory,
        "failure_category" => $failureCategory
    ];
}

function paddleocr_evaluate_node_process(array $execution): array
{
    $failureCategory = paddleocr_safe_error_category(
        $execution["failure_category"] ?? null
    );
    if ($failureCategory !== null) {
        return ["success" => false, "category" => $failureCategory];
    }
    if (($execution["started"] ?? false) !== true) {
        return ["success" => false, "category" => "process_start_failed"];
    }
    if (($execution["timed_out"] ?? false) === true) {
        return [
            "success" => false,
            "category" => "process_timeout",
            "timeout_kind" => "process_timeout"
        ];
    }

    $stdout = $execution["stdout"] ?? null;
    if (!is_string($stdout) || trim($stdout) === "") {
        $stderrCategory = paddleocr_safe_error_category(
            $execution["stderr_category"] ?? null
        );
        if ($stderrCategory !== null) {
            return ["success" => false, "category" => $stderrCategory];
        }
        if (is_int($execution["exit_code"] ?? null)
            && $execution["exit_code"] !== 0) {
            return ["success" => false, "category" => "process_start_failed"];
        }
        return [
            "success" => false,
            "category" => "empty_stdout"
        ];
    }

    $payload = json_decode(trim($stdout), true);
    if (json_last_error() !== JSON_ERROR_NONE || !is_array($payload)) {
        return ["success" => false, "category" => "invalid_json"];
    }

    $payloadCategory = paddleocr_safe_error_category(
        $payload["error_category"] ?? null
    );
    $stderrCategory = paddleocr_safe_error_category(
        $execution["stderr_category"] ?? null
    );
    $diagnostics = paddleocr_node_failure_diagnostics($payload);
    $exitCode = $execution["exit_code"] ?? null;
    if (!is_int($exitCode) || $exitCode !== 0) {
        return array_merge([
            "success" => false,
            "category" => $payloadCategory
                ?? $stderrCategory
                ?? "process_exit_nonzero"
        ], $diagnostics);
    }
    if (($payload["success"] ?? false) !== true) {
        return array_merge([
            "success" => false,
            "category" => $payloadCategory
                ?? $stderrCategory
                ?? "ocr_execution_failed"
        ], $diagnostics);
    }
    if (!is_array($payload["pages"] ?? null)
        || count($payload["pages"]) === 0
        || !is_string($payload["text"] ?? null)
        || trim($payload["text"]) === "") {
        return ["success" => false, "category" => "invalid_ocr_result"];
    }
    foreach ($payload["pages"] as $page) {
        if (!is_array($page) || !is_string($page["text"] ?? null)) {
            return ["success" => false, "category" => "invalid_ocr_result"];
        }
    }

    return [
        "success" => true,
        "category" => null,
        "payload" => $payload
    ];
}

function paddleocr_public_error_message(string $category): string
{
    switch ($category) {
        case "process_timeout":
        case "upstream_timeout":
            return "OCR processing timed out. Please try again.";
        case "api_key_missing":
        case "configuration_error":
            return "OCR service is not configured. Please contact support.";
        case "unsupported_image_format":
            return "Please upload a valid JPEG or PNG image.";
        case "rate_limited":
            return "OCR service is busy. Please try again later.";
        case "network_error":
            return "OCR service is temporarily unreachable. Please try again later.";
        case "authentication_error":
        case "invalid_request":
        case "provider_error":
        case "job_failed":
        case "upstream_api_error":
            return "OCR service could not process the image. Please try again later.";
        case "invalid_provider_response":
        case "empty_stdout":
        case "invalid_json":
        case "invalid_ocr_result":
            return "OCR service returned an invalid result. Please try again.";
        case "process_start_failed":
            return "OCR service could not be started. Please try again later.";
        default:
            return "OCR processing failed. Please try again later.";
    }
}
