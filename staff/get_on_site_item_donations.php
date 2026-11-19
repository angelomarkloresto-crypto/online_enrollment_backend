<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/on_site_helpers.php";

header("Content-Type: application/json");
ensure_student_data_protection_ready();
on_site_require_staff($conn);

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$sectionId = filter_var($_GET["section_id"] ?? null, FILTER_VALIDATE_INT);
$lrn = trim((string)($_GET["lrn"] ?? $_GET["student_id"] ?? ""));
if (!$sectionId || $sectionId < 1 || strlen($lrn) > 50) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid section_id is required."]);
    $conn->close();
    exit;
}

$sql = "
    SELECT
        d.item_donation_id,
        s.student_id,
        s.lrn_ciphertext,
        s.lrn_nonce,
        s.lrn_tag,
        d.enrollment_id,
        d.section_id,
        d.item_name,
        d.item_image,
        d.recorded_by_staff_id,
        st.full_name AS recorded_by,
        d.recorded_at
    FROM on_site_item_donations d
    INNER JOIN enrollments e ON e.enrollment_id = d.enrollment_id
    INNER JOIN students s ON s.student_id = d.student_id
    INNER JOIN staff st ON st.staff_id = d.recorded_by_staff_id
    WHERE d.section_id = ?
      AND e.enrollment_mode IN ('online', 'on_site')
";
$types = "i";
$params = [$sectionId];
if ($lrn !== "") {
    $normalizedLrn = normalize_student_lrn($lrn);
    if ($normalizedLrn === null) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "A valid LRN is required."]);
        $conn->close();
        exit;
    }
    $sql .= " AND s.lrn_lookup = ?";
    $types .= "s";
    $params[] = student_lookup_digest("lrn", $normalizedLrn);
}
$sql .= " ORDER BY d.recorded_at DESC, d.item_donation_id DESC";

$stmt = $conn->prepare($sql);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not prepare the item donation search."]);
    $conn->close();
    exit;
}
$stmt->bind_param($types, ...$params);
if (!$stmt->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load item donation records."]);
    $stmt->close();
    $conn->close();
    exit;
}

$result = $stmt->get_result();
$donations = [];
while ($row = $result->fetch_assoc()) {
    try {
        $row["lrn"] = decrypt_student_value(
            "lrn",
            (string)$row["lrn_ciphertext"],
            (string)$row["lrn_nonce"],
            (string)$row["lrn_tag"]
        );
    } catch (Throwable $exception) {
        error_log("On-site item donation LRN decryption failed: " . $exception->getMessage());
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not load item donation records."]);
        $stmt->close();
        $conn->close();
        exit;
    }
    unset($row["lrn_ciphertext"], $row["lrn_nonce"], $row["lrn_tag"]);
    $row["student_id"] = (int)$row["student_id"];
    $row["item_donation_id"] = (int)$row["item_donation_id"];
    $row["enrollment_id"] = (int)$row["enrollment_id"];
    $row["section_id"] = (int)$row["section_id"];
    $row["recorded_by_staff_id"] = (int)$row["recorded_by_staff_id"];
    $row["item_image_url"] = $row["item_image"] === null
        ? null
        : "staff/get_on_site_item_donation_image.php?item_donation_id=" . $row["item_donation_id"];
    $donations[] = $row;
}
$stmt->close();
$conn->close();

echo json_encode([
    "success" => true,
    "donations" => $donations,
    "count" => count($donations)
]);
?>
