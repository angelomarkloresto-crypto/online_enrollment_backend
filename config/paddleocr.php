<?php

function paddleocr_normalize_access_token(mixed $token): ?string
{
    if (!is_string($token)) {
        return null;
    }

    $token = trim($token);
    return $token === "" ? null : $token;
}

function paddleocr_load_access_token(?string $privateConfigPath = null): ?string
{
    $environmentValues = [
        getenv("PADDLEOCR_ACCESS_TOKEN"),
        $_ENV["PADDLEOCR_ACCESS_TOKEN"] ?? null,
        $_SERVER["PADDLEOCR_ACCESS_TOKEN"] ?? null
    ];
    foreach ($environmentValues as $value) {
        $token = paddleocr_normalize_access_token($value);
        if ($token !== null) {
            return $token;
        }
    }

    $privateConfigPath ??= __DIR__ . DIRECTORY_SEPARATOR
        . "private-config" . DIRECTORY_SEPARATOR . "paddleocr-token.php";
    if (!is_file($privateConfigPath) || !is_readable($privateConfigPath)) {
        return null;
    }

    try {
        $configuration = require $privateConfigPath;
    } catch (Throwable $exception) {
        error_log("PaddleOCR private token configuration could not be loaded.");
        return null;
    }

    if (!is_array($configuration)) {
        return null;
    }

    return paddleocr_normalize_access_token(
        $configuration["PADDLEOCR_ACCESS_TOKEN"] ?? null
    );
}

function paddleocr_child_process_environment(array $environment, string $token): array
{
    $token = paddleocr_normalize_access_token($token);
    if ($token === null) {
        throw new InvalidArgumentException("A PaddleOCR token is required.");
    }

    $environment["PADDLEOCR_ACCESS_TOKEN"] = $token;
    return $environment;
}
