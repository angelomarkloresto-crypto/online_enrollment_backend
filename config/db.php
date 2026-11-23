<?php

require_once __DIR__ . "/cors.php";
$localSupabaseConfiguration = "C:/xampp/private-config/supabase-env.php";
if (is_file($localSupabaseConfiguration)) {
    require_once $localSupabaseConfiguration;
}
/**
 * @property-read int $num_rows
 * @property-read int $affected_rows
 * @property-read int $insert_id
 * @property-read string $error
 * @property-read int $errno
 */
final class EnrollmentPdoStatement extends PDOStatement
{
    private $connection;
    private $boundReferences = [];
    private $boundTypes = "";
    private $statementErrorInfo = [];
    private $insertId = 0;
    private $fetchedRowCount = 0;
    private $bufferedRows;
    private $bufferedRowIndex = 0;
    private $resultRowCount;

    protected function __construct(EnrollmentPdoConnection $connection)
    {
        $this->connection = $connection;
    }

    public function bind_param(string $types, &...$values): bool
    {
        if (strlen($types) !== count($values)) {
            throw new InvalidArgumentException("The number of parameter types does not match the values.");
        }

        $this->boundTypes = $types;
        $this->boundReferences = [];
        foreach ($values as &$value) {
            $this->boundReferences[] = &$value;
        }
        unset($value);
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $this->fetchedRowCount = 0;
        $this->bufferedRows = null;
        $this->bufferedRowIndex = 0;
        $this->resultRowCount = null;

        try {
            if ($params !== null) {
                $this->bindValueParameters($params);
            } elseif ($this->boundReferences !== []) {
                $this->bindValueParameters($this->boundReferences, true);
            }

            $executed = parent::execute();
            if ($executed) {
                $this->statementErrorInfo = [];
                $this->connection->recordError("");
                $this->insertId = $this->connection->captureInsertId($this->queryString);
            }
            return $executed;
        } catch (PDOException $exception) {
            $this->statementErrorInfo = $this->errorInfo();
            $this->connection->recordError($exception->getMessage());
            throw $exception;
        }
    }

    public function get_result(): self
    {
        return $this;
    }

    public function fetch_assoc()
    {
        if (is_array($this->bufferedRows)) {
            if (!isset($this->bufferedRows[$this->bufferedRowIndex])) {
                return false;
            }
            $row = $this->bufferedRows[$this->bufferedRowIndex++];
        } else {
            $row = parent::fetch(PDO::FETCH_ASSOC);
            if ($row !== false) {
                $this->fetchedRowCount++;
            }
        }
        if ($row === false) {
            return false;
        }
        return $this->normalizeRow($row);
    }

    public function fetch_row()
    {
        if (is_array($this->bufferedRows)) {
            if (!isset($this->bufferedRows[$this->bufferedRowIndex])) {
                return false;
            }
            $row = $this->bufferedRows[$this->bufferedRowIndex++];
            $row = $this->normalizeRow($row);
            return array_values($row);
        }
        $row = parent::fetch(PDO::FETCH_NUM);
        if ($row !== false) {
            $this->fetchedRowCount++;
        }
        return $row;
    }

    public function free(): void
    {
        $this->closeCursor();
    }

    public function close(): bool
    {
        return $this->closeCursor();
    }

    public function __get(string $name)
    {
        if ($name === "num_rows") {
            if ($this->resultRowCount === null) {
                if ($this->columnCount() === 0) {
                    return 0;
                }
                $this->bufferedRows = parent::fetchAll(PDO::FETCH_ASSOC);
                $this->resultRowCount = $this->fetchedRowCount + count($this->bufferedRows);
            }
            return $this->resultRowCount;
        }
        if ($name === "affected_rows") {
            return $this->rowCount();
        }
        if ($name === "insert_id") {
            return $this->insertId;
        }
        if ($name === "error") {
            $info = $this->statementErrorInfo ?: $this->errorInfo();
            return (string)($info[2] ?? "");
        }
        if ($name === "errno") {
            $info = $this->statementErrorInfo ?: $this->errorInfo();
            return ($info[0] ?? null) === "23505" ? 1062 : (int)($info[1] ?? 0);
        }
        return null;
    }

