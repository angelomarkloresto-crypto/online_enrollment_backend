<?php

function student_password_is_valid(string $password): bool
{
    return strlen($password) >= 8;
}
