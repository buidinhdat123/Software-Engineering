-- CBTD - DU LIEU DEMO - CHI DUNG SAU FRESH_INSTALL TREN CSDL DEMO TRONG.
-- Mat khau demo: 123456, chi dung cho may thu nghiem; doi ngay khi dang nhap.
-- Seed khong idempotent: khong chay lai tren du lieu hien co.
-- Chua han che quyen dang nhap cua account demo: KHONG DUA LEN INTERNET.
USE chamdiem;
START TRANSACTION;
INSERT INTO classes (name, school_year) VALUES
('10A1', '2026-2027'), ('10A2', '2026-2027');
INSERT INTO users (username, password, fullname, role, must_change_password, is_admin, is_active) VALUES
('giaovien', '$2y$10$btP8M1eaAfKDkhhJYCpPmesPIxCkjfrVZge96Q1wDyk.Uuzw32iq.', 'Nguyễn Thị Minh Quyên', 'teacher', 1, 0, 1),
('admin', '$2y$10$btP8M1eaAfKDkhhJYCpPmesPIxCkjfrVZge96Q1wDyk.Uuzw32iq.', 'Quản trị viên', 'teacher', 1, 1, 1);
INSERT INTO teacher_classes (teacher_id, class_id)
SELECT u.id, c.id FROM users u JOIN classes c
 ON c.school_year = '2026-2027' AND c.name IN ('10A1', '10A2')
WHERE u.username = 'giaovien' AND u.role = 'teacher';
INSERT INTO users (username, password, fullname, role, class_id, must_change_password, is_admin, is_active)
SELECT 'hs001', '$2y$10$btP8M1eaAfKDkhhJYCpPmesPIxCkjfrVZge96Q1wDyk.Uuzw32iq.', 'Nguyễn Văn An', 'student', c.id, 1, 0, 1
FROM classes c WHERE c.name='10A1' AND c.school_year='2026-2027';
COMMIT;
