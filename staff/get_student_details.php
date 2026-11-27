<?php
error_reporting(0);
ini_set("display_errors", 0);
include "../config/cors.php";
include "../config/db.php";
require_once "../config/staff_auth.php";

header("Content-Type: application/json");
header("Cache-Control: private, no-store");

if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    http_response_code(405);
    echo json_encode(["success" => false, "message" => "Only GET requests are allowed."]);
    $conn->close();
    exit;
}

staff_start_session();
require_active_staff($conn);
session_write_close();

require_once "../config/student_data_protection.php";
require_once "../config/enrollment_learner_information.php";
ensure_student_data_protection_ready();
require_enrollment_learner_information_schema($conn);

$enrollment_id = filter_var($_GET["enrollment_id"] ?? null, FILTER_VALIDATE_INT);
if (!$enrollment_id || $enrollment_id < 1) {
    http_response_code(400);
    echo json_encode(["success" => false, "message" => "A valid enrollment_id is required."]);
    $conn->close();
    exit;
}

$stmt = $conn->prepare("
        SELECT
            s.student_id,
            s.lrn_ciphertext,
            s.lrn_nonce,
            s.lrn_tag,
            s.cellphone_ciphertext,
            s.cellphone_nonce,
            s.cellphone_tag,
            s.email_ciphertext,
            s.email_nonce,
            s.email_tag,
            s.first_name,
            s.middle_name,
            s.last_name,
            s.extension_name,
            s.psa_birth_certificate_no,
            s.date_of_birth,
            s.sex,
            s.age,
            s.indigenous_people,
            s.ip_specification,
            s.mother_tongue,
            s.house_number_street,
            s.barangay,
            s.city_municipality,
            s.province,
            s.country,
            s.zip_code,
            s.telephone_no,
            s.father_name,
            s.mother_maiden_name,
            s.guardian_name,
            s.preferred_learning_modality,
            s.created_at,
            s.father_contact_number,
            s.mother_contact_number,
            s.guardian_contact_number,
            e.enrollment_id,
            e.enrollment_period_id,
            ep.school_year,
            CASE
                WHEN e.grade_level BETWEEN 11 AND 12
                THEN COALESCE(e.semester, ep.semester)
                ELSE NULL
            END AS semester,
            ep.coverage AS enrollment_period_coverage,
            e.student_type,
            e.grade_level,
            e.section_id,
            e.is_pwd,
            e.pwd_specification_ciphertext,
            e.pwd_specification_nonce,
            e.pwd_specification_tag,
            e.is_4ps_beneficiary,
            e.four_ps_household_id_ciphertext,
            e.four_ps_household_id_nonce,
            e.four_ps_household_id_tag,
            e.average_grade,
            e.ocr_average,
            e.ocr_status,
            e.enrollment_status,
            e.level_type,
            sec.section_name,
            sec.section_name AS section_assigned,
            st.strand_name,
            r.report_card_front,
            r.report_card_back,
            r.psa_birth_certificate,
            r.good_moral,
            r.certificate_of_transfer

        FROM enrollments e
        INNER JOIN students s ON e.student_id = s.student_id
        LEFT JOIN enrollment_periods ep ON ep.enrollment_period_id = e.enrollment_period_id
        LEFT JOIN sections sec ON sec.section_id = e.section_id
        LEFT JOIN strands st ON st.strand_id = e.strand_id
        LEFT JOIN requirements r ON e.enrollment_id = r.enrollment_id
        WHERE e.enrollment_id = ?
    ");

if (!$stmt) {
    error_log("Student detail query preparation failed: " . $conn->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student details could not be loaded."]);
    $conn->close();
    exit;
}

$stmt->bind_param("i", $enrollment_id);
if (!$stmt->execute()) {
    error_log("Student detail query execution failed: " . $stmt->error);
    http_response_code(500);
    echo json_encode(["success" => false, "message" => "Student details could not be loaded."]);
    $stmt->close();
    $conn->close();
    exit;
}

$result = $stmt->get_result();
if ($result->num_rows > 0) {
    $student = $result->fetch_assoc();
    try {
        $student = decrypt_student_identity($student);
        $student["is_pwd"] = $student["is_pwd"] === null
            ? null
            : enrollment_learner_answer((string)$student["is_pwd"]);
        $student["pwd_specification"] = decrypt_enrollment_learner_value(
            "pwd_specification",
            $student["pwd_specification_ciphertext"],
            $student["pwd_specification_nonce"],
            $student["pwd_specification_tag"]
        );
        $student["is_4ps_beneficiary"] = $student["is_4ps_beneficiary"] === null
            ? null
            : enrollment_learner_answer((string)$student["is_4ps_beneficiary"]);
        $student["four_ps_household_id"] = decrypt_enrollment_learner_value(
            "four_ps_household_id",
            $student["four_ps_household_id_ciphertext"],
            $student["four_ps_household_id_nonce"],
            $student["four_ps_household_id_tag"]
        );
        $student["student_id"] = (int)$student["student_id"];
        $student["enrollment_id"] = (int)$student["enrollment_id"];
        $student["enrollment_period_id"] = $student["enrollment_period_id"] === null
            ? null
            : (int)$student["enrollment_period_id"];
        $student["grade_level"] = $student["grade_level"] === null
            ? null
            : (int)$student["grade_level"];
        $student["section_id"] = $student["section_id"] === null
            ? null
            : (int)$student["section_id"];
        foreach ([
            "report_card_front",
            "report_card_back",
            "psa_birth_certificate",
            "good_moral",
            "certificate_of_transfer"
        ] as $fileType) {
            $student[$fileType] = empty($student[$fileType])
                ? null
                : "staff/view_file.php?enrollment_id=" . $student["enrollment_id"]
                    . "&file=" . rawurlencode($fileType);
        }
    } catch (Throwable $exception) {
        error_log("Enrollment student details decryption failed: " . $exception->getMessage());
        http_response_code(500);
        echo json_encode(["success" => false, "message" => "Student details could not be loaded."]);
        $result->free();
        $stmt->close();
        $conn->close();
        exit;
    }
    unset(
        $student["lrn_ciphertext"],
        $student["lrn_nonce"],
        $student["lrn_tag"],
        $student["cellphone_ciphertext"],
        $student["cellphone_nonce"],
        $student["cellphone_tag"],
        $student["email_ciphertext"],
        $student["email_nonce"],
        $student["email_tag"],
        $student["pwd_specification_ciphertext"],
        $student["pwd_specification_nonce"],
        $student["pwd_specification_tag"],
        $student["four_ps_household_id_ciphertext"],
        $student["four_ps_household_id_nonce"],
        $student["four_ps_household_id_tag"]
    );
    echo json_encode([
        "success" => true,
        "student" => $student
    ], JSON_INVALID_UTF8_SUBSTITUTE);
} else {
    http_response_code(404);
    echo json_encode(["success" => false, "message" => "Student not found."]);
}

$result->free();
$stmt->close();
$conn->close();
?>