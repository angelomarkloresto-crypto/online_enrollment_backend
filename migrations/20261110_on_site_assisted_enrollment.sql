ALTER TABLE enrollments
    ADD COLUMN enrollment_mode ENUM('online', 'on_site') NOT NULL DEFAULT 'online'
    AFTER enrollment_status;

ALTER TABLE requirements
    ADD COLUMN report_card_front_received TINYINT(1) DEFAULT NULL AFTER certificate_of_transfer,
    ADD COLUMN report_card_back_received TINYINT(1) DEFAULT NULL AFTER report_card_front_received,
    ADD COLUMN psa_birth_certificate_received TINYINT(1) DEFAULT NULL AFTER report_card_back_received,
    ADD COLUMN good_moral_received TINYINT(1) DEFAULT NULL AFTER psa_birth_certificate_received;

CREATE TABLE on_site_item_donations (
    item_donation_id INT AUTO_INCREMENT PRIMARY KEY,
    lrn VARCHAR(50) NOT NULL,
    enrollment_id INT NOT NULL,
    section_id INT NOT NULL,
    item_name VARCHAR(255) NOT NULL,
    item_image VARCHAR(500) DEFAULT NULL,
    recorded_by_staff_id INT NOT NULL,
    recorded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_on_site_item_donation_section_date (section_id, recorded_at),
    INDEX idx_on_site_item_donation_student (lrn),
    CONSTRAINT fk_on_site_item_donation_student FOREIGN KEY (lrn)
        REFERENCES students(lrn) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_on_site_item_donation_enrollment FOREIGN KEY (enrollment_id)
        REFERENCES enrollments(enrollment_id) ON DELETE CASCADE ON UPDATE CASCADE,
    CONSTRAINT fk_on_site_item_donation_section FOREIGN KEY (section_id)
        REFERENCES sections(section_id) ON DELETE RESTRICT ON UPDATE CASCADE,
    CONSTRAINT fk_on_site_item_donation_staff FOREIGN KEY (recorded_by_staff_id)
        REFERENCES staff(staff_id) ON DELETE RESTRICT ON UPDATE CASCADE
);
