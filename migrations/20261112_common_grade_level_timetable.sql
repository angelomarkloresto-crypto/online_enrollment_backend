ALTER TABLE timetable_settings
    MODIFY COLUMN section_id INT NULL,
    ADD COLUMN grade_level INT DEFAULT NULL AFTER section_id,
    ADD COLUMN morning_break_start TIME DEFAULT NULL AFTER break_duration,
    ADD COLUMN morning_break_end TIME DEFAULT NULL AFTER morning_break_start,
    ADD COLUMN lunch_break_start TIME DEFAULT NULL AFTER morning_break_end,
    ADD COLUMN lunch_break_end TIME DEFAULT NULL AFTER lunch_break_start,
    ADD COLUMN afternoon_break_start TIME DEFAULT NULL AFTER lunch_break_end,
    ADD COLUMN afternoon_break_end TIME DEFAULT NULL AFTER afternoon_break_start,
    ADD UNIQUE KEY unique_timetable_settings_grade_level (grade_level);

ALTER TABLE timetable_subjects
    ADD COLUMN start_time TIME DEFAULT NULL AFTER display_order,
    ADD COLUMN end_time TIME DEFAULT NULL AFTER start_time;
