<?php
include "../config/cors.php";
require_once "../config/student_data_protection.php";

header("Content-Type: application/json");
student_start_session();
$_SESSION = [];
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        "",
        time() - 42000,
        $params["path"],
        $params["domain"] ?? "",
        (bool)$params["secure"],
        (bool)$params["httponly"]
    );
}
session_destroy();
echo json_encode(["success" => true, "message" => "Logout successful."]);
?>
