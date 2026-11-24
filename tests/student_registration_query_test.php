<?php

function assert_student_registration_query(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function execute_student_registration_query(PDO $pdo, string $sql, array $values): PDOStatement
{
    $statement = $pdo->prepare($sql);
    foreach (array_values($values) as $index => $value) {
        $statement->bindValue(
            $index + 1,
            $value,
            $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR
        );
    }
    $statement->execute();
    return $statement;
}

$registrationSource = file_get_contents(__DIR__ . "/../student/student_register.php");
$schemaSource = file_get_contents(__DIR__ . "/../online_enrollment_supabase_migration.sql");
assert_student_registration_query(
    is_string($registrationSource) && is_string($schemaSource),
    "Student registration query or schema could not be read."
);

$queryStart = strpos($registrationSource, '"SELECT student_id');
$queryEnd = $queryStart === false ? false : strpos($registrationSource, '"', $queryStart + 1);
assert_student_registration_query(
    $queryStart !== false && $queryEnd !== false,
    "Student duplicate-check query could not be located."
);
$duplicateCheckSql = preg_replace(
    '/\s+/',
    ' ',
    substr($registrationSource, $queryStart + 1, $queryEnd - $queryStart - 1)
);
assert_student_registration_query(
    strpos($schemaSource, 'email_lookup BYTEA') !== false
        && strpos(
            $duplicateCheckSql,
            'lrn_lookup = ? OR cellphone_lookup = ? OR (CAST(? AS BYTEA) IS NOT NULL AND email_lookup = ?)'
        ) !== false
        && strpos(
            $registrationSource,
            '$emailLookupByteaText = $identity["email_lookup"] === null'
        ) !== false
        && strpos(
            $registrationSource,
            ': "\\\\x" . bin2hex($identity["email_lookup"]);'
        ) !== false
        && strpos($registrationSource, '    $emailLookupByteaText,') !== false,
    "The lookup parameters must match the BYTEA schema and encode the optional guard as safe BYTEA text."
);

$databaseUrl = getenv("TEST_DATABASE_URL");
if ($databaseUrl === false || trim($databaseUrl) === "") {
    echo "Student registration query static checks passed; PostgreSQL binding test skipped (TEST_DATABASE_URL is not configured)." . PHP_EOL;
    exit(0);
}

$parts = parse_url($databaseUrl);
if (!is_array($parts)
    || !in_array(strtolower((string)($parts["scheme"] ?? "")), ["postgres", "postgresql"], true)
    || empty($parts["host"]) || empty($parts["path"])) {
    throw new RuntimeException("TEST_DATABASE_URL must be a PostgreSQL connection URL.");
}
$queryParameters = [];
parse_str((string)($parts["query"] ?? ""), $queryParameters);
$sslMode = strtolower((string)($queryParameters["sslmode"] ?? "require"));
if (!in_array($sslMode, ["disable", "allow", "prefer", "require", "verify-ca", "verify-full"], true)) {
    throw new RuntimeException("TEST_DATABASE_URL has an unsupported SSL mode.");
}
$port = filter_var($parts["port"] ?? 5432, FILTER_VALIDATE_INT);
if ($port === false || $port < 1 || $port > 65535) {
    throw new RuntimeException("TEST_DATABASE_URL has an invalid port.");
}
$dsn = "pgsql:host=" . $parts["host"]
    . ";port=" . $port
    . ";dbname=" . rawurldecode(ltrim((string)$parts["path"], "/"))
    . ";sslmode=" . $sslMode;
try {
    $pdo = new PDO(
        $dsn,
        rawurldecode((string)($parts["user"] ?? "")),
        rawurldecode((string)($parts["pass"] ?? "")),
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
} catch (PDOException $exception) {
    throw new RuntimeException("Could not connect to the configured PostgreSQL test database.");
}
$pdo->beginTransaction();

try {
    $pdo->exec(
        "CREATE TEMPORARY TABLE students (
            student_id BIGINT PRIMARY KEY,
            lrn_lookup BYTEA NOT NULL,
            cellphone_lookup BYTEA NOT NULL,
            email_lookup BYTEA
        ) ON COMMIT DROP"
    );

    $unfixedSql = str_replace("CAST(? AS BYTEA)", "?", $duplicateCheckSql, $replacementCount);
    assert_student_registration_query(
        $replacementCount === 1,
        "The uncast regression query could not be constructed."
    );
    $reproducedOriginalError = false;
    $pdo->exec("SAVEPOINT before_unfixed_query");
    try {
        execute_student_registration_query(
            $pdo,
            $unfixedSql,
            ["lrn-test", "phone-test", null, null]
        );
    } catch (PDOException $exception) {
        assert_student_registration_query(
            $exception->getCode() === "42P18",
            "The original nullable parameter should fail with PostgreSQL SQLSTATE 42P18."
        );
        $pdo->exec("ROLLBACK TO SAVEPOINT before_unfixed_query");
        $reproducedOriginalError = true;
    }
    assert_student_registration_query(
        $reproducedOriginalError,
        "The original uncast nullable parameter did not reproduce SQLSTATE 42P18."
    );

    $emailLookupBytes = str_repeat(chr(0x97), 32);
    $emailLookupByteaText = "\\x" . bin2hex($emailLookupBytes);
    $reproducedInvalidByteError = false;
    $pdo->exec("SAVEPOINT before_invalid_byte_query");
    try {
        execute_student_registration_query(
            $pdo,
            $duplicateCheckSql,
            ["lrn-test", "phone-test", $emailLookupBytes, $emailLookupByteaText]
        );
    } catch (PDOException $exception) {
        assert_student_registration_query(
            $exception->getCode() === "22021",
            "The raw binary optional email value should fail with SQLSTATE 22021."
        );
        $pdo->exec("ROLLBACK TO SAVEPOINT before_invalid_byte_query");
        $reproducedInvalidByteError = true;
    }
    assert_student_registration_query(
        $reproducedInvalidByteError,
        "The raw binary optional email value did not reproduce SQLSTATE 22021."
    );

    $fixedStatement = execute_student_registration_query(
        $pdo,
        $duplicateCheckSql,
        ["lrn-test", "phone-test", null, null]
    );
    assert_student_registration_query(
        $fixedStatement->fetchColumn() === false,
        "A null optional email lookup should not match a student."
    );

    execute_student_registration_query(
        $pdo,
        "INSERT INTO students (student_id, lrn_lookup, cellphone_lookup, email_lookup)
         VALUES (1, ?, ?, ?)",
        ["other-lrn", "other-phone", $emailLookupByteaText]
    );
    $fixedStatement = execute_student_registration_query(
        $pdo,
        $duplicateCheckSql,
        ["lrn-test", "phone-test", $emailLookupByteaText, $emailLookupByteaText]
    );
    assert_student_registration_query(
        (int)$fixedStatement->fetchColumn() === 1,
        "A provided email lookup should still match an existing student."
    );
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
}

echo "Student registration query PostgreSQL binding tests passed." . PHP_EOL;
