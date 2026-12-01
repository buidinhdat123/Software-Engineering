# CBTĐ — Tách script SQL an toàn (P1-05)

Nguồn: `chamdiem(1).sql` người dùng gửi 29/10/2026. Các tệp được tách để **tránh nhầm lẫn cài mới / nâng cấp / dữ liệu demo**. Không có tệp nào đã được thực thi trên MySQL thực tế của người dùng.

## Cách dùng

**Hệ thống đang chạy với dữ liệu thật trên XAMPP:** KHÔNG chạy `CBTD_01_fresh_install.sql` và `CBTD_02_seed_demo.sql`. Trước tiên xuất bản sao lưu bằng phpMyAdmin, sau đó chạy `CBTD_04_verify_readonly.sql` trên một bản sao DB. Chỉ chạy migration nếu thực sự phát hiện schema thiếu và đã thử trên DB sao chép.

**Cài đặt demo mới trên DB trống:** chạy `CBTD_01_fresh_install.sql` rồi `CBTD_02_seed_demo.sql`, sau đó kiểm thử đăng nhập và đổi mật khẩu cho toàn bộ tài khoản demo. Không chạy lại seed trên DB đã có người dùng.

**Nâng cấp DB cũ:** chỉ chạy `CBTD_03_migration_structure_safe.sql` trên **bản sao DB** trước. Script chỉ bổ sung các cột/bảng cần thiết trong những schema cũ tương thích; không tự gán lớp, giao bài hay bắt đổi mật khẩu. Khi chính thức nâng cấp, phải sao lưu và xem lại các thay đổi theo version MySQL. Script sử dụng stored procedure và `PREPARE` để kiểm tra sự tồn tại của cột, chạy trong các phiên bản MySQL hỗ trợ cú pháp đó. DDL trong MySQL tự commit nên backup là bắt buộc, không thể dựa vào ROLLBACK toàn bộ migration.

## Các hành động nguy hiểm đã tách khỏi luồng cài đặt

- Không tự chạy `UPDATE users SET must_change_password=1 ...`.
- Không tự giao **mọi bài cho mọi lớp** qua `assignment_classes`.
- Không tự phân công **mọi giáo viên cho mọi lớp** qua `teacher_classes`.
- Không tạo tài khoản MySQL mật khẩu cứng hoặc `GRANT ALL PRIVILEGES`.
- Không âm thầm thêm admin mẫu vào DB hiện có.

## Các giới hạn và công việc riêng

1. `CBTD_03` **không** sửa tất cả biến thể schema cũ, không chỉnh trường `submission_results.status` hay khóa `uq_class`; phải xem schema thực tế trước khi nâng cấp. Các bảng `manual_grades`, `assignment_classes`, `teacher_classes` cần kiểm tra khóa ngoại và engine InnoDB trên bản sao DB.
2. Hai thao tác `CREATE TABLE IF NOT EXISTS` và `CALL ...` không tự đảm bảo cấu trúc bảng cũ đã đúng nếu bảng/cột đã tồn tại nhưng có kiểu khác.
3. SQL demo chỉ để kiểm thử: hash tương ứng mật khẩu `123456`; mật khẩu này yếu. Tài khoản `admin` demo được tạo với `must_change_password=1`. Việc dùng username `admin` để xác định admin gốc là lựa chọn hiện hành của PHP, chưa phải ID/role bất biến.
4. P1-03: cần dời cấu hình bí mật ra khỏi webroot, thay mật khẩu demo và giới hạn quyền DB trước Internet.
5. P2-01 OLE: enum trong SQL đang có `AC, WA, TLE, RE, CE, MLE` — **không có OLE**; chỉ đổi sau khi xác định quy tắc mapping của bộ chấm và UI.
6. P0-05: sandbox chưa được triển khai đầy đủ, tạm hoãn theo quyết định; không mở chạy mã học sinh tùy ý qua Internet.

## Cách kiểm chứng

So sánh danh sách bảng/columns trước và sau trên DB **bản sao**. Kiểm tra `teacher_classes` và `assignment_classes` không tự tăng số dòng khi chạy `CBTD_03`. Thử đăng nhập, giao bài theo lớp, nộp/chấm và xem lịch sử trên hệ thống demo. Chưa có kết quả chạy integration test trên XAMPP từ công cụ này.
