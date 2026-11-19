<?php
include "../config/cors.php";
include "../config/db.php";
require_once "../config/admin_auth.php";
header("Content-Type: application/json");
require_admin_session($conn);

    if($_SERVER["REQUEST_METHOD"] == "POST"){
        $staff_id = $_POST['staff_id'];
        $stmt = $conn->prepare("DELETE FROM staff WHERE staff_id=?");
        $stmt->bind_param("i", $staff_id);

            if($stmt->execute()){
                echo "Staff deleted!";
            }else{
               
                    echo "Error: " . $stmt->error;        
            }
             $stmt->close();
    } 
    $conn->close(); 
?>