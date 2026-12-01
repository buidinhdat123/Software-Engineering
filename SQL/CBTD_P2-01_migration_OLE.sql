-- P2-01: Chạy trên bản sao lưu/bản thử nghiệm trước.
-- Thay đổi kiểu ENUM để bổ sung OLE, giữ nguyên các trạng thái cũ.
-- Chỉ chạy sau khi đã backup database chamdiem.
USE chamdiem;
ALTER TABLE submission_results
    MODIFY COLUMN status ENUM('AC','WA','TLE','RE','CE','MLE','OLE') NOT NULL;

-- Xác minh:
SELECT COLUMN_TYPE FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'submission_results' AND COLUMN_NAME = 'status';
