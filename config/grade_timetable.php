<?php

const GRADE_TIMETABLE_CURRICULUM_LEGACY_SHS = "legacy_shs";
const GRADE_TIMETABLE_CURRICULUM_STRENGTHENED_SHS = "strengthened_shs";
const GRADE_TIMETABLE_SUBJECT_CORE = "core";
const GRADE_TIMETABLE_SUBJECT_ACADEMIC_ELECTIVE = "academic_elective";
const GRADE_TIMETABLE_SUBJECT_TECH_PRO = "tech_pro";

function grade_timetable_time(?string $value, string $field): ?string
{
    if ($value === null || trim($value) === "") {
        return null;
    }

    $value = trim($value);
    if (!section_is_valid_time($value)) {
        throw new InvalidArgumentException("$field must be a valid time.");
    }
    if (strlen($value) === 8 && substr($value, 6, 2) !== "00") {
        throw new InvalidArgumentException("$field must use whole-minute precision.");
    }
    return strlen($value) === 5 ? $value . ":00" : $value;
}

function grade_timetable_minutes(string $time): int
{
    [$hours, $minutes, $seconds] = array_pad(array_map("intval", explode(":", $time)), 3, 0);
    return $hours * 60 + $minutes;
}

function grade_timetable_selected_days(array $config): array
{
    $selectedDays = $config["selected_days"] ?? [];
    if (is_string($selectedDays)) {
        $selectedDays = explode(",", $selectedDays);
    }
    if (!is_array($selectedDays)) {
        throw new InvalidArgumentException("selected_days must be an array or comma-separated list.");
    }
    $allowedDays = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
    $days = [];
    foreach ($selectedDays as $day) {
        $day = trim((string)$day);
        if (!in_array($day, $allowedDays, true)) {
            throw new InvalidArgumentException("selected_days must contain Monday through Saturday.");
        }
        $days[$day] = true;
    }
    return array_values(array_filter(
        $allowedDays,
        static function ($day) use ($days): bool {
            return isset($days[$day]);
        }
    ));
}

function grade_timetable_term_weeks(array $config): ?float
{
    $termWeeks = $config["term_weeks"] ?? null;
    if ($termWeeks === null || $termWeeks === "") {
        return null;
    }
    $termWeeks = filter_var($termWeeks, FILTER_VALIDATE_FLOAT);
    if ($termWeeks === false || $termWeeks <= 0 || $termWeeks > 52) {
        throw new InvalidArgumentException("term_weeks must be a positive number no greater than 52.");
    }
    return (float)$termWeeks;
}

function grade_timetable_available_minutes(array $config): int
{
    $available = grade_timetable_minutes($config["class_end"])
        - grade_timetable_minutes($config["class_start"]);
    foreach ($config["breaks"] as $break) {
        $available -= grade_timetable_minutes($break["end_time"])
            - grade_timetable_minutes($break["start_time"]);
    }

    return $available;
}

function grade_timetable_format_minutes(int $minutes): string
{
    return sprintf("%02d:%02d:00", intdiv($minutes, 60), $minutes % 60);
}

function grade_timetable_normalize_schedule_time(string $time): ?string
{
    $time = trim($time);
    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $time)) {
        return null;
    }
    return strlen($time) === 5 ? $time . ":00" : $time;
}

function grade_timetable_intervals_overlap(
    string $newStart,
    string $newEnd,
    string $existingStart,
    string $existingEnd
): bool {
    $newStart = grade_timetable_normalize_schedule_time($newStart);
    $newEnd = grade_timetable_normalize_schedule_time($newEnd);
    $existingStart = grade_timetable_normalize_schedule_time($existingStart);
    $existingEnd = grade_timetable_normalize_schedule_time($existingEnd);
    if ($newStart === null || $newEnd === null
        || $existingStart === null || $existingEnd === null) {
        return false;
    }
    return $newStart < $existingEnd && $newEnd > $existingStart;
}

function grade_timetable_conflict_key(string $day, string $subjectName): string
{
    return strtolower(trim($day)) . "|" . strtolower(trim($subjectName));
}

function grade_timetable_register_assignment(
    array &$registry,
    string $day,
    string $subjectName,
    string $startTime,
    string $endTime,
    int $sectionId
): void {
    $key = grade_timetable_conflict_key($day, $subjectName);
    $registry[$key][] = [
        "section_id" => $sectionId,
        "start_time" => $startTime,
        "end_time" => $endTime
    ];
}

function grade_timetable_assignment_conflicts(
    array $registry,
    string $day,
    string $subjectName,
    string $startTime,
    string $endTime,
    int $sectionId
): bool {
    $key = grade_timetable_conflict_key($day, $subjectName);
    foreach ($registry[$key] ?? [] as $existing) {
        if ((int)$existing["section_id"] === $sectionId) {
            continue;
        }
        if (grade_timetable_intervals_overlap(
            $startTime,
            $endTime,
            (string)$existing["start_time"],
            (string)$existing["end_time"]
        )) {
            return true;
        }
    }
    return false;
}

function grade_timetable_rotate_periods(array $periods, int $offset): array
{
    $count = count($periods);
    if ($count === 0) {
        return [];
    }
    $offset %= $count;
    $candidate = [];
    for ($slotIndex = 0; $slotIndex < $count; $slotIndex++) {
        $subjectIndex = ($slotIndex + $offset) % $count;
        $candidatePeriod = $periods[$slotIndex];
        $candidatePeriod["subject_name"] = $periods[$subjectIndex]["subject_name"];
        $candidatePeriod["display_order"] = $periods[$subjectIndex]["display_order"];
        $candidate[] = $candidatePeriod;
    }
    return $candidate;
}

