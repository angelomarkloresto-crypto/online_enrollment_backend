<?php
include "../config/cors.php";
header("Content-Type: application/json");
include "../config/db.php";

if (strtolower(trim((string)getenv("APP_ENV"))) === "production") {
    http_response_code(403);
    echo json_encode([
        "success" => false,
        "message" => "Admin registration is disabled in production."
    ]);
    $conn->close();
    exit();
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {

    $check = $conn->query("SELECT COUNT(*) as total FROM admins");
    $row = $check->fetch_assoc();

    if ($row['total'] > 0) {
        echo json_encode([
            "success" => false,
            "message" => "Admin account already exists. Registration is disabled."
        ]);
        exit();
    }

    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($email === '' || $password === '') {
        echo json_encode([
            "success" => false,
            "message" => "Email and password are required."
        ]);
        exit();
    }

    $hashed_password = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $conn->prepare("INSERT INTO admins (email, password) VALUES (?, ?)");
    $stmt->bind_param("ss", $email, $hashed_password);

    if ($stmt->execute()) {
        echo json_encode([
            "success" => true,
            "message" => "Admin account created successfully.",
            "admin_id" => $stmt->insert_id
        ]);
    } else {
        echo json_encode([
            "success" => false,
            "message" => "Error: " . $stmt->error
        ]);
    }

    $stmt->close();
}

$conn->close();
?>