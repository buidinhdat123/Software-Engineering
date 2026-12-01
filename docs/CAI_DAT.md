# HƯỚNG DẪN CÀI ĐẶT VÀ CẤU HÌNH HỆ THỐNG CHẤM BÀI TỰ ĐỘNG

Tài liệu này hướng dẫn chi tiết các bước thiết lập môi trường, cơ sở dữ liệu và cấu hình phân hệ chấm điểm tự động (Auto-Judge) để hệ thống hoạt động an toàn trên máy chủ cục bộ (XAMPP/Windows) hoặc VPS Linux.

---

## 1. Yêu cầu hệ thống

| Thành phần | Yêu cầu |
| --- | --- |
| Web Server | XAMPP (Apache) hoặc Nginx/PHP-FPM |
| PHP | Phiên bản >= 8.0 |
| Cơ sở dữ liệu | MySQL hoặc MariaDB |
| Môi trường chấm Python | Python >= 3.8, phải được thêm vào biến môi trường `PATH` |
| Môi trường chấm C/C++ | Trình biên dịch `g++` (MinGW-w64 trên Windows hoặc `gcc` trên Linux), phải được thêm vào biến môi trường `PATH` |

---

## 2. Thiết lập cơ sở dữ liệu và bảo mật phân quyền

Để hạn chế rủi ro hệ thống bị tấn công và lộ thông tin đăng nhập quản trị (`root`), hệ thống sử dụng một tài khoản MySQL riêng biệt, chỉ được cấp quyền truy cập vào cơ sở dữ liệu của dự án.

### 2.1. Import cơ sở dữ liệu

1. Mở phpMyAdmin hoặc MySQL Workbench.
2. Tạo cơ sở dữ liệu mới với tên `chamdiem`.
3. Thiết lập collation là `utf8mb4_unicode_ci`.
4. Import tệp `chamdiem.sql` được cung cấp trong mã nguồn.

### 2.2. Tạo tài khoản MySQL riêng biệt

Thực thi đoạn mã SQL sau để tạo tài khoản MySQL dành riêng cho hệ thống chấm bài:

```sql
CREATE USER 'chamdiem_user'@'localhost' IDENTIFIED BY '110405';
GRANT ALL PRIVILEGES ON chamdiem.* TO 'chamdiem_user'@'localhost';
FLUSH PRIVILEGES;
```

> **Lưu ý:** Cấu hình tài khoản cơ sở dữ liệu này đã được đồng bộ trong tệp `config/database.php`.

> **Khuyến nghị bảo mật:** Thay mật khẩu mẫu bằng mật khẩu mạnh, riêng biệt trước khi triển khai trên môi trường thực tế. Chỉ cấp những quyền thực sự cần thiết cho tài khoản ứng dụng.

---

## 3. Cấu hình môi trường thực thi (Sandbox)

Hệ thống chấm điểm sử dụng cơ chế bảo mật nhiều lớp (Multi-layer Security) nhằm cô lập mã nguồn do học sinh nộp, hạn chế nguy cơ chương trình gây ảnh hưởng đến máy chủ.

### 3.1. Lớp bảo vệ 1: Quét mã tĩnh (Static Code Analysis)

Tệp `judge/security_check.py` sử dụng thư viện AST (Abstract Syntax Tree) để phân tích cấu trúc cú pháp mã nguồn Python trước khi thực thi.

**Đối với Python:**

- Chặn thư viện nguy hiểm: `os`, `sys`, `subprocess`, `shutil`, ...
- Chặn các hàm hoặc thành phần nhạy cảm: `open()`, `eval()`, `exec()`, `__import__()`, `__builtins__`, ...

Nếu phát hiện vi phạm, hệ thống từ chối thực thi chương trình và trả về trạng thái lỗi biên dịch (Compile Error - CE).

**Đối với C++:**

Hệ thống sử dụng bộ lọc chuỗi để phát hiện và chặn một số thư viện hoặc lời gọi hàm có khả năng gây mất an toàn, chẳng hạn như:

- `<fstream>`
- `<windows.h>`
- `system()`
- `stdlib.h`

> **Lưu ý:** Quét mã tĩnh chỉ là một lớp phòng vệ, không thể bảo đảm phát hiện mọi hành vi nguy hiểm. Các cơ chế lọc chuỗi cũng có thể bị vượt qua hoặc chặn nhầm mã hợp lệ.

### 3.2. Lớp bảo vệ 2: Giới hạn tài nguyên thực thi (Resource Limits)

Tệp `judge/sandbox_run.py` đóng vai trò là lõi cô lập và quản lý tiến trình thực thi chương trình. Các thông số cấu hình được thiết lập trong tệp `config/judge_config.php`.

**Các thông số Sandbox mặc định:**

