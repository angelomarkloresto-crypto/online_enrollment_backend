<?php
include "../config/cors.php";
include "../config/db.php";
require_once "../config/admin_auth.php";

    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        $data = json_decode(file_get_contents("php://input"), true);
        $data = is_array($data) ? $data : [];

        $email = trim($data['email'] ?? '');
        $password = trim($data['password'] ?? '');

        if(empty($email) || empty($password)){
           
                echo json_encode([
                    "success" => false,
                    "message" => "Email and Password are required."
                ]);
                exit();
                
        }

        $adminLoginDiagnosticsEnabled = getenv("ADMIN_LOGIN_DIAGNOSTICS") === "true";
        $databaseIdentity = null;
        if ($adminLoginDiagnosticsEnabled) {
            try {
                $identityStmt = $conn->query("SELECT current_user, session_user");
                $databaseIdentity = $identityStmt->fetch_assoc();
                $identityStmt->close();
            } catch (Throwable $exception) {
                $databaseIdentity = null;
            }
        }

        $stmt = $conn->prepare("SELECT admin_id, email, password FROM admins WHERE email = ?");
        $stmt->bind_param("s", $email);
        $stmt->execute();
        $result = $stmt->get_result();
        if($result->num_rows === 0){
            if ($adminLoginDiagnosticsEnabled) {
                error_log("admin_login_diagnostic " . json_encode([
                    "current_user" => $databaseIdentity["current_user"] ?? "unavailable",
                    "session_user" => $databaseIdentity["session_user"] ?? "unavailable",
                    "row_found" => false
                ], JSON_INVALID_UTF8_SUBSTITUTE));
            }
            echo json_encode([
                "success" => false,
                "message" => "Invalid email or password."
            ]);
            exit();
        }
        $admin = $result->fetch_assoc();
        $storedPasswordHash = $admin['password'];
        $passwordVerified = password_verify($password, $storedPasswordHash);
        if ($adminLoginDiagnosticsEnabled) {
            $passwordHashInfo = password_get_info($storedPasswordHash);
            error_log("admin_login_diagnostic " . json_encode([
                "current_user" => $databaseIdentity["current_user"] ?? "unavailable",
                "session_user" => $databaseIdentity["session_user"] ?? "unavailable",
                "row_found" => true,
                "password_hash_algorithm" => $passwordHashInfo["algoName"] === "bcrypt" ? "bcrypt" : "other",
                "password_hash_length" => strlen($storedPasswordHash),
                "password_verified" => $passwordVerified
            ], JSON_INVALID_UTF8_SUBSTITUTE));
        }
        if(!$passwordVerified){
            echo json_encode([
                "success" => false,
                "message" => "Invalid email or password."
            ]);
            exit();
        }

        admin_start_session();
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['admin_id'] = $admin['admin_id'];
        $_SESSION['admin_email'] = $admin['email'];

        echo json_encode([
            "success" => true,
            "message" => "Login successful.",
            "admin_id" => $admin['admin_id']
        ]);
        $stmt->close();

    } else {
        http_response_code(405);
        echo json_encode(["success" => false, "message" => "Only POST requests are allowed."]);
    }

    $conn->close();
?>