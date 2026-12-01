<?php
// =============================================
// CHẠY THỬ CODE (học sinh) - endpoint trả về JSON, KHÔNG ghi CSDL, KHÔNG trừ lượt nộp
// Đặt tại: /chamdiem/student/run_sample.php
//
// Gửi POST (FormData) gồm:
//   csrf           token CSRF (lấy từ csrf_field() của form nộp bài)
//   assignment_id  mã bài tập
//   source_code    code cần chạy thử
//   mode           "sample" (chạy với một sample được phép xem) hoặc "custom" (input tự nhập)
//   testcase_id    mã sample           (chỉ khi mode=sample)
//   input          input tự nhập       (chỉ khi mode=custom)
//
// Trả về JSON:
//   { ok: true,  status: OK|CE|RE|TLE, output, error, truncated, ms, remaining,
//     expected, verdict }                 <- expected + verdict (AC|WA) chỉ có khi mode=sample
//   { ok: false, message, retry_after? }  <- lỗi (kèm mã HTTP: 400/401/403/404/405/413/419/429/500)
//
// Các giới hạn (số lần/phút, kích thước...) nằm ở khối cấu hình đầu file judge/judge.php
// =============================================
require_once __DIR__ . '/../includes/auth.php';   // session + $pdo
require_once __DIR__ . '/../judge/judge.php';

// Thời gian tối đa một lần chạy được coi là "đang chạy" (giây). Quá thời gian này mà chưa
// báo xong (ví dụ máy chủ bị ngắt giữa chừng) thì cho phép chạy lại, tránh bị kẹt mãi.
const RUN_BUSY_MAX_SECS = 120;

/** Trả JSON rồi dừng. */
function json_out($http, array $data) {
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function fail($http, $message, array $extra = []) {
    json_out($http, ['ok' => false, 'message' => $message] + $extra);
}

// ---------------------------------------------
// Giới hạn tần suất theo TỪNG HỌC SINH (lưu ở file, không phụ thuộc phiên đăng nhập
// nên đăng nhập lại / mở nhiều trình duyệt cũng không lách được)
//   - tối đa RUN_LIMIT_PER_WINDOW lần trong RUN_LIMIT_WINDOW_SECS giây
//   - mỗi lúc chỉ chạy một lần
// ---------------------------------------------
function rl_path($uid) {
    $dir = __DIR__ . '/../uploads/tmp/ratelimit';
    if (!is_dir($dir)) @mkdir($dir, 0777, true);
    return $dir . '/u' . (int)$uid . '.json';
}

/** Mở file trạng thái, khóa, chạy $fn(&$state), ghi lại. Trả về kết quả của $fn (null nếu không mở được file). */
function rl_update($uid, callable $fn) {
    $fh = @fopen(rl_path($uid), 'c+');
    if (!$fh) return null;
    flock($fh, LOCK_EX);
    $st = json_decode((string)stream_get_contents($fh), true);
    if (!is_array($st)) $st = [];
    $st += ['log' => [], 'busy' => 0];

    $ret = $fn($st);

    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($st));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $ret;
}

/** Xin phép chạy. Trả về ['ok'=>true,'remaining'=>n] hoặc ['ok'=>false,'reason'=>'busy'|'limit','retry'=>giây]. */
function rl_acquire($uid) {
    return rl_update($uid, function (array &$st) {
        $now = time();
        $st['log'] = array_values(array_filter($st['log'], fn($t) => $t > $now - RUN_LIMIT_WINDOW_SECS));

        if ($st['busy'] && $now - $st['busy'] < RUN_BUSY_MAX_SECS) {
            return ['ok' => false, 'reason' => 'busy', 'retry' => 3];
        }
        if (count($st['log']) >= RUN_LIMIT_PER_WINDOW) {
            $retry = min($st['log']) + RUN_LIMIT_WINDOW_SECS - $now;
            return ['ok' => false, 'reason' => 'limit', 'retry' => max(1, $retry)];
        }
        $st['log'][] = $now;
        $st['busy']  = $now;
        return ['ok' => true, 'remaining' => RUN_LIMIT_PER_WINDOW - count($st['log'])];
    });
}

