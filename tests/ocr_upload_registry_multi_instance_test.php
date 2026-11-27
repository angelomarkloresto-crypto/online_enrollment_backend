<?php

require_once __DIR__ . "/../config/student_data_protection.php";

function assert_upload_registry(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function run_upload_registry_worker(array $arguments): array
{
    $command = array_merge([PHP_BINARY, __FILE__, "--worker"], $arguments);
    $pipes = [];
    $process = proc_open($command, [
        0 => ["pipe", "r"],
        1 => ["pipe", "w"],
        2 => ["pipe", "w"]
    ], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException("Could not start an isolated upload-registry worker.");
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0) {
        throw new RuntimeException("Upload-registry worker failed: " . trim((string)$error));
    }
    $result = json_decode((string)$output, true);
    if (!is_array($result)) {
        throw new RuntimeException("Upload-registry worker returned invalid output.");
    }
    return $result;
}

function create_upload_registry_worker_session_path(string $root, string $name): string
{
    $path = $root . DIRECTORY_SEPARATOR . $name;
    if (!mkdir($path) && !is_dir($path)) {
        throw new RuntimeException("Could not create an isolated PHP session directory.");
    }
    return $path;
}

if (($argv[1] ?? null) === "--worker") {
    try {
        $mode = $argv[2] ?? "";
        $databasePath = $argv[3] ?? "";
        $requestSessionId = $argv[4] ?? "";
        $sessionPath = $argv[5] ?? "";
        $studentId = filter_var($argv[6] ?? null, FILTER_VALIDATE_INT);
        $filename = $argv[7] ?? "";

        if ($studentId === false || $studentId < 1) {
            throw new RuntimeException("Invalid worker student ID.");
        }

        $connection = new PDO("sqlite:" . $databasePath);
        $connection->exec("PRAGMA foreign_keys = ON");
        ini_set("session.save_path", $sessionPath);
        $_COOKIE[session_name()] = $requestSessionId;
        student_start_session();

        if ($mode === "upload") {
            $_SESSION["student_id"] = $studentId;
            $reference = ocr_expected_report_card_reference($filename);
            ocr_upload_and_store_session_reference(
                $filename,
                $reference,
                static fn(): string => $reference,
                $connection
            );
            echo json_encode(["session_id" => session_id()]);
        } elseif ($mode === "ocr") {
            $upload = ocr_get_session_upload($filename, $connection);
            if ($upload === null) {
                throw new RuntimeException("The OCR step could not resolve the uploaded reference.");
            }
            ocr_rebind_durable_upload_session(
                $connection,
                ocr_session_owner_hash(),
                ocr_session_owner_hash(session_id())
            );
            echo json_encode(["session_id" => session_id(), "reference" => $upload["reference"]]);
        } elseif ($mode === "login") {
            student_login_session([
                "student_id" => $studentId,
                "must_change_password" => 0
            ], $connection);
            $filenames = array_keys($_SESSION["ocr_uploads"] ?? []);
            session_write_close();
            echo json_encode(["session_id" => session_id(), "filenames" => $filenames]);
        } elseif ($mode === "submit" || $mode === "other_student") {
            $_SESSION["student_id"] = $studentId;
            $upload = ocr_get_student_session_upload($filename, $studentId, $connection);
            echo json_encode([
                "resolved" => $upload !== null,
                "reference" => $upload["reference"] ?? null
            ]);
        } else {
            throw new RuntimeException("Unknown upload-registry worker mode.");
        }

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
    } catch (Throwable $exception) {
        fwrite(STDERR, $exception->getMessage());
        exit(1);
    }
    exit(0);
}

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "ocr-upload-registry-" . bin2hex(random_bytes(8));
if (!mkdir($root) && !is_dir($root)) {
    throw new RuntimeException("Could not create a temporary upload-registry test directory.");
}
$databasePath = $root . DIRECTORY_SEPARATOR . "registry.sqlite";
$connection = new PDO("sqlite:" . $databasePath);
$connection->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$connection->exec("PRAGMA foreign_keys = ON");
$connection->exec(
    "CREATE TABLE students (
        student_id INTEGER PRIMARY KEY
    )"
);
$connection->exec("INSERT INTO students (student_id) VALUES (13), (14)");
$connection->exec(
    "CREATE TABLE ocr_upload_references (
        filename VARCHAR(48) PRIMARY KEY,
        storage_reference VARCHAR(255) NOT NULL,
        student_id INTEGER NULL REFERENCES students(student_id) ON DELETE CASCADE,
        session_id_hash CHAR(64) NOT NULL,
        created_at INTEGER NOT NULL
    )"
);

