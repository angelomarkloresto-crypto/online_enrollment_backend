<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/supabase_storage.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    exit;
}

$studentId = require_student_id_session($conn);
$referenceNumber = strtoupper(preg_replace('/\s+/', '', trim((string)($_POST["reference_number"] ?? ""))));
$purpose = trim((string)($_POST["purpose"] ?? ""));
$senderName = trim((string)($_POST["sender_name"] ?? ""));
$senderGcashNumber = trim((string)($_POST["sender_gcash_number"] ?? ""));
$amountInput = trim((string)($_POST["amount"] ?? ""));
$transactionInput = trim((string)($_POST["transaction_datetime"] ?? ""));
$transactionRawInput = trim((string)(
    $_POST["transaction_datetime_raw"] ?? $transactionInput
));

if ($referenceNumber === "" || $purpose === "" || $amountInput === "") {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Student, amount, reference number, and purpose are required."]);
    exit;
}

if (
    strlen($referenceNumber) > 100 ||
    strlen($purpose) > 500 ||
    strlen($senderName) > 255 ||
    strlen($senderGcashNumber) > 50 ||
    strlen($transactionRawInput) > 100
) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "One or more donation fields exceed the allowed length."]);
    exit;
}

if (!preg_match(
    '/^(?:(?:₱|PHP|P)\s*)?(?:(?:\d{1,3}(?:,\d{3})+)|\d+)(?:\.\d{1,2})?$/iu',
    $amountInput
)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Amount must be greater than zero and within the allowed limit."]);
    exit;
}

$normalizedAmountInput = preg_replace('/^(?:₱|PHP|P)\s*/iu', '', $amountInput);
$normalizedAmountInput = str_replace(",", "", $normalizedAmountInput);
if ((float)$normalizedAmountInput <= 0 || (float)$normalizedAmountInput > 99999999.99) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Amount must be greater than zero and within the allowed limit."]);
    exit;
}
$amountInput = $normalizedAmountInput;

if (!isset($_FILES["receipt"]) || $_FILES["receipt"]["error"] !== UPLOAD_ERR_OK) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid receipt image is required."]);
    exit;
}

$receipt = $_FILES["receipt"];
if ($receipt["size"] <= 0 || $receipt["size"] > 8 * 1024 * 1024) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Receipt image must be no larger than 8MB."]);
    exit;
}

$imageInfo = @getimagesize($receipt["tmp_name"]);
$allowedTypes = [
    "image/jpeg" => "jpg",
    "image/png" => "png",
    "image/webp" => "webp"
];
$mime = $imageInfo["mime"] ?? "";
if ($imageInfo === false || !isset($allowedTypes[$mime])) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Receipt must be a JPG, PNG, or WEBP image."]);
    exit;
}

$transactionDatetime = null;
if ($transactionInput !== "") {
    $parsedTransactionTime = strtotime($transactionInput);
    if ($parsedTransactionTime === false) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Transaction date and time is invalid."]);
        exit;
    }
    $transactionDatetime = date("Y-m-d H:i:s", $parsedTransactionTime);
} elseif ($transactionRawInput !== "") {
    $parsedTransactionTime = strtotime($transactionRawInput);
    if ($parsedTransactionTime !== false) {
        $transactionDatetime = date("Y-m-d H:i:s", $parsedTransactionTime);
    }
}

$enrollment = $conn->prepare("
    SELECT e.section_id
    FROM enrollments e
    INNER JOIN sections s ON s.section_id = e.section_id
    WHERE e.student_id = ? AND e.enrollment_status = 'Approved'
    ORDER BY e.enrollment_id DESC
    LIMIT 1
");
if (!$enrollment) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not verify the student's section."]);
    $conn->close();
    exit;
}
$enrollment->bind_param("i", $studentId);
if (!$enrollment->execute()) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not verify the student's section."]);
    $enrollment->close();
    $conn->close();
    exit;
}
$enrollmentResult = $enrollment->get_result();
if ($enrollmentResult->num_rows === 0) {
    http_response_code(403);
    echo json_encode(["success" => false, "message" => "An approved section enrollment is required to submit a donation."]);
    $enrollment->close();
    $conn->close();
    exit;
}
$sectionId = (int)$enrollmentResult->fetch_assoc()["section_id"];
$enrollment->close();

try {
    $receiptReference = supabase_storage_upload_file(
        "donation-receipts",
        "donations/" . bin2hex(random_bytes(16)) . "." . $allowedTypes[$mime],
        $receipt["tmp_name"],
        $mime,
        8 * 1024 * 1024
    );
} catch (Throwable $exception) {
    error_log("Donation receipt upload failed: " . get_class($exception));
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not save the receipt image."]);
    $conn->close();
    exit;
}

$receiptRelativePath = $receiptReference;
$stmt = $conn->prepare("
    INSERT INTO donation_records
        (student_id, section_id, sender_name, sender_gcash_number, amount, reference_number,
         purpose, transaction_datetime, transaction_datetime_raw, receipt_image)
    VALUES (?, ?, NULLIF(?, ''), NULLIF(?, ''), ?, ?, ?, ?, NULLIF(?, ''), ?)
");

if (!$stmt) {
    error_log("Donation record insert prepare failed: " . $conn->error);
    try {
        supabase_storage_delete($receiptReference);
    } catch (Throwable $exception) {
        error_log("Unreferenced donation receipt could not be removed from Storage.");
    }
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not prepare the donation record."]);
    $conn->close();
    exit;
}

$amount = number_format((float)$amountInput, 2, ".", "");
$stmt->bind_param(
    "iissdsssss",
    $studentId,
    $sectionId,
    $senderName,
    $senderGcashNumber,
    $amount,
    $referenceNumber,
    $purpose,
    $transactionDatetime,
    $transactionRawInput,
    $receiptRelativePath
);

try {
    $saved = $stmt->execute();
} catch (PDOException $exception) {
    $saved = false;
    error_log("Donation record insert failed: " . get_class($exception));
}
if (!$saved) {
    $duplicateReference = $stmt->errno === 1062;
    $stmt->close();
    try {
        supabase_storage_delete($receiptReference);
    } catch (Throwable $exception) {
        error_log("Unreferenced donation receipt could not be removed from Storage.");
    }
    http_response_code($duplicateReference ? 409 : 500);
    echo json_encode([
        "success" => false,
        "message" => $duplicateReference
            ? "This receipt reference number has already been submitted."
            : "Could not save the donation record."
    ]);
    exit;
}

$donationId = $conn->insert_id;
$stmt->close();
$conn->close();

echo json_encode([
    "success" => true,
    "message" => "Donation receipt recorded successfully.",
    "donation_id" => $donationId
]);
?>
