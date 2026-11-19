-- Additive phase only. Keep the existing plaintext columns and foreign keys
-- until the preflight/backfill has been verified and the cutover is approved.
ALTER TABLE students
    ADD COLUMN student_id INT UNSIGNED NOT NULL AUTO_INCREMENT FIRST,
    ADD UNIQUE KEY uq_students_student_id (student_id),
    ADD COLUMN lrn_ciphertext VARBINARY(255) DEFAULT NULL,
    ADD COLUMN lrn_nonce BINARY(12) DEFAULT NULL,
    ADD COLUMN lrn_tag BINARY(16) DEFAULT NULL,
    ADD COLUMN lrn_lookup BINARY(32) DEFAULT NULL,
    ADD COLUMN cellphone_ciphertext VARBINARY(255) DEFAULT NULL,
    ADD COLUMN cellphone_nonce BINARY(12) DEFAULT NULL,
    ADD COLUMN cellphone_tag BINARY(16) DEFAULT NULL,
    ADD COLUMN cellphone_lookup BINARY(32) DEFAULT NULL,
    ADD COLUMN email_ciphertext VARBINARY(512) DEFAULT NULL,
    ADD COLUMN email_nonce BINARY(12) DEFAULT NULL,
    ADD COLUMN email_tag BINARY(16) DEFAULT NULL,
    ADD COLUMN email_lookup BINARY(32) DEFAULT NULL,
    ADD COLUMN identity_key_version TINYINT UNSIGNED NOT NULL DEFAULT 1,
    ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0,
    ADD UNIQUE KEY uq_students_lrn_lookup (lrn_lookup),
    ADD UNIQUE KEY uq_students_cellphone_lookup (cellphone_lookup),
    ADD UNIQUE KEY uq_students_email_lookup (email_lookup);

ALTER TABLE enrollments
    ADD COLUMN student_id INT UNSIGNED DEFAULT NULL,
    ADD KEY idx_enrollments_student_id (student_id);

ALTER TABLE donation_records
    ADD COLUMN student_id INT UNSIGNED DEFAULT NULL,
    ADD KEY idx_donation_student_id (student_id);

ALTER TABLE enrollment_email_logs
    ADD COLUMN student_id INT UNSIGNED DEFAULT NULL,
    ADD KEY idx_enrollment_email_student_id (student_id),
    ADD COLUMN recipient_email_ciphertext VARBINARY(512) DEFAULT NULL,
    ADD COLUMN recipient_email_nonce BINARY(12) DEFAULT NULL,
    ADD COLUMN recipient_email_tag BINARY(16) DEFAULT NULL,
    ADD COLUMN recipient_email_key_version TINYINT UNSIGNED NOT NULL DEFAULT 1;

ALTER TABLE on_site_item_donations
    ADD COLUMN student_id INT UNSIGNED DEFAULT NULL,
    ADD KEY idx_on_site_item_donation_student_id (student_id);

CREATE TABLE admin_student_password_reset_audit (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    admin_id INT NOT NULL,
    student_id INT UNSIGNED NOT NULL,
    outcome ENUM('success') NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (audit_id),
    KEY idx_student_password_reset_admin (admin_id, created_at),
    KEY idx_student_password_reset_student (student_id, created_at),
    CONSTRAINT fk_student_password_reset_admin FOREIGN KEY (admin_id)
        REFERENCES admins(admin_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_student_password_reset_student FOREIGN KEY (student_id)
        REFERENCES students(student_id) ON DELETE RESTRICT ON UPDATE CASCADE
);
