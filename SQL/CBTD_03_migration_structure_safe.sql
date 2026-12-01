-- CBTD - NANG CAP CAU TRUC CSDL CU; KHONG TU SUA/PHAN CONG DU LIEU.
-- Truoc khi chay: SAO LUU CSDL, phai biet schema cu va kiem tra tren ban sao.
-- Chi ap dung khi CSDL cu da co: users, classes, assignments, submissions,
-- testcases, submission_results. Khong dung cho CSDL trong (dung fresh_install).
-- Co the chay lap lai voi cac cot/bang duoi day; khong bao gom moi bien the schema cu.
-- KHONG tu gan assignment_classes, teacher_classes, hay doi mat khau hang loat.
USE chamdiem;

DROP PROCEDURE IF EXISTS cbtd_add_column_if_missing;
DELIMITER $$
CREATE PROCEDURE cbtd_add_column_if_missing(
  IN p_table VARCHAR(64), IN p_column VARCHAR(64), IN p_definition TEXT
)
BEGIN
  IF NOT EXISTS (
    SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = p_table AND COLUMN_NAME = p_column
  ) THEN
    SET @cbtd_sql = CONCAT('ALTER TABLE `', REPLACE(p_table,'`',''),
      '` ADD COLUMN `', REPLACE(p_column,'`',''), '` ', p_definition);
    PREPARE cbtd_stmt FROM @cbtd_sql;
    EXECUTE cbtd_stmt;
    DEALLOCATE PREPARE cbtd_stmt;
  END IF;
END$$
DELIMITER ;

CALL cbtd_add_column_if_missing('assignments','max_attempts','INT NOT NULL DEFAULT 3');
CALL cbtd_add_column_if_missing('assignments','memory_limit','INT NOT NULL DEFAULT 256');
CALL cbtd_add_column_if_missing('assignments','html_template','MEDIUMTEXT NULL');
CALL cbtd_add_column_if_missing('submissions','attempts','INT NOT NULL DEFAULT 1');
CALL cbtd_add_column_if_missing('users','must_change_password','TINYINT(1) NOT NULL DEFAULT 0');
CALL cbtd_add_column_if_missing('users','is_admin','TINYINT(1) NOT NULL DEFAULT 0');
CALL cbtd_add_column_if_missing('users','is_active','TINYINT(1) NOT NULL DEFAULT 1');
DROP PROCEDURE cbtd_add_column_if_missing;

CREATE TABLE IF NOT EXISTS assignment_classes (
 assignment_id INT NOT NULL, class_id INT NOT NULL,
 PRIMARY KEY (assignment_id, class_id), KEY idx_ac_class (class_id),
 FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
 FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS submission_history (
 id INT AUTO_INCREMENT PRIMARY KEY,
 submission_id INT NOT NULL, assignment_id INT NOT NULL, student_id INT NOT NULL,
 attempt_no INT NOT NULL, source_code MEDIUMTEXT,
 auto_score DECIMAL(6,2) NULL, max_score DECIMAL(6,2) NULL,
 summary VARCHAR(100) NULL, manual_score DECIMAL(5,2) NULL,
 manual_comment TEXT NULL, submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
 UNIQUE KEY uq_attempt (submission_id, attempt_no),
 KEY idx_hist_student (assignment_id, student_id),
 FOREIGN KEY (submission_id) REFERENCES submissions(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS teacher_classes (
 teacher_id INT NOT NULL, class_id INT NOT NULL,
 PRIMARY KEY (teacher_id, class_id), KEY idx_tc_class (class_id),
 FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
 FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- KHONG GAN QUYEN TU DONG: quan tri vien phan cong bang giao dien sau khi kiem tra.
-- KHONG TOI UU/TU DONG SUA enum submission_results.status;
-- neu can OLE, phai dong bo judge + UI + schema va kiem thu rieng.
-- KHONG TU THAY DOI schema o nhung phien ban DB cu co su khac biet chua ro.
