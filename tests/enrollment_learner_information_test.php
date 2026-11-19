<?php

require_once __DIR__ . "/../config/enrollment_learner_information.php";

function assert_learner_information(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function assert_learner_information_rejected(array $data, string $expectedMessage): void
{
    try {
        validate_enrollment_learner_information($data);
    } catch (InvalidArgumentException $exception) {
        assert_learner_information(
            strpos($exception->getMessage(), $expectedMessage) !== false,
            "The expected validation message was not returned."
        );
        return;
    }
    throw new RuntimeException("Invalid learner information was accepted.");
}

$bothYes = validate_enrollment_learner_information([
    "is_pwd" => "Yes",
    "pwd_specification" => "  Hearing impairment  ",
    "is_4ps_beneficiary" => "Yes",
    "four_ps_household_id" => "  0012-3456  "
]);
assert_learner_information(
    $bothYes["is_pwd"] === 1
        && $bothYes["pwd_specification"] === "Hearing impairment"
        && $bothYes["is_4ps_beneficiary"] === 1
        && $bothYes["four_ps_household_id"] === "0012-3456",
    "Both affirmative disclosures should be normalized and retained."
);

$bothNo = validate_enrollment_learner_information([
    "is_pwd" => "No",
    "pwd_specification" => "must be discarded",
    "is_4ps_beneficiary" => "No",
    "four_ps_household_id" => "must be discarded"
]);
assert_learner_information(
    $bothNo["is_pwd"] === 0
        && $bothNo["pwd_specification"] === null
        && $bothNo["is_4ps_beneficiary"] === 0
        && $bothNo["four_ps_household_id"] === null,
    "Negative answers should store null for conditional details."
);

assert_learner_information_rejected([
    "is_pwd" => "Yes",
    "pwd_specification" => " ",
    "is_4ps_beneficiary" => "No"
], "PWD specification");
assert_learner_information_rejected([
    "is_pwd" => "No",
    "is_4ps_beneficiary" => "Yes",
    "four_ps_household_id" => ""
], "4Ps Household ID Number");
assert_learner_information_rejected([
    "is_pwd" => "Maybe",
    "is_4ps_beneficiary" => "No"
], "Select Yes or No");

$keyFile = tempnam(sys_get_temp_dir(), "enrollment-disclosure-test-");
if ($keyFile === false) {
    throw new RuntimeException("Could not create temporary encryption test configuration.");
}

try {
    $configuration = [
        "encryption_key_b64" => base64_encode(random_bytes(32)),
        "lookup_key_b64" => base64_encode(random_bytes(32))
    ];
    $configurationSource = "<?php return " . var_export($configuration, true) . ";";
    if (file_put_contents($keyFile, $configurationSource) === false) {
        throw new RuntimeException("Could not write temporary encryption test configuration.");
    }
    $_SERVER["DOCUMENT_ROOT"] = "";
    putenv("STUDENT_DATA_KEYS_FILE=" . $keyFile);

    $encrypted = encrypt_enrollment_learner_value("four_ps_household_id", "0012-3456");
    assert_learner_information(
        $encrypted["ciphertext"] !== "0012-3456",
        "The household identifier should not be stored as plaintext."
    );
    assert_learner_information(
        decrypt_enrollment_learner_value(
            "four_ps_household_id",
            $encrypted["ciphertext"],
            $encrypted["nonce"],
            $encrypted["tag"]
        ) === "0012-3456",
        "Encrypted learner information should round-trip."
    );

    $empty = encrypt_enrollment_learner_value("pwd_specification", null);
    assert_learner_information(
        decrypt_enrollment_learner_value(
            "pwd_specification",
            $empty["ciphertext"],
            $empty["nonce"],
            $empty["tag"]
        ) === null,
        "Conditional details should remain null when not applicable."
    );
} finally {
    putenv("STUDENT_DATA_KEYS_FILE");
    if (is_file($keyFile)) {
        unlink($keyFile);
    }
}

echo "Enrollment learner information tests passed." . PHP_EOL;