function grade_timetable_find_nonconflicting_periods(
    array $periods,
    array $registry,
    string $day,
    int $sectionId,
    int $preferredOffset
): ?array {
    $count = count($periods);
    for ($attempt = 0; $attempt < $count; $attempt++) {
        $candidate = grade_timetable_rotate_periods(
            $periods,
            ($preferredOffset + $attempt) % $count
        );
        $conflict = false;
        foreach ($candidate as $period) {
            if (grade_timetable_assignment_conflicts(
                $registry,
                $day,
                (string)$period["subject_name"],
                (string)$period["start_time"],
                (string)$period["end_time"],
                $sectionId
            )) {
                $conflict = true;
                break;
            }
        }
        if (!$conflict) {
            return $candidate;
        }
    }
    return null;
}

function normalize_grade_timetable_config(array $data): array
{
    $gradeLevel = filter_var($data["grade_level"] ?? null, FILTER_VALIDATE_INT);
    $scheduleType = strtolower(trim((string)($data["schedule_type"] ?? "")));
    $scheduleTypes = ["morning", "afternoon", "whole_day"];
    $classStart = grade_timetable_time(
        isset($data["school_start_time"]) ? (string)$data["school_start_time"] : (string)($data["class_start"] ?? ""),
        "school_start_time"
    );
    $classEnd = grade_timetable_time(
        isset($data["school_end_time"]) ? (string)$data["school_end_time"] : (string)($data["class_end"] ?? ""),
        "school_end_time"
    );
    $totalSubjects = filter_var($data["total_subjects"] ?? null, FILTER_VALIDATE_INT);
    $termWeeks = grade_timetable_term_weeks($data);

    if (!$gradeLevel || $gradeLevel < 1 || !in_array($scheduleType, $scheduleTypes, true)
        || $classStart === null || $classEnd === null || $classStart >= $classEnd
        || !$totalSubjects || $totalSubjects < 1) {
        throw new InvalidArgumentException(
            "grade_level, schedule_type, school times, and a positive total_subjects value are required."
        );
    }

    $selectedDays = $data["selected_days"] ?? ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday"];
    if (is_string($selectedDays)) {
        $selectedDays = explode(",", $selectedDays);
    }
    $allowedDays = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
    if (!is_array($selectedDays)) {
        throw new InvalidArgumentException("selected_days must be an array or comma-separated list.");
    }
    $days = [];
    foreach ($selectedDays as $day) {
        $day = trim((string)$day);
        if (!in_array($day, $allowedDays, true)) {
            throw new InvalidArgumentException("selected_days must contain Monday through Saturday.");
        }
        $days[$day] = true;
    }
    if (count($days) === 0) {
        throw new InvalidArgumentException("At least one selected day is required.");
    }

    $breaks = [];
    foreach (["morning", "lunch", "afternoon"] as $breakName) {
        $startKey = $breakName . "_break_start";
        $endKey = $breakName . "_break_end";
        $start = grade_timetable_time(
            isset($data[$startKey]) ? (string)$data[$startKey] : null,
            $startKey
        );
        $end = grade_timetable_time(
            isset($data[$endKey]) ? (string)$data[$endKey] : null,
            $endKey
        );
        if (($start === null) !== ($end === null)) {
            throw new InvalidArgumentException("$startKey and $endKey must both be provided or both be empty.");
        }
        if ($start !== null) {
            if ($start >= $end || $start < $classStart || $end > $classEnd) {
                throw new InvalidArgumentException("$breakName break must be a valid interval within school hours.");
            }
            $breaks[] = ["name" => $breakName, "start_time" => $start, "end_time" => $end];
        }
    }

    usort($breaks, static function ($left, $right) {
        return strcmp($left["start_time"], $right["start_time"]);
    });
    for ($index = 1; $index < count($breaks); $index++) {
        if ($breaks[$index]["start_time"] < $breaks[$index - 1]["end_time"]) {
            throw new InvalidArgumentException("Break periods must not overlap.");
        }
    }

    return [
        "grade_level" => (int)$gradeLevel,
        "schedule_type" => $scheduleType,
        "class_start" => $classStart,
        "class_end" => $classEnd,
        "total_subjects" => (int)$totalSubjects,
        "term_weeks" => $termWeeks,
        "selected_days" => implode(",", array_values(array_filter(
            $allowedDays,
            static function ($day) use ($days) {
                return isset($days[$day]);
            }
        ))),
        "breaks" => $breaks
    ];
}

