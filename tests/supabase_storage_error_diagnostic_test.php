<?php

require_once __DIR__ . "/../config/supabase_storage.php";

function assert_storage_error_diagnostic(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$knownError = supabase_storage_error_diagnostic(json_encode([
    "code" => "InvalidKey",
    "message" => "Invalid key: student-name, signed URL, Bearer secret"
]));
assert_storage_error_diagnostic(
    $knownError === [
        "code" => "invalid_object_key",
        "message" => "Storage rejected the object key."
    ],
    "A recognized Storage error must map to its fixed safe diagnostic."
);

$nestedError = supabase_storage_error_diagnostic(json_encode([
    "error" => ["code" => "NoSuchBucket", "message" => "private upstream details"]
]));
assert_storage_error_diagnostic(
    $nestedError["code"] === "bucket_not_found",
    "A recognized nested Storage error code must be extracted."
);

$messageError = supabase_storage_error_diagnostic(json_encode([
    "error" => "Invalid key: student-name, signed URL, Bearer secret",
    "message" => "Invalid key: private object path"
]));
assert_storage_error_diagnostic(
    $messageError["code"] === "invalid_object_key"
        && $messageError["message"] === "Storage rejected the object key."
        && strpos($messageError["message"], "signed URL") === false
        && strpos($messageError["message"], "Bearer secret") === false,
    "Recognized upstream messages must map to fixed sanitized diagnostics."
);

$unrecognizedError = supabase_storage_error_diagnostic(json_encode([
    "code" => "UnexpectedProviderValue",
    "message" => "student data and secret token"
]));
assert_storage_error_diagnostic(
    $unrecognizedError["code"] === "unclassified_storage_error"
        && strpos($unrecognizedError["message"], "student data") === false
        && strpos($unrecognizedError["message"], "secret token") === false,
    "Unrecognized upstream details must not appear in diagnostics."
);

$malformedResponse = supabase_storage_error_diagnostic("not JSON");
assert_storage_error_diagnostic(
    $malformedResponse["code"] === "unclassified_storage_error",
    "Malformed upstream responses must map to a safe generic diagnostic."
);

echo "Supabase Storage error diagnostic tests passed." . PHP_EOL;
