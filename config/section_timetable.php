<?php

function normalize_section_subjects(array $subjects, int $totalSubjects, bool $requireSchedules = true): array
{
    if ($totalSubjects < 1 || count($subjects) !== $totalSubjects) {
        throw new InvalidArgumentException("The subject count must match total_subjects.");
    }

    $allowedDays = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
    $normalized = [];
    $names = [];
    $hasSchedules = false;
    $hasSubjectsWithoutSchedules = false;
    $scheduleSlots = [];

    foreach ($subjects as $subject) {
        if (is_array($subject)) {
            $name = trim((string)($subject["subject_name"] ?? ""));
            $rawSchedules = $subject["schedules"] ?? null;
            if ($rawSchedules === null && isset($subject["day"], $subject["start_time"], $subject["end_time"])) {
                $rawSchedules = [[
                    "day" => $subject["day"],
                    "start_time" => $subject["start_time"],
                    "end_time" => $subject["end_time"]
                ]];
            }
        } else {
            $name = trim((string)$subject);
            $rawSchedules = null;
        }

        if ($name === "") {
            throw new InvalidArgumentException("Every subject must have a name.");
        }

        $nameKey = strtolower($name);
        if (isset($names[$nameKey])) {
            throw new InvalidArgumentException("Duplicate subject names are not allowed within a section.");
        }
        $names[$nameKey] = true;

        if ($rawSchedules === null) {
            $hasSubjectsWithoutSchedules = true;
            $normalized[] = ["subject_name" => $name, "schedules" => []];
            continue;
        }
        if (!is_array($rawSchedules) || count($rawSchedules) === 0) {
            throw new InvalidArgumentException("Each scheduled subject must have at least one schedule.");
        }

        $hasSchedules = true;
        $schedules = [];
        foreach ($rawSchedules as $schedule) {
            if (!is_array($schedule)) {
                throw new InvalidArgumentException("Subject schedules must include a day, start_time, and end_time.");
            }

            $day = trim((string)($schedule["day"] ?? ""));
            $startTime = trim((string)($schedule["start_time"] ?? ""));
            $endTime = trim((string)($schedule["end_time"] ?? ""));

            if (!in_array($day, $allowedDays, true)) {
                throw new InvalidArgumentException("Schedule day must be Monday through Saturday.");
            }
            if (!section_is_valid_time($startTime) || !section_is_valid_time($endTime) || $startTime >= $endTime) {
                throw new InvalidArgumentException("Schedule start_time and end_time must form a valid time range.");
            }
            if (strlen($startTime) === 5) {
                $startTime .= ":00";
            }
            if (strlen($endTime) === 5) {
                $endTime .= ":00";
            }
            if ($startTime >= $endTime) {
                throw new InvalidArgumentException("Schedule start_time and end_time must form a valid time range.");
            }

            foreach ($scheduleSlots[$day] ?? [] as $slot) {
                if ($startTime < $slot["end_time"] && $endTime > $slot["start_time"]) {
                    throw new InvalidArgumentException("Subject schedules cannot overlap within the same section.");
                }
            }
            $scheduleSlots[$day][] = ["start_time" => $startTime, "end_time" => $endTime];
            $schedules[] = ["day" => $day, "start_time" => $startTime, "end_time" => $endTime];
        }

        $normalized[] = ["subject_name" => $name, "schedules" => $schedules];
    }

    if ($hasSchedules && $hasSubjectsWithoutSchedules) {
        throw new InvalidArgumentException("Provide schedule details for every subject or none.");
    }
    if ($requireSchedules && !$hasSchedules) {
        throw new InvalidArgumentException("Every subject must include timetable details.");
    }

    return $normalized;
}

function section_is_valid_time(string $time): bool
{
    return preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $time) === 1;
}

function section_timetable_minutes(string $time): int
{
    [$hours, $minutes] = array_map("intval", explode(":", $time));
    return $hours * 60 + $minutes;
}

function section_timetable_intervals_overlap(
    string $newStart,
    string $newEnd,
    string $existingStart,
    string $existingEnd
): bool {
    $normalize = static function (string $time): ?string {
        $time = trim($time);
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $time)) {
            return null;
        }
        return strlen($time) === 5 ? $time . ":00" : $time;
    };
    $newStart = $normalize($newStart);
    $newEnd = $normalize($newEnd);
    $existingStart = $normalize($existingStart);
    $existingEnd = $normalize($existingEnd);
    if ($newStart === null || $newEnd === null
        || $existingStart === null || $existingEnd === null) {
        return false;
    }
    return $newStart < $existingEnd && $newEnd > $existingStart;
}

