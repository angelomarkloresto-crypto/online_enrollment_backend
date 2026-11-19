<?php

require_once __DIR__ . "/../config/staff_password.php";

function assert_staff_password(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$password = "Test-Only!Password-2026";
$hash = staff_password_hash($password);

assert_staff_password(password_get_info($hash)["algo"] !== 0, "PASSWORD_DEFAULT did not create a modern password hash.");
assert_staff_password(staff_password_verify($password, $hash), "Modern password verification rejected a valid password.");
assert_staff_password(!staff_password_verify("incorrect-password", $hash), "Modern password verification accepted an invalid password.");
assert_staff_password(!staff_password_verify($password, null), "Password verification accepted a missing hash.");
assert_staff_password(!staff_password_verify($password, ""), "Password verification accepted an empty hash.");

foreach (["plain-text-password", md5($password), sha1($password), '$2x$invalid'] as $legacyOrInvalid) {
    assert_staff_password(
        staff_password_storage_status($legacyOrInvalid) === "legacy_or_unrecognized",
        "Legacy or invalid storage was not classified for controlled password reset."
    );
    assert_staff_password(
        !staff_password_verify($password, $legacyOrInvalid),
        "A legacy or invalid password format was accepted for authentication."
    );
}

assert_staff_password(
    staff_password_storage_status($hash) === "modern",
    "A modern hash was not classified as modern."
);

$legacyPasswordReset = staff_password_storage_status(md5($password));
assert_staff_password(
    $legacyPasswordReset === "legacy_or_unrecognized",
    "Legacy password handling did not require a controlled reset."
);

$lowCostHash = password_hash($password, PASSWORD_BCRYPT, ["cost" => 4]);
$lowCostNeedsRehash = staff_password_needs_rehash($lowCostHash);
assert_staff_password(
    $lowCostNeedsRehash === password_needs_rehash($lowCostHash, PASSWORD_DEFAULT),
    "Modern bcrypt hash upgrade classification should match PASSWORD_DEFAULT rehash requirements."
);

$upgradedHash = staff_password_hash($password);
assert_staff_password(
    staff_password_verify($password, $upgradedHash)
        && !staff_password_verify("incorrect-password", $upgradedHash),
    "A hash upgrade target must verify the valid password only."
);

$controlledResetHash = staff_password_hash("Admin-Controlled-Reset-2026");
assert_staff_password(
    staff_password_storage_status($controlledResetHash) === "modern"
        && staff_password_verify("Admin-Controlled-Reset-2026", $controlledResetHash)
        && !staff_password_verify($password, $controlledResetHash),
    "Controlled password reset behavior did not produce a verifiable modern hash."
);

echo "Staff password tests passed.\n";
