<?php

include "../config/cors.php";
include "../config/db.php";
require_once "../config/admin_auth.php";

header("Content-Type: application/json");
$adminId = require_admin_session($conn);

if($_SERVER["REQUEST_METHOD"] == "POST"){
    $email = trim($_POST['email'] ?? '');

    if ($email === '') {
        echo json_encode([
            "success" => false,
            "message" => "Email is required."
        ]);
        exit();
    }

    $check = $conn->prepare(
        "SELECT admin_id FROM admins WHERE email = ? AND admin_id != ?"
    );
    $check->bind_param("si", $email, $adminId);
    $check->execute();
    $result = $check->get_result();

    if($result->num_rows > 0){
        echo json_encode([
            "success" => false,
            "message" => "Email already exists."
        ]);
        exit();
    }

    $stmt = $conn->prepare(
        "UPDATE admins SET email = ? WHERE admin_id = ?"
    );
    $stmt->bind_param("si", $email, $adminId);
    if($stmt->execute()){
        echo json_encode([
            "success" => true,
            "message" => "Profile updated successfully."
        ]);
    }else{
        echo json_encode([
            "success" => false,
            "message" => $stmt->error
        ]);
    }
    $stmt->close();
}
$conn->close();



?>