function validate_section_timetable_school_bounds(
    array $subjects,
    array $settings
): void {
    $classStart = trim((string)($settings["class_start"] ?? ""));
    $classEnd = trim((string)($settings["class_end"] ?? ""));
    if (!section_is_valid_time($classStart)
        || !section_is_valid_time($classEnd)
        || $classStart >= $classEnd) {
        throw new InvalidArgumentException(
            "The timetable class_start and class_end values must form a valid range."
        );
    }
    if (strlen($classStart) === 5) {
        $classStart .= ":00";
    }
    if (strlen($classEnd) === 5) {
        $classEnd .= ":00";
    }

    $breaks = [];
    $breakEnabled = (string)($settings["break_enabled"] ?? "No");
    if ($breakEnabled === "Yes") {
        $legacyStart = trim((string)($settings["break_start"] ?? ""));
        $legacyDuration = filter_var(
            $settings["break_duration"] ?? null,
            FILTER_VALIDATE_INT
        );
        if ($legacyStart !== "") {
            if (!section_is_valid_time($legacyStart)
                || $legacyDuration === false
                || $legacyDuration < 1) {
                throw new InvalidArgumentException(
                    "The timetable break settings are invalid."
                );
            }
            if (strlen($legacyStart) === 5) {
                $legacyStart .= ":00";
            }
            $legacyEndMinutes = section_timetable_minutes($legacyStart)
                + (int)$legacyDuration;
            $breaks[] = [
                "start" => $legacyStart,
                "end" => sprintf(
                    "%02d:%02d:00",
                    intdiv($legacyEndMinutes, 60),
                    $legacyEndMinutes % 60
                )
            ];
        }
    }

    if ($breakEnabled === "Yes") {
        foreach (["morning", "lunch", "afternoon"] as $name) {
            $start = trim((string)($settings[$name . "_break_start"] ?? ""));
            $end = trim((string)($settings[$name . "_break_end"] ?? ""));
            if ($start === "" && $end === "") {
                continue;
            }
            if (!section_is_valid_time($start)
                || !section_is_valid_time($end)
                || $start >= $end) {
                throw new InvalidArgumentException(
                    "The timetable break settings are invalid."
                );
            }
            if (strlen($start) === 5) {
                $start .= ":00";
            }
            if (strlen($end) === 5) {
                $end .= ":00";
            }
            $breaks[] = ["start" => $start, "end" => $end];
        }
    }

    foreach ($breaks as $break) {
        if ($break["start"] < $classStart || $break["end"] > $classEnd) {
            throw new InvalidArgumentException(
                "The timetable break settings must stay within school hours."
            );
        }
    }
    usort($breaks, static function ($left, $right): int {
        return strcmp($left["start"], $right["start"]);
    });
    for ($index = 1; $index < count($breaks); $index++) {
        if ($breaks[$index]["start"] < $breaks[$index - 1]["end"]) {
            throw new InvalidArgumentException(
                "The timetable break periods cannot overlap."
            );
        }
    }

    foreach ($subjects as $subject) {
        foreach ($subject["schedules"] as $schedule) {
            $start = (string)$schedule["start_time"];
            $end = (string)$schedule["end_time"];
            if ($start < $classStart || $end > $classEnd) {
                throw new InvalidArgumentException(
                    "Manual schedules must stay within school hours."
                );
            }
            foreach ($breaks as $break) {
                if ($start < $break["end"] && $end > $break["start"]) {
                    throw new InvalidArgumentException(
                        "Manual schedules cannot overlap a break period."
                    );
                }
            }
        }
    }
}

