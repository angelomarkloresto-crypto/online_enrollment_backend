<?php

function assert_existing_student_new_period(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$statusSource = file_get_contents(__DIR__ . "/../student/check_enrollment_status.php");
$submitSource = file_get_contents(__DIR__ . "/../student/submit_enrollment.php");
$registrationSource = file_get_contents(__DIR__ . "/../student/student_register.php");
$frontendSource = @file_get_contents(
    "D:/online enrollment with Ai-Assistan/online-enrollment/src/pages/student/StudentRegister.jsx"
);

assert_existing_student_new_period(
    is_string($statusSource) && is_string($submitSource) && is_string($registrationSource),
    "Enrollment source files could not be read."
);

assert_existing_student_new_period(
    strpos($statusSource, '$_GET["enrollment_period_id"]') !== false
        && strpos($statusSource, 'AND e.enrollment_period_id = ?') !== false
        && strpos($statusSource, '$stmt->bind_param("ii", $studentId, $periodId);') !== false
        && strpos($statusSource, 'A valid enrollment_period_id is required.') !== false
        && strpos($statusSource, 'Enrollment period not found.') !== false,
    "Enrollment status must validate and filter by the authenticated student and selected period."
);

assert_existing_student_new_period(
    strpos($submitSource, 'WHERE a.enrollment_period_id = ? AND a.student_id = ?') !== false
        && strpos($submitSource, '$currentAttempt->bind_param("ii", $periodId, $studentId);') !== false
        && strpos($submitSource, 'INSERT INTO enrollments') !== false
        && strpos($submitSource, 'enrollment_period_applications') !== false
        && strpos($submitSource, '$studentId = require_student_id_session($conn);') !== false
        && strpos($submitSource, '$studentId,') !== false
        && strpos($submitSource, 'INSERT INTO students') === false,
    "Submission must insert a period-scoped enrollment for the existing student without recreating students."
);

assert_existing_student_new_period(
    strpos($submitSource, 'if ($previousAttempt !== null') !== false
        && strpos($submitSource, '["Pending", "Approved"]') !== false
        && strpos($submitSource, '$application->bind_param("iii", $enrollmentId, $periodId, $studentId);') !== false,
    "Same-period pending or approved applications remain blocked."
);

assert_existing_student_new_period(
    strpos($registrationSource, 'WHERE lrn_lookup = ?') !== false
        && strpos($registrationSource, 'cellphone_lookup = ?') !== false
        && strpos($registrationSource, 'email_lookup = ?') !== false
        && strpos($registrationSource, 'LRN, phone number, or email is already registered.') !== false,
    "New registration duplicate LRN, phone, and email protections remain intact."
);

assert_existing_student_new_period(
    is_string($frontendSource)
        && strpos($frontendSource, 'enrollment_period_id=${encodeURIComponent(selectedPeriodId)}') !== false
        && strpos($frontendSource, 'checkEnrollmentStatus(selectedEnrollmentPeriod.enrollment_period_id)') !== false
        && strpos($frontendSource, 'statusData.enrollment_status === "Pending"') !== false
        && strpos($frontendSource, 'currentStatus === "Pending"') !== false
        && strpos($frontendSource, 'The selected enrollment period is invalid.') !== false,
    "The frontend must scope status checks to the selected enrollment period."
);

echo "Existing student new-period regression checks passed.\n";