    private function bindValueParameters(array $values, bool $references = false): void
    {
        $columns = $this->parameterColumns();
        $binaryColumns = [
            "lrn_ciphertext", "lrn_nonce", "lrn_tag", "lrn_lookup",
            "cellphone_ciphertext", "cellphone_nonce", "cellphone_tag", "cellphone_lookup",
            "email_ciphertext", "email_nonce", "email_tag", "email_lookup",
            "recipient_email_ciphertext", "recipient_email_nonce", "recipient_email_tag",
            "pwd_specification_ciphertext", "pwd_specification_nonce", "pwd_specification_tag",
            "four_ps_household_id_ciphertext", "four_ps_household_id_nonce", "four_ps_household_id_tag"
        ];
        $booleanColumns = [
            "must_change_password", "is_pwd", "is_4ps_beneficiary",
            "report_card_front_received", "report_card_back_received",
            "psa_birth_certificate_received", "good_moral_received"
        ];

        foreach (array_values($values) as $index => $value) {
            $type = $this->boundTypes[$index] ?? "s";
            if ($references) {
                $value = $value;
            }
            $column = strtolower((string)($columns[$index] ?? ""));
            if ($type === "b" || in_array($column, $binaryColumns, true)) {
                $value = $value === null ? null : "\\x" . bin2hex((string)$value);
                $pdoType = $value === null ? PDO::PARAM_NULL : PDO::PARAM_STR;
            } elseif (in_array($column, $booleanColumns, true) && $value !== null) {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? true : false;
                $pdoType = PDO::PARAM_BOOL;
            } elseif ($value === null) {
                $pdoType = PDO::PARAM_NULL;
            } elseif ($type === "i") {
                $value = (int)$value;
                $pdoType = PDO::PARAM_INT;
            } elseif ($type === "d") {
                $value = (float)$value;
                $pdoType = PDO::PARAM_STR;
            } else {
                $value = (string)$value;
                $pdoType = PDO::PARAM_STR;
            }
            $this->bindValue($index + 1, $value, $pdoType);
        }
    }

    private function parameterColumns(): array
    {
        $sql = $this->queryString;
        $columns = [];

        if (preg_match(
            '/\bINSERT\s+INTO\s+(?:public\.)?[a-z_][a-z0-9_]*\s*\((.*?)\)\s*VALUES\s*\((.*?)\)/is',
            $sql,
            $insert
        )) {
            $names = self::splitSqlList($insert[1]);
            $expressions = self::splitSqlList($insert[2]);
            $position = 0;
            foreach ($expressions as $index => $expression) {
                $placeholderCount = substr_count($expression, "?");
                for ($placeholder = 0; $placeholder < $placeholderCount; $placeholder++) {
                    if (isset($names[$index])) {
                        $columns[$position] = trim($names[$index], " \t\n\r\0\x0B\"`");
                    }
                    $position++;
                }
            }
        }

        if (preg_match_all('/\b([a-z_][a-z0-9_]*)\s*=\s*\?/i', $sql, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[1] as $index => $match) {
                $placeholderOffset = $matches[0][$index][1] + strlen($matches[0][$index][0]) - 1;
                $position = substr_count(substr($sql, 0, $placeholderOffset), "?");
                $columns[$position] = $match[0];
            }
        }

        return $columns;
    }

    private static function splitSqlList(string $input): array
    {
        $parts = [];
        $start = 0;
        $depth = 0;
        $quote = null;
        $length = strlen($input);

        for ($index = 0; $index < $length; $index++) {
            $character = $input[$index];
            if ($quote !== null) {
                if ($character === $quote) {
                    if ($index + 1 < $length && $input[$index + 1] === $quote) {
                        $index++;
                    } else {
                        $quote = null;
                    }
                } elseif ($character === "\\" && $index + 1 < $length) {
                    $index++;
                }
                continue;
            }

            if ($character === "'" || $character === '"') {
                $quote = $character;
            } elseif ($character === "(") {
                $depth++;
            } elseif ($character === ")") {
                $depth--;
            } elseif ($character === "," && $depth === 0) {
                $parts[] = trim(substr($input, $start, $index - $start));
                $start = $index + 1;
            }
        }

        $parts[] = trim(substr($input, $start));
        return $parts;
    }