function validate_section_timetable_cross_section_conflicts(
    EnrollmentPdoConnection $conn,
    int $sectionId,
    array $subjects
): void {
    $sectionStmt = $conn->prepare(
        "SELECT grade_level, section_name FROM sections WHERE section_id = ?"
    );
    if (!$sectionStmt) {
        throw new RuntimeException("Could not load the section grade for schedule validation.");
    }
    $sectionStmt->bind_param("i", $sectionId);
    if (!$sectionStmt->execute()) {
        $sectionStmt->close();
        throw new RuntimeException("Could not load the section grade for schedule validation.");
    }
    $section = $sectionStmt->get_result()->fetch_assoc();
    $sectionStmt->close();
    if (!is_array($section)) {
        throw new InvalidArgumentException("The selected section was not found.");
    }

    $gradeLevel = (int)$section["grade_level"];
    $sectionName = (string)$section["section_name"];
    $existingStmt = $conn->prepare(
        "SELECT t.day, t.subject_name, t.start_time, t.end_time, t.section_id
         FROM timetable t
         INNER JOIN sections s ON s.section_id = t.section_id
         WHERE s.grade_level = ? AND t.section_id <> ?"
    );
    if (!$existingStmt) {
        throw new RuntimeException("Could not load same-grade timetable conflicts.");
    }
    $existingStmt->bind_param("ii", $gradeLevel, $sectionId);
    if (!$existingStmt->execute()) {
        $existingStmt->close();
        throw new RuntimeException("Could not load same-grade timetable conflicts.");
    }
    $existingResult = $existingStmt->get_result();
    $existing = [];
    while ($row = $existingResult->fetch_assoc()) {
        $existing[] = $row;
    }
    $existingResult->free();
    $existingStmt->close();

    foreach ($subjects as $subject) {
        $subjectName = trim((string)$subject["subject_name"]);
        foreach ($subject["schedules"] as $schedule) {
            foreach ($existing as $other) {
                if (strcasecmp(trim($subjectName), trim((string)$other["subject_name"])) !== 0
                    || (string)$schedule["day"] !== (string)$other["day"]) {
                    continue;
                }
                if (section_timetable_intervals_overlap(
                    (string)$schedule["start_time"],
                    (string)$schedule["end_time"],
                    (string)$other["start_time"],
                    (string)$other["end_time"]
                )) {
                    throw new DomainException(
                        "Scheduling conflict: " . $subjectName
                        . " overlaps another section in Grade " . $gradeLevel
                        . " on " . (string)$schedule["day"]
                        . " for " . $sectionName
                        . "; no invalid schedule was saved."
                    );
                }
            }
        }
    }
}

function insert_section_timetable(
    EnrollmentPdoConnection $conn,
    int $sectionId,
    array $settings,
    array $subjects
): int {
    validate_section_timetable_cross_section_conflicts($conn, $sectionId, $subjects);
    $allSchedules = [];
    foreach ($subjects as $subject) {
        foreach ($subject["schedules"] as $schedule) {
            $allSchedules[] = [
                "subject_name" => $subject["subject_name"],
                "day" => $schedule["day"],
                "start_time" => $schedule["start_time"],
                "end_time" => $schedule["end_time"]
            ];
        }
    }
    if (count($allSchedules) === 0) {
        throw new InvalidArgumentException("Timetable details are required.");
    }

    $days = [];
    $startTimes = [];
    $endTimes = [];
    foreach ($allSchedules as $schedule) {
        $days[$schedule["day"]] = true;
        $startTimes[] = $schedule["start_time"];
        $endTimes[] = $schedule["end_time"];
    }
    $dayOrder = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
    $selectedDays = implode(",", array_values(array_filter(
        $dayOrder,
        static function ($day) use ($days) {
            return isset($days[$day]);
        }
    )));
    $classStart = min($startTimes);
    $classEnd = max($endTimes);
    $scheduleType = trim((string)($settings["schedule_type"] ?? "Custom"));
    $breakEnabled = (string)($settings["break_enabled"] ?? "No");
    $breakStart = trim((string)($settings["break_start"] ?? ""));
    $breakStart = $breakStart === "" ? null : $breakStart;
    $breakDuration = filter_var($settings["break_duration"] ?? 20, FILTER_VALIDATE_INT);

    if ($scheduleType === "" || strlen($scheduleType) > 50
        || !in_array($breakEnabled, ["Yes", "No"], true)
        || ($breakStart !== null && !section_is_valid_time($breakStart))
        || $breakDuration === false || $breakDuration < 0) {
        throw new InvalidArgumentException("Timetable settings are invalid.");
    }

    $totalSubjects = count($subjects);
    $settingStmt = $conn->prepare(
        "INSERT INTO timetable_settings
            (section_id, schedule_type, class_start, class_end, break_enabled,
             break_start, break_duration, total_subjects, selected_days, generated)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'Yes')"
    );
    if (!$settingStmt) {
        throw new RuntimeException("Could not save timetable settings.");
    }
    $settingStmt->bind_param(
        "isssssiis",
        $sectionId,
        $scheduleType,
        $classStart,
        $classEnd,
        $breakEnabled,
        $breakStart,
        $breakDuration,
        $totalSubjects,
        $selectedDays
    );
    if (!$settingStmt->execute()) {
        $settingStmt->close();
        throw new RuntimeException("Could not save timetable settings.");
    }
    $settingId = (int)$conn->insert_id;
    $settingStmt->close();

    insert_section_timetable_contents($conn, $settingId, $sectionId, $subjects);
    return $settingId;
}

