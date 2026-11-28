<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/enrollment_periods.php";

header("Content-Type: application/json");
$studentId = require_student_id_session($conn);
require_enrollment_period_schema($conn);
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

$requestedStudentType = $_GET["student_type"] ?? null;
$studentType = is_string($requestedStudentType)
    ? enrollment_period_normalize_student_type($requestedStudentType)
    : null;
if ($studentType === null) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Invalid student type."]);
    $conn->close();
    exit;
}

try {
    $history = load_student_enrollment_history($conn, $studentId);
} catch (Throwable $exception) {
    error_log("Student enrollment period history lookup failed: " . $exception->getMessage());
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment periods could not be loaded."]);
    $conn->close();
    exit;
}

$result = $conn->query(
    "SELECT enrollment_period_id, school_year, coverage, semester, status, opens_at, closes_at
     FROM enrollment_periods
     WHERE status IN ('Open', 'Closed')
     ORDER BY school_year DESC, created_at DESC"
);
if (!$result) {
    error_log("Student enrollment period list failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Enrollment periods could not be loaded."]);
    $conn->close();
    exit;
}

$periods = [];
while ($period = $result->fetch_assoc()) {
    $periodId = (int)$period["enrollment_period_id"];
    $attempt = null;
    $attemptStmt = $conn->prepare(
        "SELECT e.enrollment_id, e.enrollment_status, e.rejection_reason, e.submitted_at
         FROM enrollment_period_applications a
         INNER JOIN enrollments e ON e.enrollment_id = a.current_enrollment_id
         WHERE a.enrollment_period_id = ? AND a.student_id = ?
         LIMIT 1"
    );
    if (!$attemptStmt) {
        error_log("Student period application lookup prepare failed: " . $conn->error);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment status could not be loaded."]);
        $conn->close();
        exit;
    }
    $attemptStmt->bind_param("ii", $periodId, $studentId);
    if (!$attemptStmt->execute()) {
        error_log("Student period application lookup failed: " . $attemptStmt->error);
        $attemptStmt->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Enrollment status could not be loaded."]);
        $conn->close();
        exit;
    }
    $attempt = $attemptStmt->get_result()->fetch_assoc() ?: null;
    $attemptStmt->close();

    $eligibleResult = enrollment_period_eligible_options(
        $period,
        $history,
        $studentType,
        true
    );
    if ($attempt !== null && in_array($attempt["enrollment_status"], ["Pending", "Approved"], true)) {
        $eligibleResult = [
            "eligible" => false,
            "options" => [],
            "reason" => $attempt["enrollment_status"] === "Pending"
                ? "You already have a pending application for this enrollment period."
                : "You already have an approved application for this enrollment period."
        ];
    }

    $period["enrollment_period_id"] = $periodId;
    $period["eligible"] = (bool)$eligibleResult["eligible"];
    $period["eligible_options"] = $eligibleResult["options"];
    $period["eligible_grade_level"] = count($eligibleResult["options"]) === 1
        ? $eligibleResult["options"][0]["grade_level"]
        : null;
    $period["eligible_semester"] = count($eligibleResult["options"]) === 1
        ? $eligibleResult["options"][0]["semester"]
        : null;
    $period["eligibility_message"] = $eligibleResult["reason"] ?? null;
    $period["latest_attempt"] = $attempt === null ? null : [
        "enrollment_id" => (int)$attempt["enrollment_id"],
        "status" => $attempt["enrollment_status"],
        "rejection_reason" => $attempt["rejection_reason"],
        "submitted_at" => $attempt["submitted_at"]
    ];
    $periods[] = $period;
}
$result->free();
$conn->close();

echo json_encode(["success" => true, "periods" => $periods], JSON_INVALID_UTF8_SUBSTITUTE);
?>
