<?php

require_once __DIR__ . "/../config/paddleocr.php";
require_once __DIR__ . "/../config/gemini.php";

function assert_paddleocr_token(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function write_paddleocr_test_config(string $token): string
{
    $path = tempnam(sys_get_temp_dir(), "paddleocr-token-test-");
    if ($path === false) {
        throw new RuntimeException("Could not prepare the PaddleOCR token test.");
    }

    $source = "<?php return [\"PADDLEOCR_ACCESS_TOKEN\" => "
        . var_export($token, true) . "];";
    if (file_put_contents($path, $source) === false) {
        unlink($path);
        throw new RuntimeException("Could not prepare the PaddleOCR token test.");
    }

    return $path;
}

$originalEnvironmentToken = getenv("PADDLEOCR_ACCESS_TOKEN");
$hadEnvToken = array_key_exists("PADDLEOCR_ACCESS_TOKEN", $_ENV);
$originalEnvToken = $_ENV["PADDLEOCR_ACCESS_TOKEN"] ?? null;
$hadServerToken = array_key_exists("PADDLEOCR_ACCESS_TOKEN", $_SERVER);
$originalServerToken = $_SERVER["PADDLEOCR_ACCESS_TOKEN"] ?? null;
$configPath = write_paddleocr_test_config("local-test-token");
$emptyConfigPath = write_paddleocr_test_config(" \t ");
$missingConfigPath = $configPath . ".missing";

try {
    putenv("PADDLEOCR_ACCESS_TOKEN=environment-test-token");
    $_ENV["PADDLEOCR_ACCESS_TOKEN"] = "superglobal-test-token";
    $_SERVER["PADDLEOCR_ACCESS_TOKEN"] = "server-test-token";
    assert_paddleocr_token(
        paddleocr_load_access_token($configPath) === "environment-test-token",
        "The environment variable must take precedence over local configuration."
    );

    putenv("PADDLEOCR_ACCESS_TOKEN= \t ");
    unset($_ENV["PADDLEOCR_ACCESS_TOKEN"], $_SERVER["PADDLEOCR_ACCESS_TOKEN"]);
    assert_paddleocr_token(
        paddleocr_load_access_token($configPath) === "local-test-token",
        "The private local configuration must be used when the environment token is empty."
    );

    assert_paddleocr_token(
        paddleocr_load_access_token($emptyConfigPath) === null
            && paddleocr_load_access_token($missingConfigPath) === null,
        "Missing, whitespace-only, and absent local tokens must be treated as unconfigured."
    );

    $baseEnvironment = getenv();
    assert_paddleocr_token(is_array($baseEnvironment), "The inherited process environment must be available.");
    $baseEnvironment["PADDLEOCR_TEST_EXPECTED"] = "child-test-token";
    $childEnvironment = paddleocr_child_process_environment(
        $baseEnvironment,
        "child-test-token"
    );
    assert_paddleocr_token(
        $childEnvironment["PADDLEOCR_ACCESS_TOKEN"] === "child-test-token"
            && $childEnvironment["PADDLEOCR_TEST_EXPECTED"] === "child-test-token"
            && $childEnvironment["PATH"] === ($baseEnvironment["PATH"] ?? null),
        "The OCR child environment must contain the token and preserve inherited variables."
    );

    $nodeSource = 'process.exit(process.env.PADDLEOCR_ACCESS_TOKEN === process.env.PADDLEOCR_TEST_EXPECTED ? 0 : 1);';
    $nodeExecutable = getenv("NODE_BINARY");
    if (!is_string($nodeExecutable) || trim($nodeExecutable) === "") {
        $nodeExecutable = PHP_OS_FAMILY === "Windows" ? "node.exe" : "node";
    }
    $command = [$nodeExecutable, "--input-type=commonjs", "-e", $nodeSource];
    assert_paddleocr_token(
        !in_array("child-test-token", $command, true),
        "The token must not be included in the child command arguments."
    );

    $descriptors = [
        0 => ["pipe", "r"],
        1 => ["pipe", "w"],
        2 => ["pipe", "w"]
    ];
    $process = proc_open($command, $descriptors, $pipes, __DIR__, $childEnvironment);
    assert_paddleocr_token(is_resource($process), "Could not start the Node environment test.");
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    assert_paddleocr_token(
        $exitCode === 0 && $stdout === "" && $stderr === "",
        "The Node child process must receive the token through its environment without printing it."
    );

    $ocrRunner = file_get_contents(__DIR__ . "/../ocr/run_ocr.mjs");
    $ocrEndpoint = file_get_contents(__DIR__ . "/../ocr/process_ocr.php");
    assert_paddleocr_token(
        is_string($ocrRunner)
            && strpos($ocrRunner, "process.env.GEMINI_API_KEY") !== false
            && strpos($ocrRunner, "process.env.GEMINI_MODEL") !== false
            && strpos($ocrRunner, 'const DEFAULT_MODEL = "gemini-3.1-flash-lite"') !== false
            && strpos($ocrRunner, "structured_data: parsed.extractedData") !== false
            && strpos($ocrRunner, "GEMINI_DIAG:") !== false
            && is_string($ocrEndpoint)
            && strpos($ocrEndpoint, "gemini_load_api_key()") !== false
            && strpos($ocrEndpoint, "gemini_child_process_environment") !== false
            && strpos($ocrEndpoint, '"document_type" => $documentType') !== false
            && strpos($ocrEndpoint, '"extracted_data" => $extractedData') !== false
            && strpos($ocrEndpoint, '"average" => $extractedData["average_grade"]') !== false
            && strpos($ocrEndpoint, '"requires_review" => $requiresReview') !== false,
        "The Gemini runner must use server environment configuration and preserve the PHP response contract."
    );
} finally {
    if ($originalEnvironmentToken === false) {
        putenv("PADDLEOCR_ACCESS_TOKEN");
    } else {
        putenv("PADDLEOCR_ACCESS_TOKEN=" . $originalEnvironmentToken);
    }
    if ($hadEnvToken) {
        $_ENV["PADDLEOCR_ACCESS_TOKEN"] = $originalEnvToken;
    } else {
        unset($_ENV["PADDLEOCR_ACCESS_TOKEN"]);
    }
    if ($hadServerToken) {
        $_SERVER["PADDLEOCR_ACCESS_TOKEN"] = $originalServerToken;
    } else {
        unset($_SERVER["PADDLEOCR_ACCESS_TOKEN"]);
    }

    foreach ([$configPath, $emptyConfigPath] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

echo "PaddleOCR token loading tests passed." . PHP_EOL;