function replace_section_timetable_schedules(
    EnrollmentPdoConnection $conn,
    int $sectionId,
    array $subjects,
    array $settings
): void {
    $normalizedSubjects = normalize_section_subjects($subjects, count($subjects), true);
    validate_section_timetable_school_bounds($normalizedSubjects, $settings);
    validate_section_timetable_cross_section_conflicts(
        $conn,
        $sectionId,
        $normalizedSubjects
    );

    $delete = $conn->prepare("DELETE FROM timetable WHERE section_id = ?");
    $insert = $conn->prepare(
        "INSERT INTO timetable (section_id, day, subject_name, start_time, end_time)
         VALUES (?, ?, ?, ?, ?)"
    );
    if (!$delete || !$insert) {
        if ($delete) {
            $delete->close();
        }
        if ($insert) {
            $insert->close();
        }
        throw new RuntimeException("Could not prepare timetable replacement.");
    }
    $delete->bind_param("i", $sectionId);
    if (!$delete->execute()) {
        $delete->close();
        $insert->close();
        throw new RuntimeException("Could not clear the existing timetable.");
    }
    $delete->close();

    foreach ($normalizedSubjects as $subject) {
        foreach ($subject["schedules"] as $schedule) {
            $subjectName = $subject["subject_name"];
            $day = $schedule["day"];
            $startTime = $schedule["start_time"];
            $endTime = $schedule["end_time"];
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
                throw new RuntimeException("Could not save the edited timetable.");
            }
        }
    }
    $insert->close();
}

function insert_section_timetable_contents(
    EnrollmentPdoConnection $conn,
    int $settingId,
    int $sectionId,
    array $subjects
): void {
    $subjectStmt = $conn->prepare(
        "INSERT INTO timetable_subjects (setting_id, subject_name, display_order)
         VALUES (?, ?, ?)"
    );
    $scheduleStmt = $conn->prepare(
        "INSERT INTO timetable (section_id, day, subject_name, start_time, end_time)
         VALUES (?, ?, ?, ?, ?)"
    );
    if (!$subjectStmt || !$scheduleStmt) {
        if ($subjectStmt) {
            $subjectStmt->close();
        }
        if ($scheduleStmt) {
            $scheduleStmt->close();
        }
        throw new RuntimeException("Could not save section subjects and timetable.");
    }

    foreach ($subjects as $index => $subject) {
        $subjectName = $subject["subject_name"];
        $displayOrder = $index + 1;
        $subjectStmt->bind_param("isi", $settingId, $subjectName, $displayOrder);
        if (!$subjectStmt->execute()) {
            $subjectStmt->close();
            $scheduleStmt->close();
            throw new RuntimeException("Could not save section subjects and timetable.");
        }

        foreach ($subject["schedules"] as $schedule) {
            $day = $schedule["day"];
            $startTime = $schedule["start_time"];
            $endTime = $schedule["end_time"];
            $scheduleStmt->bind_param("issss", $sectionId, $day, $subjectName, $startTime, $endTime);
            if (!$scheduleStmt->execute()) {
                $subjectStmt->close();
                $scheduleStmt->close();
                throw new RuntimeException("Could not save section subjects and timetable.");
            }
        }
    }

    $subjectStmt->close();
    $scheduleStmt->close();
}

function update_section_timetable_settings(
    EnrollmentPdoConnection $conn,
    int $settingId,
    array $subjects
): void {
    $days = [];
    $startTimes = [];
    $endTimes = [];
    foreach ($subjects as $subject) {
        foreach ($subject["schedules"] as $schedule) {
            $days[$schedule["day"]] = true;
            $startTimes[] = $schedule["start_time"];
            $endTimes[] = $schedule["end_time"];
        }
    }

    if (count($startTimes) === 0) {
        return;
    }

    $dayOrder = ["Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday"];
    $selectedDays = implode(",", array_values(array_filter(
        $dayOrder,
        static function ($day) use ($days) {
            return isset($days[$day]);
        }
    )));
    $classStart = min($startTimes);
    $classEnd = max($endTimes);
    $stmt = $conn->prepare(
        "UPDATE timetable_settings
         SET class_start = ?, class_end = ?, selected_days = ?, generated = 'Yes'
         WHERE setting_id = ?"
    );
    if (!$stmt) {
        throw new RuntimeException("Could not update timetable settings.");
    }
    $stmt->bind_param("sssi", $classStart, $classEnd, $selectedDays, $settingId);
    if (!$stmt->execute()) {
        $stmt->close();
        throw new RuntimeException("Could not update timetable settings.");
    }
    $stmt->close();
}
?>