    private function normalizeRow(array $row): array
    {
        $binaryColumns = [
            "lrn_ciphertext", "lrn_nonce", "lrn_tag", "lrn_lookup",
            "cellphone_ciphertext", "cellphone_nonce", "cellphone_tag", "cellphone_lookup",
            "email_ciphertext", "email_nonce", "email_tag", "email_lookup",
            "recipient_email_ciphertext", "recipient_email_nonce", "recipient_email_tag",
            "pwd_specification_ciphertext", "pwd_specification_nonce", "pwd_specification_tag",
            "four_ps_household_id_ciphertext", "four_ps_household_id_nonce", "four_ps_household_id_tag"
        ];
        $booleanColumns = [
            "must_change_password", "is_pwd", "is_4ps_beneficiary",
            "report_card_front_received", "report_card_back_received",
            "psa_birth_certificate_received", "good_moral_received"
        ];

        foreach ($row as $column => $value) {
            if (is_resource($value)) {
                $value = stream_get_contents($value);
            }
            if ($value !== null && in_array(strtolower((string)$column), $binaryColumns, true)
                && is_string($value) && preg_match('/\A\\\\x([a-f0-9]*)\z/i', $value, $match)) {
                $decoded = hex2bin($match[1]);
                if ($decoded !== false) {
                    $value = $decoded;
                }
            }
            if ($value !== null && in_array(strtolower((string)$column), $booleanColumns, true)) {
                $value = in_array($value, [true, 1, "1", "t", "true"], true) ? 1 : 0;
            }
            $row[$column] = $value;
        }
        return $row;
    }
}

final class EnrollmentPdoConnection extends PDO
{
    public $insert_id = 0;
    private $lastError = "";
    private const INSERT_IDS = [
        "admins" => "admin_id",
        "staff" => "staff_id",
        "students" => "student_id",
        "admin_student_password_reset_audit" => "audit_id",
        "enrollment_periods" => "enrollment_period_id",
        "admin_enrollment_period_deletion_audit" => "audit_id",
        "strands" => "strand_id",
        "subjects" => "subject_id",
        "sections" => "section_id",
        "timetable_settings" => "setting_id",
        "timetable_subjects" => "timetable_subject_id",
        "timetable" => "timetable_id",
        "enrollments" => "enrollment_id",
        "enrollment_email_logs" => "email_log_id",
        "requirements" => "requirement_id",
        "donation_records" => "donation_id",
        "on_site_item_donations" => "item_donation_id",
        "system_settings" => "id"
    ];

    public function __construct(string $dsn, string $username, string $password)
    {
        parent::__construct($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]);
        $this->setAttribute(
            PDO::ATTR_STATEMENT_CLASS,
            [EnrollmentPdoStatement::class, [$this]]
        );
        $this->exec("SET search_path TO public");
    }

    public function begin_transaction(): bool
    {
        return $this->beginTransaction();
    }

    /**
     * @return EnrollmentPdoStatement|false
     */
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $statement = parent::prepare($query, $options);
        if ($statement === false) {
            return false;
        }
        if (!$statement instanceof EnrollmentPdoStatement) {
            throw new LogicException("PostgreSQL statement compatibility is not configured.");
        }
        return $statement;
    }

    /**
     * @return EnrollmentPdoStatement|false
     */
    public function query(
        string $query,
        ?int $fetchMode = null,
        mixed ...$fetchModeArgs
    ): PDOStatement|false
    {
        $statement = $fetchMode === null
            ? parent::query($query)
            : parent::query($query, $fetchMode, ...$fetchModeArgs);
        if ($statement === false) {
            return false;
        }
        if (!$statement instanceof EnrollmentPdoStatement) {
            throw new LogicException("PostgreSQL statement compatibility is not configured.");
        }
        return $statement;
    }

    public function close(): void
    {
    }

    public function recordError(string $message): void
    {
        $this->lastError = $message;
    }

    public function captureInsertId(string $sql): int
    {
        if (!preg_match('/\bINSERT\s+INTO\s+(?:public\.)?([a-z_][a-z0-9_]*)/i', $sql, $match)) {
            return 0;
        }
        $table = strtolower($match[1]);
        if (!isset(self::INSERT_IDS[$table])) {
            return 0;
        }

        $column = self::INSERT_IDS[$table];
        $sequence = $this->lastInsertId("public.{$table}_{$column}_seq");
        $this->insert_id = $sequence === false || $sequence === "" ? 0 : (int)$sequence;
        return $this->insert_id;
    }

    public function __get(string $name)
    {
        if ($name === "error") {
            return $this->lastError;
        }
        return null;
    }
}

