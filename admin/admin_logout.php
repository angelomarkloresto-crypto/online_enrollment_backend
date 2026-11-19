<?php
include "../config/cors.php";
require_once "../config/admin_auth.php";

admin_start_session();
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
echo json_encode(["status" => "success", "message" => "Admin logged out"]);
?>