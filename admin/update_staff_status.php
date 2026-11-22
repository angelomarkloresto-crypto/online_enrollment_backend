<?php
require_once "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";
require_once "../config/staff_status.php";
header("Content-Type: application/json");
require_admin_session($conn);

    if($_SERVER["REQUEST_METHOD"] == 'POST'){
        $staff_id = $_POST['staff_id'];
        $statusInput = $_POST['status'] ?? null;
        $status = is_string($statusInput) ? normalize_staff_status($statusInput) : null;
        if ($status === null) {
            echo "Error: Invalid staff status.";
            $conn->close();
            exit();
        }

        $stmt = $conn->prepare("UPDATE STAFF SET status=? WHERE staff_id=?");
        $stmt->bind_param("si", $status, $staff_id);

        if($stmt->execute()){
            echo "Status update!";
        }else{
            echo "Error: " . $stmt->error;
        }
        $stmt->close();
    }
    $conn->close();
?>