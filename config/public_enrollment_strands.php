<?php

function public_enrollment_strands_from_rows(array $rows): array
{
    $strands = [];
    foreach ($rows as $row) {
        if (!is_array($row)
            || strtolower(trim((string)($row["status"] ?? ""))) !== "active") {
            continue;
        }

        $strandId = filter_var($row["strand_id"] ?? null, FILTER_VALIDATE_INT);
        $strandName = $row["strand_name"] ?? null;
        if ($strandId === false || $strandId < 1 || !is_string($strandName)) {
            continue;
        }

        $strands[] = [
            "strand_id" => (int)$strandId,
            "strand_name" => $strandName
        ];
    }

    return $strands;
}
