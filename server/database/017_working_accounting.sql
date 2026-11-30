CREATE TABLE IF NOT EXISTS work_accounting_subject (
 subject_id CHAR(11) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 closed_through DATE NULL,
 recovery_hold TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS work_account (
 subject_id CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 code VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(160) NOT NULL,
 PRIMARY KEY(subject_id,code),
 FOREIGN KEY(subject_id) REFERENCES work_accounting_subject(subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS work_journal (
 subject_id CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 entry_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 posting_date DATE NOT NULL,
 description VARCHAR(240) NOT NULL,
 recorded_at DATETIME(6) NOT NULL,
 PRIMARY KEY(subject_id,entry_id),
 KEY period_lookup(subject_id,posting_date,entry_id),
 FOREIGN KEY(subject_id) REFERENCES work_accounting_subject(subject_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS work_journal_line (
 subject_id CHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 entry_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 line_no SMALLINT UNSIGNED NOT NULL,
 account_code VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 debit_cents BIGINT UNSIGNED NOT NULL,
 credit_cents BIGINT UNSIGNED NOT NULL,
 PRIMARY KEY(subject_id,entry_id,line_no),
 KEY account_lookup(subject_id,account_code),
 FOREIGN KEY(subject_id,entry_id) REFERENCES work_journal(subject_id,entry_id),
 FOREIGN KEY(subject_id,account_code) REFERENCES work_account(subject_id,code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
