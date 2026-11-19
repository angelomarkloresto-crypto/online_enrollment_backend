<?php

function staff_password_verify(string $password, ?string $storedHash): bool
{
    if ($storedHash === null || $storedHash === "") {
        return false;
    }
    return password_verify($password, $storedHash);
}

function staff_password_storage_status(?string $storedHash): string
{
    if ($storedHash === null || $storedHash === "") {
        return "missing";
    }
    if (!preg_match('/\A\$(2y|2b|argon2id|argon2i)\$/', $storedHash)) {
        return "legacy_or_unrecognized";
    }
    $info = password_get_info($storedHash);
    return $info["algo"] === 0 ? "legacy_or_unrecognized" : "modern";
}

function staff_password_needs_rehash(?string $storedHash): bool
{
    if ($storedHash === null || $storedHash === "") {
        return false;
    }
    if (staff_password_storage_status($storedHash) !== "modern") {
        return false;
    }
    $info = password_get_info($storedHash);
    return $info["algo"] !== 0 && password_needs_rehash($storedHash, PASSWORD_DEFAULT);
}

function staff_password_hash(string $password): string
{
    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($hash === false) {
        throw new RuntimeException("A staff password hash could not be created.");
    }
    return $hash;
}
