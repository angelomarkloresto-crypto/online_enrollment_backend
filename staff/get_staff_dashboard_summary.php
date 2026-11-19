<?php
error_reporting(0);
ini_set("display_errors", 0);
include "../config/cors.php";
include "../config/db.php";

header("Content-Type: application/json");
require_once "../config/staff_auth.php";
require_active_staff($conn);

function asInt($value) {
    return (int)($value ?? 0);
}

function statusWhereClause($value) {
    return "LOWER(enrollment_status::text) = '$value'";
}

// 1) Core totals
$totalEnrolledStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM enrollments WHERE " . statusWhereClause('approved')
);
$totalEnrolledStmt->execute();
$totalEnrolledResult = $totalEnrolledStmt->get_result();
$totalEnrolled = asInt($totalEnrolledResult->fetch_assoc()['total'] ?? 0);
$totalEnrolledStmt->close();

$pendingStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM enrollments WHERE " . statusWhereClause('pending')
);
$pendingStmt->execute();
$pendingResult = $pendingStmt->get_result();
$pending = asInt($pendingResult->fetch_assoc()['total'] ?? 0);
$pendingStmt->close();

$approvedStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM enrollments WHERE " . statusWhereClause('approved')
);
$approvedStmt->execute();
$approvedResult = $approvedStmt->get_result();
$approved = asInt($approvedResult->fetch_assoc()['total'] ?? 0);
$approvedStmt->close();

$rejectedStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM enrollments WHERE " . statusWhereClause('rejected')
);
$rejectedStmt->execute();
$rejectedResult = $rejectedStmt->get_result();
$rejected = asInt($rejectedResult->fetch_assoc()['total'] ?? 0);
$rejectedStmt->close();

// 2) New applications today / this week
$todayApplicationsStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM enrollments WHERE submitted_at::date = CURRENT_DATE"
);
$todayApplicationsStmt->execute();
$todayApplications = asInt($todayApplicationsStmt->get_result()->fetch_assoc()['total'] ?? 0);
$todayApplicationsStmt->close();

$thisWeekApplicationsStmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM enrollments WHERE submitted_at >= CURRENT_DATE - INTERVAL '7 days'"
);
$thisWeekApplicationsStmt->execute();
$thisWeekApplications = asInt($thisWeekApplicationsStmt->get_result()->fetch_assoc()['total'] ?? 0);
$thisWeekApplicationsStmt->close();

// 3) Grade 7 and Grade 11 registrations
$grade7Stmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM enrollments WHERE grade_level = 7 AND " . statusWhereClause('approved')
);
$grade7Stmt->execute();
$grade7 = asInt($grade7Stmt->get_result()->fetch_assoc()['total'] ?? 0);
$grade7Stmt->close();

$grade11Stmt = $conn->prepare(
    "SELECT COUNT(*) AS total FROM enrollments WHERE grade_level = 11 AND " . statusWhereClause('approved')
);
$grade11Stmt->execute();
$grade11 = asInt($grade11Stmt->get_result()->fetch_assoc()['total'] ?? 0);
$grade11Stmt->close();

// 4) Weekly trend for the last 7 days
$trendStmt = $conn->prepare(
    "SELECT DATE(submitted_at) AS day, COUNT(*) AS count
     FROM enrollments
     WHERE submitted_at >= CURRENT_DATE - INTERVAL '6 days'
     GROUP BY DATE(submitted_at)"
);
$trendStmt->execute();
$trendResult = $trendStmt->get_result();

$trendMap = [];
while ($row = $trendResult->fetch_assoc()) {
    $trendMap[date('D', strtotime($row['day']))] = (int)$row['count'];
}
$trendStmt->close();

$days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
$weeklyTrend = [];
foreach ($days as $day) {
    $weeklyTrend[] = [
        'day' => $day,
        'applications' => $trendMap[$day] ?? 0,
    ];
}

// 5) Recent applications
$statusAlias = "e.enrollment_status";

$studentJoin = "s.student_id = e.student_id";

$recentStmt = $conn->prepare(
    "SELECT e.enrollment_id, e.grade_level, $statusAlias, e.submitted_at,
            s.first_name, s.last_name,
            st.strand_name AS strand_name
     FROM enrollments e
     LEFT JOIN students s ON $studentJoin
     LEFT JOIN strands st ON st.strand_id = e.strand_id
     ORDER BY e.submitted_at DESC
     LIMIT 5"
);
if (!$recentStmt) {
    error_log("Staff dashboard recent applications prepare failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load recent applications."]);
    $conn->close();
    exit;
}

$recentStmt->execute();
$recentResult = $recentStmt->get_result();

$recentApplications = [];
while ($row = $recentResult->fetch_assoc()) {
    $name = trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? ''));
    $recentApplications[] = [
        'student_name' => $name !== '' ? $name : 'Unknown Student',
        'grade_level' => $row['grade_level'] ?? null,
        'strand_name' => $row['strand_name'] ?? '—',
        'enrollment_status' => $row['enrollment_status'] ?? 'Pending',
        'submitted_at' => $row['submitted_at'] ?? null,
    ];
}
$recentStmt->close();

$conn->close();

echo json_encode([
    'success' => true,
    'total_enrolled_students' => $totalEnrolled,
    'pending_enrollments' => $pending,
    'approved_enrollments' => $approved,
    'rejected_incomplete_applications' => $rejected,
    'new_applications_today' => $todayApplications,
    'new_applications_this_week' => $thisWeekApplications,
    'new_registrations_grade_7' => $grade7,
    'new_registrations_grade_11' => $grade11,
    'weekly_trend' => $weeklyTrend,
    'recent_applications' => $recentApplications,
]);
?>
