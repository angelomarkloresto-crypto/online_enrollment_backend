<?php

function normalize_student_phone_number(string $phone): ?string
{
    $phone = trim($phone);
    if ($phone === "" || preg_match('/[^0-9+\s().-]/', $phone)) {
        return null;
    }

    $compact = preg_replace('/[\s().-]/', '', $phone);
    if ($compact === "" || (strpos($compact, "+") !== false && ($compact[0] !== "+" || substr_count($compact, "+") !== 1))) {
        return null;
    }

    $digits = ltrim($compact, "+");
    if (preg_match('/^09[0-9]{9}$/', $digits)) {
        return "+63" . substr($digits, 1);
    }
    if (preg_match('/^639[0-9]{9}$/', $digits)) {
        return "+" . $digits;
    }
    if (preg_match('/^00[1-9][0-9]{7,14}$/', $digits)) {
        return "+" . substr($digits, 2);
    }

    $normalized = "+" . $digits;
    return preg_match('/^\+[1-9][0-9]{7,14}$/', $normalized)
        ? $normalized
        : null;
}
?>