/** Báo đã chạy xong (cho phép lần chạy tiếp theo). */
function rl_release($uid) {
    rl_update($uid, function (array &$st) { $st['busy'] = 0; return true; });
}

/** Đọc file test (input/output của sample); chỉ đọc file nằm trong uploads/testcases/. Trả về null nếu lỗi. */
function doc_file_test($rel) {
    $root = realpath(__DIR__ . '/..');
    $dir  = realpath($root . '/uploads/testcases');
    $path = $rel !== '' ? realpath($root . '/' . $rel) : false;
    if (!$dir || !$path || strpos($path, $dir . DIRECTORY_SEPARATOR) !== 0 || !is_file($path)) return null;
    return (string)file_get_contents($path);
}

// ---------------------------------------------
// 1. Kiểm tra phương thức, đăng nhập, vai trò, CSRF
// ---------------------------------------------
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    fail(405, 'Chỉ chấp nhận phương thức POST.');
}
if (empty($_SESSION['user_id'])) {
    fail(401, 'Phiên đăng nhập đã hết, hãy tải lại trang và đăng nhập lại.');
}
// P1-06: Không tin vai trò/trạng thái lưu trong session cũ.
// auth.php đã có tai_khoan(): đọc is_active, role từ CSDL theo user_id.
$tk = tai_khoan();
if (!$tk || (int)$tk['is_active'] !== 1) {
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            $params['secure'], $params['httponly']);
    }
    session_destroy();
    fail(401, 'Tài khoản không còn hiệu lực. Vui lòng đăng nhập lại hoặc liên hệ quản trị viên.');
}
// Endpoint JSON không gọi require_login() vì hàm đó trả redirect HTML.
// Phải kiểm tra phiên bị thu hồi ngay tại đây, trước khi nhả khóa session.
if (!phien_hop_le_voi_mat_khau($tk)) {
    huy_phien_dang_nhap();
    fail(401, 'Phiên đăng nhập đã hết hiệu lực. Vui lòng đăng nhập lại.');
}
if ($tk['role'] !== 'student') {
    fail(403, 'Chỉ học sinh mới dùng được chức năng này.');
}
if ((int)$tk['must_change_password'] === 1) {
    fail(403, 'Bạn cần đổi mật khẩu trước khi tiếp tục.');
}
if (!(isset($_POST['csrf'], $_SESSION['csrf']) && hash_equals($_SESSION['csrf'], (string)$_POST['csrf']))) {
    fail(419, 'Phiên làm việc không hợp lệ, hãy tải lại trang và thử lại.');
}

$uid = (int)$_SESSION['user_id'];
session_write_close();   // thả khóa phiên: lần chạy chậm không làm đứng các trang khác của em

// ---------------------------------------------
// 2. Kiểm tra bài tập
// ---------------------------------------------
$aid = (int)($_POST['assignment_id'] ?? 0);
$stmt = $pdo->prepare("SELECT * FROM assignments WHERE id=?");
$stmt->execute([$aid]);
$asg = $stmt->fetch();
if (!$asg) fail(404, 'Bài tập không tồn tại.');

// Bài phải được giao cho lớp hiện tại của học sinh này (hàm dùng chung trong includes/auth.php)
if (!hoc_sinh_duoc_giao_bai($pdo, $aid, $uid)) fail(403, 'Bài tập này không được giao cho lớp của bạn.');

if ($asg['is_locked'] || time() > strtotime($asg['deadline'])) {
    fail(403, 'Bài tập đã đóng, không thể chạy thử.');
}
if ($asg['grading_mode'] !== 'auto' || !in_array($asg['language'], ['python', 'cpp'], true)) {
    fail(400, 'Bài này không hỗ trợ chạy thử.');
}

