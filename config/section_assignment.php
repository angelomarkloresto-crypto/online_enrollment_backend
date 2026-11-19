<?php

function find_heterogeneous_section(
    EnrollmentPdoConnection $conn,
    int $gradeLevel,
    ?int $strandId,
    bool $lockForUpdate = false
): ?array {
    $sql = "
        SELECT section_id, section_name, grade_level, strand_id, current_capacity, max_capacity
        FROM sections
        WHERE grade_level = ?
          AND status = 'active'
          AND current_capacity < max_capacity
    ";

    if ($gradeLevel >= 11 && $strandId !== null) {
        $sql .= " AND strand_id = ?";
    }

    $sql .= " ORDER BY current_capacity ASC, section_id ASC LIMIT 1";
    if ($lockForUpdate) {
        $sql .= " FOR UPDATE";
    }

    $stmt = $conn->prepare($sql);
    if (!$stmt) {
        throw new RuntimeException("Could not find an available section.");
    }

    if ($gradeLevel >= 11 && $strandId !== null) {
        $stmt->bind_param("ii", $gradeLevel, $strandId);
    } else {
        $stmt->bind_param("i", $gradeLevel);
    }

    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not find an available section.");
    }

    $result = $stmt->get_result();
    $section = $result->num_rows === 1 ? $result->fetch_assoc() : null;
    $stmt->close();

    return $section;
}
?>
