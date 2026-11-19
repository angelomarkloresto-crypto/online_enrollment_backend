<?php

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store");

try {
    require_once __DIR__ . "/config/db.php";
    require_once __DIR__ . "/config/student_data_protection.php";
    student_data_keys();

    $statement = $conn->query("SELECT 1 AS health_check");
    $row = $statement->fetch_assoc();
    $statement->close();

    if (!is_array($row) || (int)($row["health_check"] ?? 0) !== 1) {
        throw new RuntimeException("Database readiness query returned an unexpected result.");
    }

    $conn->close();
    echo json_encode(["status" => "ok"]);
} catch (Throwable $exception) {
    error_log("Health check unavailable: " . get_class($exception));
    http_response_code(503);
    echo json_encode(["status" => "unavailable"]);
}
