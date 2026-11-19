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

    // Basic length guard: keeps the shell command from ballooning on very
    // long input and gives the user a clear reason instead of a silent fail.
    if (mb_strlen($message) > MAX_MESSAGE_LENGTH) {
        http_response_code(400);
        echo json_encode(["success" => false, "message" => "Message is too long (max " . MAX_MESSAGE_LENGTH . " characters)."]);
        exit;
    }

    // Role identifies who is talking to Hirumi (student vs admin). Both
    // still hit this same endpoint; the Python engine adjusts behavior
    // based on this value rather than the frontend using a separate route.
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
    $curlError = curl_error($curl);
    $httpStatus = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    curl_close($curl);
    if (!is_string($responseBody)) {
        error_log("Hirumi AI API request failed: " . $curlError);
        http_response_code(502);
        echo json_encode(["success" => false, "message" => "Hirumi's AI service could not be reached."]);
        exit;
    }

    $decoded = json_decode($responseBody, true);
    if (!is_array($decoded)) {
        error_log("Hirumi AI API returned an invalid JSON response (HTTP " . $httpStatus . ").");
        http_response_code(502);
        echo json_encode(["success" => false, "message" => "Hirumi's AI service returned an invalid response."]);
        exit;
    }
    if (is_array($decoded) && ($decoded["success"] ?? false)) {
        echo json_encode(["success" => true, "reply" => $decoded["reply"] ?? ""]);
    } else {
        $providerCode = (int)($decoded["code"] ?? $httpStatus);
        if ($providerCode === 429 || $httpStatus === 429) {
            http_response_code(429);
        }
        echo json_encode([
            "success" => false,
            "message" => $decoded["message"] ?? "Hirumi could not process the request.",
            "code" => $decoded["code"] ?? ($httpStatus >= 400 ? $httpStatus : null)
        ]);
    }
} catch (Throwable $e) {
    error_log("Hirumi backend request failed: " . get_class($e));
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Hirumi backend error."
    ]);
}
