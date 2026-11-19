<?php

function staff_start_session(): void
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

function require_active_staff(EnrollmentPdoConnection $conn)
{
    staff_start_session();
    $staffId = filter_var($_SESSION["staff_id"] ?? null, FILTER_VALIDATE_INT);
    if (!$staffId || $staffId < 1) {
        http_response_code(401);
        echo json_encode(["success" => false, "message" => "Active staff login is required."]);
        exit();
    }

    $stmt = $conn->prepare("SELECT staff_id FROM staff WHERE staff_id = ? AND LOWER(TRIM(status)) = 'active' LIMIT 1");
    if (!$stmt) {
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not verify staff authorization."]);
        exit();
    }

    $stmt->bind_param("i", $staffId);
    if (!$stmt->execute()) {
        $stmt->close();
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Could not verify staff authorization."]);
        exit();
    }

    $authorized = $stmt->get_result()->num_rows === 1;
    $stmt->close();
    if (!$authorized) {
        http_response_code(401);
        echo json_encode(["success" => false, "message" => "Active staff login is required."]);
        exit();
    }
}
?>
