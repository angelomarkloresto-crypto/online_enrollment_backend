<?php

require_once __DIR__ . "/../config/supabase_storage.php";

function assert_storage_auth_headers(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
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
} catch (RuntimeException $exception) {
    $unsupportedFormatRejected = $exception->getMessage() === "Supabase Storage is not configured."
        && strpos($exception->getMessage(), $unsupportedKey) === false;
}
assert_storage_auth_headers(
    $unsupportedFormatRejected,
    "Unsupported key errors must be safe and must not expose the supplied value."
);

echo "Supabase Storage auth header tests passed." . PHP_EOL;
