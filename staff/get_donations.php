<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/staff_auth.php";
ensure_student_data_protection_ready();
staff_start_session();
require_active_staff($conn);
session_write_close();

$sectionId = filter_var($_GET["section_id"] ?? null, FILTER_VALIDATE_INT);
if (!$sectionId || $sectionId < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid section_id is required."]);
    exit;
}

$search = trim((string)($_GET["search"] ?? ""));
$fromDate = trim((string)($_GET["from_date"] ?? ""));
$toDate = trim((string)($_GET["to_date"] ?? ""));
$datePattern = '/^\d{4}-\d{2}-\d{2}$/';
$isValidDate = static function ($date) use ($datePattern) {
    if ($date === "") {
        return true;
    }
    if (!preg_match($datePattern, $date)) {
        return false;
    }
    $parts = explode("-", $date);
    return checkdate((int)$parts[1], (int)$parts[2], (int)$parts[0]);
};

if (strlen($search) > 100
    || !$isValidDate($fromDate)
    || !$isValidDate($toDate)
    || ($fromDate !== "" && $toDate !== "" && $fromDate > $toDate)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Search or date filters are invalid."]);
    exit;
}

$sql = "
    SELECT
        d.donation_id,
        s.student_id,
        s.lrn_ciphertext,
        s.lrn_nonce,
        s.lrn_tag,
        CONCAT_WS(' ', s.first_name, NULLIF(s.middle_name, ''), s.last_name, NULLIF(s.extension_name, '')) AS student_name,
        d.sender_name,
        d.sender_gcash_number,
        d.amount,
        d.reference_number,
        d.purpose,
        d.receipt_image,
        d.transaction_datetime,
        d.transaction_datetime_raw,
        d.submitted_at
    FROM donation_records d
    INNER JOIN students s ON s.student_id = d.student_id
    INNER JOIN sections sec ON sec.section_id = d.section_id
    WHERE d.section_id = ?
";
$types = "i";
$params = [$sectionId];

if ($search !== "") {
    $sql .= " AND (CONCAT_WS(' ', s.first_name, s.middle_name, s.last_name) LIKE ? OR d.reference_number LIKE ? OR d.purpose LIKE ? OR d.sender_name LIKE ?)";
    $like = "%" . $search . "%";
    $types .= "ssss";
    array_push($params, $like, $like, $like, $like);
}
if ($fromDate !== "") {
    $sql .= " AND d.submitted_at >= ?";
    $types .= "s";
    $params[] = $fromDate . " 00:00:00";
}
if ($toDate !== "") {
    $sql .= " AND d.submitted_at < (?::date + INTERVAL '1 day')";
    $types .= "s";
    $params[] = $toDate . " 00:00:00";
}
$sql .= " ORDER BY d.submitted_at DESC, d.donation_id DESC";

$stmt = $conn->prepare($sql);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not prepare the donation search."]);
    exit;
}
$stmt->bind_param($types, ...$params);
if (!$stmt->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load donation records."]);
    $stmt->close();
    exit;
}

$result = $stmt->get_result();
$donations = [];
$totalAmount = 0.0;
while ($row = $result->fetch_assoc()) {
    try {
        $row["lrn"] = decrypt_student_value(
            "lrn",
            (string)$row["lrn_ciphertext"],
            (string)$row["lrn_nonce"],
            (string)$row["lrn_tag"]
        );
    } catch (Throwable $exception) {
        error_log("Donation LRN decryption failed: " . $exception->getMessage());
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not load donation records."]);
        $stmt->close();
        $conn->close();
        exit;
    }
    unset($row["lrn_ciphertext"], $row["lrn_nonce"], $row["lrn_tag"]);
    $row["student_id"] = (int)$row["student_id"];
    $row["amount"] = (float)$row["amount"];
    $row["receipt_image_url"] = "staff/get_donation_receipt.php?donation_id=" . (int)$row["donation_id"];
    unset($row["receipt_image"]);
    $totalAmount += $row["amount"];
    $donations[] = $row;
}
$stmt->close();

$sectionStmt = $conn->prepare("SELECT grade_level, section_name FROM sections WHERE section_id = ? LIMIT 1");
if (!$sectionStmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section details."]);
    $conn->close();
    exit;
}
$sectionStmt->bind_param("i", $sectionId);
if (!$sectionStmt->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section details."]);
    $sectionStmt->close();
    $conn->close();
    exit;
}
$sectionResult = $sectionStmt->get_result();
if ($sectionResult->num_rows === 0) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Section not found."]);
    $sectionStmt->close();
    $conn->close();
    exit;
}
$section = $sectionResult->fetch_assoc();
$sectionStmt->close();
$conn->close();

echo json_encode([
    "success" => true,
    "section" => $section,
    "donations" => $donations,
    "count" => count($donations),
    "total_amount" => number_format($totalAmount, 2, ".", "")
]);
?>
