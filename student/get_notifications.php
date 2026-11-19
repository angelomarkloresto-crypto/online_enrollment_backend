<?php
error_reporting(0);
ini_set('display_errors', 0);

include "../config/cors.php";
include "../config/db.php";
require_once "../config/student_data_protection.php";

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    echo json_encode(["success" => false, "message" => "Invalid request."]);
    exit();
}

$studentId = require_student_id_session($conn);

$notifications = [];

$enrollment = $conn->prepare("
    SELECT enrollment_status, student_type, grade_level, rejection_reason, section_id
    FROM enrollments
    WHERE student_id = ?
    ORDER BY enrollment_id DESC LIMIT 1
");
if ($enrollment) {
    $enrollment->bind_param("i", $studentId);
    $enrollment->execute();
    $result = $enrollment->get_result();
    if ($result->num_rows > 0) {
        $row = $result->fetch_assoc();
        switch ($row['enrollment_status']) {
            case 'Pending':
                $notifications[] = ["type" => "info", "title" => "Enrollment Pending", "message" => "Your enrollment is currently under review."];
                break;
            case 'Approved':
                $message = "Congratulations! Your enrollment has been approved.";
                if ($row['student_type'] === 'New' && in_array((int)$row['grade_level'], [7, 11], true)) {
                    $message .= " Bring a hard copy of Birth Certificate, Good Moral, and the Report Card/Form 137 and pass to your Adviser.";
                } elseif ($row['student_type'] === 'Old') {
                    $message .= " Bring the hard copy of Report Card/Form 137 and pass to your Adviser.";
                }
                $notifications[] = ["type" => "success", "title" => "Enrollment Approved", "message" => $message];
                break;
            case 'Rejected':
                $message = "Your enrollment was rejected. Please contact the school.";
                if (!empty($row['rejection_reason'])) {
                    $message .= " Reason: " . $row['rejection_reason'];
                }
                $notifications[] = ["type" => "error", "title" => "Enrollment Rejected", "message" => $message];
                break;
        }
    }
    $enrollment->close();
}

$systemCheck = $conn->query(
    "SELECT COUNT(*) AS table_count
     FROM information_schema.tables
     WHERE table_schema = 'public' AND table_name = 'system_settings'"
);
if ($systemCheck && (int)$systemCheck->fetch_assoc()["table_count"] > 0) {
    $system = $conn->query("SELECT enrollment_status FROM system_settings LIMIT 1");
    if ($system && $system->num_rows > 0) {
        $status = $system->fetch_assoc();
        if (($status['enrollment_status'] ?? '') === "Open") {
            $notifications[] = ["type" => "success", "title" => "Enrollment Open", "message" => "Online enrollment is currently open."];
        } else {
            $notifications[] = ["type" => "warning", "title" => "Enrollment Closed", "message" => "Online enrollment is currently closed."];
        }
    }
}

$timetable = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM timetable t
    INNER JOIN enrollments e ON e.section_id = t.section_id
    WHERE e.student_id = ?
    AND e.enrollment_status = 'Approved'
");
if ($timetable) {
    $timetable->bind_param("i", $studentId);
    $timetable->execute();
    $row = $timetable->get_result()->fetch_assoc();
    if (intval($row['total']) > 0) {
        $notifications[] = ["type" => "info", "title" => "Timetable Ready", "message" => "Your class timetable is now available."];
    }
    $timetable->close();
}

echo json_encode([
    "success" => true,
    "total_notifications" => count($notifications),
    "notifications" => $notifications
]);

$conn->close();
?>