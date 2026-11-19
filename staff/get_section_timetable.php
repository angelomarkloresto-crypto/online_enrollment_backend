<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/staff_auth.php";

header("Content-Type: application/json");
require_active_staff($conn);
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Invalid request."]);
    $conn->close();
    exit;
}

$sectionId = filter_var($_GET["section_id"] ?? null, FILTER_VALIDATE_INT);
$gradeLevel = filter_var($_GET["grade_level"] ?? null, FILTER_VALIDATE_INT);
if ((!$sectionId || $sectionId < 1) && (!$gradeLevel || $gradeLevel < 1)) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "Provide a valid section_id or grade_level."]);
    $conn->close();
    exit;
}

$sectionQuery = $sectionId && $sectionId > 0
    ? $conn->prepare(
        "SELECT section_id, section_name, grade_level
         FROM sections
         WHERE section_id = ?
         LIMIT 1"
    )
    : $conn->prepare(
        "SELECT section_id, section_name, grade_level
         FROM sections
         WHERE grade_level = ?
         ORDER BY section_name, section_id"
    );
if (!$sectionQuery) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section timetable."]);
    $conn->close();
    exit;
}
if ($sectionId && $sectionId > 0) {
    $sectionQuery->bind_param("i", $sectionId);
} else {
    $sectionQuery->bind_param("i", $gradeLevel);
}
if (!$sectionQuery->execute()) {
    $sectionQuery->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section timetable."]);
    $conn->close();
    exit;
}

$sectionResult = $sectionQuery->get_result();
$sections = [];
$timetableQuery = $conn->prepare(
    "SELECT timetable_id, day, subject_name, start_time, end_time
     FROM timetable
     WHERE section_id = ?
     ORDER BY CASE day
                  WHEN 'Monday' THEN 1
                  WHEN 'Tuesday' THEN 2
                  WHEN 'Wednesday' THEN 3
                  WHEN 'Thursday' THEN 4
                  WHEN 'Friday' THEN 5
                  WHEN 'Saturday' THEN 6
                  ELSE 0
              END,
              start_time"
);
if (!$timetableQuery) {
    $sectionResult->free();
    $sectionQuery->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section schedules."]);
    $conn->close();
    exit;
}

while ($section = $sectionResult->fetch_assoc()) {
    $currentSectionId = (int)$section["section_id"];
    $timetableQuery->bind_param("i", $currentSectionId);
    if (!$timetableQuery->execute()) {
        $sectionResult->free();
        $sectionQuery->close();
        $timetableQuery->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not load section schedules."]);
        $conn->close();
        exit;
    }
    $scheduleResult = $timetableQuery->get_result();
    $schedule = [];
    while ($row = $scheduleResult->fetch_assoc()) {
        $schedule[] = $row;
    }
    $scheduleResult->free();
    $sections[] = [
        "section_id" => $currentSectionId,
        "section_name" => $section["section_name"],
        "grade_level" => (int)$section["grade_level"],
        "total" => count($schedule),
        "timetable" => $schedule
    ];
}
$sectionResult->free();
$sectionQuery->close();
$timetableQuery->close();
$conn->close();

if ($sectionId && $sectionId > 0) {
    if (count($sections) === 0) {
        http_response_code(404);
        echo json_encode(["success" => false, "message" => "Section was not found."]);
        exit;
    }
    echo json_encode([
        "success" => true,
        "total" => $sections[0]["total"],
        "timetable" => $sections[0]["timetable"]
    ]);
    exit;
}

echo json_encode([
    "success" => true,
    "grade_level" => $gradeLevel,
    "sections" => $sections,
    "total_sections" => count($sections)
]);
?>
