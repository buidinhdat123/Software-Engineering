<?php
// =============================================
// CẤU HÌNH CHẤM BÀI & CHẠY THỬ  (đặt tại: config/judge_config.php)
//
// Đây là NƠI DUY NHẤT cần sửa khi đổi máy hoặc đổi giới hạn. judge/judge.php, student/run_sample.php,
// teacher/assignments.php đều đọc các giá trị ở đây.
// Mọi hằng số dùng  defined(..) || define(..)  nên có thể đặt trước (ví dụ trong test) để ghi đè.
//
// Các thông số gắn với từng bài tập (do giáo viên chọn khi tạo bài):
//   - Thời gian chạy mỗi test : assignments.time_limit   (giây)  -> giá trị mặc định ở dưới
//   - Bộ nhớ tối đa           : assignments.memory_limit (MB)    -> giá trị mặc định ở dưới
// Các giới hạn còn lại (số tiến trình, output, biên dịch...) dùng chung cho mọi bài.
// =============================================

// ---------------------------------------------
// 1. MÁY CHẠY: hệ điều hành và đường dẫn chương trình
// ---------------------------------------------
defined('IS_WINDOWS') || define('IS_WINDOWS', stripos(PHP_OS, 'WIN') === 0);

// Lệnh chạy Python. Nếu "python" không chạy được khi gọi từ Apache thì ghi đường dẫn đầy đủ, ví dụ:
//   'C:\\Python312\\python.exe'      (nhớ nhân đôi dấu \ trong chuỗi PHP)
// Lưu ý Windows: tránh bản Python cài từ Microsoft Store (lệnh "python" chỉ là lối tắt, không chạy được từ Apache)
// và tránh môi trường ảo (venv) nếu có thể, vì chương trình trung gian có thể sinh thêm tiến trình con.
defined('PYTHON_CMD') || define('PYTHON_CMD', IS_WINDOWS ? 'python' : 'python3');

// Lệnh biên dịch C/C++. Nếu "g++" không có trong PATH của Apache thì ghi đường dẫn đầy đủ, ví dụ:
//   'C:\\msys64\\ucrt64\\bin\\g++.exe'  hoặc  'C:\\MinGW\\bin\\g++.exe'
defined('GPP_CMD') || define('GPP_CMD', 'g++');

// Tham số biên dịch. Thêm -static nếu chương trình báo thiếu libstdc++-6.dll / libgcc_s_seh-1.dll khi chạy
// (liên kết tĩnh nên không phụ thuộc DLL của MinGW trong PATH).
defined('CPP_FLAGS') || define('CPP_FLAGS', '-O2 -std=c++17');

// ---------------------------------------------
// 2. SANDBOX (bộ khởi chạy giới hạn tài nguyên): judge/sandbox_run.py
// ---------------------------------------------
// true : mọi chương trình (biên dịch lẫn chạy) đi qua sandbox_run.py, được giới hạn bộ nhớ, số tiến trình, thời gian
//        (Windows: Job Object; Linux: setrlimit). Nên để true.
// false: chạy trực tiếp như trước (chỉ giới hạn thời gian). Dùng để gỡ lỗi khi nghi ngờ sandbox.
defined('JUDGE_USE_SANDBOX') || define('JUDGE_USE_SANDBOX', true);

// Python dùng để chạy sandbox_run.py (thường trùng PYTHON_CMD)
defined('JUDGE_SANDBOX_PYTHON') || define('JUDGE_SANDBOX_PYTHON', PYTHON_CMD);

// Đường dẫn tới bộ khởi chạy
defined('JUDGE_SANDBOX_SCRIPT') || define('JUDGE_SANDBOX_SCRIPT', realpath(__DIR__ . '/../judge') . DIRECTORY_SEPARATOR . 'sandbox_run.py');

// Thư mục tạm chứa bài đang chấm / chạy thử (mỗi lần một thư mục con có tên ngẫu nhiên, xóa sau khi xong)
defined('JUDGE_TMP_DIR') || define('JUDGE_TMP_DIR', __DIR__ . '/../uploads/tmp');

// ---------------------------------------------
// 3. GIỚI HẠN CHƯƠNG TRÌNH CỦA HỌC SINH
// ---------------------------------------------
// -- Thời gian chạy mỗi test (giây): mặc định khi tạo bài, và khoảng giáo viên được phép chọn
defined('JUDGE_DEFAULT_TIME_LIMIT') || define('JUDGE_DEFAULT_TIME_LIMIT', 5);
defined('JUDGE_MIN_TIME_LIMIT')     || define('JUDGE_MIN_TIME_LIMIT', 1);
defined('JUDGE_MAX_TIME_LIMIT')     || define('JUDGE_MAX_TIME_LIMIT', 30);

// -- Bộ nhớ tối đa (MB): mặc định khi tạo bài, và khoảng giáo viên được phép chọn.
//    Python cần ít nhất vài chục MB chỉ để khởi động nên không đặt MIN quá thấp.
defined('JUDGE_DEFAULT_MEMORY_MB') || define('JUDGE_DEFAULT_MEMORY_MB', 256);
defined('JUDGE_MIN_MEMORY_MB')     || define('JUDGE_MIN_MEMORY_MB', 32);
defined('JUDGE_MAX_MEMORY_MB')     || define('JUDGE_MAX_MEMORY_MB', 1024);

