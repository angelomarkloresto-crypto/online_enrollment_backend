<?php
include_once __DIR__ . "/../config/cors.php";

header("Content-Type: application/json; charset=UTF-8");
if (($_SERVER["REQUEST_METHOD"] ?? "") !== "GET") {
    header("Allow: GET");
    http_response_code(405);
    echo json_encode([
        "success" => false,
        "message" => "Only GET requests are allowed."
    ]);
    exit;
}

require_once __DIR__ . "/../config/db.php";
require_once __DIR__ . "/../config/public_enrollment_strands.php";

try {
    $result = $conn->query(
        "SELECT strand_id, strand_name, status
         FROM strands
         WHERE LOWER(TRIM(status)) = 'active'
         ORDER BY strand_name ASC"
    );
    if ($result === false) {
        throw new RuntimeException("Active strand query failed.");
    }

    $rows = [];
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $result->free();
    $strands = public_enrollment_strands_from_rows($rows);
} catch (Throwable $exception) {
    error_log("Public enrollment strand lookup failed: " . get_class($exception));
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Strands could not be loaded."
    ]);
    $conn->close();
    exit;
}

$conn->close();
echo json_encode([
    "success" => true,
    "strands" => $strands
], JSON_INVALID_UTF8_SUBSTITUTE);
