<?php

require_once __DIR__ . "/../scripts/cleanup_ocr_temp.php";

function assert_ocr_temp_cleanup(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$now = new DateTimeImmutable("2026-01-02T12:00:00+00:00");
$oldTimestamp = $now->modify("-25 hours")->format("Y-m-d\TH:i:s.u\Z");
$recentTimestamp = $now->modify("-1 hour")->format("Y-m-d\TH:i:s.u\Z");
$oldName = "report_0123456789abcdef0123456789abcdef.jpg";
$oldObject = ["name" => $oldName, "created_at" => $oldTimestamp];

assert_ocr_temp_cleanup(
    ocr_temp_cleanup_parse_arguments([]) === false
        && ocr_temp_cleanup_parse_arguments(["--delete"]) === true,
    "Cleanup must default to dry-run and require --delete for removal."
);

$dryRunDeleteCalls = 0;
$dryRun = ocr_temp_cleanup_run(
    static function (string $prefix, int $limit, int $offset) use ($oldObject): array {
        assert_ocr_temp_cleanup(
            $prefix === "pending/",
            "Storage listing must be restricted to the pending prefix."
        );
        return $offset === 0 ? [$oldObject] : [];
    },
    static function (string $path) use (&$dryRunDeleteCalls): void {
        $dryRunDeleteCalls++;
    },
    ocr_temp_cleanup_parse_arguments([]),
    $now
);
assert_ocr_temp_cleanup(
    $dryRun["eligible"] === 1
        && $dryRun["deleted"] === 0
        && $dryRunDeleteCalls === 0,
    "Default dry-run must count eligible objects without deleting."
);

$recent = ocr_temp_cleanup_run(
    static function (string $prefix, int $limit, int $offset) use ($recentTimestamp, $oldName): array {
        return $offset === 0
            ? [["name" => $oldName, "created_at" => $recentTimestamp]]
            : [];
    },
    static function (string $path): void {
        throw new RuntimeException("A recent object must not be deleted.");
    },
    true,
    $now
);
assert_ocr_temp_cleanup(
    $recent["eligible"] === 0 && $recent["deleted"] === 0,
    "Objects newer than 24 hours must be retained."
);

$deletedPaths = [];
$oldObjectResult = ocr_temp_cleanup_run(
    static function (string $prefix, int $limit, int $offset) use ($oldObject): array {
        return $offset === 0 ? [$oldObject] : [];
    },
    static function (string $path) use (&$deletedPaths): void {
        $deletedPaths[] = $path;
    },
    true,
    $now
);
assert_ocr_temp_cleanup(
    $oldObjectResult["eligible"] === 1
        && $oldObjectResult["deleted"] === 1
        && $deletedPaths === ["pending/" . $oldName],
    "An old generated object under pending/ must be eligible for deletion."
);

$outsideDeleteCalls = 0;
$outsidePrefixResult = ocr_temp_cleanup_run(
    static function (string $prefix, int $limit, int $offset) use ($oldTimestamp, $oldName): array {
        return $offset === 0 ? [
            ["name" => "../outside/" . $oldName, "created_at" => $oldTimestamp],
            ["name" => "outside/" . $oldName, "created_at" => $oldTimestamp],
            ["name" => "pending/nested/" . $oldName, "created_at" => $oldTimestamp]
        ] : [];
    },
    static function (string $path) use (&$outsideDeleteCalls): void {
        $outsideDeleteCalls++;
    },
    true,
    $now
);
assert_ocr_temp_cleanup(
    $outsidePrefixResult["eligible"] === 0
        && $outsidePrefixResult["rejected"] === 3
        && $outsideDeleteCalls === 0,
    "Paths outside the exact pending object namespace must never be deleted."
);

$malformedTimestampResult = ocr_temp_cleanup_run(
    static function (string $prefix, int $limit, int $offset) use ($oldName): array {
        return $offset === 0
            ? [["name" => $oldName, "created_at" => "not-a-storage-timestamp"]]
            : [];
    },
    static function (string $path): void {
        throw new RuntimeException("An object with an invalid timestamp must not be deleted.");
    },
    true,
    $now
);
assert_ocr_temp_cleanup(
    $malformedTimestampResult["eligible"] === 0
        && $malformedTimestampResult["rejected"] === 1,
    "Malformed Storage creation timestamps must be rejected."
);

$pageOffsets = [];
$paginated = ocr_temp_cleanup_run(
    static function (string $prefix, int $limit, int $offset) use (
        &$pageOffsets,
        $oldObject,
        $oldTimestamp,
        $recentTimestamp,
        $oldName
    ): array {
        $pageOffsets[] = $offset;
        if ($offset === 0) {
            return [
                $oldObject,
                ["name" => $oldName, "created_at" => $recentTimestamp]
            ];
        }
        if ($offset === 2) {
            return [[
                "name" => "report_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.png",
                "created_at" => $oldTimestamp
            ]];
        }
        return [];
    },
    static function (string $path): void {
    },
    false,
    $now,
    2
);
assert_ocr_temp_cleanup(
    $pageOffsets === [0, 2]
        && $paginated["eligible"] === 2,
    "Pagination must advance by the page size and include later eligible objects."
);

$listingFailureResult = null;
try {
    $listingFailureResult = ocr_temp_cleanup_run(
        static function (string $prefix, int $limit, int $offset): array {
            throw new RuntimeException("Bearer token and private object path");
        },
        static function (string $path): void {
        },
        true,
        $now
    );
} catch (OcrTempCleanupException $exception) {
    assert_ocr_temp_cleanup(
        $exception->category === "storage_list_failed"
            && strpos($exception->getMessage(), "Bearer token") === false,
        "Listing failures must be sanitized and must not return a success result."
    );
}
assert_ocr_temp_cleanup(
    $listingFailureResult === null,
    "A failed listing must not be reported as a successful cleanup."
);

$deleteFailure = null;
try {
    ocr_temp_cleanup_run(
        static function (string $prefix, int $limit, int $offset) use ($oldObject): array {
            return $offset === 0 ? [$oldObject] : [];
        },
        static function (string $path): void {
            throw new RuntimeException("private object path");
        },
        true,
        $now
    );
} catch (OcrTempCleanupException $exception) {
    $deleteFailure = $exception;
}
assert_ocr_temp_cleanup(
    $deleteFailure instanceof OcrTempCleanupException
        && $deleteFailure->category === "storage_delete_failed"
        && $deleteFailure->eligibleCount === 1
        && $deleteFailure->deletedCount === 0,
    "A failed deletion must not be reported as a successful cleanup."
);

echo "OCR temporary cleanup tests passed." . PHP_EOL;
