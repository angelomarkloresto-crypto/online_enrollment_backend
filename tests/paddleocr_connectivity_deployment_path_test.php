<?php

function assert_paddleocr_connectivity_deployment_path(
    bool $condition,
    string $message
): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$repositoryRoot = realpath(__DIR__ . "/..");
assert_paddleocr_connectivity_deployment_path(
    is_string($repositoryRoot),
    "The repository root must resolve."
);

$runtimeFiles = [
    "ocr/paddleocr_connectivity.php",
    "ocr/paddleocr_connectivity_probe.mjs",
    "config/paddleocr_connectivity.php"
];
foreach ($runtimeFiles as $relativePath) {
    assert_paddleocr_connectivity_deployment_path(
        is_file($repositoryRoot . DIRECTORY_SEPARATOR . str_replace(
            "/",
            DIRECTORY_SEPARATOR,
            $relativePath
        )),
        "A required diagnostic runtime file is missing from the build context."
    );
}

$dockerfile = file_get_contents($repositoryRoot . DIRECTORY_SEPARATOR . "Dockerfile");
assert_paddleocr_connectivity_deployment_path(
    is_string($dockerfile)
        && preg_match('/^WORKDIR \/var\/www\/html\r?$/m', $dockerfile) === 1
        && preg_match('/^COPY \. \/var\/www\/html\r?$/m', $dockerfile) === 1,
    "The Docker image must copy the repository into Apache's document root."
);
foreach ($runtimeFiles as $relativePath) {
    $imagePath = "/var/www/html/" . $relativePath;
    assert_paddleocr_connectivity_deployment_path(
        str_contains($dockerfile, "test -f " . $imagePath),
        "The Docker build must verify each diagnostic runtime file is present."
    );
}

$apacheSecurity = file_get_contents(
    $repositoryRoot . DIRECTORY_SEPARATOR . "docker" . DIRECTORY_SEPARATOR . "apache-security.conf"
);
assert_paddleocr_connectivity_deployment_path(
    is_string($apacheSecurity)
        && preg_match('/<Directory\s+\/var\/www\/html\/ocr\s*>/i', $apacheSecurity) !== 1,
    "Apache security rules must not deny the complete OCR directory."
);

$deniedFilePatterns = [];
preg_match_all(
    '/<FilesMatch\s+"([^"]+)">\s*Require all denied\s*<\/FilesMatch>/is',
    $apacheSecurity,
    $deniedFilePatterns
);
$endpointBasename = "paddleocr_connectivity.php";
foreach ($deniedFilePatterns[1] ?? [] as $pattern) {
    assert_paddleocr_connectivity_deployment_path(
        @preg_match("~" . $pattern . "~", $endpointBasename) !== 1,
        "Apache file rules must not deny the diagnostic PHP endpoint."
    );
}

echo "PaddleOCR connectivity deployment-path tests passed." . PHP_EOL;
