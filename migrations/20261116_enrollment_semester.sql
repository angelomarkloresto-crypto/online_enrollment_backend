ALTER TABLE enrollments
    ADD COLUMN semester ENUM('1st sem', '2nd sem') DEFAULT NULL
    AFTER grade_level;
