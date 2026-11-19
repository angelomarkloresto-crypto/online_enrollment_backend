<?php
include "../config/cors.php";
require_once "../config/db.php";
require_once "../config/staff_auth.php";
require_once "../config/staff_password.php";
staff_start_session();
header("Content-Type: application/json");
 
if($_SERVER["REQUEST_METHOD"] == "POST"){
    $email = isset($_POST['email']) ? trim($_POST['email']) : '';
    $password = isset($_POST['password']) ? $_POST['password'] : '';
    $debug = (isset($_GET['debug']) && $_GET['debug'] == '1');

    $stmt = $conn->prepare("SELECT staff_id, full_name, email, password, status FROM staff WHERE LOWER(email) = LOWER(?)");
    $stmt->bind_param("s", $email);
    $stmt->execute();
    $result = $stmt->get_result();

    if($result->num_rows == 0){
        $resp = [ "success" => false, "message" => "Invalid email or password" ];
        if($debug) $resp['debug'] = 'no_user_found';
        echo json_encode($resp);
        exit();
    }
    $staff = $result->fetch_assoc();
    $status = strtolower(trim((string)$staff['status']));
    if($status !== 'active'){
        $resp = [ "success" => false, "message" => "Your account is inactive." ];
        if($debug) $resp['debug'] = 'status_not_active';
        echo json_encode($resp);
        exit();
    }
    $storageStatus = staff_password_storage_status($staff['password']);
    if ($storageStatus === "legacy_or_unrecognized") {
        http_response_code(403);
        echo json_encode([
            "success" => false,
            "password_reset_required" => true,
            "message" => "Password reset is required before this account can log in."
        ]);
        $stmt->close();
        $conn->close();
        exit();
    }

    if(staff_password_verify($password, $staff['password'])){
        if (staff_password_needs_rehash($staff['password'])) {
            $new_hash = staff_password_hash($password);
            $update_stmt = $conn->prepare("UPDATE staff SET password = ? WHERE staff_id = ?");
            $update_stmt->bind_param("si", $new_hash, $staff['staff_id']);
            if (!$update_stmt->execute()) {
                error_log("Staff password hash upgrade failed.");
            }
            $update_stmt->close();
        }

        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['staff_id'] = $staff['staff_id'];
        $_SESSION['staff_email'] = $staff['email'];
        $_SESSION['staff_name'] = $staff['full_name'];

        echo json_encode([
            "success" => true, 
            "message" => "Login successful.",
            "staff_id" => $staff['staff_id'],
            "full_name" => $staff['full_name'],
            "email" => $staff['email']
        ]);

    }else{
        $resp = [ "success" => false, "message" => "Invalid email or password" ];
        if($debug) $resp['debug'] = 'wrong_password';
        echo json_encode($resp);
    }
    $stmt->close(); 
}
$conn->close();
?>