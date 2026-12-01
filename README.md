# CBTĐ — Hệ thống Nộp bài & Chấm điểm Tự động (Môn Tin học)

Hệ thống web hỗ trợ giáo viên và học sinh trong việc **giao bài tập, nộp mã nguồn trực tuyến, chạy thử, chấm điểm tự động (Python, C/C++) và chấm tay kèm xem trước an toàn (HTML, CSS)**.

Dự án được xây dựng bằng **PHP (PDO + MySQL)** kết hợp bộ khởi chạy giới hạn tài nguyên bằng **Python**, hướng đến việc triển khai gọn nhẹ trên môi trường phòng máy hoặc XAMPP localhost.

---

## Mục lục

1. [Tính năng chính](#1-tính-năng-chính)
2. [Phân quyền hệ thống](#2-phân-quyền-hệ-thống)
3. [Công nghệ sử dụng](#3-công-nghệ-sử-dụng)
4. [Cấu trúc thư mục](#4-cấu-trúc-thư-mục)
5. [Cơ sở dữ liệu](#5-cơ-sở-dữ-liệu)
6. [Hướng dẫn cài đặt & chạy dự án](#6-hướng-dẫn-cài-đặt--chạy-dự-án)
7. [Tài khoản demo](#7-tài-khoản-demo)
8. [Kiểm thử (Testing)](#8-kiểm-thử-testing)
9. [Cơ chế bảo mật & Giới hạn hiện tại](#9-cơ-chế-bảo-mật--giới-hạn-hiện-tại)

---

## 1. Tính năng chính

### Dành cho Học sinh
- **Tổng quan bài tập:** Theo dõi số bài đã nộp, bài sắp đến hạn (đổi màu cảnh báo theo mức độ khẩn cấp) và các bài quá hạn.
- **Trình soạn thảo code tích hợp:** Hỗ trợ viết code trực tiếp bằng **CodeMirror** (tô màu cú pháp Python, C/C++, HTML, CSS, tự động đóng ngoặc) hoặc tải lên tệp nguồn (tối đa 200 KB).
- **Đề bài trực quan:** Hỗ trợ định dạng **Markdown** (được làm sạch bằng DOMPurify) và công thức toán học **LaTeX (KaTeX)**.
- **Chạy thử không tốn lượt nộp (Python / C++):** Chạy thử code với Sample Test hoặc Input tự nhập (giới hạn tần suất 10 lần / 60 giây cho mỗi học sinh).
- **Xem trước trực tiếp (HTML / CSS):** Tự động cập nhật kết quả hiển thị ngay khi gõ code trong khung `<iframe>` cách ly an toàn; bài CSS tự động áp lên trang HTML mẫu của giáo viên.
- **Lịch sử nộp bài:** Giới hạn số lượt nộp theo cấu hình bài tập; lưu lại mã nguồn, điểm số và nhận xét của các lần nộp trước.

### Dành cho Giáo viên
- **Quản lý lớp học & học sinh:** Tạo/sửa/xóa lớp theo năm học; thêm/sửa/reset mật khẩu học sinh; hỗ trợ **Import danh sách học sinh hàng loạt từ file CSV** (tự nhận dấu phân cách `,`, `;`, tab và tùy chọn tự tạo lớp mới).
- **Quản lý bài tập:** Tạo bài chấm tự động (`python`, `cpp`) hoặc chấm tay (`html`, `css`); soạn đề bài kèm xem trước Markdown/LaTeX thời gian thực; cấu hình hạn nộp, giới hạn thời gian chạy (1–30s), bộ nhớ (32–1024 MB), số lần nộp tối đa và chọn lớp được giao bài.
- **Quản lý Test case:** Thêm từng cặp `.inp`/`.out` hoặc **nhập hàng loạt từ tệp `.zip`** (tối đa 100 cặp/lần); phân loại nhãn (`Sample`, `Normal`, `Corner`, `Boundary`, `Subtask 1–3`) và quyền hiển thị cho học sinh.
- **Chấm bài & Quản lý bài nộp:**
  - Chấm tự động theo test case với các trạng thái: `AC`, `WA`, `TLE`, `MLE`, `RE`, `CE`, `OLE`.
  - Hỗ trợ **Chấm lại** từng bài hoặc **Chấm lại hàng loạt** sau khi cập nhật test case.
  - Chấm tay / ghi đè điểm (override) kèm nhận xét; hỗ trợ luồng chấm liền tay (**"Lưu & bài kế tiếp"**) và bộ lọc bài chưa chấm cho bài HTML/CSS.
  - Xem code học sinh có tô màu cú pháp (Highlight.js), sao chép nhanh và xem lại toàn bộ các lần nộp cũ.
- **Báo cáo & Xuất bảng điểm:** Tự động quy đổi điểm về **thang 10**, vẽ biểu đồ cột điểm trung bình theo bài tập (Chart.js), lọc theo lớp và xuất bảng điểm chuẩn **Microsoft Excel (`.xlsx`)** hoặc **CSV (`.csv`)**.

---

## 2. Phân quyền hệ thống

Hệ thống kiểm tra quyền trực tiếp từ cơ sở dữ liệu ở mỗi lượt truy cập (không lưu cứng vào session):

| Vai trò | Phạm vi & Quyền hạn |
| :--- | :--- |
| **Quản trị viên gốc (`admin`)** | Toàn quyền trên hệ thống: quản lý tài khoản giáo viên, cấp/thu hồi quyền quản trị, vô hiệu hóa/kích hoạt tài khoản, phân công lớp, xem và thao tác mọi lớp, bài tập và học sinh. |
| **Quản trị viên ủy quyền** | Được xem toàn bộ lớp học, bài tập, học sinh, giáo viên và báo cáo thống kê; chỉ được chỉnh sửa dữ liệu và chấm điểm trong phạm vi các lớp được phân công. |
| **Giáo viên** | Chỉ xem và quản lý các lớp được phân công, học sinh thuộc các lớp đó và các bài tập do chính mình tạo. |
| **Học sinh** | Chỉ xem, chạy thử và nộp các bài tập được giao cho lớp hiện tại của mình; chỉ xem được kết quả và lịch sử của bản thân. |

---

## 3. Công nghệ sử dụng

- **Backend:** PHP 8.2+ (PDO MySQL), Python 3 (sandbox thực thi & kiểm tra AST), `g++` (`-O2 -std=c++17`).
- **Cơ sở dữ liệu:** MySQL / MariaDB (`utf8mb4_unicode_ci`).
- **Frontend:**
  - Bootstrap 5.3.3 & Bootstrap Icons 1.11.3
  - Hệ thống giao diện tùy chỉnh (`assets/css/style.css`) sử dụng cặp font **IBM Plex Sans** & **IBM Plex Mono**
  - **CodeMirror 5.65.16** (soạn thảo code), **Highlight.js 11.9.0** (hiển thị code bài nộp)
  - **Marked.js** + **DOMPurify 3.2.6** + **KaTeX 0.16.9** (hiển thị đề bài Markdown & toán học)
  - **Chart.js 4.4.3** (biểu đồ thống kê)
- **Kiểm thử:** PHPUnit 11.5 (quản lý qua Composer).

---

## 4. Cấu trúc thư mục

```text
chamdiem/
├── assets/
│   └── css/
│       └── style.css                # Giao diện dùng chung toàn hệ thống
├── config/
│   ├── database.php                 # Cấu hình kết nối MySQL & múi giờ
│   └── judge_config.php             # Cấu hình đường dẫn Python/g++ và giới hạn chấm bài
├── docs/
│   └── CAI_DAT.md                   # Tài liệu cài đặt chi tiết
├── includes/
│   ├── auth.php                     # Xác thực, CSRF, phiên đăng nhập và phân quyền
│   ├── header.php                   # Phần đầu trang (nạp font, CSS)
│   ├── sidebar.php                  # Thanh điều hướng theo vai trò & thanh tiêu đề
│   ├── footer.php                   # Phần cuối trang (Bootstrap JS)
│   └── preview.php                  # Tạo iframe sandbox & CSP xem trước HTML/CSS
├── judge/
│   ├── judge.php                    # Engine chấm bài tự động & chạy thử
│   ├── sandbox_run.py               # Bộ khởi chạy giới hạn tài nguyên (Job Object / setrlimit)
│   ├── security_check.py            # Kiểm tra tĩnh AST chặn thư viện/hàm cấm trong Python
│   └── utils.php                    # Hàm so sánh output, ẩn đường dẫn, tóm tắt kết quả
├── SQL/
│   ├── CBTD_CO_SO_DU_LIEU_TONG_HOP.sql   # Cài mới CSDL + dữ liệu demo (khuyên dùng)
│   ├── CBTD_01_fresh_install.sql         # Chỉ cấu trúc 10 bảng (bản gốc)
│   ├── CBTD_P2-01_fresh_install.sql      # Chỉ cấu trúc 10 bảng (đã gồm trạng thái OLE)
│   ├── CBTD_02_seed_demo.sql             # Dữ liệu mẫu tối thiểu
│   ├── CBTD_03_migration_structure_safe.sql # Nâng cấp cấu trúc cho CSDL cũ
│   ├── CBTD_04_verify_readonly.sql       # Kiểm tra CSDL (chỉ đọc)
│   └── CBTD_SQL_README.md                # Hướng dẫn sử dụng các file SQL
├── student/
│   ├── dashboard.php                # Trang chủ học sinh
│   ├── assignments.php              # Danh sách bài tập được giao
│   ├── view_assignment.php          # Xem đề, viết code, chạy thử, nộp bài, lịch sử
│   ├── run_sample.php               # API JSON chạy thử code (không tốn lượt)
│   └── results.php                  # Bảng kết quả & nhận xét của giáo viên
├── teacher/
│   ├── dashboard.php                # Trang chủ giáo viên (tổng quan & việc cần làm)
│   ├── classes.php                  # Quản lý lớp học & giao bài đang mở
│   ├── students.php                 # Quản lý học sinh
│   ├── import.php                   # Import danh sách học sinh từ CSV
│   ├── assignments.php              # Quản lý bài tập (Markdown/KaTeX + HTML mẫu)
│   ├── testcases.php                # Quản lý test case (lẻ & import ZIP)
│   ├── submissions.php              # Tổng hợp bài nộp theo bài tập
│   ├── assignment_submissions.php   # Chi tiết bài nộp của một bài tập & chấm lại hàng loạt
│   ├── view_submission.php          # Xem code, chấm tay, override, lịch sử nộp
│   ├── reports.php                  # Báo cáo thống kê & biểu đồ điểm
│   ├── export_grades.php            # Xuất bảng điểm .xlsx và .csv
│   └── teachers.php                 # Quản lý giáo viên & phân công lớp (Admin)
├── tests/
│   ├── JudgeConfigTest.php          # Unit test chuẩn hóa giới hạn thời gian/bộ nhớ
│   └── UtilsTest.php                # Unit test so sánh output, ẩn đường dẫn, tóm tắt
├── uploads/
│   ├── .htaccess                    # Chặn truy cập trực tiếp vào thư mục uploads
│   ├── submissions/                 # Lưu file nộp cũ (nếu có)
│   ├── testcases/                   # Lưu file .inp / .out của bài tập
│   └── tmp/                         # Thư mục tạm cho bộ chấm & rate limit
├── index.php                        # Điều hướng tự động theo vai trò
├── login.php                        # Trang đăng nhập (có chống brute-force)
├── logout.php                       # Đăng xuất & hủy cookie phiên
├── change_password.php              # Đổi mật khẩu (bắt buộc ở lần đầu / tự nguyện)
├── composer.json                    # Khai báo PHPUnit
└── phpunit.xml                      # Cấu hình PHPUnit
```

---

## 5. Cơ sở dữ liệu

CSDL tên `chamdiem` gồm **10 bảng** (InnoDB, `utf8mb4_unicode_ci`):

1. `classes` — Danh sách lớp học theo năm học.
2. `users` — Tài khoản giáo viên, quản trị viên và học sinh.
3. `assignments` — Thông tin bài tập, ngôn ngữ, chế độ chấm, hạn nộp, giới hạn tài nguyên và trang HTML mẫu.
4. `testcases` — Danh sách cặp file input/output, nhãn, điểm và trạng thái hiển thị sample.
5. `submissions` — Bài nộp mới nhất của từng học sinh theo bài tập (kèm số lần đã nộp).
6. `submission_results` — Kết quả chấm từng test case (`AC`, `WA`, `TLE`, `RE`, `CE`, `MLE`, `OLE`).
7. `manual_grades` — Điểm chấm tay (bài HTML/CSS) hoặc điểm giáo viên ghi đè (override).
8. `assignment_classes` — Bảng trung gian giao bài tập cho từng lớp.
9. `submission_history` — Lưu lại mã nguồn, điểm số và nhận xét của tất cả các lần nộp.
10. `teacher_classes` — Phân công lớp học phụ trách cho từng giáo viên.

---

## 6. Hướng dẫn cài đặt & chạy dự án

### Bước 1: Yêu cầu môi trường
- **XAMPP** (Apache, MySQL/MariaDB, **PHP >= 8.2**).
- **Python 3** (đã thêm vào biến môi trường `PATH`; trên Windows nên dùng bản cài đặt chính thức từ python.org, tránh bản Microsoft Store).
- **g++** (MinGW-w64 / MSYS2 trên Windows hoặc `build-essential` trên Linux) nếu chấm bài C/C++.
- Bật extension **`zip`** trong `php.ini` của XAMPP (bỏ dấu `;` trước dòng `extension=zip` rồi khởi động lại Apache) để dùng tính năng xuất Excel `.xlsx` và nhập test case `.zip`.

### Bước 2: Tải mã nguồn về thư mục webroot
Mở Terminal tại thư mục `htdocs` của XAMPP (ví dụ `D:\Xampp\htdocs\`) và chạy:

```bash
git clone [https://github.com/buidinhdat123/Software-Engineering.git](https://github.com/buidinhdat123/Software-Engineering.git) chamdiem
```

> **Lưu ý:** Hệ thống đang đặt hằng số `BASE_URL = '/chamdiem'` trong `includes/auth.php`, nên hãy giữ đúng tên thư mục là `chamdiem`.

### Bước 3: Khởi tạo cơ sở dữ liệu
1. Khởi động **Apache** và **MySQL** trong XAMPP Control Panel.
2. Mở **phpMyAdmin** tại `http://localhost/phpmyadmin`.
3. Chọn tab **Import** và nạp tệp `SQL/CBTD_CO_SO_DU_LIEU_TONG_HOP.sql` để tạo mới toàn bộ 10 bảng cùng dữ liệu mẫu tối thiểu.
   *(Nếu bạn đang nâng cấp từ phiên bản CSDL cũ, đọc kỹ hướng dẫn trong `SQL/CBTD_SQL_README.md` và không import file cài mới).*

### Bước 4: Cấu hình kết nối & bộ chấm
- Mở `config/database.php` và chỉnh thông tin `DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` cho khớp với MySQL trên máy bạn (trên XAMPP mặc định thường là `DB_USER = 'root'`, `DB_PASS = ''`, hoặc tạo user `chamdiem_user` theo câu lệnh cuối file `chamdiem.sql`).
- Mở `config/judge_config.php` nếu cần chỉ định đường dẫn tuyệt đối cho `PYTHON_CMD` hoặc `GPP_CMD`.

### Bước 5: Truy cập hệ thống
Mở trình duyệt và truy cập:
```text
http://localhost/chamdiem
```

---

## 7. Tài khoản demo

Dữ liệu mẫu trong `SQL/CBTD_CO_SO_DU_LIEU_TONG_HOP.sql` tạo sẵn 2 lớp (`10A1`, `10A2` năm học `2026-2027`) và 3 tài khoản (mật khẩu mặc định đều là **`123456`**, bắt buộc đổi mật khẩu ở lần đăng nhập đầu tiên):

| Tên đăng nhập | Mật khẩu | Vai trò | Ghi chú |
| :--- | :--- | :--- | :--- |
| `admin` | `123456` | Quản trị viên gốc | Toàn quyền quản trị hệ thống |
| `giaovien` | `123456` | Giáo viên | Phụ trách lớp `10A1`, `10A2` |
| `hs001` | `123456` | Học sinh | Thuộc lớp `10A1` |

---

## 8. Kiểm thử (Testing)

### Kiểm tra bộ khởi chạy sandbox
Chạy tự kiểm tra 6 kịch bản (chạy bình thường, vòng lặp vô hạn TLE, tràn RAM MLE, lỗi runtime RE, chặn tạo tiến trình con, tràn output OLE):

```bash
python judge/sandbox_run.py --selftest
```

### Chạy Unit Test PHPUnit
Cài đặt thư viện dev bằng Composer rồi chạy bộ test trong `tests/`:

```bash
composer install
vendor/bin/phpunit
```

---

## 9. Cơ chế bảo mật & Giới hạn hiện tại

### Đã áp dụng
- **Xác thực & Phiên:** Mật khẩu băm bằng `password_hash()`, chống session fixation (`session_regenerate_id`), cookie `HttpOnly` + `SameSite=Lax`, thu hồi phiên cũ bằng `password_fingerprint` khi đổi/reset mật khẩu, tạm khóa đăng nhập 60 giây sau 5 lần nhập sai liên tiếp.
- **Chống CSRF & XSS:** Mọi form POST đều kiểm tra token CSRF (`csrf_field()` / `csrf_verify()`); dữ liệu hiển thị được escape bằng `htmlspecialchars()`; Markdown đề bài được lọc bằng DOMPurify.
- **Xem trước HTML/CSS an toàn:** Chạy trong `<iframe sandbox="">` kèm `Content-Security-Policy` chặn JavaScript, form và mọi tài nguyên tải từ bên ngoài.
- **Bảo vệ file test & Xuất file:** Chặn truy cập trực tiếp thư mục `uploads/` bằng `.htaccess`; kiểm tra cấu trúc và chống path traversal / zip bomb khi nhập file ZIP; chặn CSV Formula Injection khi xuất bảng điểm.

### Lưu ý khi triển khai thực tế
- `judge/sandbox_run.py` hiện thực hiện **giới hạn tài nguyên** (CPU/thời gian, RAM, số tiến trình, dung lượng output), **chưa phải cô lập hệ điều hành hoàn toàn** như container Docker. Chương trình học sinh vẫn chạy dưới quyền người dùng của Apache.
- Do đó, dự án phù hợp để trình diễn đồ án hoặc chạy trong mạng LAN phòng máy nội bộ; **không nên mở công khai trực tiếp lên Internet** nếu chưa bọc thêm Docker hoặc tách tài khoản hệ điều hành ít quyền và đổi toàn bộ mật khẩu mặc định.
