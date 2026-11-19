<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/supabase_storage.php";
require_once "../config/on_site_helpers.php";

header("Content-Type: application/json");
ensure_student_data_protection_ready();
$staffId = on_site_require_staff($conn);

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    $conn->close();
    exit;
}

$data = on_site_request_data();
$lrn = trim((string)($data["lrn"] ?? $data["student_id"] ?? ""));
$enrollmentId = filter_var($data["enrollment_id"] ?? null, FILTER_VALIDATE_INT);
$sectionId = filter_var($data["section_id"] ?? null, FILTER_VALIDATE_INT);
$gradeLevel = filter_var($data["grade_level"] ?? null, FILTER_VALIDATE_INT);
$itemName = trim((string)($data["item_name"] ?? ""));

if ($lrn === "" || strlen($lrn) > 50 || !$enrollmentId || $enrollmentId < 1
    || !$sectionId || $sectionId < 1 || !$gradeLevel || $gradeLevel < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Valid lrn, enrollment_id, grade_level, and section_id are required."]);
    $conn->close();
    exit;
}
if ($itemName === "" || strlen($itemName) > 255) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A donated item name of 1 to 255 characters is required."]);
    $conn->close();
    exit;
}

$lrnLookup = student_lookup_digest("lrn", normalize_student_lrn($lrn));
$studentLookup = $conn->prepare("SELECT student_id FROM students WHERE lrn_lookup = ? LIMIT 1");
if (!$studentLookup) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not verify the student account."]);
    $conn->close();
    exit;
}
$studentLookup->bind_param("s", $lrnLookup);
if (!$studentLookup->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not verify the student account."]);
    $studentLookup->close();
    $conn->close();
    exit;
}
$studentRow = $studentLookup->get_result()->fetch_assoc();
$studentLookup->close();
if (!$studentRow) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Student not found."]);
    $conn->close();
    exit;
}
$studentId = (int)$studentRow["student_id"];

$enrollmentCheck = $conn->prepare(
    "SELECT e.enrollment_id
     FROM enrollments e
     INNER JOIN sections sec ON sec.section_id = e.section_id
     WHERE e.enrollment_id = ?
       AND e.student_id = ?
       AND e.grade_level = ?
       AND e.section_id = ?
       AND sec.grade_level = ?
       AND e.enrollment_mode IN ('online', 'on_site')
       AND e.enrollment_status IN ('Pending', 'Approved')
     LIMIT 1"
);
if (!$enrollmentCheck) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not verify the student enrollment."]);
    $conn->close();
    exit;
}
$enrollmentCheck->bind_param("iiiii", $enrollmentId, $studentId, $gradeLevel, $sectionId, $gradeLevel);
if (!$enrollmentCheck->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not verify the student enrollment."]);
    $enrollmentCheck->close();
    $conn->close();
    exit;
}
$enrollmentExists = $enrollmentCheck->get_result()->num_rows === 1;
$enrollmentCheck->close();
if (!$enrollmentExists) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "The student is not enrolled in the selected section."]);
    $conn->close();
    exit;
}

$imageRelativePath = null;
$imageReference = null;
if (isset($_FILES["item_image"]) && $_FILES["item_image"]["error"] !== UPLOAD_ERR_NO_FILE) {
    $image = $_FILES["item_image"];
    if ($image["error"] !== UPLOAD_ERR_OK || $image["size"] <= 0 || $image["size"] > 5 * 1024 * 1024) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Item image must be a valid image no larger than 5MB."]);
        $conn->close();
        exit;
    }

    $imageInfo = @getimagesize($image["tmp_name"]);
    $allowedTypes = [
        "image/jpeg" => "jpg",
        "image/png" => "png",
        "image/webp" => "webp"
    ];
    $mime = $imageInfo["mime"] ?? "";
    if ($imageInfo === false || !isset($allowedTypes[$mime])) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Item image must be a JPG, PNG, or WEBP image."]);
        $conn->close();
        exit;
    }

    try {
        $imageReference = supabase_storage_upload_file(
            "on-site-item-images",
            "items/" . bin2hex(random_bytes(16)) . "." . $allowedTypes[$mime],
            $image["tmp_name"],
            $mime,
            5 * 1024 * 1024
        );
    } catch (Throwable $exception) {
        error_log("On-site item image upload failed: " . get_class($exception));
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not create a safe item image name."]);
        $conn->close();
        exit;
    }
    $imageRelativePath = $imageReference;
}

$stmt = $conn->prepare(
    "INSERT INTO on_site_item_donations
        (student_id, enrollment_id, section_id, item_name, item_image, recorded_by_staff_id)
     VALUES (?, ?, ?, ?, ?, ?)"
);
if (!$stmt) {
    if ($imageReference !== null) {
        try {
            supabase_storage_delete($imageReference);
        } catch (Throwable $exception) {
            error_log("Unreferenced item image could not be removed from Storage.");
        }
    }
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not prepare the item donation record."]);
    $conn->close();
    exit;
}
$stmt->bind_param("iiissi", $studentId, $enrollmentId, $sectionId, $itemName, $imageRelativePath, $staffId);
try {
    $saved = $stmt->execute();
} catch (PDOException $exception) {
    $saved = false;
    error_log("On-site item donation insert failed: " . $exception->getMessage());
}
if (!$saved) {
    $stmt->close();
    if ($imageReference !== null) {
        try {
            supabase_storage_delete($imageReference);
        } catch (Throwable $exception) {
            error_log("Unreferenced item image could not be removed from Storage.");
        }
    }
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not save the item donation record."]);
    $conn->close();
    exit;
}

$donationId = $conn->insert_id;
$stmt->close();
$conn->close();

http_response_code(201);
echo json_encode([
    "success" => true,
    "message" => "Donated item recorded successfully.",
    "item_donation_id" => $donationId,
    "item_image" => $imageRelativePath,
    "item_image_url" => $imageRelativePath === null
        ? null
        : "staff/get_on_site_item_donation_image.php?item_donation_id=" . $donationId
]);
?>