$frontFilename = "report_db8a93da36bf48bec4dea102256cc8c0.jpg";
$backFilename = "report_0bfb29ca878b7401c39f5e22e0f85729.jpg";
$requestCookie = bin2hex(random_bytes(16));
$lastCookie = $requestCookie;
$sessionPaths = [];

try {
    foreach ([[$frontFilename, "front"], [$backFilename, "back"]] as $upload) {
        $uploadPath = create_upload_registry_worker_session_path($root, "upload_" . $upload[1]);
        $sessionPaths[] = $uploadPath;
        $uploadResult = run_upload_registry_worker([
            "upload",
            $databasePath,
            $lastCookie,
            $uploadPath,
            "13",
            $upload[0]
        ]);
        $processPath = create_upload_registry_worker_session_path($root, "ocr_" . $upload[1]);
        $sessionPaths[] = $processPath;
        $ocrResult = run_upload_registry_worker([
            "ocr",
            $databasePath,
            $uploadResult["session_id"],
            $processPath,
            "13",
            $upload[0]
        ]);
        assert_upload_registry(
            ($ocrResult["reference"] ?? null) === ocr_expected_report_card_reference($upload[0]),
            "Each OCR request on an isolated instance must resolve the exact uploaded reference."
        );
        $lastCookie = $ocrResult["session_id"];
    }

    $loginPath = create_upload_registry_worker_session_path($root, "login");
    $sessionPaths[] = $loginPath;
    $loginResult = run_upload_registry_worker([
        "login",
        $databasePath,
        $lastCookie,
        $loginPath,
        "13",
        $frontFilename
    ]);
    assert_upload_registry(
        count($loginResult["filenames"] ?? []) === 2,
        "Existing-student login must retain Front and Back references after rotating the session."
    );

    foreach ([$frontFilename, $backFilename] as $filename) {
        $submitPath = create_upload_registry_worker_session_path(
            $root,
            "submit_" . ($filename === $frontFilename ? "front" : "back")
        );
        $sessionPaths[] = $submitPath;
        $submitResult = run_upload_registry_worker([
            "submit",
            $databasePath,
            $loginResult["session_id"],
            $submitPath,
            "13",
            $filename
        ]);
        assert_upload_registry(
            ($submitResult["resolved"] ?? false) === true,
            "The authenticated owner must resolve both references at enrollment submission."
        );
    }

    $otherPath = create_upload_registry_worker_session_path($root, "other_student");
    $sessionPaths[] = $otherPath;
    $otherResult = run_upload_registry_worker([
        "other_student",
        $databasePath,
        $loginResult["session_id"],
        $otherPath,
        "14",
        $frontFilename
    ]);
    assert_upload_registry(
        ($otherResult["resolved"] ?? true) === false,
        "A different authenticated student must not resolve the uploaded documents."
    );

    $expiredFilename = "report_eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.jpg";
    $expiredReference = ocr_expected_report_card_reference($expiredFilename);
    $insertExpired = $connection->prepare(
        "INSERT INTO ocr_upload_references
            (filename, storage_reference, student_id, session_id_hash, created_at)
         VALUES (?, ?, ?, ?, ?)"
    );
    $insertExpired->execute([
        $expiredFilename,
        $expiredReference,
        13,
        ocr_session_owner_hash($loginResult["session_id"]),
        time() - OCR_SESSION_UPLOAD_TTL_SECONDS - 1
    ]);
    $expiredPath = create_upload_registry_worker_session_path($root, "expired");
    $sessionPaths[] = $expiredPath;
    $expiredResult = run_upload_registry_worker([
        "submit",
        $databasePath,
        $loginResult["session_id"],
        $expiredPath,
        "13",
        $expiredFilename
    ]);
    assert_upload_registry(
        ($expiredResult["resolved"] ?? true) === false,
        "Expired durable upload references must still be rejected."
    );

    $missingPath = create_upload_registry_worker_session_path($root, "missing");
    $sessionPaths[] = $missingPath;
    $missingResult = run_upload_registry_worker([
        "submit",
        $databasePath,
        $loginResult["session_id"],
        $missingPath,
        "13",
        "report_00000000000000000000000000000000.jpg"
    ]);
    assert_upload_registry(
        ($missingResult["resolved"] ?? true) === false,
        "A missing arbitrary reference must not be accepted."
    );

    echo "Durable OCR upload references survive isolated PHP instance/session rotation workers.\n";
} finally {
    unset($insertExpired);
    $connection = null;
    foreach ($sessionPaths as $path) {
        foreach (new DirectoryIterator($path) as $entry) {
            if ($entry->isFile() && !$entry->isDot()) {
                unlink($entry->getPathname());
            }
        }
        rmdir($path);
    }
    foreach ([$databasePath, $databasePath . "-journal", $databasePath . "-wal", $databasePath . "-shm"] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    rmdir($root);
}
