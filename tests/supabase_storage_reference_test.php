<?php

require_once __DIR__ . "/../config/supabase_storage.php";

function assert_storage_reference_location(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

assert_storage_reference_location(
    supabase_storage_reference_matches_location(
        "supabase://section-qr-codes/sections/12/ab34.png",
        "section-qr-codes",
        "sections/12/"
    ),
    "A section QR reference in its own bucket and section path should be accepted."
);
assert_storage_reference_location(
    !supabase_storage_reference_matches_location(
        "supabase://student-documents/enrollments/12/report.png",
        "section-qr-codes",
        "sections/12/"
    ),
    "A private document reference must not be accepted as a section QR."
);
assert_storage_reference_location(
    !supabase_storage_reference_matches_location(
        "supabase://section-qr-codes/sections/120/ab34.png",
        "section-qr-codes",
        "sections/12/"
    ),
    "A neighboring section path must not be accepted."
);
assert_storage_reference_location(
    !supabase_storage_reference_matches_location(
        "supabase://section-qr-codes/sections/12/../private.png",
        "section-qr-codes",
        "sections/12/"
    ),
    "A traversal reference must be rejected."
);

echo "Supabase storage reference tests passed." . PHP_EOL;