function enrollment_database_configuration(): array
{
    $validSslModes = ["disable", "allow", "prefer", "require", "verify-ca", "verify-full"];
    $databaseUrl = getenv("DATABASE_URL");
    if ($databaseUrl !== false && trim($databaseUrl) !== "") {
        $parts = parse_url($databaseUrl);
        if (!is_array($parts)
            || !in_array(strtolower((string)($parts["scheme"] ?? "")), ["postgres", "postgresql"], true)
            || empty($parts["host"]) || empty($parts["path"])) {
            throw new RuntimeException("DATABASE_URL must be a PostgreSQL connection URL.");
        }
        $query = [];
        parse_str((string)($parts["query"] ?? ""), $query);
        $sslMode = getenv("DB_SSLMODE");
        if ($sslMode === false || trim($sslMode) === "") {
            $sslMode = $query["sslmode"] ?? "require";
        }
        $sslMode = strtolower(trim((string)$sslMode));
        $databaseName = rawurldecode(ltrim((string)$parts["path"], "/"));
        if (!in_array($sslMode, $validSslModes, true)
            || preg_match('/[;\r\n\0]/', (string)$parts["host"])
            || preg_match('/[;\r\n\0]/', $databaseName)
            || $databaseName === "") {
            throw new RuntimeException("DATABASE_URL contains invalid PostgreSQL settings.");
        }
        $port = filter_var($parts["port"] ?? 5432, FILTER_VALIDATE_INT);
        if ($port === false || $port < 1 || $port > 65535) {
            throw new RuntimeException("DATABASE_URL contains an invalid PostgreSQL port.");
        }
        return [
            "dsn" => "pgsql:host=" . $parts["host"]
                . ";port=" . $port
                . ";dbname=" . $databaseName
                . ";sslmode=" . $sslMode,
            "username" => rawurldecode((string)($parts["user"] ?? "")),
            "password" => rawurldecode((string)($parts["pass"] ?? ""))
        ];
    }

    $required = ["DB_HOST", "DB_NAME", "DB_USER", "DB_PASSWORD"];
    $settings = [];
    foreach ($required as $name) {
        $value = getenv($name);
        if ($value === false || trim($value) === "") {
            throw new RuntimeException("Missing required database environment variable: " . $name);
        }
        $settings[$name] = $value;
    }
    $port = getenv("DB_PORT");
    $sslMode = getenv("DB_SSLMODE");
    $port = $port === false || trim($port) === "" ? 5432 : filter_var($port, FILTER_VALIDATE_INT);
    $sslMode = $sslMode === false || trim($sslMode) === ""
        ? "require"
        : strtolower(trim($sslMode));
    if ($port === false || $port < 1 || $port > 65535
        || !in_array($sslMode, $validSslModes, true)
        || preg_match('/[;\r\n\0]/', $settings["DB_HOST"])
        || preg_match('/[;\r\n\0]/', $settings["DB_NAME"])) {
        throw new RuntimeException("PostgreSQL connection settings are invalid.");
    }
    return [
        "dsn" => "pgsql:host=" . $settings["DB_HOST"]
            . ";port=" . $port
            . ";dbname=" . $settings["DB_NAME"]
            . ";sslmode=" . $sslMode,
        "username" => $settings["DB_USER"],
        "password" => $settings["DB_PASSWORD"]
    ];
}

try {
    $database = enrollment_database_configuration();
    $conn = new EnrollmentPdoConnection(
        $database["dsn"],
        $database["username"],
        $database["password"]
    );
    unset($database);
} catch (Throwable $exception) {
    error_log(
        "PostgreSQL connection failed: "
        . get_class($exception)
        . " - "
        . $exception->getMessage()
    );
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "The database connection is not configured or is unavailable."
    ]);
    exit;
}

?>
