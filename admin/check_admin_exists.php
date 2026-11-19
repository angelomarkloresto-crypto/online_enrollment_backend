<?php
include "../config/cors.php";
header("Content-Type: application/json");
include "../config/db.php";

$sql = "SELECT COUNT(*) AS total_admins FROM admins";
$row = $conn->query($sql)->fetch_assoc();

if ($row['total_admins'] > 0) {
    echo json_encode([
        "exists" => true,
        "message" => "Admin account already exists."
    ]);
} else {
    echo json_encode([
        "exists" => false,
        "message" => "No admin account found."
    ]);
}

$conn->close();
?>