| Thông số | Giá trị mặc định | Mục đích |
| --- | --- | --- |
| `JUDGE_DEFAULT_TIME_LIMIT` | 5 giây | Giới hạn thời gian chạy, hạn chế vòng lặp vô hạn (Time Limit Exceeded - TLE) |
| `JUDGE_DEFAULT_MEMORY_MB` | 256 MB | Giới hạn bộ nhớ sử dụng, hạn chế cấp phát bộ nhớ quá mức (Memory Limit Exceeded - MLE) |
| `JUDGE_MAX_PROCESSES` | 1 | Giới hạn số lượng tiến trình, hạn chế việc tạo tiến trình con hoặc tấn công kiểu fork bomb |
| `MAX_OUTPUT_BYTES` | 1 MB | Giới hạn dung lượng dữ liệu đầu ra (stdout), tránh chương trình tạo lượng dữ liệu quá lớn |

**Cơ chế thực thi theo hệ điều hành:**

**Trên Windows:**

- Sử dụng Windows Job Object API (`kernel32.dll`) để quản lý tiến trình.
- Khởi tạo chương trình ở trạng thái tạm dừng bằng cờ `CREATE_SUSPENDED`.
- Gắn tiến trình vào Job Object và thiết lập các giới hạn tài nguyên.
- Cho phép tiến trình tiếp tục thực thi sau khi thiết lập các giới hạn.

**Trên Linux:**

Sử dụng `setrlimit` để thiết lập các giới hạn tài nguyên cấp hệ điều hành, bao gồm:

- `RLIMIT_AS`: Giới hạn không gian địa chỉ bộ nhớ.
- `RLIMIT_CPU`: Giới hạn thời gian sử dụng CPU.
- `RLIMIT_NPROC`: Giới hạn số lượng tiến trình.

> **Lưu ý bảo mật:** Các cơ chế giới hạn tài nguyên cần được kiểm thử trên từng hệ điều hành. `setrlimit` và Job Object không tự động tạo ra một môi trường cô lập hoàn chỉnh. Khi triển khai thực tế, nên kết hợp với tài khoản hệ điều hành có quyền hạn tối thiểu và các cơ chế cô lập bổ sung phù hợp.

---

## 4. Xử lý sự cố thường gặp

### 4.1. Lỗi Compile Error (CE) do không tìm thấy Python hoặc g++

**Nguyên nhân:** Hệ thống không tìm thấy trình thông dịch Python hoặc trình biên dịch C/C++ khi thực thi chương trình.

**Cách khắc phục:**

1. Kiểm tra Python và MinGW-w64 hoặc GCC đã được cài đặt đầy đủ.
2. Thêm đường dẫn đến thư mục cài đặt tương ứng vào biến môi trường `PATH`.
3. Mở terminal và kiểm tra các lệnh sau:

```bash
   python --version
   g++ --version
```

   > Trên một số hệ thống Windows, có thể cần sử dụng lệnh `py --version` để kiểm tra Python.

4. Khởi động lại Apache/XAMPP hoặc dịch vụ PHP-FPM sau khi thay đổi biến môi trường để dịch vụ nhận cấu hình mới.

### 4.2. Lỗi Permission Denied khi nộp bài

**Nguyên nhân:** Tài khoản chạy Web Server không có quyền đọc hoặc ghi cần thiết đối với các thư mục lưu tệp tạm và bộ dữ liệu kiểm thử.

**Cách khắc phục:**

1. Kiểm tra sự tồn tại của các thư mục:
   - `uploads/tmp/`
   - `uploads/testcases/`
2. Cấp quyền đọc/ghi phù hợp cho tài khoản chạy Web Server đối với những thư mục cần thiết.
3. Kiểm tra quyền truy cập của các thư mục cha và quyền sở hữu tệp trên Linux.
4. Trên Windows, kiểm tra quyền truy cập của tài khoản chạy Apache trong phần **Security** của thư mục.

> **Lưu ý:** Chỉ cấp quyền tối thiểu cần thiết. Không nên cấp quyền ghi cho tất cả người dùng hoặc sử dụng quyền truy cập quá rộng trên máy chủ triển khai thực tế.

---

## 5. Tổng kết

Để hệ thống chấm bài tự động hoạt động ổn định và an toàn, cần bảo đảm các điều kiện sau:

- [ ] Cài đặt đầy đủ PHP, MySQL/MariaDB, Python và trình biên dịch C/C++.
- [ ] Tạo cơ sở dữ liệu `chamdiem` và import dữ liệu từ `chamdiem.sql`.
- [ ] Tạo tài khoản MySQL riêng cho ứng dụng và cấu hình kết nối trong `config/database.php`.
- [ ] Kiểm tra các thông số giới hạn tài nguyên trong `config/judge_config.php`.
- [ ] Kiểm thử cơ chế quét mã và cô lập tiến trình trên hệ điều hành triển khai.
- [ ] Cấp quyền phù hợp cho các thư mục lưu tệp tạm và bộ dữ liệu kiểm thử.
- [ ] Thay mật khẩu mẫu và rà soát các biện pháp bảo mật trước khi đưa hệ thống vào sử dụng thực tế.