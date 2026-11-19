<?php
include "../config/cors.php";
include "../config/db.php";
require_once "../config/admin_auth.php";

header("Content-Type: application/json");
$adminId = require_admin_session($conn);

if($_SERVER["REQUEST_METHOD"] == "POST"){
    $current_password = $_POST['current_password'] ?? '';
    $new_password = $_POST['new_password'] ?? '';

    if ($current_password === '' || $new_password === '') {
        echo json_encode([
            "success" => false,
            "message" => "Current and new passwords are required."
        ]);
        exit();
    }

    $stmt = $conn->prepare("SELECT password FROM admins WHERE admin_id = ?");
    $stmt->bind_param("i", $adminId);
    $stmt->execute();
    $result = $stmt->get_result();

    if($result->num_rows == 0){
        echo json_encode([
            "success" => false,
            "message" => "Admin not found."
        ]);
        $stmt->close();
        $conn->close();
        exit();
    }

    $admin = $result->fetch_assoc();
    if(!password_verify($current_password, $admin['password'])){
        echo json_encode([
            "success" => false,
            "message" => "Current password is incorrect."
        ]);
        $stmt->close();
        $conn->close();
        exit();
    }

    $hashed_password = password_hash($new_password, PASSWORD_DEFAULT);
    $update = $conn->prepare(
        "UPDATE admins SET password = ? WHERE admin_id = ?"
    );
    $update->bind_param("si", $hashed_password, $adminId);

    if($update->execute()){
        echo json_encode([
            "success" => true,
            "message" => "Password changed successfully."
        ]);
    }else{
        echo json_encode([
            "success" => false,
            "message" => $update->error
        ]);
    }

    $update->close();
    $stmt->close();
    $conn->close();
}
?>