<?php

if (PHP_SAPI !== "cli") {
    http_response_code(403);
    header("Content-Type: application/json");
    echo json_encode(["success" => false, "message" => "CLI execution is required."]);
    exit(1);
}

if ($argc !== 1) {
    fwrite(STDERR, "This tool accepts no command-line arguments.\n");
    exit(2);
}

require_once __DIR__ . "/../config/first_admin_provisioner.php";
require_once __DIR__ . "/../config/db.php";

function provision_prompt(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    $value = fgets(STDIN);
    if ($value === false) {
        throw new RuntimeException("Interactive input was not received.");
    }
    return rtrim($value, "\r\n");
}

function set_provision_password_echo(bool $enabled): void
{
    if (!function_exists("stream_isatty") || !stream_isatty(STDIN) || !is_file("/dev/tty")) {
        throw new RuntimeException("A secure interactive terminal is required.");
    }

    $process = proc_open(
        ["stty", $enabled ? "echo" : "-echo"],
        [
            0 => ["file", "/dev/tty", "r"],
            1 => ["file", "/dev/null", "w"],
            2 => ["file", "/dev/null", "w"]
        ],
        $pipes
    );
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException("Terminal password echo could not be controlled.");
    }
}

function provision_prompt_password(string $prompt): string
{
    fwrite(STDOUT, $prompt);
    set_provision_password_echo(false);
    try {
        $password = fgets(STDIN);
    } finally {
        set_provision_password_echo(true);
        fwrite(STDOUT, PHP_EOL);
    }

    if ($password === false) {
        throw new RuntimeException("Interactive password input was not received.");
    }
    return rtrim($password, "\r\n");
}

try {
    fwrite(STDOUT, "One-time initial administrator provisioning\n");
    $email = trim(provision_prompt("Administrator email: "));
    $password = provision_prompt_password("Password (hidden): ");
    $confirmation = provision_prompt_password("Confirm password (hidden): ");
    if (!hash_equals($password, $confirmation)) {
        throw new InvalidArgumentException("Passwords do not match.");
    }

    $adminId = provision_first_admin(new FirstAdminPdoStore($conn), $email, $password);
    $password = "";
    $confirmation = "";
    fwrite(STDOUT, "Initial administrator created successfully (ID " . $adminId . ").\n");
    exit(0);
} catch (FirstAdminAlreadyExistsException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
} catch (Throwable $exception) {
    error_log("Initial administrator provisioning failed (" . get_class($exception) . ").");
    fwrite(STDERR, "Provisioning failed; no administrator was created. Check server logs for the failure class.\n");
    exit(1);
} finally {
    if (isset($conn)) {
        $conn->close();
    }
}
