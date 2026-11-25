<?php

require_once __DIR__ . "/../config/student_password.php";

function assert_student_password(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

assert_student_password(!student_password_is_valid(""), "An empty student password must be rejected.");
assert_student_password(!student_password_is_valid("1234567"), "A password shorter than eight characters must be rejected.");
assert_student_password(student_password_is_valid("12345678"), "An eight-character password must be accepted.");

echo "Student password tests passed." . PHP_EOL;