function normalize_grade_timetable_subjects(
    array $subjects,
    int $totalSubjects,
    ?int $gradeLevel = null
): array
{
    if ($totalSubjects < 1 || count($subjects) !== $totalSubjects) {
        throw new InvalidArgumentException("The subject count must match total_subjects.");
    }

    $normalized = [];
    $names = [];
    $orders = [];
    foreach ($subjects as $index => $subject) {
        if (is_array($subject)) {
            $name = trim((string)($subject["subject_name"] ?? ""));
            $order = filter_var($subject["display_order"] ?? ($index + 1), FILTER_VALIDATE_INT);
            $curriculumType = trim((string)($subject["curriculum_type"] ?? ""));
            $subjectType = trim((string)($subject["subject_type"] ?? ""));
            $durationMinutes = filter_var(
                $subject["duration_minutes"] ?? null,
                FILTER_VALIDATE_INT
            );
            $requiredHours = filter_var(
                $subject["required_hours"] ?? null,
                FILTER_VALIDATE_FLOAT
            );
        } else {
            $name = trim((string)$subject);
            $order = $index + 1;
            $curriculumType = "";
            $subjectType = "";
            $durationMinutes = null;
            $requiredHours = null;
        }

        if ($name === "" || strlen($name) > 255) {
            throw new InvalidArgumentException("Every subject must have a non-blank name of at most 255 characters.");
        }
        if (!$order || $order < 1 || isset($orders[$order])) {
            throw new InvalidArgumentException("Subject display_order values must be unique positive integers.");
        }
        $nameKey = strtolower($name);
        if (isset($names[$nameKey])) {
            throw new InvalidArgumentException("Duplicate subject names are not allowed in a grade-level timetable.");
        }
        $names[$nameKey] = true;
        $orders[$order] = true;
        $normalizedSubject = [
            "subject_name" => $name,
            "display_order" => (int)$order,
            "curriculum_type" => $curriculumType === "" ? null : $curriculumType,
            "subject_type" => $subjectType === "" ? null : $subjectType,
            "duration_minutes" => $durationMinutes === false ? null : $durationMinutes,
            "required_hours" => $requiredHours === false ? null : (float)$requiredHours
        ];

        if ($normalizedSubject["curriculum_type"] !== null
            && !in_array($normalizedSubject["curriculum_type"], [
                GRADE_TIMETABLE_CURRICULUM_LEGACY_SHS,
                GRADE_TIMETABLE_CURRICULUM_STRENGTHENED_SHS
            ], true)) {
            throw new InvalidArgumentException("curriculum_type must be legacy_shs or strengthened_shs.");
        }
        if ($normalizedSubject["curriculum_type"] === GRADE_TIMETABLE_CURRICULUM_STRENGTHENED_SHS) {
            if ($gradeLevel === null || $gradeLevel < 11 || $gradeLevel > 12) {
                throw new InvalidArgumentException(
                    "Strengthened SHS subject requirements are supported only for Grade 11 or Grade 12."
                );
            }
            if (!in_array($normalizedSubject["subject_type"], [
                GRADE_TIMETABLE_SUBJECT_CORE,
                GRADE_TIMETABLE_SUBJECT_ACADEMIC_ELECTIVE,
                GRADE_TIMETABLE_SUBJECT_TECH_PRO
            ], true)) {
                throw new InvalidArgumentException(
                    "A strengthened SHS subject requires a valid subject_type."
                );
            }
            if ($normalizedSubject["duration_minutes"] === null
                || $normalizedSubject["duration_minutes"] < 15
                || $normalizedSubject["duration_minutes"] > 240) {
                throw new InvalidArgumentException(
                    "A strengthened SHS subject duration must be from 15 to 240 minutes."
                );
            }
            if ($normalizedSubject["subject_type"] === GRADE_TIMETABLE_SUBJECT_ACADEMIC_ELECTIVE
                && !in_array($normalizedSubject["required_hours"], [80.0, 160.0], true)) {
                throw new InvalidArgumentException(
                    "Academic electives require either 80 or 160 instructional hours."
                );
            }
            if ($normalizedSubject["subject_type"] === GRADE_TIMETABLE_SUBJECT_CORE) {
                $normalizedSubject["required_hours"] = 160.0;
            } elseif ($normalizedSubject["subject_type"] === GRADE_TIMETABLE_SUBJECT_TECH_PRO) {
                $normalizedSubject["required_hours"] = 320.0;
            }
        } elseif ($normalizedSubject["curriculum_type"] === GRADE_TIMETABLE_CURRICULUM_LEGACY_SHS
            && ($gradeLevel === null || $gradeLevel < 11 || $gradeLevel > 12)) {
            throw new InvalidArgumentException("legacy_shs is supported only for Grade 11 or Grade 12.");
        }
        $normalized[] = $normalizedSubject;
    }

    usort($normalized, static function ($left, $right) {
        return $left["display_order"] <=> $right["display_order"];
    });
    return $normalized;
}

function grade_timetable_subject_requirement(
    array $subject,
    int $gradeLevel,
    float $termWeeks
): ?array {
    if (($subject["curriculum_type"] ?? null)
        !== GRADE_TIMETABLE_CURRICULUM_STRENGTHENED_SHS) {
        return null;
    }
    $subjectType = (string)($subject["subject_type"] ?? "");
    $termCount = 1;
    if ($subjectType === GRADE_TIMETABLE_SUBJECT_CORE) {
        $termCount = 3;
    } elseif ($subjectType === GRADE_TIMETABLE_SUBJECT_TECH_PRO) {
        $termCount = $gradeLevel === 11 ? 3 : 1;
    } elseif ($subjectType !== GRADE_TIMETABLE_SUBJECT_ACADEMIC_ELECTIVE) {
        throw new InvalidArgumentException("A strengthened SHS subject has an invalid subject_type.");
    }

    $requiredHours = (float)($subject["required_hours"] ?? 0);
    if ($requiredHours <= 0) {
        throw new InvalidArgumentException("A strengthened SHS subject requires valid instructional hours.");
    }
    $weeklyMinutes = (int)round($requiredHours * 60 / $termCount / $termWeeks);
    if ($weeklyMinutes < 1) {
        throw new InvalidArgumentException("The configured term_weeks value creates no instructional time.");
    }
    return [
        "required_hours" => $requiredHours,
        "term_count" => $termCount,
        "weekly_minutes" => $weeklyMinutes,
        "duration_minutes" => (int)$subject["duration_minutes"]
    ];
}

