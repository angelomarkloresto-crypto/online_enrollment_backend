<?php
include "../config/cors.php";
require_once "../config/staff_auth.php";
staff_start_session();
session_unset();
session_destroy();

echo json_encode([
    "success" => true,
    "message" => "Logout successful."
]);
?>