<?php

function normalize_staff_status(string $status): ?string
{
    $normalizedStatus = strtolower(trim($status));
    return in_array($normalizedStatus, ["active", "inactive"], true)
        ? $normalizedStatus
        : null;
}
