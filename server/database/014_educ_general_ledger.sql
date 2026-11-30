CREATE TABLE IF NOT EXISTS educ_general_ledger (
 subject_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 sealed_state MEDIUMBLOB NOT NULL,
 FOREIGN KEY(subject_id) REFERENCES educ_business_subject(subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
