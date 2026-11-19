<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";

header("Content-Type: application/json");
require_admin_session($conn);

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode([
        "success" => false,
        "message" => "Only POST requests are allowed."
    ]);
    $conn->close();
    exit;
}

http_response_code(409);
echo json_encode([
    "success" => false,
    "message" => "Bulk reset is disabled because it would delete historical enrollment and section data."
]);
$conn->close();
