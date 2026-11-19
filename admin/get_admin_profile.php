<?php
include "../config/cors.php";
include "../config/db.php";
require_once "../config/admin_auth.php";

header("Content-Type: application/json");
$adminId = require_admin_session($conn);

if($_SERVER["REQUEST_METHOD"] == "GET"){
    $stmt = $conn->prepare(
        "SELECT admin_id, email, created_at FROM admins WHERE admin_id = ?"
    );
    $stmt->bind_param("i", $adminId);
    $stmt->execute();
    $result = $stmt->get_result();

    if($result->num_rows > 0){
        $admin = $result->fetch_assoc();
        echo json_encode([
            "success" => true,
            "admin" => $admin
        ]);
    }else{
        echo json_encode([
            "success" => false,
            "message" => "Admin not found."
        ]);
    }
    $stmt->close();
}
$conn->close();

?>