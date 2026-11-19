<?php
require_once "../config/cors.php";
require_once "../config/db.php";
require_once "../config/admin_auth.php";

header("Content-Type: application/json");
require_admin_session($conn);

$sql = "SELECT staff_id, full_name, email, status FROM staff ORDER BY staff_id DESC";

$result = $conn->query($sql);
$staffs = [];

while($row = $result->fetch_assoc()){
    $staffs[] = $row;
}
echo json_encode([
    "success" => true,
    "message" => $staffs
]);
$conn->close();

?>