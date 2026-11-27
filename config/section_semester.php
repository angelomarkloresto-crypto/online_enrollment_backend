<?php

const SECTION_SEMESTERS = ["1st sem", "2nd sem"];

function section_semester_for_grade(int $gradeLevel, mixed $semester): ?string
{
    if ($gradeLevel >= 7 && $gradeLevel <= 10) {
        if ($semester !== null && (!is_string($semester) || trim($semester) !== "")) {
            throw new InvalidArgumentException("Junior High School sections must not have a semester.");
        }
        return null;
    }

    if ($gradeLevel >= 11 && $gradeLevel <= 12) {
        $semester = is_string($semester) ? trim($semester) : "";
        if (in_array($semester, SECTION_SEMESTERS, true)) {
            return $semester;
        }
        throw new InvalidArgumentException("A valid semester is required for Grade 11 or Grade 12.");
    }

    throw new InvalidArgumentException("Sections must use a grade level from 7 through 12.");
}

function section_semester_for_update(
    int $gradeLevel,
    mixed $semester,
    bool $semesterProvided,
    int $currentGradeLevel,
    mixed $currentSemester
): ?string {
    if ($gradeLevel < 7 || $gradeLevel > 12) {
        throw new InvalidArgumentException("Sections must use a grade level from 7 through 12.");
    }

    if ($semesterProvided) {
        return section_semester_for_grade($gradeLevel, $semester);
    }

    if ($gradeLevel === $currentGradeLevel) {
        if ($currentSemester === null || is_string($currentSemester)) {
            return $currentSemester;
        }
        throw new InvalidArgumentException("The saved section semester is invalid.");
    }

    return section_semester_for_grade($gradeLevel, null);
}

function section_matches_enrollment_semester(
    int $gradeLevel,
    mixed $sectionSemester,
    mixed $enrollmentSemester
): bool {
    if ($gradeLevel >= 7 && $gradeLevel <= 10) {
        return $sectionSemester === null
            && ($enrollmentSemester === null || $enrollmentSemester === "");
    }

    return ($gradeLevel === 11 || $gradeLevel === 12)
        && is_string($sectionSemester)
        && is_string($enrollmentSemester)
        && in_array($enrollmentSemester, SECTION_SEMESTERS, true)
        && $sectionSemester === $enrollmentSemester;
}

function enrollment_semester_for_display(int $gradeLevel, mixed $semester): ?string
{
    if ($gradeLevel >= 7 && $gradeLevel <= 10) {
        return null;
    }

    return ($gradeLevel === 11 || $gradeLevel === 12)
        && is_string($semester)
        && in_array($semester, SECTION_SEMESTERS, true)
            ? $semester
            : null;
}
