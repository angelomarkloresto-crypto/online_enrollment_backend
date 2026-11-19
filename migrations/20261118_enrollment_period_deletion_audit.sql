CREATE TABLE admin_enrollment_period_deletion_audit (
    audit_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    admin_id INT NOT NULL,
    enrollment_period_id INT UNSIGNED NOT NULL,
    deleted_enrollments INT UNSIGNED NOT NULL,
    deleted_requirements INT UNSIGNED NOT NULL,
    deleted_email_logs INT UNSIGNED NOT NULL,
    deleted_applications INT UNSIGNED NOT NULL,
    deleted_item_donations INT UNSIGNED NOT NULL,
    files_removed INT UNSIGNED NOT NULL DEFAULT 0,
    file_cleanup_failures INT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (audit_id),
    KEY idx_enrollment_period_deletion_admin (admin_id, created_at),
    KEY idx_enrollment_period_deletion_period (enrollment_period_id, created_at),
    CONSTRAINT fk_enrollment_period_deletion_admin FOREIGN KEY (admin_id)
        REFERENCES admins(admin_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_enrollment_period_deletion_period FOREIGN KEY (enrollment_period_id)
        REFERENCES enrollment_periods(enrollment_period_id) ON DELETE RESTRICT ON UPDATE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
