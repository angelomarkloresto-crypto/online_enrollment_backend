<?php

require_once __DIR__ . "/section_semester.php";

function find_heterogeneous_section(
    EnrollmentPdoConnection $conn,
    int $gradeLevel,
    ?int $strandId,
    ?string $semester,
    bool $lockForUpdate = false
): ?array {
    $semester = section_semester_for_grade($gradeLevel, $semester);
    if ($gradeLevel >= 11 && (!$strandId || $strandId < 1)) {
        throw new InvalidArgumentException("A valid strand is required for Grade 11 or Grade 12.");
    }
    $sql = "
        SELECT section_id, section_name, grade_level, strand_id, semester,
               current_capacity, max_capacity
        FROM sections
        WHERE grade_level = ?
          AND status = 'active'
          AND current_capacity < max_capacity
    ";

    if ($gradeLevel >= 11) {
        $sql .= " AND semester = ?";
    } else {
        $sql .= " AND semester IS NULL";
    }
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
        $stmt->bind_param("isi", $gradeLevel, $semester, $strandId);
    } elseif ($gradeLevel >= 11) {
        $stmt->bind_param("is", $gradeLevel, $semester);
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
