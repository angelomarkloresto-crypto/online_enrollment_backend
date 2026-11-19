CREATE TABLE enrollment_periods (
    enrollment_period_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    school_year VARCHAR(9) NOT NULL,
    coverage ENUM('all_grade_levels', 'shs_second_semester') NOT NULL,
    semester ENUM('1st sem', '2nd sem') NOT NULL,
    status ENUM('Draft', 'Open', 'Closed', 'Archived') NOT NULL DEFAULT 'Draft',
    opens_at DATETIME DEFAULT NULL,
    closes_at DATETIME DEFAULT NULL,
    created_by_admin_id INT NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (enrollment_period_id),
    UNIQUE KEY uq_enrollment_period_school_year_coverage (school_year, coverage),
    KEY idx_enrollment_period_status_dates (status, opens_at, closes_at),
    CONSTRAINT fk_enrollment_period_admin
        FOREIGN KEY (created_by_admin_id) REFERENCES admins(admin_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE enrollments
    ADD COLUMN enrollment_period_id INT UNSIGNED DEFAULT NULL AFTER student_id,
    ADD KEY idx_enrollments_period_section_status
        (enrollment_period_id, section_id, enrollment_status),
    ADD UNIQUE KEY uq_enrollments_period_student_attempt
        (enrollment_period_id, student_id, enrollment_id),
    ADD CONSTRAINT fk_enrollment_period
        FOREIGN KEY (enrollment_period_id)
        REFERENCES enrollment_periods(enrollment_period_id)
        ON DELETE RESTRICT ON UPDATE CASCADE;

CREATE TABLE enrollment_period_applications (
    enrollment_period_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    current_enrollment_id INT NOT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (enrollment_period_id, student_id),
    UNIQUE KEY uq_period_application_current_enrollment (current_enrollment_id),
    CONSTRAINT fk_period_application_enrollment
        FOREIGN KEY (enrollment_period_id, student_id, current_enrollment_id)
        REFERENCES enrollments(enrollment_period_id, student_id, enrollment_id)
        ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

DELIMITER //
CREATE TRIGGER trg_enrollments_require_open_period
BEFORE INSERT ON enrollments
FOR EACH ROW
BEGIN
    DECLARE period_school_year VARCHAR(9);
    DECLARE period_coverage VARCHAR(32);
    DECLARE period_status VARCHAR(16);
    DECLARE period_opens_at DATETIME;
    DECLARE period_closes_at DATETIME;

    IF NEW.enrollment_period_id IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'A valid enrollment period is required.';
    END IF;

    SELECT school_year, coverage, status, opens_at, closes_at
    INTO period_school_year, period_coverage, period_status, period_opens_at, period_closes_at
    FROM enrollment_periods
    WHERE enrollment_period_id = NEW.enrollment_period_id;

    IF period_status IS NULL OR period_status <> 'Open'
        OR (period_opens_at IS NOT NULL AND period_opens_at > CURRENT_TIMESTAMP)
        OR (period_closes_at IS NOT NULL AND period_closes_at < CURRENT_TIMESTAMP)
        OR NEW.school_year <> period_school_year THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'The enrollment period is not open or does not match the school year.';
    END IF;

    IF period_coverage = 'all_grade_levels'
        AND (NEW.grade_level < 7 OR NEW.grade_level > 12
            OR (NEW.grade_level >= 11 AND NOT (NEW.semester <=> '1st sem'))
            OR (NEW.grade_level < 11 AND NEW.semester IS NOT NULL)) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Grade and semester do not match the all-grade enrollment period.';
    END IF;

    IF period_coverage = 'shs_second_semester'
        AND (NEW.grade_level NOT IN (11, 12)
            OR NOT (NEW.semester <=> '2nd sem')) THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Only Grade 11 or Grade 12 second-semester enrollment is allowed.';
    END IF;
END//
DELIMITER ;
