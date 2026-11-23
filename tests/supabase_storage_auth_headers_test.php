<?php

require_once __DIR__ . "/../config/supabase_storage.php";

function assert_storage_auth_headers(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function with_storage_environment(array $values, callable $callback): void
{
    $originalValues = [];
    foreach ($values as $name => $value) {
        $originalValues[$name] = getenv($name);
    }

    try {
        foreach ($values as $name => $value) {
            $updated = $value === null
                ? putenv($name)
                : putenv($name . "=" . $value);
            if (!$updated) {
                throw new RuntimeException("Could not prepare Storage configuration test.");
            }
        }
        $callback();
    } finally {
        foreach ($originalValues as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . "=" . $value);
            }
        }
    }
}

$legacyFallbackKey = "eyJfallback-test.jwt";
assert_storage_auth_headers(
    supabase_storage_select_api_key("sb_secret_primary-test", $legacyFallbackKey)
        === "sb_secret_primary-test",
    "SUPABASE_SECRET_KEY must take precedence when both keys are configured."
);
assert_storage_auth_headers(
    supabase_storage_select_api_key(null, $legacyFallbackKey) === $legacyFallbackKey,
    "The legacy service-role key must be used when the primary key is unset."
);
assert_storage_auth_headers(
    supabase_storage_select_api_key("  ", $legacyFallbackKey) === $legacyFallbackKey,
    "The legacy service-role key must be used when the primary key is empty."
);

with_storage_environment(
    [
        "SUPABASE_URL" => "https://storage-config-test.supabase.co",
        "SUPABASE_SECRET_KEY" => "sb_secret_primary-test",
        "SUPABASE_SERVICE_ROLE_KEY" => $legacyFallbackKey
    ],
    function (): void {
        $configuration = supabase_storage_configuration();
        assert_storage_auth_headers(
            $configuration["auth_headers"] === ["apikey: sb_secret_primary-test"],
            "Storage configuration must read SUPABASE_SECRET_KEY before the legacy variable."
        );
    }
);
with_storage_environment(
    [
        "SUPABASE_URL" => "https://storage-config-test.supabase.co",
        "SUPABASE_SECRET_KEY" => null,
        "SUPABASE_SERVICE_ROLE_KEY" => $legacyFallbackKey
    ],
    function () use ($legacyFallbackKey): void {
        $configuration = supabase_storage_configuration();
        assert_storage_auth_headers(
            in_array("Authorization: Bearer " . $legacyFallbackKey, $configuration["auth_headers"], true)
                && in_array("apikey: " . $legacyFallbackKey, $configuration["auth_headers"], true),
            "Storage configuration must fall back to the legacy service-role variable."
        );
    }
);

$missingKeyCategory = null;
try {
    supabase_storage_select_api_key(null, " ");
} catch (SupabaseStorageConfigurationException $exception) {
    $missingKeyCategory = $exception->diagnosticCode;
    assert_storage_auth_headers(
        $exception->getMessage() === "Supabase Storage is not configured.",
        "Missing key failures must retain a generic exception message."
    );
}
assert_storage_auth_headers(
    $missingKeyCategory === "missing_api_key",
    "Missing credentials must have a safe diagnostic category."
);

$legacyKey = "eyJtest-only.jwt";
$legacyHeaders = supabase_storage_auth_headers($legacyKey);
assert_storage_auth_headers(
    in_array("Authorization: Bearer " . $legacyKey, $legacyHeaders, true),
    "Legacy JWT keys must be sent in the Authorization header."
);
assert_storage_auth_headers(
    in_array("apikey: " . $legacyKey, $legacyHeaders, true),
    "Legacy JWT keys must also be sent in the apikey header."
);

$secretKey = "sb_secret_test-placeholder";
$secretHeaders = supabase_storage_auth_headers($secretKey);
assert_storage_auth_headers(
    $secretHeaders === ["apikey: " . $secretKey],
    "New secret keys must use only the apikey header."
);

$unsupportedKey = "unsupported-test-key";
$unsupportedFormatRejected = false;
try {
    supabase_storage_auth_headers($unsupportedKey);
} catch (SupabaseStorageConfigurationException $exception) {
    $unsupportedFormatRejected = $exception->diagnosticCode === "unsupported_key_format"
        && $exception->getMessage() === "Supabase Storage is not configured."
        && strpos($exception->getMessage(), $unsupportedKey) === false;
}
assert_storage_auth_headers(
    $unsupportedFormatRejected,
    "Unsupported key errors must be safe and must not expose the supplied value."
);

echo "Supabase Storage auth header tests passed." . PHP_EOL;
