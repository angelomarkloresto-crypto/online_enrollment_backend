<?php

include "../config/cors.php";
include "../config/db.php";
require_once "../config/admin_auth.php";
header("Content-Type: application/json");
require_admin_session($conn);

if($_SERVER["REQUEST_METHOD"] == "POST"){

    $staff_id = $_POST['staff_id'];
    $full_name = $_POST['full_name'];
    $email = $_POST['email'];
    $password = isset($_POST['password']) ? (string)$_POST['password'] : "";

    if ($password !== "" && strlen($password) < 8) {
        http_response_code(400);
        echo "Password must be at least 8 characters.";
        exit();
    }

    if ($password !== "") {
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        if ($hashed_password === false) {
            http_response_code(500);
            echo "Could not prepare staff password reset.";
            exit();
        }
        $stmt = $conn->prepare(
            "UPDATE staff SET full_name=?, email=?, password=? WHERE staff_id=?"
        );
        $stmt->bind_param("sssi", $full_name, $email, $hashed_password, $staff_id);
    } else {
        $stmt = $conn->prepare(
            "UPDATE staff SET full_name=?, email=? WHERE staff_id=?"
        );

        $stmt->bind_param("ssi", $full_name, $email, $staff_id);
    }

    if($stmt->execute()){

        echo "Staff updated successfully!";

    }else{

        echo "Error: " . $stmt->error;

    }

    $stmt->close();
}

$conn->close();

?>