-- Destructive contract phase. Do not run until:
-- 1) a database backup has been restored and verified,
-- 2) the migration utility reports a complete backfill with no missing IDs,
-- 3) application and schema cutover are coordinated in a maintenance window,
-- 4) smoke tests have passed on a restored clone,
-- 5) the owner explicitly approves removal of plaintext identifiers.

ALTER TABLE enrollments
    MODIFY student_id INT UNSIGNED NOT NULL,
    ADD CONSTRAINT fk_enrollment_student_id
        FOREIGN KEY (student_id) REFERENCES students(student_id)
        ON DELETE CASCADE ON UPDATE CASCADE;

ALTER TABLE donation_records
    MODIFY student_id INT UNSIGNED NOT NULL,
    ADD CONSTRAINT fk_donation_student_id
        FOREIGN KEY (student_id) REFERENCES students(student_id)
        ON DELETE CASCADE ON UPDATE CASCADE;

ALTER TABLE enrollment_email_logs
    MODIFY student_id INT UNSIGNED NOT NULL,
    ADD CONSTRAINT fk_enrollment_email_student_id
        FOREIGN KEY (student_id) REFERENCES students(student_id)
        ON DELETE CASCADE ON UPDATE CASCADE;

ALTER TABLE on_site_item_donations
    MODIFY student_id INT UNSIGNED NOT NULL,
    ADD CONSTRAINT fk_on_site_item_donation_student_id
        FOREIGN KEY (student_id) REFERENCES students(student_id)
        ON DELETE CASCADE ON UPDATE CASCADE;

ALTER TABLE enrollments
    DROP FOREIGN KEY fk_enrollment_student,
    DROP INDEX idx_lrn,
    DROP COLUMN lrn;

ALTER TABLE donation_records
    DROP FOREIGN KEY fk_donation_student,
    DROP INDEX idx_donation_student,
    DROP COLUMN lrn;

ALTER TABLE enrollment_email_logs
    DROP FOREIGN KEY fk_enrollment_email_student,
    DROP INDEX fk_enrollment_email_student,
    DROP COLUMN lrn,
    DROP COLUMN recipient_email;

ALTER TABLE on_site_item_donations
    DROP FOREIGN KEY fk_on_site_item_donation_student,
    DROP INDEX idx_on_site_item_donation_student,
    DROP COLUMN lrn;

ALTER TABLE students
    DROP PRIMARY KEY,
    DROP INDEX uq_students_student_id,
    DROP INDEX unique_cellphone_no,
    DROP INDEX unique_email,
    ADD PRIMARY KEY (student_id),
    MODIFY lrn_ciphertext VARBINARY(255) NOT NULL,
    MODIFY lrn_nonce BINARY(12) NOT NULL,
    MODIFY lrn_tag BINARY(16) NOT NULL,
    MODIFY lrn_lookup BINARY(32) NOT NULL,
    MODIFY cellphone_ciphertext VARBINARY(255) NOT NULL,
    MODIFY cellphone_nonce BINARY(12) NOT NULL,
    MODIFY cellphone_tag BINARY(16) NOT NULL,
    MODIFY cellphone_lookup BINARY(32) NOT NULL,
    DROP COLUMN lrn,
    DROP COLUMN cellphone_no,
    DROP COLUMN email;
