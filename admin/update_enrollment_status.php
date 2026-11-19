<?php
require_once "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_admin_session($conn);

    if($_SERVER["REQUEST_METHOD"] == "POST"){
        $status = $_POST['enrollment_status'] ?? '';
        if(
            $status === "Open" || 
            $status === "Closed"
        ){
            $stmt = $conn->prepare(
                "UPDATE system_settings SET enrollment_status=?"
            );
            $stmt->bind_param("s", $status);
            if($stmt->execute()){
                echo "Enrollment status updated successfully";
            }else{
                echo "Error: " . $stmt->error;
            }
            $stmt->close();
        }
        $conn->close();
    }
?>