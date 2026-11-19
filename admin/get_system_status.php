<?php
require_once "../config/cors.php";
require_once "../config/db.php";

$result = $conn->query("SELECT enrollment_status FROM system_settings LIMIT 1");
$row = $result->fetch_assoc();

echo json_encode([
    "success" => true,
    "enrollment_status" => $row["enrollment_status"]
]);
$conn->close();
?>