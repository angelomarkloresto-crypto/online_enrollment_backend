-- Apply after reviewing the preflight queries below. Do not invent phone numbers
-- for legacy students; populate any missing values before changing cellphone_no
-- to NOT NULL. Resolve canonical phone collisions before adding the unique key.
--
-- SELECT COUNT(*) AS students_without_phone
-- FROM students
-- WHERE cellphone_no IS NULL OR TRIM(cellphone_no) = '';
--
-- On MySQL 8.0+ / MariaDB 10.0.5+, this expression strips common formatting and canonicalizes
-- Philippine 09XXXXXXXXX / 639XXXXXXXXX values to +639XXXXXXXXX.
UPDATE students
SET cellphone_no = CASE
    WHEN REGEXP_REPLACE(cellphone_no, '[^0-9]', '') REGEXP '^09[0-9]{9}$'
        THEN CONCAT('+63', SUBSTRING(REGEXP_REPLACE(cellphone_no, '[^0-9]', ''), 2))
    WHEN REGEXP_REPLACE(cellphone_no, '[^0-9]', '') REGEXP '^639[0-9]{9}$'
        THEN CONCAT('+', REGEXP_REPLACE(cellphone_no, '[^0-9]', ''))
    WHEN REGEXP_REPLACE(cellphone_no, '[^0-9]', '') REGEXP '^00[1-9][0-9]{7,14}$'
        THEN CONCAT('+', SUBSTRING(REGEXP_REPLACE(cellphone_no, '[^0-9]', ''), 3))
    WHEN REGEXP_REPLACE(cellphone_no, '[^0-9]', '') REGEXP '^[1-9][0-9]{7,14}$'
        THEN CONCAT('+', REGEXP_REPLACE(cellphone_no, '[^0-9]', ''))
    ELSE cellphone_no
END
WHERE cellphone_no IS NOT NULL;

-- Blank legacy email values must become NULL so any number of students can
-- have no email while the existing unique_email constraint remains in place.
UPDATE students
SET email = NULL
WHERE email IS NOT NULL AND TRIM(email) = '';

-- Confirm this returns no rows before proceeding with the unique index.
-- SELECT cellphone_no, COUNT(*) AS duplicate_count
-- FROM students
-- WHERE cellphone_no IS NOT NULL
-- GROUP BY cellphone_no
-- HAVING COUNT(*) > 1;
ALTER TABLE students
    MODIFY cellphone_no VARCHAR(30) NOT NULL,
    MODIFY email VARCHAR(150) DEFAULT NULL,
    ADD UNIQUE KEY unique_cellphone_no (cellphone_no);

ALTER TABLE enrollment_email_logs
    MODIFY recipient_email VARCHAR(255) DEFAULT NULL,
    MODIFY status ENUM('Pending', 'Sent', 'Failed', 'Skipped') NOT NULL DEFAULT 'Pending';
