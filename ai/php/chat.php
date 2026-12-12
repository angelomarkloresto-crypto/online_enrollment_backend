<?php
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(0);
header("Content-Type: application/json; charset=utf-8");

try {
    ob_start();
    $baseDir = __DIR__;
    require_once $baseDir . "/../../config/cors.php";
    require_once $baseDir . "/config.php";
    require_once $baseDir . "/../../config/student_data_protection.php";
    ob_end_clean();

    if ($_SERVER["REQUEST_METHOD"] !== "POST") {
        http_response_code(405);
        echo json_encode(["success" => false, "message" => "Only POST requests are allowed."], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $input = file_get_contents("php://input");
    $data = json_decode($input, true);

    if (!is_array($data) || empty(trim((string) ($data["message"] ?? "")))) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Message is required."]);
        exit;
    }

    $message = trim((string) $data["message"]);

    // Keep requests within the Python service's message length limit.
    if (mb_strlen($message) > MAX_MESSAGE_LENGTH) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Message is too long (max " . MAX_MESSAGE_LENGTH . " characters)."]);
        exit;
    }

    // Role identifies who is talking to Hirumi. All roles use this endpoint.
    $allowedRoles = ["student", "staff", "admin"];
    $role = isset($data["role"]) ? strtolower(trim((string) $data["role"])) : "student";
    if (!in_array($role, $allowedRoles, true)) {
        $role = "student";
    }
    $studentId = isset($data["student_id"]) ? trim((string)$data["student_id"]) : "";
    $staffId = null;
    $adminId = null;
    if ($role === "student") {
        student_start_session();
        if (!empty($_SESSION["student_id"])) {
            $studentId = (string)require_student_id_session($conn);
        } else {
            $studentId = "";
        }
        session_write_close();
    } elseif ($role === "staff") {
        require_once $baseDir . "/../../config/staff_auth.php";
        staff_start_session();
        require_active_staff($conn);
        $staffId = (int)$_SESSION["staff_id"];
        session_write_close();
    } elseif ($role === "admin") {
        require_once $baseDir . "/../../config/admin_auth.php";
        $adminId = require_admin_session($conn);
        session_write_close();
    }

    $pythonApiUrl = getenv("PYTHON_AI_API_URL");
    if ($pythonApiUrl === false || trim($pythonApiUrl) === "") {
        http_response_code(503);
        echo json_encode(["success" => false, "message" => "Hirumi's AI service is not configured."]);
        exit;
    }
    $pythonApiUrl = trim($pythonApiUrl);
    $pythonApiToken = getenv("PYTHON_AI_API_TOKEN");
    if ($pythonApiToken === false || trim($pythonApiToken) === "") {
        http_response_code(503);
        echo json_encode(["success" => false, "message" => "Hirumi's AI service is not configured."]);
        exit;
    }
    $urlParts = parse_url($pythonApiUrl);
    $isLocalDevelopmentUrl = is_array($urlParts)
        && in_array(strtolower((string)($urlParts["host"] ?? "")), ["localhost", "127.0.0.1", "::1"], true)
        && getenv("APP_ENV") !== "production";
    if (!is_array($urlParts)
        || !in_array(strtolower((string)($urlParts["scheme"] ?? "")), $isLocalDevelopmentUrl ? ["http", "https"] : ["https"], true)
        || empty($urlParts["host"])
        || isset($urlParts["user"])
        || isset($urlParts["pass"])
        || isset($urlParts["fragment"])
        || !function_exists("curl_init")) {
        http_response_code(503);
        echo json_encode(["success" => false, "message" => "Hirumi's AI service URL is invalid or unavailable."]);
        exit;
    }

    $payload = json_encode([
        "message" => $message,
        "student_id" => ($studentId !== "" ? $studentId : null),
        "role" => $role,
        "staff_id" => $staffId,
        "admin_id" => $adminId
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    $curl = curl_init($pythonApiUrl);
    if ($curl === false) {
        http_response_code(502);
        echo json_encode(["success" => false, "message" => "Hirumi's AI service could not be reached."]);
        exit;
    }
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_HTTPHEADER => [
            "Content-Type: application/json",
            "Accept: application/json",
            "Authorization: Bearer " . trim($pythonApiToken)
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 70,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_PROTOCOLS => $isLocalDevelopmentUrl ? CURLPROTO_HTTP | CURLPROTO_HTTPS : CURLPROTO_HTTPS
    ]);
    $responseBody = curl_exec($curl);
    $curlErrorCode = curl_errno($curl);
    $httpStatus = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if (!is_string($responseBody)) {
        error_log("Hirumi AI API request failed (cURL error " . $curlErrorCode . ").");
        http_response_code(502);
        echo json_encode(["success" => false, "message" => "Hirumi's AI service could not be reached."]);
        exit;
    }

    if ($httpStatus < 200 || $httpStatus >= 300) {
        $responseStatus = 502;
        $safeMessage = "Hirumi's AI service could not process the request.";
        if ($httpStatus === 400) {
            $responseStatus = 400;
            $safeMessage = "Hirumi could not process the request.";
        } elseif ($httpStatus === 413) {
            $responseStatus = 413;
            $safeMessage = "The request is too large for Hirumi's AI service.";
        } elseif ($httpStatus === 401 || $httpStatus === 403) {
            $responseStatus = 503;
            $safeMessage = "Hirumi's AI service authentication is temporarily unavailable.";
        } elseif ($httpStatus === 429) {
            $responseStatus = 429;
            $safeMessage = "Hirumi's AI service is temporarily rate-limited. Please try again shortly.";
        } elseif ($httpStatus === 503) {
            $responseStatus = 503;
            $safeMessage = "Hirumi's AI service is temporarily unavailable.";
        }
        error_log("Hirumi AI API returned HTTP " . $httpStatus . ".");
        http_response_code($responseStatus);
        echo json_encode([
            "success" => false,
            "message" => $safeMessage,
            "code" => $responseStatus
        ]);
        exit;
    }

    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) {
        error_log("Hirumi AI API returned an invalid JSON response (HTTP " . $httpStatus . ").");
        http_response_code(502);
        echo json_encode([
            "success" => false,
            "message" => "Hirumi's AI service returned an invalid response."
        ]);
        exit;
    }

    if (($decoded["success"] ?? false) === true && is_string($decoded["reply"] ?? null)) {
        echo json_encode(["success" => true, "reply" => $decoded["reply"]]);
        exit;
    }

    if ((int)($decoded["code"] ?? 0) === 429) {
        http_response_code(429);
        echo json_encode([
            "success" => false,
            "message" => "Hirumi's AI service is temporarily rate-limited. Please try again shortly.",
            "code" => 429
        ]);
        exit;
    }

    error_log("Hirumi AI API returned an unsuccessful response.");
    http_response_code(502);
    echo json_encode([
        "success" => false,
        "message" => "Hirumi's AI service could not process the request.",
        "code" => 502
    ]);
} catch (Throwable $e) {
    error_log("Hirumi backend request failed: " . get_class($e));
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Hirumi backend error."
    ]);
}
