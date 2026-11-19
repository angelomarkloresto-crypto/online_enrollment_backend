<?php

function admin_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set("session.use_strict_mode", "1");
    ini_set("session.use_only_cookies", "1");
    $production = getenv("APP_ENV") === "production";
    session_set_cookie_params([
        "lifetime" => 0,
        "path" => "/",
        "secure" => $production || (!empty($_SERVER["HTTPS"]) && strtolower((string)$_SERVER["HTTPS"]) !== "off"),
        "httponly" => true,
        "samesite" => $production ? "None" : "Strict"
    ]);
    session_start();
}

function require_admin_session(EnrollmentPdoConnection $conn): int
{
    admin_start_session();
    $adminId = filter_var($_SESSION["admin_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$adminId || $adminId < 1) {
        http_response_code(401);
        echo json_encode(["success" => false, "message" => "Admin login is required."]);
        exit;
    }

    $stmt = $conn->prepare("SELECT admin_id FROM admins WHERE admin_id = ? LIMIT 1");
    if (!$stmt) {
        error_log("Admin session lookup prepare failed: " . $conn->error);
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Admin session could not be verified."]);
        exit;
    }
    $stmt->bind_param("i", $adminId);
    if (!$stmt->execute()) {
        error_log("Admin session lookup failed: " . $stmt->error);
        $stmt->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Admin session could not be verified."]);
        exit;
    }
    $valid = $stmt->get_result()->num_rows === 1;
    $stmt->close();
    if (!$valid) {
        $_SESSION = [];
        session_destroy();
        http_response_code(401);
        echo json_encode(["success" => false, "message" => "Admin login is required."]);
        exit;
    }
    return $adminId;
}
