<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/student_data_protection.php";
require_once "../config/supabase_storage.php";

$studentId = require_student_id_session($conn);
$stmt = $conn->prepare(
    "SELECT e.enrollment_status, s.section_id, s.section_name, s.grade_level,
            s.adviser_name, s.adviser_qr, s.qr_updated_at
     FROM enrollments e
     INNER JOIN sections s ON s.section_id = e.section_id
     WHERE e.student_id = ?
     ORDER BY e.enrollment_id DESC
     LIMIT 1"
);
if (!$stmt) {
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section QR details."]);
    $conn->close();
    exit;
}
$stmt->bind_param("i", $studentId);
if (!$stmt->execute()) {
    $stmt->close();
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Could not load section QR details."]);
    $conn->close();
    exit;
}
$data = $stmt->get_result()->fetch_assoc();
$stmt->close();
$conn->close();
if (!$data) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "No enrollment record found."]);
    exit;
}
if ($data["enrollment_status"] !== "Approved") {
    http_response_code(403);
    echo json_encode(["success" => false, "message" => "Your enrollment has not been approved yet."]);
    exit;
}
if (empty($data["adviser_qr"])) {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "No QR code has been uploaded for your section yet."]);
    exit;
}

$imageUrl = "student/get_section_qr.php?image=1";
if (($_GET["image"] ?? "") === "1") {
    try {
        $reference = (string)$data["adviser_qr"];
        if (!supabase_storage_reference_matches_location(
            $reference,
            "section-qr-codes",
            "sections/" . (int)$data["section_id"] . "/"
        )) {
            http_response_code(404);
            exit;
        }
        $contents = supabase_storage_download($reference);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($contents);
        if (!in_array($mime, ["image/jpeg", "image/png", "image/gif", "image/webp"], true)) {
            http_response_code(415);
            exit;
        }
        header("Content-Type: " . $mime);
        header("Content-Length: " . strlen($contents));
        header("Content-Disposition: inline; filename=\"section-qr\"");
        header("Cache-Control: private, no-store");
        header("X-Content-Type-Options: nosniff");
        echo $contents;
    } catch (Throwable $exception) {
        error_log("Student section QR retrieval failed: " . get_class($exception));
        http_response_code(502);
    }
    exit;
}

echo json_encode([
    "success" => true,
    "data" => [
        "section_id" => $data["section_id"],
        "section_name" => $data["section_name"],
        "grade_level" => $data["grade_level"],
        "adviser_name" => $data["adviser_name"],
        "qr_code" => $data["adviser_qr"],
        "qr_code_url" => $imageUrl,
        "updated_at" => $data["qr_updated_at"]
    ]
]);
