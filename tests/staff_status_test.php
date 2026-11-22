<?php

require_once __DIR__ . "/../config/staff_status.php";

function assert_staff_status(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$validStatuses = [
    "active" => "active",
    "Active" => "active",
    " INACTIVE " => "inactive"
];
foreach ($validStatuses as $input => $expected) {
    assert_staff_status(
        normalize_staff_status($input) === $expected,
        "A valid staff status was not normalized."
    );
}

foreach (["", "suspended", "active disabled"] as $invalidStatus) {
    assert_staff_status(
        normalize_staff_status($invalidStatus) === null,
        "An unsupported staff status was accepted."
    );
}

echo "Staff status tests passed." . PHP_EOL;
