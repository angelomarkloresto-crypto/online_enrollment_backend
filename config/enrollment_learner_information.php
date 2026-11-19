<?php

require_once __DIR__ . "/student_data_protection.php";

function enrollment_learner_information_schema_ready(EnrollmentPdoConnection $conn): bool
{
    $result = $conn->query(
        "SELECT COUNT(DISTINCT COLUMN_NAME) AS column_count
         FROM information_schema.columns
         WHERE table_schema = 'public'
           AND table_name = 'enrollments'
           AND column_name IN (
               'is_pwd',
               'pwd_specification_ciphertext',
               'pwd_specification_nonce',
               'pwd_specification_tag',
               'is_4ps_beneficiary',
               'four_ps_household_id_ciphertext',
               'four_ps_household_id_nonce',
               'four_ps_household_id_tag'
           )"
    );
    if (!$result) {
        error_log("Learner information schema check failed: " . $conn->error);
        return false;
    }
    $ready = (int)$result->fetch_assoc()["column_count"] === 8;
    $result->free();
    return $ready;
}

function require_enrollment_learner_information_schema(EnrollmentPdoConnection $conn): void
{
    if (enrollment_learner_information_schema_ready($conn)) {
        return;
    }

    http_response_code(503);
    echo json_encode([
        "success" => false,
        "message" => "The learner information database migration is required before this feature can be used."
    ]);
    $conn->close();
    exit;
}

function enrollment_disclosure_text(array $data, string $field, int $maxLength, string $label): string
{
    $rawValue = $data[$field] ?? "";
    if (!is_string($rawValue)) {
        throw new InvalidArgumentException($label . " must be text.");
    }
    $value = trim($rawValue);
    if (preg_match('/\A.{0,' . $maxLength . '}\z/us', $value) !== 1
        || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
        throw new InvalidArgumentException($label . " is too long or contains invalid characters.");
    }
    return $value;
}

function validate_enrollment_learner_information(array $data): array
{
    $isPwd = $data["is_pwd"] ?? null;
    $isFourPs = $data["is_4ps_beneficiary"] ?? null;
    if (!in_array($isPwd, ["Yes", "No"], true)
        || !in_array($isFourPs, ["Yes", "No"], true)) {
        throw new InvalidArgumentException("Select Yes or No for the PWD and 4Ps questions.");
    }

    $pwdSpecification = null;
    if ($isPwd === "Yes") {
        $pwdSpecification = enrollment_disclosure_text(
            $data,
            "pwd_specification",
            500,
            "PWD specification"
        );
        if ($pwdSpecification === "") {
            throw new InvalidArgumentException("Please provide the PWD specification.");
        }
    }

    $householdId = null;
    if ($isFourPs === "Yes") {
        $householdId = enrollment_disclosure_text(
            $data,
            "four_ps_household_id",
            100,
            "4Ps Household ID Number"
        );
        if ($householdId === "") {
            throw new InvalidArgumentException("Please provide the 4Ps Household ID Number.");
        }
    }

    return [
        "is_pwd" => $isPwd === "Yes" ? 1 : 0,
        "pwd_specification" => $pwdSpecification,
        "is_4ps_beneficiary" => $isFourPs === "Yes" ? 1 : 0,
        "four_ps_household_id" => $householdId
    ];
}

function encrypt_enrollment_learner_value(string $field, ?string $value): array
{
    if (!in_array($field, ["pwd_specification", "four_ps_household_id"], true)) {
        throw new InvalidArgumentException("Unsupported enrollment disclosure field.");
    }
    if ($value === null) {
        return ["ciphertext" => null, "nonce" => null, "tag" => null];
    }

    $nonce = random_bytes(12);
    $tag = "";
    $ciphertext = openssl_encrypt(
        $value,
        "aes-256-gcm",
        student_data_keys()["encryption"],
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        "enrollments:" . $field . ":v1",
        16
    );
    if ($ciphertext === false || strlen($tag) !== 16) {
        throw new RuntimeException("Enrollment learner information encryption failed.");
    }

    return ["ciphertext" => $ciphertext, "nonce" => $nonce, "tag" => $tag];
}

function decrypt_enrollment_learner_value(
    string $field,
    ?string $ciphertext,
    ?string $nonce,
    ?string $tag
): ?string {
    if (!in_array($field, ["pwd_specification", "four_ps_household_id"], true)) {
        throw new InvalidArgumentException("Unsupported enrollment disclosure field.");
    }
    if ($ciphertext === null && $nonce === null && $tag === null) {
        return null;
    }
    if ($ciphertext === null || $nonce === null || strlen($nonce) !== 12
        || $tag === null || strlen($tag) !== 16) {
        throw new RuntimeException("Enrollment learner information encryption metadata is invalid.");
    }

    $value = openssl_decrypt(
        $ciphertext,
        "aes-256-gcm",
        student_data_keys()["encryption"],
        OPENSSL_RAW_DATA,
        $nonce,
        $tag,
        "enrollments:" . $field . ":v1"
    );
    if ($value === false) {
        throw new RuntimeException("Enrollment learner information authentication failed.");
    }
    return $value;
}

function enrollment_learner_answer(?string $value): ?string
{
    if ($value === null) {
        return null;
    }
    if (!in_array($value, ["0", "1"], true)) {
        throw new RuntimeException("Enrollment learner information response is invalid.");
    }
    return $value === "1" ? "Yes" : "No";
}
