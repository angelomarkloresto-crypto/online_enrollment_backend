<?php

require_once __DIR__ . "/../config/public_enrollment_strands.php";

function assert_public_enrollment_strands(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$_SESSION = [];
$strands = public_enrollment_strands_from_rows([
    ["strand_id" => "4", "strand_name" => "STEM", "status" => "active"],
    ["strand_id" => "5", "strand_name" => "ABM", "status" => "inactive"],
    ["strand_id" => "6", "strand_name" => "HUMSS", "status" => " ACTIVE "]
]);
assert_public_enrollment_strands(
    !isset($_SESSION["staff_id"])
        && !isset($_SESSION["student_id"])
        && $strands === [
            ["strand_id" => 4, "strand_name" => "STEM"],
            ["strand_id" => 6, "strand_name" => "HUMSS"]
        ],
    "Public strand results must work without login and include active strands only."
);

$publicEndpoint = file_get_contents(__DIR__ . "/../public/get_active_strands.php");
assert_public_enrollment_strands(
    is_string($publicEndpoint)
        && strpos($publicEndpoint, "require_active_staff") === false
        && strpos($publicEndpoint, "require_student_id_session") === false
        && strpos($publicEndpoint, "WHERE LOWER(TRIM(status)) = 'active'") !== false,
    "The public endpoint must filter active strands without authentication guards."
);

foreach (["get_strand.php", "create_strand.php", "update_strand.php", "delete_strand.php"] as $file) {
    $staffEndpoint = file_get_contents(__DIR__ . "/../staff/" . $file);
    assert_public_enrollment_strands(
        is_string($staffEndpoint)
            && strpos($staffEndpoint, "require_active_staff") !== false,
        "Staff strand endpoint " . $file . " must remain protected."
    );
}

echo "Public enrollment strand tests passed." . PHP_EOL;