function grade_timetable_instruction_segments(array $config): array
{
    $classStart = grade_timetable_minutes($config["class_start"]);
    $classEnd = grade_timetable_minutes($config["class_end"]);
    $breakIntervals = [];
    foreach ($config["breaks"] as $break) {
        $breakIntervals[] = [
            "start" => grade_timetable_minutes($break["start_time"]),
            "end" => grade_timetable_minutes($break["end_time"])
        ];
    }
    usort($breakIntervals, static function ($left, $right): int {
        return $left["start"] <=> $right["start"];
    });

    $segments = [];
    $cursor = $classStart;
    foreach ($breakIntervals as $break) {
        if ($cursor < $break["start"]) {
            $segments[] = ["start" => $cursor, "end" => $break["start"]];
        }
        $cursor = $break["end"];
    }
    if ($cursor < $classEnd) {
        $segments[] = ["start" => $cursor, "end" => $classEnd];
    }
    return $segments;
}

function grade_timetable_subject_occurrences(
    array $subject,
    int $weeklyMinutes
): array {
    $minimumDuration = (int)$subject["duration_minutes"];
    $periodCount = intdiv($weeklyMinutes, $minimumDuration);
    if ($periodCount < 1) {
        throw new InvalidArgumentException(
            "The required instructional minutes cannot form a period at least "
            . $minimumDuration . " minutes long."
        );
    }

    $baseDuration = intdiv($weeklyMinutes, $periodCount);
    $extraMinutes = $weeklyMinutes % $periodCount;
    $occurrences = [];
    for ($index = 0; $index < $periodCount; $index++) {
        $occurrences[] = $baseDuration + ($index < $extraMinutes ? 1 : 0);
    }
    return $occurrences;
}

function generate_strengthened_shs_timetable_periods(
    array $config,
    array $subjects
): array {
    $gradeLevel = (int)$config["grade_level"];
    $termWeeks = grade_timetable_term_weeks($config);
    if ($termWeeks === null) {
        throw new InvalidArgumentException(
            "Strengthened SHS schedules require an explicit term_weeks value."
        );
    }
    $days = grade_timetable_selected_days($config);
    if (count($days) === 0) {
        throw new InvalidArgumentException("At least one selected day is required.");
    }
    $segments = grade_timetable_instruction_segments($config);
    if (count($segments) === 0) {
        throw new InvalidArgumentException("The configured school hours do not contain instructional time.");
    }

    $dayOccurrences = array_fill_keys($days, []);
    $subjectTotals = [];
    foreach ($subjects as $subjectIndex => $subject) {
        $requirement = grade_timetable_subject_requirement(
            $subject,
            $gradeLevel,
            $termWeeks
        );
        if ($requirement === null) {
            throw new InvalidArgumentException(
                "Every subject must use strengthened_shs metadata for a strengthened SHS schedule."
            );
        }
        $subjectName = (string)$subject["subject_name"];
        $subjectTotals[$subjectName] = [
            "required" => $requirement["weekly_minutes"],
            "scheduled" => 0
        ];
        $occurrences = grade_timetable_subject_occurrences(
            $subject,
            $requirement["weekly_minutes"]
        );
        foreach ($occurrences as $occurrenceIndex => $duration) {
            $day = $days[($subjectIndex + $occurrenceIndex) % count($days)];
            $dayOccurrences[$day][] = [
                "subject_name" => $subjectName,
                "display_order" => (int)$subject["display_order"],
                "duration" => $duration
            ];
        }
    }

    $periods = [];
    foreach ($days as $day) {
        $occurrences = $dayOccurrences[$day];
        usort($occurrences, static function ($left, $right): int {
            return [$left["display_order"], $left["subject_name"]]
                <=> [$right["display_order"], $right["subject_name"]];
        });
        $segmentIndex = 0;
        $cursor = $segments[0]["start"];
        foreach ($occurrences as $occurrence) {
            $duration = (int)$occurrence["duration"];
            while ($segmentIndex < count($segments)
                && $cursor + $duration > $segments[$segmentIndex]["end"]) {
                $segmentIndex++;
                if ($segmentIndex < count($segments)) {
                    $cursor = $segments[$segmentIndex]["start"];
                }
            }
            if ($segmentIndex >= count($segments)) {
                throw new InvalidArgumentException(
                    "The configured school hours cannot accommodate the required strengthened SHS instructional time."
                );
            }
            $end = $cursor + $duration;
            $periods[] = [
                "subject_name" => $occurrence["subject_name"],
                "display_order" => $occurrence["display_order"],
                "day" => $day,
                "start_time" => grade_timetable_format_minutes($cursor),
                "end_time" => grade_timetable_format_minutes($end),
                "duration" => $duration
            ];
            $subjectTotals[$occurrence["subject_name"]]["scheduled"] += $duration;
            $cursor = $end;
        }
    }

    foreach ($subjectTotals as $subjectName => $totals) {
        if ($totals["scheduled"] !== $totals["required"]) {
            throw new InvalidArgumentException(
                "The generated schedule cannot satisfy the required instructional time for "
                . $subjectName . "."
            );
        }
    }
    return $periods;
}

