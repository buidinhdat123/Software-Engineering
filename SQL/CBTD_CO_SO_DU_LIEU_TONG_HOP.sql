-- ============================================================================
-- CBTĐ — HỆ THỐNG NỘP BÀI VÀ CHẤM ĐIỂM TỰ ĐỘNG
-- CSDL TỔNG HỢP PHỤC VỤ NỘP ĐỒ ÁN / TRÌNH DIỄN LOCALHOST
-- Ngày tổng hợp: 29/10/2026
-- Nguồn cấu trúc: CBTD_P2-01_fresh_install.sql (đã tích hợp OLE)
-- Nguồn dữ liệu mẫu: CBTD_02_seed_demo.sql
-- ============================================================================
-- CÀI MỚI DUY NHẤT trên MySQL/MariaDB chưa có database tên `chamdiem`.
-- KHÔNG import lên hệ thống đang có dữ liệu: đây KHÔNG PHẢI migration/backup.
-- KHÔNG có DROP, ALTER dữ liệu cũ, GRANT, CREATE USER, phân quyền hàng loạt.
-- Gồm 10 bảng + 2 lớp học + 3 tài khoản demo (không có dữ liệu học sinh thật).
-- Dữ liệu demo: admin / giaovien / hs001; mật khẩu tạm 123456.
-- Mật khẩu này chỉ dùng trên máy demo và bắt buộc đổi ở lần đầu đăng nhập.
-- Tuyệt đối KHÔNG sử dụng tài khoản demo này trên Internet.
-- Bản SQL KHÔNG chứa tệp input/output nằm trong uploads/testcases/.
-- ============================================================================

SET NAMES utf8mb4;

CREATE DATABASE chamdiem CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE chamdiem;

