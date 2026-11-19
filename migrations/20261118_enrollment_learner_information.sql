ALTER TABLE enrollments
    ADD COLUMN is_pwd TINYINT(1) DEFAULT NULL AFTER section_id,
    ADD COLUMN pwd_specification_ciphertext VARBINARY(2048) DEFAULT NULL AFTER is_pwd,
    ADD COLUMN pwd_specification_nonce BINARY(12) DEFAULT NULL AFTER pwd_specification_ciphertext,
    ADD COLUMN pwd_specification_tag BINARY(16) DEFAULT NULL AFTER pwd_specification_nonce,
    ADD COLUMN is_4ps_beneficiary TINYINT(1) DEFAULT NULL AFTER pwd_specification_tag,
    ADD COLUMN four_ps_household_id_ciphertext VARBINARY(400) DEFAULT NULL AFTER is_4ps_beneficiary,
    ADD COLUMN four_ps_household_id_nonce BINARY(12) DEFAULT NULL AFTER four_ps_household_id_ciphertext,
    ADD COLUMN four_ps_household_id_tag BINARY(16) DEFAULT NULL AFTER four_ps_household_id_nonce;
