<?php

interface FirstAdminProvisioningStore
{
    public function beginTransaction(): bool;
    public function lockAdminsTable(): void;
    public function countAdmins(): int;
    public function insertAdmin(string $email, string $passwordHash): int;
    public function commit(): bool;
    public function rollBack(): bool;
    public function inTransaction(): bool;
}

final class FirstAdminAlreadyExistsException extends RuntimeException
{
}

final class FirstAdminPdoStore implements FirstAdminProvisioningStore
{
    private PDO $connection;

    public function __construct(PDO $connection)
    {
        $this->connection = $connection;
    }

    public function beginTransaction(): bool
    {
        return $this->connection->beginTransaction();
    }

    public function lockAdminsTable(): void
    {
        $this->connection->exec("LOCK TABLE public.admins IN SHARE ROW EXCLUSIVE MODE");
    }

    public function countAdmins(): int
    {
        $statement = $this->connection->query("SELECT COUNT(*) FROM public.admins");
        if ($statement === false) {
            throw new RuntimeException("Administrator table could not be checked.");
        }
        return (int)$statement->fetchColumn();
    }

    public function insertAdmin(string $email, string $passwordHash): int
    {
        $statement = $this->connection->prepare(
            "INSERT INTO public.admins (email, password) VALUES (:email, :password) RETURNING admin_id"
        );
        if ($statement === false) {
            throw new RuntimeException("Administrator account could not be prepared.");
        }
        $statement->bindValue(":email", $email, PDO::PARAM_STR);
        $statement->bindValue(":password", $passwordHash, PDO::PARAM_STR);
        if (!$statement->execute()) {
            throw new RuntimeException("Administrator account could not be inserted.");
        }
        $adminId = $statement->fetchColumn();
        if ($adminId === false) {
            throw new RuntimeException("Administrator account ID was not returned.");
        }
        return (int)$adminId;
    }

    public function commit(): bool
    {
        return $this->connection->commit();
    }

    public function rollBack(): bool
    {
        return $this->connection->rollBack();
    }

    public function inTransaction(): bool
    {
        return $this->connection->inTransaction();
    }
}

function provision_first_admin(
    FirstAdminProvisioningStore $store,
    string $email,
    string $password
): int {
    $email = trim($email);
    if ($email === "" || strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        throw new InvalidArgumentException("Enter a valid administrator email address.");
    }
    if ($password !== trim($password)
        || strlen($password) < 15 || strlen($password) > 72
        || strpos($password, "\0") !== false) {
        throw new InvalidArgumentException(
            "Password must be 15 to 72 bytes and must not start or end with whitespace."
        );
    }

    $transactionStarted = false;
    try {
        if (!$store->beginTransaction()) {
            throw new RuntimeException("Provisioning transaction could not be started.");
        }
        $transactionStarted = true;
        $store->lockAdminsTable();
        if ($store->countAdmins() !== 0) {
            throw new FirstAdminAlreadyExistsException(
                "An administrator already exists; no changes were made."
            );
        }

        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        if ($passwordHash === false) {
            throw new RuntimeException("Administrator password hash could not be created.");
        }

        $adminId = $store->insertAdmin($email, $passwordHash);
        if ($adminId < 1) {
            throw new RuntimeException("Administrator account ID is invalid.");
        }
        if (!$store->commit()) {
            throw new RuntimeException("Provisioning transaction could not be committed.");
        }
        $transactionStarted = false;
        return $adminId;
    } catch (Throwable $exception) {
        if ($transactionStarted && $store->inTransaction()) {
            $store->rollBack();
        }
        throw $exception;
    }
}
