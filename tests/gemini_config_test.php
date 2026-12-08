<?php

require_once __DIR__ . "/../config/gemini.php";
require_once __DIR__ . "/../config/supabase_storage.php";

function assert_gemini_config(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$originalApiKey = getenv("GEMINI_API_KEY");
$hadEnvKey = array_key_exists("GEMINI_API_KEY", $_ENV);
$originalEnvKey = $_ENV["GEMINI_API_KEY"] ?? null;
$hadServerKey = array_key_exists("GEMINI_API_KEY", $_SERVER);
$originalServerKey = $_SERVER["GEMINI_API_KEY"] ?? null;

try {
    putenv("GEMINI_API_KEY=environment-only-key");
    $_ENV["GEMINI_API_KEY"] = "superglobal-key";
    $_SERVER["GEMINI_API_KEY"] = "server-key";
    assert_gemini_config(
        gemini_load_api_key() === "environment-only-key",
        "The Gemini key must be read from the process environment."
    );
    assert_gemini_config(
        gemini_ocr_proxy_configuration(null, null) === null,
        "The existing direct Gemini path must remain available when proxy settings are absent."
    );
    $proxyConfiguration = gemini_ocr_proxy_configuration(
        "https://enrollment.example/api/gemini-ocr-proxy",
        "server-to-server-secret-0123456789abcdef"
    );
    assert_gemini_config(
        $proxyConfiguration === [
            "url" => "https://enrollment.example/api/gemini-ocr-proxy",
            "secret" => "server-to-server-secret-0123456789abcdef"
        ],
        "The OCR proxy must require an HTTPS endpoint and a dedicated shared secret."
    );
    foreach ([
        ["http://enrollment.example/api/gemini-ocr-proxy", "server-to-server-secret-0123456789abcdef"],
        ["https://enrollment.example/api/gemini-ocr-proxy?key=value", "server-to-server-secret-0123456789abcdef"],
        ["https://enrollment.example/other", "server-to-server-secret-0123456789abcdef"],
        ["https://enrollment.example/api/gemini-ocr-proxy", "short-secret"]
    ] as [$proxyUrl, $proxySecret]) {
        $proxyRejected = false;
        try {
            gemini_ocr_proxy_configuration($proxyUrl, $proxySecret);
        } catch (InvalidArgumentException $exception) {
            $proxyRejected = true;
        }
        assert_gemini_config(
            $proxyRejected,
            "Malformed or incomplete Gemini OCR proxy configuration must be rejected."
        );
    }

    $signedReference = "supabase://ocr-temp/pending/0123456789abcdef0123456789abcdef.jpg";
    $normalizedSignedUrl = supabase_storage_normalize_signed_url(
        "/object/sign/ocr-temp/pending/0123456789abcdef0123456789abcdef.jpg?token=private-token",
        "https://project-ref.supabase.co",
        $signedReference
    );
    assert_gemini_config(
        $normalizedSignedUrl
            === "https://project-ref.supabase.co/storage/v1/object/sign/ocr-temp/pending/0123456789abcdef0123456789abcdef.jpg?token=private-token",
        "A Supabase relative signed URL must normalize to the verified project origin and exact OCR object."
    );
    foreach ([
        "https://attacker.example/storage/v1/object/sign/ocr-temp/pending/0123456789abcdef0123456789abcdef.jpg?token=private-token",
        "/object/sign/ocr-temp/pending/ffffffffffffffffffffffffffffffff.jpg?token=private-token",
        "/object/sign/ocr-temp/pending/0123456789abcdef0123456789abcdef.jpg?token=private-token&redirect=https://attacker.example",
        "/object/sign/ocr-temp/pending/0123456789abcdef0123456789abcdef.jpg"
    ] as $invalidSignedUrl) {
        $signedUrlRejected = false;
        try {
            supabase_storage_normalize_signed_url(
                $invalidSignedUrl,
                "https://project-ref.supabase.co",
                $signedReference
            );
        } catch (SupabaseStorageException $exception) {
            $signedUrlRejected = true;
        }
        assert_gemini_config(
            $signedUrlRejected,
            "Signed URLs for another origin, object, or query shape must be rejected."
        );
    }
    foreach ([
        [$signedReference, 29],
        ["supabase://ocr-temp/pending/not-a-generated-object.jpg", 180]
    ] as [$reference, $expiry]) {
        $signedRequestRejected = false;
        try {
            supabase_storage_create_signed_url($reference, $expiry);
        } catch (InvalidArgumentException $exception) {
            $signedRequestRejected = true;
        }
        assert_gemini_config(
            $signedRequestRejected,
            "Only generated OCR objects and short signed URL expirations may be requested."
        );
    }

    putenv("GEMINI_API_KEY= \t ");
    assert_gemini_config(
        gemini_load_api_key() === null,
        "Blank environment keys must not fall back to superglobals."
    );

    $baseEnvironment = getenv();
    assert_gemini_config(is_array($baseEnvironment), "The inherited environment must be available.");
    $childEnvironment = gemini_child_process_environment(
        $baseEnvironment,
        "child-only-key"
    );
    assert_gemini_config(
        $childEnvironment["GEMINI_API_KEY"] === "child-only-key"
            && ($childEnvironment["PATH"] ?? null) === ($baseEnvironment["PATH"] ?? null),
        "The Gemini key must be passed to the child environment without replacing inherited variables."
    );
    assert_gemini_config(
        !in_array("child-only-key", [$childEnvironment["PATH"] ?? null], true),
        "The Gemini key must not be added to executable configuration."
    );

    $fields = gemini_merge_report_card_fields([
        "first_name" => null,
        "middle_name" => "Manual",
        "last_name" => null,
        "suffix" => null,
        "lrn" => null,
        "average_grade" => null,
        "date_of_birth" => null
    ], [
        "first_name" => " Ana ",
        "middle_name" => "Ignored",
        "last_name" => "Santos",
        "suffix" => "jr",
        "lrn" => "1234-5678-9012",
        "average_grade" => "89.5"
    ]);
    assert_gemini_config(
        $fields === [
            "first_name" => "Ana",
            "middle_name" => "Manual",
            "last_name" => "Santos",
            "suffix" => "Jr.",
            "lrn" => "123456789012",
            "average_grade" => "89.5",
            "date_of_birth" => null
        ],
        "Structured values must pass the existing field contract and never overwrite extracted values."
    );

    $invalidFields = gemini_merge_report_card_fields([
        "first_name" => null,
        "middle_name" => null,
        "last_name" => null,
        "suffix" => null,
        "lrn" => null,
        "average_grade" => null
    ], [
        "first_name" => "Unknown",
        "middle_name" => null,
        "last_name" => "Santos<script>",
        "suffix" => "V",
        "lrn" => "123",
        "average_grade" => "101"
    ]);
    assert_gemini_config(
        $invalidFields["first_name"] === "Unknown"
            && $invalidFields["last_name"] === null
            && $invalidFields["suffix"] === null
            && $invalidFields["lrn"] === null
            && $invalidFields["average_grade"] === null,
        "Unusable or out-of-range model fields must remain null."
    );

    $endpoint = file_get_contents(__DIR__ . "/../ocr/process_ocr.php");
    $responseStart = strpos($endpoint, 'respond(true, "OCR completed successfully.", [');
    $responseEnd = $responseStart === false
        ? false
        : strpos($endpoint, "]);", $responseStart);
    $responseBlock = $responseStart !== false && $responseEnd !== false
        ? substr($endpoint, $responseStart, $responseEnd - $responseStart)
        : "";
    foreach ([
        '"document_type"',
        '"extracted_data"',
        '"average"',
        '"receipt_data"',
        '"requires_review"',
        '"verification"',
        '"text"',
        '"pages"'
    ] as $contractKey) {
        assert_gemini_config(
            strpos($responseBlock, $contractKey) !== false,
            "The existing PHP OCR response must retain {$contractKey}."
        );
    }

    $commandStart = strpos($endpoint, '$command = [', strpos($endpoint, "gemini_child_process_environment"));
    $commandEnd = $commandStart === false
        ? false
        : strpos($endpoint, "];", $commandStart);
    $commandBlock = $commandStart !== false && $commandEnd !== false
        ? substr($endpoint, $commandStart, $commandEnd - $commandStart)
        : "";
    assert_gemini_config(
        $commandBlock !== ""
            && strpos($commandBlock, '$apiKey') === false
            && strpos($endpoint, '$environment["PADDLEOCR_ACCESS_TOKEN"]') !== false,
        "The API key must be passed only through the child environment, not command arguments or unrelated PaddleOCR state."
    );
    assert_gemini_config(
        preg_match(
            '/paddleocr_execute_node_process\(\s*\$command,\s*\$environment,\s*dirname\(\$scriptPath\),\s*90\s*\)/',
            $endpoint
        ) === 1,
        "The OCR Node process must use the 90-second timeout."
    );
    $ownershipCheck = strpos($endpoint, '$upload = ocr_get_session_upload($filename, $conn);');
    $signedUrlCreation = strpos($endpoint, 'supabase_storage_create_signed_url($reference, 180)');
    assert_gemini_config(
        $ownershipCheck !== false
            && $signedUrlCreation !== false
            && $ownershipCheck < $signedUrlCreation,
        "The signed image reference must only be created after the session-owned OCR registry lookup."
    );
} finally {
    if ($originalApiKey === false) {
        putenv("GEMINI_API_KEY");
    } else {
        putenv("GEMINI_API_KEY=" . $originalApiKey);
    }
    if ($hadEnvKey) {
        $_ENV["GEMINI_API_KEY"] = $originalEnvKey;
    } else {
        unset($_ENV["GEMINI_API_KEY"]);
    }
    if ($hadServerKey) {
        $_SERVER["GEMINI_API_KEY"] = $originalServerKey;
    } else {
        unset($_SERVER["GEMINI_API_KEY"]);
    }
}

echo "Gemini configuration tests passed." . PHP_EOL;
