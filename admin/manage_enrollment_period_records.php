<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/enrollment_periods.php";
require_once "../config/supabase_storage.php";

header("Content-Type: application/json");
$adminId = require_admin_session($conn);
require_enrollment_period_schema($conn);

function deletion_json_error(EnrollmentPdoConnection $conn, int $status, string $message): void
{
    http_response_code($status);
    echo json_encode(["success" => false, "message" => $message]);
    $conn->close();
    exit;
}

function deletion_table_exists(EnrollmentPdoConnection $conn, string $table): bool
{
    $stmt = $conn->prepare(
        "SELECT COUNT(*) AS table_count
         FROM information_schema.tables
         WHERE table_schema = 'public' AND table_name = ?"
    );
    if (!$stmt) {
        error_log("Enrollment period deletion table check prepare failed: " . $conn->error);
        return false;
    }
    $stmt->bind_param("s", $table);
    if (!$stmt->execute()) {
        error_log("Enrollment period deletion table check failed: " . $stmt->error);
        $stmt->close();
        return false;
    }
    $exists = (int)$stmt->get_result()->fetch_assoc()["table_count"] === 1;
    $stmt->close();
    return $exists;
}

function deletion_count(EnrollmentPdoConnection $conn, string $sql, int $periodId): int
{
    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException("Could not prepare enrollment period deletion preview.");
    }
    $stmt->bind_param("i", $periodId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not load enrollment period deletion counts.");
    }
    $count = (int)$stmt->get_result()->fetch_assoc()["row_count"];
    $stmt->close();
    return $count;
}

function deletion_snapshot(EnrollmentPdoConnection $conn, int $periodId, bool $lockRows = false): array
{
    $periodStmt = $conn->prepare(
        "SELECT enrollment_period_id, school_year, coverage, semester, status
         FROM enrollment_periods
         WHERE enrollment_period_id = ?" . ($lockRows ? " FOR UPDATE" : "")
    );
    if (!$periodStmt) {
        throw new RuntimeException("Could not prepare enrollment period lookup.");
    }
    $periodStmt->bind_param("i", $periodId);
    if (!$periodStmt->execute()) {
        $periodStmt->close();
        throw new RuntimeException("Could not load the selected enrollment period.");
    }
    $period = $periodStmt->get_result()->fetch_assoc();
    $periodStmt->close();
    if (!$period) {
        throw new InvalidArgumentException("Enrollment period not found.");
    }

    $enrollmentStmt = $conn->prepare(
        "SELECT enrollment_id, enrollment_status
         FROM enrollments
         WHERE enrollment_period_id = ?
         ORDER BY enrollment_id" . ($lockRows ? " FOR UPDATE" : "")
    );
    if (!$enrollmentStmt) {
        throw new RuntimeException("Could not prepare enrollment records lookup.");
    }
    $enrollmentStmt->bind_param("i", $periodId);
    if (!$enrollmentStmt->execute()) {
        $enrollmentStmt->close();
        throw new RuntimeException("Could not load enrollment records.");
    }
    $enrollmentIds = [];
    $pending = 0;
    $result = $enrollmentStmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $enrollmentIds[] = (int)$row["enrollment_id"];
        if ($row["enrollment_status"] === "Pending") {
            $pending++;
        }
    }
    $enrollmentStmt->close();

    $counts = [
        "enrollments" => count($enrollmentIds),
        "pending" => $pending,
        "requirements" => deletion_count(
            $conn,
            "SELECT COUNT(*) AS row_count
             FROM requirements r
             INNER JOIN enrollments e ON e.enrollment_id = r.enrollment_id
             WHERE e.enrollment_period_id = ?",
            $periodId
        ),
        "email_logs" => deletion_count(
            $conn,
            "SELECT COUNT(*) AS row_count
             FROM enrollment_email_logs l
             INNER JOIN enrollments e ON e.enrollment_id = l.enrollment_id
             WHERE e.enrollment_period_id = ?",
            $periodId
        ),
        "applications" => deletion_count(
            $conn,
            "SELECT COUNT(*) AS row_count
             FROM enrollment_period_applications
             WHERE enrollment_period_id = ?",
            $periodId
        ),
        "item_donations" => deletion_count(
            $conn,
            "SELECT COUNT(*) AS row_count
             FROM on_site_item_donations d
             INNER JOIN enrollments e ON e.enrollment_id = d.enrollment_id
             WHERE e.enrollment_period_id = ?",
            $periodId
        ),
    ];
    $counts["approved"] = 0;
    $counts["rejected"] = 0;
    $statusStmt = $conn->prepare(
        "SELECT enrollment_status, COUNT(*) AS row_count
         FROM enrollments
         WHERE enrollment_period_id = ?
         GROUP BY enrollment_status"
    );
    if (!$statusStmt) {
        throw new RuntimeException("Could not prepare enrollment status counts.");
    }
    $statusStmt->bind_param("i", $periodId);
    if (!$statusStmt->execute()) {
        $statusStmt->close();
        throw new RuntimeException("Could not load enrollment status counts.");
    }
    $statusResult = $statusStmt->get_result();
    while ($row = $statusResult->fetch_assoc()) {
        if ($row["enrollment_status"] === "Approved") {
            $counts["approved"] = (int)$row["row_count"];
        } elseif ($row["enrollment_status"] === "Rejected") {
            $counts["rejected"] = (int)$row["row_count"];
        }
    }
    $statusStmt->close();

    return [
        "period" => $period,
        "enrollment_ids" => $enrollmentIds,
        "counts" => $counts,
        "fingerprint" => hash("sha256", json_encode([
            $periodId,
            $enrollmentIds,
            $counts,
        ])),
    ];
}

