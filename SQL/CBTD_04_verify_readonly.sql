-- CBTD - CHI DOC: kiem ke CSDL truoc/sau migration, an toan de chay.
USE chamdiem;
SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' ORDER BY TABLE_NAME;
SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT
 FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA=DATABASE()
 AND ((TABLE_NAME='users' AND COLUMN_NAME IN ('is_admin','is_active','must_change_password','class_id'))
 OR (TABLE_NAME='assignments' AND COLUMN_NAME IN ('max_attempts','memory_limit','html_template'))
 OR (TABLE_NAME='submissions' AND COLUMN_NAME='attempts')
 OR (TABLE_NAME='submission_results' AND COLUMN_NAME='status'))
 ORDER BY TABLE_NAME,ORDINAL_POSITION;
SELECT COUNT(*) AS so_quan_he_giao_bai FROM assignment_classes;
SELECT COUNT(*) AS so_phan_cong_giao_vien FROM teacher_classes;
SELECT COUNT(*) AS so_nguoi_dung FROM users;
SELECT COUNT(*) AS so_bai_nop FROM submissions;