// -- Số tiến trình tối đa mà chương trình học sinh được tạo (kể cả chính nó). 1 = không cho tạo tiến trình con
//    (chặn "fork bomb" và việc gọi chương trình khác). Nếu Python của bạn là bản "launcher" tự sinh thêm
//    một tiến trình (thấy bài Python đúng bị báo lỗi hệ thống), tăng lên 2.
defined('JUDGE_MAX_PROCESSES') || define('JUDGE_MAX_PROCESSES', 1);

// -- Output tối đa mỗi test (byte): in nhiều hơn thì dừng chương trình
defined('MAX_OUTPUT_BYTES') || define('MAX_OUTPUT_BYTES', 1048576);   // 1MB

// ---------------------------------------------
// 4. BIÊN DỊCH / KIỂM TRA CÚ PHÁP
// ---------------------------------------------
defined('JUDGE_COMPILE_TIME')       || define('JUDGE_COMPILE_TIME', 30);          // giây cho g++
defined('JUDGE_PYCHECK_TIME')       || define('JUDGE_PYCHECK_TIME', 10);          // giây cho py_compile
defined('JUDGE_COMPILE_MEMORY_MB')  || define('JUDGE_COMPILE_MEMORY_MB', 1024);   // g++ cần nhiều bộ nhớ hơn chương trình chạy
defined('JUDGE_COMPILE_MAX_PROCESSES') || define('JUDGE_COMPILE_MAX_PROCESSES', 16); // g++ sinh cc1plus, as, ld...

// ---------------------------------------------
// 5. MÔI TRƯỜNG CỦA CHƯƠNG TRÌNH HỌC SINH
// ---------------------------------------------
// Chỉ chuyển những biến môi trường này cho chương trình (trước đây chuyển toàn bộ biến của Apache, có thể
// chứa thông tin cấu hình máy chủ). TEMP và TMP luôn được đặt thành thư mục làm việc của bài đang chấm.
defined('JUDGE_ENV_KEEP') || define('JUDGE_ENV_KEEP', serialize([
    'SystemRoot', 'SystemDrive', 'PATH', 'PATHEXT', 'COMSPEC',   // cần để Windows nạp được DLL và chạy lệnh
    'LANG', 'LC_ALL',                                            // Linux
]));

// ---------------------------------------------
// 6. QUY ƯỚC CHUNG CHO CHẠY THỬ (student/run_sample.php)
// ---------------------------------------------
defined('RUN_MAX_SOURCE_BYTES')  || define('RUN_MAX_SOURCE_BYTES', 204800);   // code chạy thử tối đa 200KB (bằng khi nộp bài)
defined('RUN_MAX_INPUT_BYTES')   || define('RUN_MAX_INPUT_BYTES', 4096);      // input TỰ NHẬP tối đa 4KB. Đừng đặt quá lớn: nếu chương trình
                                                                              //   không đọc input mà input lớn hơn bộ đệm ống (pipe) thì bị treo
defined('RUN_MAX_OUTPUT_CHARS')  || define('RUN_MAX_OUTPUT_CHARS', 10000);    // output hiển thị tối đa (ký tự), dài hơn thì cắt
defined('RUN_LIMIT_PER_WINDOW')  || define('RUN_LIMIT_PER_WINDOW', 10);       // mỗi học sinh được chạy thử tối đa bấy nhiêu lần...
defined('RUN_LIMIT_WINDOW_SECS') || define('RUN_LIMIT_WINDOW_SECS', 60);      // ...trong khoảng thời gian này (giây)

// ---------------------------------------------
// HÀM CHUẨN HÓA GIỚI HẠN (dùng chung cho trang tạo bài và engine chấm)
// ---------------------------------------------

/** Đưa thời gian chạy (giây) về khoảng cho phép; giá trị không hợp lệ -> mặc định. */
function judge_clamp_time($v) {
    $v = (int)$v;
    if ($v <= 0) return JUDGE_DEFAULT_TIME_LIMIT;
    return max(JUDGE_MIN_TIME_LIMIT, min(JUDGE_MAX_TIME_LIMIT, $v));
}

/** Đưa giới hạn bộ nhớ (MB) về khoảng cho phép; giá trị không hợp lệ (hoặc bài cũ chưa có) -> mặc định. */
function judge_clamp_memory($v) {
    $v = (int)$v;
    if ($v <= 0) return JUDGE_DEFAULT_MEMORY_MB;
    return max(JUDGE_MIN_MEMORY_MB, min(JUDGE_MAX_MEMORY_MB, $v));
}

/** Danh sách biến môi trường được chuyển cho chương trình học sinh. */
function judge_env_keep() {
    $list = @unserialize(JUDGE_ENV_KEEP);
    return is_array($list) ? $list : [];
}