function deletion_file_path(string $value, string $kind, int $enrollmentId): ?string
{
    $reference = supabase_storage_parse_reference($value);
    if ($reference !== null) {
        if ($kind === "requirement" && $reference["bucket"] === "student-documents"
            && strpos($reference["path"], "enrollments/" . $enrollmentId . "/") === 0) {
            return $value;
        }
        if ($kind === "donation" && $reference["bucket"] === "on-site-item-images"
            && strpos($reference["path"], "items/") === 0) {
            return $value;
        }
        return null;
    }

    $uploadsRoot = realpath(dirname(__DIR__) . DIRECTORY_SEPARATOR . "uploads");
    if ($uploadsRoot === false) {
        return null;
    }

    if ($kind === "requirement") {
        $expectedDirectory = $uploadsRoot . DIRECTORY_SEPARATOR . "enrollments"
            . DIRECTORY_SEPARATOR . $enrollmentId;
        $resolvedDirectory = realpath($expectedDirectory);
        $resolvedFile = realpath($value);
        if ($resolvedDirectory === false || $resolvedFile === false
            || is_link($value) || !is_file($resolvedFile)) {
            return null;
        }
        $prefix = rtrim($resolvedDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        return stripos($resolvedFile, $prefix) === 0 ? $resolvedFile : null;
    }

    if (preg_match('/^uploads\/on_site_item_donations\/[A-Za-z0-9._-]{1,255}$/', $value) !== 1) {
        return null;
    }
    $donationDirectory = $uploadsRoot . DIRECTORY_SEPARATOR . "on_site_item_donations";
    $resolvedDirectory = realpath($donationDirectory);
    $candidate = dirname(__DIR__) . DIRECTORY_SEPARATOR
        . str_replace("/", DIRECTORY_SEPARATOR, $value);
    $resolvedFile = realpath($candidate);
    if ($resolvedDirectory === false || $resolvedFile === false
        || is_link($candidate) || !is_file($resolvedFile)
        || realpath(dirname($resolvedFile)) !== $resolvedDirectory) {
        return null;
    }
    return $resolvedFile;
}

function deletion_files(EnrollmentPdoConnection $conn, int $periodId): array
{
    $files = [];
    $requirements = $conn->prepare(
        "SELECT r.enrollment_id, r.report_card_front, r.report_card_back,
                r.psa_birth_certificate, r.good_moral, r.certificate_of_transfer
         FROM requirements r
         INNER JOIN enrollments e ON e.enrollment_id = r.enrollment_id
         WHERE e.enrollment_period_id = ?"
    );
    if (!$requirements) {
        throw new RuntimeException("Could not prepare enrollment document lookup.");
    }
    $requirements->bind_param("i", $periodId);
    if (!$requirements->execute()) {
        $requirements->close();
        throw new RuntimeException("Could not load enrollment documents.");
    }
    $result = $requirements->get_result();
    $columns = [
        "report_card_front",
        "report_card_back",
        "psa_birth_certificate",
        "good_moral",
        "certificate_of_transfer",
    ];
    while ($row = $result->fetch_assoc()) {
        foreach ($columns as $column) {
            $path = $row[$column];
            if (is_string($path) && $path !== "") {
                $resolved = deletion_file_path($path, "requirement", (int)$row["enrollment_id"]);
                if ($resolved !== null) {
                    if (!isset($files[$resolved])) {
                        $files[$resolved] = ["path" => $resolved, "references" => []];
                    }
                    $files[$resolved]["references"][] = [
                        "source" => "requirement",
                        "column" => $column,
                        "value" => $path,
                    ];
                }
            }
        }
    }
    $requirements->close();

    $donations = $conn->prepare(
        "SELECT d.item_donation_id, d.enrollment_id, d.item_image
         FROM on_site_item_donations d
         INNER JOIN enrollments e ON e.enrollment_id = d.enrollment_id
         WHERE e.enrollment_period_id = ?"
    );
    if (!$donations) {
        throw new RuntimeException("Could not prepare donated item image lookup.");
    }
    $donations->bind_param("i", $periodId);
    if (!$donations->execute()) {
        $donations->close();
        throw new RuntimeException("Could not load donated item images.");
    }
    $result = $donations->get_result();
    while ($row = $result->fetch_assoc()) {
        $path = $row["item_image"];
        if (is_string($path) && $path !== "") {
            $resolved = deletion_file_path($path, "donation", (int)$row["enrollment_id"]);
            if ($resolved !== null) {
                if (!isset($files[$resolved])) {
                    $files[$resolved] = ["path" => $resolved, "references" => []];
                }
                $files[$resolved]["references"][] = ["source" => "donation", "value" => $path];
            }
        }
    }
    $donations->close();

    foreach ($files as $key => $file) {
        foreach ($file["references"] as $reference) {
            if ($reference["source"] === "requirement") {
                $column = $reference["column"];
                $sql = "SELECT COUNT(*) AS row_count
                        FROM requirements r
                        LEFT JOIN enrollments e ON e.enrollment_id = r.enrollment_id
                        WHERE r." . $column . " = ?
                          AND (e.enrollment_id IS NULL OR e.enrollment_period_id <> ?)";
                $stmt = $conn->prepare($sql);
                if (!$stmt) {
                    throw new RuntimeException("Could not prepare shared document reference check.");
                }
                $stmt->bind_param("si", $reference["value"], $periodId);
            } else {
                $stmt = $conn->prepare(
                    "SELECT COUNT(*) AS row_count
                     FROM on_site_item_donations d
                     LEFT JOIN enrollments e ON e.enrollment_id = d.enrollment_id
                     WHERE d.item_image = ?
                       AND (e.enrollment_id IS NULL OR e.enrollment_period_id <> ?)"
                );
                if (!$stmt) {
                    throw new RuntimeException("Could not prepare shared item image reference check.");
                }
                $stmt->bind_param("si", $reference["value"], $periodId);
            }
            if (!$stmt->execute()) {
                $stmt->close();
                throw new RuntimeException("Could not verify stored document references.");
            }
            $shared = (int)$stmt->get_result()->fetch_assoc()["row_count"] > 0;
            $stmt->close();
            if ($shared) {
                unset($files[$key]);
                break;
            }
        }
    }
    return array_values($files);
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    deletion_json_error($conn, 405, "Only POST requests are allowed.");
}

$data = enrollment_period_request_data();
$action = trim((string)($data["action"] ?? ""));
$periodId = filter_var($data["enrollment_period_id"] ?? null, FILTER_VALIDATE_INT);
if (!in_array($action, ["preview", "delete"], true) || !$periodId || $periodId < 1) {
    deletion_json_error($conn, 400, "A valid action and enrollment_period_id are required.");
}

if ($action === "preview") {
    unset($_SESSION["enrollment_period_deletion_preview"]);
    $snapshot = null;
    $files = [];
    try {
        $snapshot = deletion_snapshot($conn, $periodId);
        $files = deletion_files($conn, $periodId);
    } catch (InvalidArgumentException $exception) {
        deletion_json_error($conn, 404, $exception->getMessage());
    } catch (Throwable $exception) {
        error_log("Enrollment period deletion preview failed: " . $exception->getMessage());
        deletion_json_error($conn, 500, "Could not prepare the enrollment period deletion preview.");
    }

    $canDelete = $snapshot["period"]["status"] !== "Open"
        && $snapshot["counts"]["pending"] === 0;
    $token = null;
    if ($canDelete) {
        try {
            $token = bin2hex(random_bytes(32));
        } catch (Throwable $exception) {
            error_log("Enrollment period deletion confirmation token generation failed.");
            deletion_json_error($conn, 500, "Could not prepare a secure deletion confirmation.");
        }
        $_SESSION["enrollment_period_deletion_preview"] = [
            "token" => $token,
            "period_id" => $periodId,
            "fingerprint" => $snapshot["fingerprint"],
            "expires_at" => time() + 600,
        ];
    }

    echo json_encode([
        "success" => true,
        "period" => array_merge($snapshot["period"], ["kind" => "period"]),
        "counts" => $snapshot["counts"],
        "files_to_remove" => count($files),
        "can_delete" => $canDelete,
        "blocked_reason" => $snapshot["period"]["status"] === "Open"
            ? "Close this enrollment period before deleting its records."
            : ($snapshot["counts"]["pending"] > 0
                ? "Resolve all pending applications before deleting this period's records."
                : null),
        "confirmation_token" => $token,
    ]);
    $conn->close();
    exit;
}

$confirmationToken = trim((string)($data["confirmation_token"] ?? ""));
$savedPreview = $_SESSION["enrollment_period_deletion_preview"] ?? null;
if (!is_array($savedPreview)
    || !hash_equals((string)($savedPreview["token"] ?? ""), $confirmationToken)
    || (int)($savedPreview["period_id"] ?? 0) !== $periodId
    || (int)($savedPreview["expires_at"] ?? 0) < time()) {
    deletion_json_error($conn, 409, "The deletion preview expired or changed. Review the records again.");
}
unset($_SESSION["enrollment_period_deletion_preview"]);

if (!deletion_table_exists($conn, "admin_enrollment_period_deletion_audit")) {
    deletion_json_error($conn, 503, "Apply the enrollment period deletion audit migration before deleting records.");
}

$files = [];
$snapshot = null;
$auditId = 0;
try {
    if (!$conn->begin_transaction()) {
        throw new RuntimeException("Could not start the deletion transaction.");
    }
    $snapshot = deletion_snapshot($conn, $periodId, true);
    if ($snapshot["period"]["status"] === "Open") {
        throw new DomainException("Close this enrollment period before deleting its records.");
    }
    if ($snapshot["counts"]["pending"] > 0) {
        throw new DomainException("Resolve all pending applications before deleting this period's records.");
    }
    if (!hash_equals((string)$savedPreview["fingerprint"], $snapshot["fingerprint"])) {
        throw new DomainException("Enrollment records changed after the preview. Review the records again.");
    }
    $files = deletion_files($conn, $periodId);

    $deleteApplications = $conn->prepare(
        "DELETE FROM enrollment_period_applications WHERE enrollment_period_id = ?"
    );
    if (!$deleteApplications) {
        throw new RuntimeException("Could not prepare period application cleanup.");
    }
    $deleteApplications->bind_param("i", $periodId);
    if (!$deleteApplications->execute()) {
        $deleteApplications->close();
        throw new RuntimeException("Could not remove period application mappings.");
    }
    $deleteApplications->close();

    $deleteEnrollments = $conn->prepare(
        "DELETE FROM enrollments WHERE enrollment_period_id = ?"
    );
    if (!$deleteEnrollments) {
        throw new RuntimeException("Could not prepare enrollment record cleanup.");
    }
    $deleteEnrollments->bind_param("i", $periodId);
    if (!$deleteEnrollments->execute()
        || $deleteEnrollments->affected_rows !== $snapshot["counts"]["enrollments"]) {
        $deleteEnrollments->close();
        throw new RuntimeException("The selected period's enrollment records could not all be removed.");
    }
    $deleteEnrollments->close();

    $audit = $conn->prepare(
        "INSERT INTO admin_enrollment_period_deletion_audit
            (admin_id, enrollment_period_id, deleted_enrollments, deleted_requirements,
             deleted_email_logs, deleted_applications, deleted_item_donations)
         VALUES (?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$audit) {
        throw new RuntimeException("Could not prepare the enrollment deletion audit entry.");
    }
    $counts = $snapshot["counts"];
    $audit->bind_param(
        "iiiiiii",
        $adminId,
        $periodId,
        $counts["enrollments"],
        $counts["requirements"],
        $counts["email_logs"],
        $counts["applications"],
        $counts["item_donations"]
    );
    if (!$audit->execute()) {
        $audit->close();
        throw new RuntimeException("Could not record the enrollment deletion audit entry.");
    }
    $auditId = (int)$conn->insert_id;
    $audit->close();
    if (!$conn->commit()) {
        throw new RuntimeException("Could not commit enrollment period deletion.");
    }
} catch (DomainException $exception) {
    $conn->rollback();
    deletion_json_error($conn, 409, $exception->getMessage());
} catch (Throwable $exception) {
    $conn->rollback();
    error_log("Enrollment period deletion failed: " . $exception->getMessage());
    deletion_json_error($conn, 500, "Enrollment period records could not be deleted.");
}

$filesRemoved = 0;
$fileCleanupFailures = 0;
foreach ($files as $file) {
    if (supabase_storage_parse_reference((string)$file["path"]) !== null) {
        try {
            supabase_storage_delete((string)$file["path"]);
            $filesRemoved++;
        } catch (Throwable $exception) {
            $fileCleanupFailures++;
            error_log("Enrollment period deletion could not remove a Supabase Storage object.");
        }
    } elseif (is_file($file["path"]) && !is_link($file["path"]) && @unlink($file["path"])) {
        $filesRemoved++;
    } elseif (file_exists($file["path"])) {
        $fileCleanupFailures++;
        error_log("Enrollment period deletion could not remove a stored upload.");
    }
}

$auditUpdate = $conn->prepare(
    "UPDATE admin_enrollment_period_deletion_audit
     SET files_removed = ?, file_cleanup_failures = ?
     WHERE audit_id = ?"
);
if ($auditUpdate) {
    $auditUpdate->bind_param("iii", $filesRemoved, $fileCleanupFailures, $auditId);
    if (!$auditUpdate->execute()) {
        error_log("Enrollment period deletion file cleanup audit update failed: " . $auditUpdate->error);
    }
    $auditUpdate->close();
} else {
    error_log("Enrollment period deletion file cleanup audit prepare failed: " . $conn->error);
}

echo json_encode([
    "success" => true,
    "message" => $fileCleanupFailures > 0
        ? "Enrollment records were deleted, but some stored files could not be removed."
        : "Enrollment period records were deleted successfully.",
    "deleted" => $snapshot["counts"],
    "files_removed" => $filesRemoved,
    "file_cleanup_failures" => $fileCleanupFailures,
]);
$conn->close();
?>