function generate_grade_timetable_periods(array $config, array $subjects): array
{
    $hasStrengthenedShs = false;
    foreach ($subjects as $subject) {
        if (($subject["curriculum_type"] ?? null)
            === GRADE_TIMETABLE_CURRICULUM_STRENGTHENED_SHS) {
            $hasStrengthenedShs = true;
            break;
        }
    }
    if ($hasStrengthenedShs) {
        return generate_strengthened_shs_timetable_periods($config, $subjects);
    }

    $classStart = grade_timetable_minutes($config["class_start"]);
    $classEnd = grade_timetable_minutes($config["class_end"]);
    $breakIntervals = [];
    foreach ($config["breaks"] as $break) {
        $breakIntervals[] = [
            "start" => grade_timetable_minutes($break["start_time"]),
            "end" => grade_timetable_minutes($break["end_time"])
        ];
    }

    $segments = [];
    $cursor = $classStart;
    foreach ($breakIntervals as $break) {
        if ($cursor < $break["start"]) {
            $segments[] = ["start" => $cursor, "end" => $break["start"]];
        }
        $cursor = $break["end"];
    }
    if ($cursor < $classEnd) {
        $segments[] = ["start" => $cursor, "end" => $classEnd];
    }

    $availableMinutes = 0;
    foreach ($segments as $segment) {
        $availableMinutes += $segment["end"] - $segment["start"];
    }
    $subjectCount = count($subjects);
    if ($subjectCount !== $config["total_subjects"] || $availableMinutes < $subjectCount) {
        throw new InvalidArgumentException("The configured schedule cannot accommodate the subject count.");
    }
    if (count($segments) > $subjectCount) {
        throw new InvalidArgumentException(
            "The subject count is too small to schedule at least one subject in every instructional period between breaks."
        );
    }

    $subjectsPerSegment = array_fill(0, count($segments), 1);
    for ($remaining = $subjectCount - count($segments); $remaining > 0; $remaining--) {
        $selectedSegment = 0;
        $largestSubjectPeriod = -1;
        foreach ($segments as $index => $segment) {
            $periodLength = ($segment["end"] - $segment["start"]) / $subjectsPerSegment[$index];
            if ($periodLength > $largestSubjectPeriod) {
                $largestSubjectPeriod = $periodLength;
                $selectedSegment = $index;
            }
        }
        $subjectsPerSegment[$selectedSegment]++;
    }

    $periods = [];
    $subjectIndex = 0;
    foreach ($segments as $segmentIndex => $segment) {
        $segmentMinutes = $segment["end"] - $segment["start"];
        $periodCount = $subjectsPerSegment[$segmentIndex];
        $baseDuration = intdiv($segmentMinutes, $periodCount);
        $extraMinutes = $segmentMinutes % $periodCount;
        $cursor = $segment["start"];

        for ($periodIndex = 0; $periodIndex < $periodCount; $periodIndex++) {
            $duration = $baseDuration + ($periodIndex < $extraMinutes ? 1 : 0);
            if ($duration < 1 || !isset($subjects[$subjectIndex])) {
                throw new InvalidArgumentException("The configured schedule cannot accommodate the subject count.");
            }
            $end = $cursor + $duration;
            $periods[] = [
                "subject_name" => $subjects[$subjectIndex]["subject_name"],
                "display_order" => $subjects[$subjectIndex]["display_order"],
                "start_time" => grade_timetable_format_minutes($cursor),
                "end_time" => grade_timetable_format_minutes($end)
            ];
            $cursor = $end;
            $subjectIndex++;
        }
    }

    if ($subjectIndex !== $subjectCount) {
        throw new InvalidArgumentException("The configured schedule cannot accommodate the subject count.");
    }
    return $periods;
}

function insert_grade_timetable_configuration(
    EnrollmentPdoConnection $conn,
    array $config,
    array $subjects,
    array $periods
): int {
    $settingId = create_grade_timetable_settings($conn, $config);
    insert_grade_timetable_subjects($conn, $settingId, $subjects, $periods);
    set_grade_timetable_generated($conn, $settingId, true);
    return $settingId;
}

function create_grade_timetable_settings(EnrollmentPdoConnection $conn, array $config): int
{
    $breakValues = [
        "morning_break_start" => null,
        "morning_break_end" => null,
        "lunch_break_start" => null,
        "lunch_break_end" => null,
        "afternoon_break_start" => null,
        "afternoon_break_end" => null
    ];
    foreach ($config["breaks"] as $break) {
        $breakValues[$break["name"] . "_break_start"] = $break["start_time"];
        $breakValues[$break["name"] . "_break_end"] = $break["end_time"];
    }

    $gradeLevel = $config["grade_level"];
    $scheduleType = $config["schedule_type"];
    $classStart = $config["class_start"];
    $classEnd = $config["class_end"];
    $breakEnabled = count($config["breaks"]) > 0 ? "Yes" : "No";
    $breakStart = null;
    $breakDuration = 0;
    $morningBreakStart = $breakValues["morning_break_start"];
    $morningBreakEnd = $breakValues["morning_break_end"];
    $lunchBreakStart = $breakValues["lunch_break_start"];
    $lunchBreakEnd = $breakValues["lunch_break_end"];
    $afternoonBreakStart = $breakValues["afternoon_break_start"];
    $afternoonBreakEnd = $breakValues["afternoon_break_end"];
    $totalSubjects = $config["total_subjects"];
    $selectedDays = $config["selected_days"];
    $termWeeks = $config["term_weeks"];
    $stmt = $conn->prepare(
        "INSERT INTO timetable_settings
            (section_id, grade_level, schedule_type, class_start, class_end, break_enabled,
             break_start, break_duration, morning_break_start, morning_break_end,
             lunch_break_start, lunch_break_end, afternoon_break_start, afternoon_break_end,
             total_subjects, selected_days, term_weeks, generated)
         VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'No')"
    );
    if (!$stmt) {
        throw new RuntimeException("Could not save the grade-level timetable configuration.");
    }
    $stmt->bind_param(
        "isssssi" . "ssssss" . "isd",
        $gradeLevel,
        $scheduleType,
        $classStart,
        $classEnd,
        $breakEnabled,
        $breakStart,
        $breakDuration,
        $morningBreakStart,
        $morningBreakEnd,
        $lunchBreakStart,
        $lunchBreakEnd,
        $afternoonBreakStart,
        $afternoonBreakEnd,
        $totalSubjects,
        $selectedDays,
        $termWeeks
    );
    if (!$stmt->execute()) {
        $errorCode = $stmt->errno;
        $stmt->close();
        if ($errorCode === 1062) {
            throw new DomainException("A timetable configuration already exists for this grade level.");
        }
        throw new RuntimeException("Could not save the grade-level timetable configuration.");
    }
    $settingId = (int)$conn->insert_id;
    $stmt->close();
    return $settingId;
}