-- 1. Bảng LỚP HỌC ------------------------------------------------
CREATE TABLE classes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,              -- Tên lớp, ví dụ: "10A1"
    school_year VARCHAR(20) NOT NULL,        -- Năm học, ví dụ: "2026-2027"
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_class (name, school_year)  -- không trùng lớp cùng năm học
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. Bảng NGƯỜI DÙNG (giáo viên + học sinh) ----------------------
CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,    -- Tên đăng nhập
    password VARCHAR(255) NOT NULL,          -- Mật khẩu đã hash bằng password_hash()
    fullname VARCHAR(100) NOT NULL,          -- Họ tên
    role ENUM('teacher','student') NOT NULL, -- Vai trò
    class_id INT NULL,                       -- Chỉ học sinh mới có lớp
    must_change_password TINYINT(1) NOT NULL DEFAULT 0, -- 1 = bắt đổi mật khẩu ở lần đăng nhập kế tiếp
    is_admin TINYINT(1) NOT NULL DEFAULT 0,  -- 1 = quản trị viên (vẫn là role 'teacher', thêm quyền quản lý giáo viên
                                             --     và xem mọi lớp / mọi bài). Chỉ dùng cho giáo viên
    is_active TINYINT(1) NOT NULL DEFAULT 1, -- 0 = tài khoản bị vô hiệu hóa (không đăng nhập được)
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Bảng BÀI TẬP -------------------------------------------------
CREATE TABLE assignments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(200) NOT NULL,             -- Tiêu đề bài tập
    description TEXT,                        -- Mô tả đề bài
    html_template MEDIUMTEXT NULL,           -- Trang HTML mẫu để áp CSS của học sinh lên (chỉ dùng cho bài CSS,
                                             --   dùng để xem trước và chấm; NULL = chưa có trang mẫu)
    language ENUM('python','cpp','html','css') NOT NULL DEFAULT 'python',
    grading_mode ENUM('auto','manual') NOT NULL DEFAULT 'auto',
                                             -- auto: chấm tự động (python/cpp)
                                             -- manual: chấm tay (html/css)
    deadline DATETIME NOT NULL,              -- Hạn nộp
    time_limit INT NOT NULL DEFAULT 5,       -- Giới hạn chạy mỗi test (giây)
    memory_limit INT NOT NULL DEFAULT 256,   -- Giới hạn bộ nhớ mỗi test (MB)
    max_attempts INT NOT NULL DEFAULT 3,     -- Số lần nộp tối đa của mỗi học sinh
    is_locked TINYINT(1) NOT NULL DEFAULT 0, -- 1 = khóa bài tập
    created_by INT NOT NULL,                 -- Giáo viên tạo bài
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. Bảng TEST CASE ----------------------------------------------
CREATE TABLE testcases (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assignment_id INT NOT NULL,
    input_file VARCHAR(255) NOT NULL,        -- Đường dẫn file .inp
    output_file VARCHAR(255) NOT NULL,       -- Đường dẫn file .out
    label ENUM('sample','normal','corner','boundary','subtask1','subtask2','subtask3')
         NOT NULL DEFAULT 'normal',
    points DECIMAL(5,2) NOT NULL DEFAULT 1,  -- Số điểm test này mang lại
    is_visible TINYINT(1) NOT NULL DEFAULT 0, -- 1 = học sinh được xem (sample)
    FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. Bảng BÀI NỘP (1 học sinh / 1 bài tập = 1 dòng, nộp lại = UPDATE)
--    Luôn là lần nộp MỚI NHẤT; các lần nộp trước nằm ở submission_history (bảng 9)
CREATE TABLE submissions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assignment_id INT NOT NULL,
    student_id INT NOT NULL,
    source_code MEDIUMTEXT,                -- Code khi học sinh dán trực tiếp
    file_path VARCHAR(255) NULL,           -- File (chỉ dùng cho bài nộp cũ lưu bằng file)
    attempts INT NOT NULL DEFAULT 1,       -- Số lần đã nộp (so với assignments.max_attempts)
    submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ON UPDATE CURRENT_TIMESTAMP,       -- Thời gian tự động cập nhật khi nộp lại
    UNIQUE KEY uq_submission (assignment_id, student_id),
    FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. Bảng KẾT QUẢ CHẤM TỪNG TEST ---------------------------------
--    Chỉ giữ kết quả của lần nộp mới nhất
CREATE TABLE submission_results (
    id INT AUTO_INCREMENT PRIMARY KEY,
    submission_id INT NOT NULL,
    testcase_id INT NOT NULL,
    status ENUM('AC','WA','TLE','RE','CE','MLE','OLE') NOT NULL,
                                             -- AC: đúng / WA: sai output
                                             -- TLE: quá giờ / RE: lỗi runtime / CE: lỗi biên dịch / MLE: quá bộ nhớ / OLE: quá output
    actual_output MEDIUMTEXT,               -- Output thực tế khi chạy
    earned_points DECIMAL(5,2) DEFAULT 0,   -- Điểm đạt được ở test này
    judged_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    KEY idx_result_submission (submission_id),
    FOREIGN KEY (submission_id) REFERENCES submissions(id) ON DELETE CASCADE,
    FOREIGN KEY (testcase_id) REFERENCES testcases(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. Bảng ĐIỂM CHẤM TAY (ghi đè điểm tự động / bài html-css) ----
CREATE TABLE manual_grades (
    id INT AUTO_INCREMENT PRIMARY KEY,
    assignment_id INT NOT NULL,
    student_id INT NOT NULL,
    score DECIMAL(5,2) NOT NULL,
    comment TEXT,
    graded_by INT NOT NULL,
    graded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_manual (assignment_id, student_id),
    FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
    FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (graded_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. Bảng GIAO BÀI THEO LỚP (bài tập nào được giao cho lớp nào) --
CREATE TABLE assignment_classes (
    assignment_id INT NOT NULL,
    class_id INT NOT NULL,
    PRIMARY KEY (assignment_id, class_id),
    KEY idx_ac_class (class_id),
    FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
    FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. Bảng LỊCH SỬ CÁC LẦN NỘP (mỗi lần nộp một dòng) ------------
--    Lần cũ: điểm + nhận xét được chụp lại lúc bị thay thế (xem student/view_assignment.php)
--    Lần mới nhất: điểm tự động được cập nhật sau mỗi lần chấm (xem judge/judge.php)
CREATE TABLE submission_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    submission_id INT NOT NULL,
    assignment_id INT NOT NULL,
    student_id INT NOT NULL,
    attempt_no INT NOT NULL,                 -- lần nộp thứ mấy (1, 2, 3...)
    source_code MEDIUMTEXT,                  -- code của lần nộp này
    auto_score DECIMAL(6,2) NULL,            -- điểm tự động của lần nộp này
    max_score DECIMAL(6,2) NULL,             -- tổng điểm test lúc chấm
    summary VARCHAR(100) NULL,               -- ví dụ "AC 3 · WA 1 · TLE 1"
    manual_score DECIMAL(5,2) NULL,          -- điểm GV chấm tay (lưu lại trước khi bị xóa do nộp lại)
    manual_comment TEXT NULL,                -- nhận xét của GV cho lần nộp này
    submitted_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_attempt (submission_id, attempt_no),
    KEY idx_hist_student (assignment_id, student_id),
    FOREIGN KEY (submission_id) REFERENCES submissions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. Bảng PHÂN CÔNG GIÁO VIÊN THEO LỚP (giáo viên nào phụ trách lớp nào) --
--     Giáo viên thường chỉ thấy / quản lý các lớp được phân công ở đây (và bài do mình tạo).
--     Quản trị viên (users.is_admin = 1) không cần phân công, thấy tất cả.
CREATE TABLE teacher_classes (
    teacher_id INT NOT NULL,
    class_id INT NOT NULL,
    PRIMARY KEY (teacher_id, class_id),
    KEY idx_tc_class (class_id),
    FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (class_id) REFERENCES classes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- DỮ LIỆU MẪU TỐI THIỂU CHO TRÌNH DIỄN LOCALHOST
-- Không chạy lại phần seed; nếu cần dữ liệu thật, hãy tạo qua giao diện.
-- ============================================================================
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

-- ============================================================================
-- KIỂM TRA SAU IMPORT (chỉ đọc)
-- ============================================================================
SELECT COUNT(*) AS so_bang
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'chamdiem' AND TABLE_TYPE = 'BASE TABLE';

SELECT COLUMN_TYPE AS trang_thai_cham
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = 'chamdiem'
  AND TABLE_NAME = 'submission_results' AND COLUMN_NAME = 'status';

SELECT COUNT(*) AS so_lop FROM classes;
SELECT COUNT(*) AS so_tai_khoan_demo FROM users;
-- Kỳ vọng cho CSDL trống mới: 10 bảng, có OLE, 2 lớp, 3 tài khoản.
