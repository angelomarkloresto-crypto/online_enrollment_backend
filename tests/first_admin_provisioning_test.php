<?php

require_once __DIR__ . "/../config/first_admin_provisioner.php";

function assert_first_admin_test(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class FakeFirstAdminStore implements FirstAdminProvisioningStore
{
    public $adminCount = 0;
    public $insertedEmail;
    public $insertedPasswordHash;
    public $insertedCount = 0;
    public $commitCount = 0;
    public $rollbackCount = 0;
    public $calls = [];
    public $failInsert = false;
    private $transaction = false;

    public function beginTransaction(): bool
    {
        $this->calls[] = "begin";
        $this->transaction = true;
        return true;
    }

    public function lockAdminsTable(): void
    {
        $this->calls[] = "lock";
    }

    public function countAdmins(): int
    {
        $this->calls[] = "count";
        return $this->adminCount;
    }

    public function insertAdmin(string $email, string $passwordHash): int
    {
        $this->calls[] = "insert";
        if ($this->failInsert) {
            throw new RuntimeException("Synthetic insert failure.");
        }
        $this->insertedEmail = $email;
        $this->insertedPasswordHash = $passwordHash;
        $this->insertedCount++;
        return 42;
    }

    public function commit(): bool
    {
        $this->calls[] = "commit";
        $this->commitCount++;
        $this->transaction = false;
        return true;
    }

    public function rollBack(): bool
    {
        $this->calls[] = "rollback";
        $this->rollbackCount++;
        $this->transaction = false;
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->transaction;
    }
}

function assert_cli_endpoint_rejected(): void
{
    $projectRoot = dirname(__DIR__);
    $socket = stream_socket_server("tcp://127.0.0.1:0", $errorNumber, $errorMessage);
    assert_first_admin_test($socket !== false, "Could not reserve a port for the CLI-only test.");
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int)substr(strrchr($address, ":"), 1);
    $logPath = tempnam(sys_get_temp_dir(), "first-admin-cli-test-");
    assert_first_admin_test($logPath !== false, "Could not create the CLI-only test log.");
    $logHandle = fopen($logPath, "ab");
    $process = proc_open(
        [PHP_BINARY, "-S", "127.0.0.1:" . $port, "-t", $projectRoot],
        [
            0 => ["pipe", "r"],
            1 => $logHandle,
            2 => $logHandle
        ],
        $pipes
    );
    assert_first_admin_test(is_resource($process), "Could not start the CLI-only test server.");

    try {
        fclose($pipes[0]);
        $responseHeaders = [];
        $responseBody = false;
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $context = stream_context_create([
                "http" => ["ignore_errors" => true, "timeout" => 2]
            ]);
            $responseBody = @file_get_contents(
                "http://127.0.0.1:" . $port . "/scripts/provision_first_admin.php",
                false,
                $context
            );
            $responseHeaders = $http_response_header ?? [];
            if ($responseHeaders !== []) {
                break;
            }
            usleep(100000);
        }

        $status = 0;
        foreach ($responseHeaders as $header) {
            if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $match)) {
                $status = (int)$match[1];
                break;
            }
        }
        assert_first_admin_test($status === 403, "The provisioning endpoint must reject HTTP execution.");
        assert_first_admin_test(
            is_string($responseBody) && strpos($responseBody, "CLI execution is required.") !== false,
            "The CLI-only rejection response was not returned."
        );
    } finally {
        proc_terminate($process);
        proc_close($process);
        fclose($logHandle);
        unlink($logPath);
    }
}

function assert_cli_arguments_rejected(): void
{
    $scriptPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . "scripts"
        . DIRECTORY_SEPARATOR . "provision_first_admin.php";
    $process = proc_open(
        [PHP_BINARY, $scriptPath, "synthetic-argument"],
        [
            0 => ["pipe", "r"],
            1 => ["pipe", "w"],
            2 => ["pipe", "w"]
        ],
        $pipes
    );
    assert_first_admin_test(is_resource($process), "Could not test command-line argument rejection.");
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);
    assert_first_admin_test($exitCode === 2, "The script must reject every command-line argument.");
    assert_first_admin_test(
        strpos((string)$stderr, "accepts no command-line arguments") !== false
            && strpos((string)$stdout, "created successfully") === false,
        "The script must not treat a command-line argument as a password or proceed."
    );
}

$store = new FakeFirstAdminStore();
$password = "Synthetic-Long-Passphrase-2026";
$adminId = provision_first_admin($store, "  first.admin@example.test  ", $password);
assert_first_admin_test($adminId === 42, "Provisioning did not return the inserted admin ID.");
assert_first_admin_test(
    $store->calls === ["begin", "lock", "count", "insert", "commit"],
    "Provisioning must lock and check the table before insertion and commit."
);
assert_first_admin_test($store->insertedEmail === "first.admin@example.test", "Email was not normalized.");
assert_first_admin_test(
    is_string($store->insertedPasswordHash)
        && password_verify($password, $store->insertedPasswordHash)
        && $store->insertedPasswordHash !== $password,
    "The password must be stored as a PASSWORD_DEFAULT hash."
);

$duplicateStore = new FakeFirstAdminStore();
$duplicateStore->adminCount = 1;
try {
    provision_first_admin($duplicateStore, "first.admin@example.test", $password);
    throw new RuntimeException("Provisioning accepted a non-empty administrator table.");
} catch (FirstAdminAlreadyExistsException $exception) {
    assert_first_admin_test($duplicateStore->insertedCount === 0, "A duplicate admin row was inserted.");
    assert_first_admin_test($duplicateStore->rollbackCount === 1, "Duplicate prevention must roll back.");
}

$failedInsertStore = new FakeFirstAdminStore();
$failedInsertStore->failInsert = true;
try {
    provision_first_admin($failedInsertStore, "first.admin@example.test", $password);
    throw new RuntimeException("Provisioning did not surface a failed insertion.");
} catch (RuntimeException $exception) {
    assert_first_admin_test(
        $failedInsertStore->rollbackCount === 1 && $failedInsertStore->commitCount === 0,
        "A failed insertion must roll back without committing."
    );
}

$invalidStore = new FakeFirstAdminStore();
try {
    provision_first_admin($invalidStore, "invalid-email", "short");
    throw new RuntimeException("Invalid credentials were accepted.");
} catch (InvalidArgumentException $exception) {
    assert_first_admin_test($invalidStore->calls === [], "Invalid input must not start a transaction.");
}

assert_cli_endpoint_rejected();
assert_cli_arguments_rejected();
echo "First-admin provisioning tests passed.\n";