function insert_grade_timetable_subjects(
    EnrollmentPdoConnection $conn,
    int $settingId,
    array $subjects,
    ?array $periods = null
): void {
    $stmt = $conn->prepare(
        "INSERT INTO timetable_subjects
            (setting_id, subject_name, display_order, start_time, end_time,
             curriculum_type, subject_type, duration_minutes, required_hours)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    if (!$stmt) {
        throw new RuntimeException("Could not save the grade-level subjects.");
    }

    foreach ($subjects as $index => $subject) {
        $subjectName = $subject["subject_name"];
        $displayOrder = $subject["display_order"];
        $period = $periods[$index] ?? null;
        $startTime = $period !== null
            && !isset($period["day"])
                ? $period["start_time"] ?? null
                : null;
        $endTime = $period !== null
            && !isset($period["day"])
                ? $period["end_time"] ?? null
                : null;
        $curriculumType = $subject["curriculum_type"] ?? null;
        $subjectType = $subject["subject_type"] ?? null;
        $durationMinutes = $subject["duration_minutes"] ?? null;
        $requiredHours = $subject["required_hours"] ?? null;
        $stmt->bind_param(
            "isissssid",
            $settingId,
            $subjectName,
            $displayOrder,
            $startTime,
            $endTime,
            $curriculumType,
            $subjectType,
            $durationMinutes,
            $requiredHours
        );
        if (!$stmt->execute()) {
            $stmt->close();
            throw new RuntimeException("Could not save the grade-level subjects.");
        }
    }
    $stmt->close();
}

function set_grade_timetable_generated(EnrollmentPdoConnection $conn, int $settingId, bool $generated): void
{
    $value = $generated ? "Yes" : "No";
    $stmt = $conn->prepare(
        "UPDATE timetable_settings SET generated = ? WHERE setting_id = ? AND grade_level IS NOT NULL"
    );
    if (!$stmt) {
        throw new RuntimeException("Could not update grade-level timetable status.");
    }
    $stmt->bind_param("si", $value, $settingId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not update grade-level timetable status.");
    }
    $stmt->close();
}

function grade_timetable_periods_are_day_specific(array $periods): bool
{
    foreach ($periods as $period) {
        if (isset($period["day"])) {
            return true;
        }
    }
    return false;
}

function validate_grade_timetable_periods(
    array $periods,
    array $config
): void {
    $classStart = grade_timetable_minutes($config["class_start"]);
    $classEnd = grade_timetable_minutes($config["class_end"]);
    $breakIntervals = [];
    foreach ($config["breaks"] as $break) {
        $breakIntervals[] = [
            "start" => grade_timetable_minutes($break["start_time"]),
            "end" => grade_timetable_minutes($break["end_time"])
        ];
    }
    $byDay = [];
    foreach ($periods as $period) {
        $day = (string)($period["day"] ?? "");
        $start = grade_timetable_normalize_schedule_time(
            (string)($period["start_time"] ?? "")
        );
        $end = grade_timetable_normalize_schedule_time(
            (string)($period["end_time"] ?? "")
        );
        if ($day === "" || $start === null || $end === null
            || $start >= $end) {
            throw new InvalidArgumentException(
                "Every generated schedule period must have a valid day and time range."
            );
        }
        $startMinutes = grade_timetable_minutes($start);
        $endMinutes = grade_timetable_minutes($end);
        if ($startMinutes < $classStart || $endMinutes > $classEnd) {
            throw new InvalidArgumentException(
                "Generated schedules must stay within school hours."
            );
        }
        foreach ($breakIntervals as $break) {
            if ($startMinutes < $break["end"] && $endMinutes > $break["start"]) {
                throw new InvalidArgumentException(
                    "Generated schedules cannot overlap a break period."
                );
            }
        }
        $byDay[$day][] = [
            "start" => $startMinutes,
            "end" => $endMinutes
        ];
    }
    foreach ($byDay as $day => $intervals) {
        usort($intervals, static function ($left, $right): int {
            return $left["start"] <=> $right["start"];
        });
        for ($index = 1; $index < count($intervals); $index++) {
            if ($intervals[$index]["start"] < $intervals[$index - 1]["end"]) {
                throw new InvalidArgumentException(
                    "Generated schedules cannot overlap within the same section on "
                    . $day . "."
                );
            }
        }
    }
}

function grade_timetable_subject_totals(
    array $periods,
    int $dayCount
): array {
    $totals = [];
    foreach ($periods as $period) {
        $subjectName = (string)$period["subject_name"];
        $duration = isset($period["duration"])
            ? (int)$period["duration"]
            : grade_timetable_minutes((string)$period["end_time"])
                - grade_timetable_minutes((string)$period["start_time"]);
        $multiplier = isset($period["day"]) ? 1 : $dayCount;
        $totals[$subjectName] = ($totals[$subjectName] ?? 0)
            + $duration * $multiplier;
    }
    ksort($totals, SORT_NATURAL | SORT_FLAG_CASE);
    return array_map(
        static function (int $minutes): array {
            return [
                "minutes" => $minutes,
                "hours" => round($minutes / 60, 2)
            ];
        },
        $totals
    );
}

function apply_grade_timetable_to_sections(
    EnrollmentPdoConnection $conn,
    int $gradeLevel,
    array $sectionIds,
    array $days,
    array $periods
): void {
    if (grade_timetable_periods_are_day_specific($periods)) {
        $insert = $conn->prepare(
            "INSERT INTO timetable (section_id, day, subject_name, start_time, end_time)
             VALUES (?, ?, ?, ?, ?)"
        );
        if (!$insert) {
            throw new RuntimeException("Could not prepare section timetable application.");
        }
        foreach ($sectionIds as $sectionId) {
            foreach ($periods as $period) {
                $day = (string)$period["day"];
                $subjectName = (string)$period["subject_name"];
                $startTime = (string)$period["start_time"];
                $endTime = (string)$period["end_time"];
                $insert->bind_param(
                    "issss",
                    $sectionId,
                    $day,
                    $subjectName,
                    $startTime,
                    $endTime
                );
                if (!$insert->execute()) {
                    $insert->close();
                    throw new RuntimeException(
                        "Could not apply the strengthened SHS timetable to all sections."
                    );
                }
            }
        }
        $insert->close();
        return;
    }

    $registry = [];
    $existingStmt = $conn->prepare(
        "SELECT t.section_id, t.day, t.subject_name, t.start_time, t.end_time
         FROM timetable t
         INNER JOIN sections s ON s.section_id = t.section_id
         WHERE s.grade_level = ?
         ORDER BY t.section_id, t.day, t.start_time"
    );
    if (!$existingStmt) {
        throw new RuntimeException("Could not load existing same-grade timetable conflicts.");
    }
    $existingStmt->bind_param("i", $gradeLevel);
    if (!$existingStmt->execute()) {
        $existingStmt->close();
        throw new RuntimeException("Could not load existing same-grade timetable conflicts.");
    }
    $existingResult = $existingStmt->get_result();
    while ($existing = $existingResult->fetch_assoc()) {
        grade_timetable_register_assignment(
            $registry,
            (string)$existing["day"],
            (string)$existing["subject_name"],
            (string)$existing["start_time"],
            (string)$existing["end_time"],
            (int)$existing["section_id"]
        );
    }
    $existingResult->free();
    $existingStmt->close();

    $allocations = [];
    $sectionOrder = array_values($sectionIds);
    sort($sectionOrder, SORT_NUMERIC);
    foreach ($sectionOrder as $sectionIndex => $sectionId) {
        foreach ($days as $dayIndex => $day) {
            $preferredOffset = $sectionIndex + $dayIndex;
            $candidate = grade_timetable_find_nonconflicting_periods(
                $periods,
                $registry,
                $day,
                $sectionId,
                $preferredOffset
            );
            if ($candidate === null) {
                $sectionNameStmt = $conn->prepare("SELECT section_name FROM sections WHERE section_id = ?");
                $sectionName = "Section " . $sectionId;
                if ($sectionNameStmt) {
                    $sectionNameStmt->bind_param("i", $sectionId);
                    if ($sectionNameStmt->execute()) {
                        $sectionNameRow = $sectionNameStmt->get_result()->fetch_assoc();
                        if (is_array($sectionNameRow)) {
                            $sectionName = (string)$sectionNameRow["section_name"];
                        }
                    }
                    $sectionNameStmt->close();
                }
                throw new DomainException(
                    "Scheduling conflict: no available time slot for a subject in Grade "
                    . $gradeLevel . " for " . $sectionName . " on " . $day
                    . "; no invalid schedule was saved."
                );
            }
            $allocations[$sectionId][$day] = $candidate;
            foreach ($candidate as $period) {
                grade_timetable_register_assignment(
                    $registry,
                    $day,
                    (string)$period["subject_name"],
                    (string)$period["start_time"],
                    (string)$period["end_time"],
                    $sectionId
                );
            }
        }
    }

    $insert = $conn->prepare(
        "INSERT INTO timetable (section_id, day, subject_name, start_time, end_time)
         VALUES (?, ?, ?, ?, ?)"
    );
    if (!$insert) {
        throw new RuntimeException("Could not prepare section timetable application.");
    }
    foreach ($sectionIds as $sectionId) {
        foreach ($days as $day) {
            foreach ($allocations[$sectionId][$day] as $period) {
                $subjectName = $period["subject_name"];
                $startTime = $period["start_time"];
                $endTime = $period["end_time"];
                $insert->bind_param("issss", $sectionId, $day, $subjectName, $startTime, $endTime);
                if (!$insert->execute()) {
                    $insert->close();
                    throw new RuntimeException("Could not apply the grade-level timetable to all sections.");
                }
            }
        }
    }
    $insert->close();
}

function load_grade_timetable_periods(EnrollmentPdoConnection $conn, int $settingId): array
{
    $stmt = $conn->prepare(
        "SELECT subject_name, display_order, start_time, end_time,
                curriculum_type, subject_type, duration_minutes, required_hours
         FROM timetable_subjects
         WHERE setting_id = ?
         ORDER BY display_order"
    );
    if (!$stmt) {
        throw new RuntimeException("Could not load grade-level timetable subjects.");
    }

    $stmt->bind_param("i", $settingId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not load grade-level timetable subjects.");
    }
    $result = $stmt->get_result();
    $periods = [];
    while ($row = $result->fetch_assoc()) {
        if ($row["start_time"] === null || $row["end_time"] === null) {
            $result->free();
            $stmt->close();
            throw new DomainException("The grade-level subject list has not been generated yet.");
        }
        $periods[] = [
            "subject_name" => $row["subject_name"],
            "display_order" => (int)$row["display_order"],
            "start_time" => $row["start_time"],
            "end_time" => $row["end_time"],
            "curriculum_type" => $row["curriculum_type"],
            "subject_type" => $row["subject_type"],
            "duration_minutes" => $row["duration_minutes"] === null
                ? null
                : (int)$row["duration_minutes"],
            "required_hours" => $row["required_hours"] === null
                ? null
                : (float)$row["required_hours"]
        ];
    }
    $result->free();
    $stmt->close();
    return $periods;
}

function load_grade_timetable_subjects(
    EnrollmentPdoConnection $conn,
    int $settingId
): array {
    $stmt = $conn->prepare(
        "SELECT subject_name, display_order, curriculum_type, subject_type,
                duration_minutes, required_hours
         FROM timetable_subjects
         WHERE setting_id = ?
         ORDER BY display_order"
    );
    if (!$stmt) {
        throw new RuntimeException("Could not load grade-level timetable subjects.");
    }
    $stmt->bind_param("i", $settingId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not load grade-level timetable subjects.");
    }
    $result = $stmt->get_result();
    $subjects = [];
    while ($row = $result->fetch_assoc()) {
        $subjects[] = [
            "subject_name" => $row["subject_name"],
            "display_order" => (int)$row["display_order"],
            "curriculum_type" => $row["curriculum_type"],
            "subject_type" => $row["subject_type"],
            "duration_minutes" => $row["duration_minutes"] === null
                ? null
                : (int)$row["duration_minutes"],
            "required_hours" => $row["required_hours"] === null
                ? null
                : (float)$row["required_hours"]
        ];
    }
    $result->free();
    $stmt->close();
    return $subjects;
}

function apply_grade_timetable_to_new_sections(
    EnrollmentPdoConnection $conn,
    int $gradeLevel,
    array $sectionIds,
    int $settingId
): array|false {
    $stmt = $conn->prepare(
        "SELECT selected_days, total_subjects, term_weeks,
                schedule_type, class_start, class_end,
                morning_break_start, morning_break_end,
                lunch_break_start, lunch_break_end,
                afternoon_break_start, afternoon_break_end
         FROM timetable_settings
         WHERE setting_id = ? AND grade_level = ?
         FOR UPDATE"
    );
    if (!$stmt) {
        throw new RuntimeException("Could not load the grade-level timetable configuration.");
    }
    $stmt->bind_param("ii", $settingId, $gradeLevel);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not load the grade-level timetable configuration.");
    }
    $result = $stmt->get_result();
    if ($result->num_rows !== 1) {
        $stmt->close();
        throw new DomainException("The timetable configuration does not belong to the selected grade level.");
    }
    $config = $result->fetch_assoc();
    $result->free();
    $stmt->close();

    $subjects = load_grade_timetable_subjects($conn, $settingId);
    if (count($subjects) !== (int)$config["total_subjects"]) {
        return false;
    }
    $subjects = normalize_grade_timetable_subjects(
        $subjects,
        (int)$config["total_subjects"],
        $gradeLevel
    );
    $breaks = [];
    foreach (["morning", "lunch", "afternoon"] as $name) {
        $start = $config[$name . "_break_start"];
        $end = $config[$name . "_break_end"];
        if ($start !== null && $end !== null) {
            $breaks[] = ["name" => $name, "start_time" => $start, "end_time" => $end];
        }
    }
    $scheduleConfig = [
        "grade_level" => $gradeLevel,
        "schedule_type" => $config["schedule_type"],
        "class_start" => $config["class_start"],
        "class_end" => $config["class_end"],
        "total_subjects" => (int)$config["total_subjects"],
        "selected_days" => $config["selected_days"],
        "term_weeks" => $config["term_weeks"],
        "breaks" => $breaks
    ];
    $periods = generate_grade_timetable_periods($scheduleConfig, $subjects);
    if (grade_timetable_periods_are_day_specific($periods)) {
        validate_grade_timetable_periods($periods, $scheduleConfig);
    }
    $days = array_values(array_filter(array_map("trim", explode(",", $config["selected_days"]))));
    apply_grade_timetable_to_sections($conn, $gradeLevel, $sectionIds, $days, $periods);
    return $periods;
}
?>