// ---------------------------------------------
// 3. Kiểm tra code và input
// ---------------------------------------------
$source = (string)($_POST['source_code'] ?? '');
$source = mb_convert_encoding($source, 'UTF-8', 'UTF-8');   // loại byte lỗi mã hóa
if (trim($source) === '') fail(400, 'Bạn chưa nhập code để chạy thử.');
if (strlen($source) > RUN_MAX_SOURCE_BYTES) {
    fail(413, 'Code quá lớn (tối đa ' . (int)(RUN_MAX_SOURCE_BYTES / 1024) . 'KB).');
}

$mode = ($_POST['mode'] ?? 'custom') === 'sample' ? 'sample' : 'custom';
$expected = null;
if ($mode === 'sample') {
    // Chỉ chạy được sample CÓ is_visible=1 và thuộc đúng bài này (tránh lộ test ẩn)
    $stmt = $pdo->prepare("SELECT * FROM testcases WHERE id=? AND assignment_id=? AND is_visible=1");
    $stmt->execute([(int)($_POST['testcase_id'] ?? 0), $aid]);
    $tc = $stmt->fetch();
    if (!$tc) fail(404, 'Không tìm thấy sample này.');

    $input    = doc_file_test($tc['input_file']);
    $expected = doc_file_test($tc['output_file']);
    if ($input === null || $expected === null) fail(500, 'Không đọc được file sample, hãy báo giáo viên.');
} else {
    $input = str_replace("\r\n", "\n", (string)($_POST['input'] ?? ''));
    $input = mb_convert_encoding($input, 'UTF-8', 'UTF-8');
    if (strlen($input) > RUN_MAX_INPUT_BYTES) {
        fail(400, 'Input quá dài (tối đa ' . RUN_MAX_INPUT_BYTES . ' byte).');
    }
}

// ---------------------------------------------
// 4. Giới hạn tần suất, rồi chạy
// ---------------------------------------------
$lock = rl_acquire($uid);
if ($lock === null) fail(500, 'Không kiểm tra được giới hạn chạy thử, hãy báo giáo viên.');
if (!$lock['ok']) {
    $msg = $lock['reason'] === 'busy'
        ? 'Lần chạy thử trước vẫn đang chạy, hãy đợi nó xong.'
        : 'Bạn chạy thử quá nhiều lần. Hãy đợi ' . $lock['retry'] . ' giây rồi thử lại.';
    fail(429, $msg, ['retry_after' => $lock['retry']]);
}

ignore_user_abort(true);   // đóng trình duyệt giữa chừng vẫn phải dọn dẹp và nhả khóa
try {
    $run = judge_run_once($asg['language'], $source, $input, max(1, (int)$asg['time_limit']), $uid);
} catch (Throwable $e) {
    rl_release($uid);
    fail(500, 'Chạy thử gặp lỗi, vui lòng thử lại.');
}
rl_release($uid);

// ---------------------------------------------
// 5. Trả kết quả
// ---------------------------------------------
$res = [
    'ok'        => true,
    'status'    => $run['status'],
    'output'    => $run['output'],
    'error'     => $run['error'],
    'truncated' => $run['truncated'],
    'ms'        => $run['ms'],
    'remaining' => $lock['remaining'],
];

if ($mode === 'sample') {
    $expected_show = mb_scrub($expected, 'UTF-8');
    $res['expected'] = mb_substr($expected_show, 0, RUN_MAX_OUTPUT_CHARS);
    $res['verdict']  = null;
    if ($run['status'] === 'OK') {
        if (!$run['truncated']) {
            $res['verdict'] = outputs_match($run['output'], $expected_show) ? 'AC' : 'WA';
        } else {
            // output bị cắt: nếu đáp án ngắn hơn giới hạn thì chắc chắn sai, còn lại không kết luận được
            $res['verdict'] = mb_strlen($expected_show) > RUN_MAX_OUTPUT_CHARS ? null : 'WA';
        }
    }
}

json_out(200, $res);