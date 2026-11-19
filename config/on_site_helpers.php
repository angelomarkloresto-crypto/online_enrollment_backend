<?php

function on_site_request_data(): array
{
    if ($_POST) {
        return $_POST;
    }

    $raw = file_get_contents("php://input");
    if ($raw === false || trim($raw) === "") {
        return [];
    }

    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

function on_site_boolean_field(array $data, string $field): ?int
{
    if (!array_key_exists($field, $data)) {
        return null;
    }

    $value = filter_var($data[$field], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $value === null ? null : (int)$value;
}

function on_site_valid_date(string $date): bool
{
    $parts = explode("-", $date);
    return count($parts) === 3
        && checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0])
        && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
}

function on_site_require_staff(EnrollmentPdoConnection $conn): int
{
    require_once __DIR__ . "/staff_auth.php";
    staff_start_session();
    require_active_staff($conn);

    $staffId = (int)$_SESSION["staff_id"];
    session_write_close();
    return $staffId;
}
?>
