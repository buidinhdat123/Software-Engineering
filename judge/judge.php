<?php
// =============================================
// ENGINE CHẤM ĐIỂM TỰ ĐỘNG (Module 4)
// - Hỗ trợ Python/C++
// - Giới hạn tài nguyên qua sandbox_run.py
// - Chấm bài theo test case
// - Chạy thử không ghi điểm vào CSDL
// =============================================

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../config/judge_config.php';
require_once __DIR__ . '/utils.php';

defined('IS_WINDOWS') || define('IS_WINDOWS', stripos(PHP_OS, 'WIN') === 0);
if (!defined('PYTHON_CMD')) {
    define('PYTHON_CMD', IS_WINDOWS ? 'python' : 'python3');
}
defined('MAX_OUTPUT_BYTES') || define('MAX_OUTPUT_BYTES', 1048576);

defined('RUN_MAX_SOURCE_BYTES') || define('RUN_MAX_SOURCE_BYTES', 204800);
defined('RUN_MAX_INPUT_BYTES') || define('RUN_MAX_INPUT_BYTES', 4096);
defined('RUN_MAX_OUTPUT_CHARS') || define('RUN_MAX_OUTPUT_CHARS', 10000);
defined('RUN_LIMIT_PER_WINDOW') || define('RUN_LIMIT_PER_WINDOW', 10);
defined('RUN_LIMIT_WINDOW_SECS') || define('RUN_LIMIT_WINDOW_SECS', 60);

/**
 * Diệt tiến trình và các tiến trình con.
 */
function kill_process_tree($process) {
    $pid = (int)proc_get_status($process)['pid'];

    if (IS_WINDOWS) {
        exec("taskkill /F /T /PID $pid 2>&1");
    }

    proc_terminate($process, 9);
}


/**
 * Xóa thư mục làm việc tạm sau khi chạy/chấm bài.
 *
 * Trên Windows, tiến trình vừa kết thúc đôi khi vẫn
 * giữ handle khiến rmdir() tạm thời thất bại.
 *
 * Thử lại tối đa 10 lần, cách nhau 100ms.
 * Không đưa cảnh báo PHP vào JSON của API.
 * Nếu vẫn thất bại thì ghi error_log để kiểm tra.
 */
function rrmdir($dir) {
    if (!is_dir($dir)) return;

    $maxAttempts = 10;

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        clearstatcache(true, $dir);

        if (!is_dir($dir)) return;

        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator(
                    $dir,
                    FilesystemIterator::SKIP_DOTS
                ),
                RecursiveIteratorIterator::CHILD_FIRST
            );

            foreach ($it as $item) {
                $path = $item->getPathname();

                if ($item->isDir() && !$item->isLink()) {
                    @rmdir($path);
                } else {
                    @unlink($path);
                }
            }
        } catch (UnexpectedValueException $e) {
            // Thư mục có thể đang bị khóa hoặc thay đổi.
            // Thử lại ở vòng tiếp theo.
        }

        if (@rmdir($dir) || !is_dir($dir)) {
            return;
        }

        usleep(100000);
    }

    error_log(
        'CBTD: Khong the xoa thu muc tam sau 10 lan thu: ' . $dir
    );
}

// an_duong_dan(), judge_tom_tat() và outputs_match()
// được định nghĩa duy nhất trong utils.php.

/**
 * Chạy tiến trình với thời gian tối đa cho phép.
 *
 * Hỗ trợ argv array để không ghép lệnh shell.
 */
function run_with_timeout($cmd, $workdir, $input, $timeout) {
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w']
    ];

    $env = array_merge(
        getenv(),
        ['PYTHONIOENCODING' => 'utf-8']
    );

    $command = is_array($cmd)
        ? $cmd
        : (IS_WINDOWS ? $cmd : 'exec ' . $cmd);

    $process = proc_open(
        $command,
        $descriptors,
        $pipes,
        $workdir,
        $env
    );

    if (!is_resource($process)) {
        return [
            'ok' => false,
            'tle' => false,
            'output' => '',
            'stderr' => 'Không thể khởi tạo tiến trình',
            'exit_code' => -1
        ];
    }

    fwrite($pipes[0], $input);
    fclose($pipes[0]);

    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $output = '';
    $stderr = '';
    $exit_code = null;
    $tle = false;
    $start = microtime(true);

    while (true) {
        $output .= (string)stream_get_contents($pipes[1]);
        $stderr .= (string)stream_get_contents($pipes[2]);

        $status = proc_get_status($process);

        if (!$status['running']) {
            $exit_code = $status['exitcode'];

            $output .= (string)stream_get_contents($pipes[1]);
            $stderr .= (string)stream_get_contents($pipes[2]);
            break;
        }

        if (strlen($output) > MAX_OUTPUT_BYTES) {
            kill_process_tree($process);
            $stderr .= "\nOutput vượt quá giới hạn cho phép.";
            $exit_code = 1;
            break;
        }

        if (microtime(true) - $start >= $timeout) {
            kill_process_tree($process);
            $tle = true;
            $exit_code = 124;
            break;
        }

        usleep(20000);
    }

    fclose($pipes[1]);
    fclose($pipes[2]);

    $close_code = proc_close($process);

    if ($exit_code === null || $exit_code === -1) {
        $exit_code = $close_code;
    }

    return [
        'ok' => true,
        'tle' => $tle,
        'output' => substr($output, 0, MAX_OUTPUT_BYTES),
        'stderr' => $stderr,
        'exit_code' => $exit_code
    ];
}

/**
 * Tạo danh sách đối số cho sandbox_run.py.
 */
function judge_sandbox_argv($time, $memory, $procs, array $program_args) {
    return array_merge([
        JUDGE_SANDBOX_PYTHON,
        JUDGE_SANDBOX_SCRIPT,
        '--time', (string)$time,
        '--memory', (string)$memory,
        '--procs', (string)$procs,
        '--'
    ], $program_args);
}

/**
 * Thực thi sandbox theo giao thức thống nhất.
 *
 * --stdin: input của chương trình học sinh
 * --stdout: output của chương trình học sinh
 * --stderr: lỗi của chương trình học sinh
 *
 * stdout của sandbox_run.py chỉ chứa JSON metadata.
 *
 * Mỗi lần chạy sử dụng tên tệp ngẫu nhiên để tránh
 * trùng tệp giữa các test hoặc lần thực thi.
 */
function judge_execute_sandbox(array $cmd, $workdir, $input, $outer_timeout) {
    $token = bin2hex(random_bytes(8));

    $stdin_path = $workdir . '/stdin_' . $token . '.txt';
    $stdout_path = $workdir . '/stdout_' . $token . '.txt';
    $stderr_path = $workdir . '/stderr_' . $token . '.txt';

    try {
        // P0-04: đưa input vào tệp để wrapper đọc qua --stdin.
        $written = @file_put_contents(
            $stdin_path,
            (string)$input
        );

        if ($written === false || $written !== strlen((string)$input)) {
            throw new RuntimeException(
                'Không thể ghi tệp input cho bộ chấm.'
            );
        }

        $separator = array_search('--', $cmd, true);

        if ($separator === false) {
            throw new RuntimeException(
                'Lệnh sandbox thiếu dấu phân cách tham số.'
            );
        }

        // Chèn tham số I/O trước dấu --.
        array_splice($cmd, $separator, 0, [
            '--stdin', $stdin_path,
            '--stdout', $stdout_path,
            '--stderr', $stderr_path,
            '--out-limit', (string)MAX_OUTPUT_BYTES
        ]);

        // Không gửi input vào stdin của wrapper.
        $run = run_with_timeout(
            $cmd,
            $workdir,
            '',
            $outer_timeout
        );

        // P0-03: chỉ đọc JSON metadata từ stdout wrapper.
        $meta = json_decode(trim($run['output']), true);

        $statuses = [
            'ok',
            're',
            'tle',
            'mle',
            'ole'
        ];

        if (
            !$run['ok'] ||
            $run['tle'] ||
            $run['exit_code'] !== 0 ||
            !is_array($meta) ||
            ($meta['ok'] ?? false) !== true ||
            !in_array($meta['status'] ?? '', $statuses, true) ||
            !is_file($stdout_path) ||
            !is_file($stderr_path)
        ) {
            throw new RuntimeException(
                'Bộ khởi chạy không trả về kết quả hợp lệ.'
            );
        }

        // Tránh chấm AC nếu output đã bị cắt.
        if (
            $meta['status'] === 'ok' &&
            !empty($meta['out_truncated'])
        ) {
            $meta['status'] = 'ole';
        }

        // Đọc stdout/stderr thực từ các tệp riêng.
        $stdout = @file_get_contents($stdout_path);
        $stderr = @file_get_contents($stderr_path);

        if ($stdout === false || $stderr === false) {
            throw new RuntimeException(
                'Không thể đọc output của bộ chấm.'
            );
        }

        return [
            'meta' => $meta,
            'stdout' => $stdout,
            'stderr' => $stderr
        ];

    } finally {
        // Luôn xóa các tệp I/O tạm, kể cả khi có lỗi.
        foreach (
            [$stdin_path, $stdout_path, $stderr_path]
            as $path
        ) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }
}

/**
 * Chuyển cờ biên dịch thành danh sách argv.
 */
function judge_cpp_flags_argv() {
    return preg_split(
        '/\s+/',
        trim(CPP_FLAGS),
        -1,
        PREG_SPLIT_NO_EMPTY
    );
}


/**
 * P1-07: Kiểm tra đường dẫn tệp test đã cấu hình.
 * Tệp có nội dung rỗng vẫn hợp lệ nếu tồn tại và đọc được.
 */
function judge_test_file_path($relativePath, $testcaseId, $kind) {
    $relativePath = (string)$relativePath;
    $path = __DIR__ . '/../' . $relativePath;

    if (
        trim($relativePath) === '' ||
        !is_file($path) ||
        !is_readable($path)
    ) {
        error_log(
            'CBTD P1-07: Test case #' . (int)$testcaseId .
            ' thieu/khong doc duoc file ' . $kind
        );

        throw new RuntimeException(
            'Bộ test của bài tập chưa đầy đủ. Vui lòng liên hệ giáo viên.'
        );
    }

    return $path;
}

/**
 * P1-07: Đọc dữ liệu test.
 * Phân biệt tệp rỗng hợp lệ với lỗi đọc tệp.
 */
function judge_read_test_file($relativePath, $testcaseId, $kind) {
    $path = judge_test_file_path(
        $relativePath,
        $testcaseId,
        $kind
    );

    $content = @file_get_contents($path);

    if ($content === false) {
        error_log(
            'CBTD P1-07: Test case #' . (int)$testcaseId .
            ' doc file ' . $kind . ' that bai'
        );

        throw new RuntimeException(
            'Không thể đọc dữ liệu bộ test. Vui lòng liên hệ giáo viên.'
        );
    }

    return $content;
}

/**
 * Chấm một bài nộp bằng toàn bộ test case.
 *
 * Trả về:
 * [
 *   'total' => tổng điểm,
 *   'results' => danh sách kết quả
 * ]
 */
function judge_submission(PDO $pdo, $submission_id) {
    set_time_limit(300);

    $stmt = $pdo->prepare(
        "SELECT s.*, a.language, a.grading_mode, a.time_limit, a.memory_limit
         FROM submissions s
         JOIN assignments a ON a.id = s.assignment_id
         WHERE s.id = ?"
    );

    $stmt->execute([$submission_id]);
    $sub = $stmt->fetch();

    if (!$sub) return null;

    // P1-02: Không đưa bài chấm tay hoặc cấu hình sai vào bộ chấm mã.
    if (
        $sub['grading_mode'] !== 'auto' ||
        !in_array($sub['language'], ['python', 'cpp'], true)
    ) {
        throw new RuntimeException(
            'Bài tập không phù hợp với chế độ chấm tự động.'
        );
    }


    $source = !empty($sub['file_path'])
        ? (string)@file_get_contents(
            __DIR__ . '/../' . $sub['file_path']
        )
        : (string)$sub['source_code'];


    $tcs = $pdo->prepare(
        "SELECT * FROM testcases
         WHERE assignment_id = ?
         ORDER BY id"
    );

    $tcs->execute([$sub['assignment_id']]);
    $tcs = $tcs->fetchAll();

    // P1-07: Bài tập phải có ít nhất một test case.
    if (!$tcs) {
        throw new RuntimeException(
            'Bài tập chưa có test case để chấm. Vui lòng liên hệ giáo viên.'
        );
    }

    // Kiểm tra toàn bộ đường dẫn trước khi biên dịch hoặc ghi CSDL.
    foreach ($tcs as $tc) {
        $tcId = $tc['id'] ?? 0;

        judge_test_file_path(
            $tc['input_file'] ?? '',
            $tcId,
            'input'
        );

        judge_test_file_path(
            $tc['output_file'] ?? '',
            $tcId,
            'output'
        );
    }

    // P2-02: Mỗi lượt chấm có thư mục riêng, kể cả khi cùng submission_id.
    // Không dùng lại judge_<id> vì hai yêu cầu có thể ghi/xóa main.py, main.exe của nhau.
    $workroot = __DIR__ . '/../uploads/tmp';
    if (!is_dir($workroot) && !@mkdir($workroot, 0700, true) && !is_dir($workroot)) {
        throw new RuntimeException('Không thể tạo thư mục tạm cho bộ chấm.');
    }
    $workdir = $workroot . '/judge_' . (int)$submission_id
        . '_' . bin2hex(random_bytes(12));
    if (!@mkdir($workdir, 0700)) {
        throw new RuntimeException('Không thể tạo thư mục làm việc riêng cho lượt chấm.');
    }

    $timeout = max(1, (int)$sub['time_limit']);
    $compile_error = null;
    $total = 0;
    $results = [];

    try {
        // =========================================
        // BƯỚC 1: CHUẨN BỊ CHƯƠNG TRÌNH
        // =========================================

        if ($sub['language'] === 'python') {
            file_put_contents(
                "$workdir/main.py",
                $source
            );

            $checker_path = realpath(
                __DIR__ . '/security_check.py'
            );

            $chk = run_with_timeout(
                [PYTHON_CMD, $checker_path, 'main.py'],
                $workdir,
                '',
                10
            );

            if ($chk['exit_code'] !== 0) {
                $err_msg = trim($chk['output'])
                    ?: trim($chk['stderr']);

                $compile_error = an_duong_dan($err_msg)
                    ?: 'Lỗi cú pháp hoặc vi phạm bảo mật.';
            }

            $cmd = judge_sandbox_argv(
                $timeout,
                (int)($sub['memory_limit'] ?? JUDGE_DEFAULT_MEMORY_MB),
                JUDGE_MAX_PROCESSES,
                [PYTHON_CMD, 'main.py']
            );

        } else {
            // C++
            $cpp_lower = strtolower($source);

            $pattern = '/(?:<fstream|windows\.h|unistd\.h|stdlib\.h|cstdlib|system\s*\(|popen\s*\(|fopen\s*\(|freopen\s*\()|#include\s*["<]\s*\.\./i';

            if (preg_match($pattern, $cpp_lower)) {
                $compile_error =
                    "Lỗi bảo mật: Vi phạm từ khóa hoặc cú pháp bị cấm trong C++.";
            }

            if ($compile_error === null) {
                file_put_contents(
                    "$workdir/main.cpp",
                    $source
                );

                $compile_args = array_merge(
                    [
                        GPP_CMD,
                        'main.cpp',
                        '-o',
                        'main.exe'
                    ],
                    judge_cpp_flags_argv()
                );

                // Biên dịch cũng sử dụng giao thức sandbox.
                $compile = judge_execute_sandbox(
                    judge_sandbox_argv(
                        JUDGE_COMPILE_TIME,
                        JUDGE_COMPILE_MEMORY_MB,
                        JUDGE_COMPILE_MAX_PROCESSES,
                        $compile_args
                    ),
                    $workdir,
                    '',
                    JUDGE_COMPILE_TIME + 10
                );

                if (
                    $compile['meta']['status'] !== 'ok' ||
                    !file_exists("$workdir/main.exe")
                ) {
                    $err = trim($compile['stderr']);

                    if (
                        $err === '' &&
                        $compile['meta']['status'] === 'tle'
                    ) {
                        $err = 'Biên dịch quá thời gian.';
                    }

                    if (
                        $err === '' &&
                        $compile['meta']['status'] === 'mle'
                    ) {
                        $err = 'Biên dịch vượt bộ nhớ.';
                    }

                    $compile_error = an_duong_dan($err)
                        ?: 'Lỗi biên dịch.';
                }
            }

            $exe_name = IS_WINDOWS
                ? 'main.exe'
                : './main.exe';

            $cmd = judge_sandbox_argv(
                $timeout,
                (int)($sub['memory_limit'] ?? JUDGE_DEFAULT_MEMORY_MB),
                JUDGE_MAX_PROCESSES,
                [$exe_name]
            );
        }

        // =========================================
        // BƯỚC 2: CHẤM THEO TEST CASE
        // =========================================

        $pdo->beginTransaction();

        // P2-02: Khóa bản ghi bài nộp trước khi ghi điểm. Nếu học sinh đã
        // nộp lại trong lúc bộ chấm chạy, không cho kết quả lần cũ ghi đè.
        // SELECT FOR UPDATE đồng bộ với UPDATE submissions khi nộp lại.
        $freshStmt = $pdo->prepare(
            "SELECT attempts, source_code, file_path FROM submissions WHERE id = ? FOR UPDATE"
        );
        $freshStmt->execute([$submission_id]);
        $fresh = $freshStmt->fetch(PDO::FETCH_ASSOC);
        if (!$fresh
            || (int)$fresh['attempts'] !== (int)$sub['attempts']
            || (string)($fresh['source_code'] ?? '') !== (string)($sub['source_code'] ?? '')
            || (string)($fresh['file_path'] ?? '') !== (string)($sub['file_path'] ?? '')) {
            throw new RuntimeException(
                'Bài nộp đã thay đổi trong lúc chấm; hủy kết quả cũ. Hãy chấm lại lần mới nhất.'
            );
        }

        $pdo->prepare(
            "DELETE FROM submission_results
             WHERE submission_id = ?"
        )->execute([$submission_id]);

        $ins = $pdo->prepare(
            "INSERT INTO submission_results
             (submission_id, testcase_id, status,
              actual_output, earned_points)
             VALUES (?,?,?,?,?)"
        );

        foreach ($tcs as $tc) {
            // P1-07: Nếu tệp bị xóa/không đọc được trong khi chấm,
            // phát sinh ngoại lệ để rollback transaction.
            $input = judge_read_test_file(
                $tc['input_file'] ?? '',
                $tc['id'],
                'input'
            );

            $expected = judge_read_test_file(
                $tc['output_file'] ?? '',
                $tc['id'],
                'output'
            );

            if ($compile_error !== null) {
                $status = 'CE';
                $actual = $compile_error;
                $earned = 0;

            } else {
                // P0-03 + P0-04:
                // Input được chuyển qua --stdin.
                // Output được lấy từ tệp stdout riêng.
                $run = judge_execute_sandbox(
                    $cmd,
                    $workdir,
                    $input,
                    $timeout + 10
                );

                $sandbox_res = $run['meta'];
                $actual = $run['stdout'];

                if ($sandbox_res['status'] === 'tle') {
                    $status = 'TLE';
                    $earned = 0;

                } elseif ($sandbox_res['status'] === 'mle') {
                    $status = 'MLE';
                    $earned = 0;

                } elseif ($sandbox_res['status'] === 'ole') {
                    $status = 'OLE';
                    $earned = 0;

                } elseif ($sandbox_res['status'] === 're') {
                    $status = 'RE';
                    $earned = 0;

                    $actual .= "\n"
                        . an_duong_dan($run['stderr']);

                } elseif (
                    $sandbox_res['status'] === 'ok' &&
                    outputs_match($actual, $expected)
                ) {
                    $status = 'AC';
                    $earned = $tc['points'];

                } else {
                    $status = 'WA';
                    $earned = 0;
                }
            }

            // Làm sạch output trước khi lưu MySQL.
            $actual_luu = mb_substr(
                mb_scrub((string)$actual, 'UTF-8'),
                0,
                60000
            );

            $ins->execute([
                $submission_id,
                $tc['id'],
                $status,
                $actual_luu,
                $earned
            ]);

            $total += $earned;

            $results[] = [
                'testcase' => $tc,
                'status' => $status,
                'earned' => $earned,
                'actual' => $actual
            ];
        }

        // =========================================
        // BƯỚC 3: GHI LỊCH SỬ NỘP BÀI
        // =========================================

        try {
            $pdo->prepare(
                "INSERT INTO submission_history
                 (submission_id, assignment_id, student_id,
                  attempt_no, source_code, auto_score,
                  max_score, summary, submitted_at)
                 VALUES (?,?,?,?,?,?,?,?,?)
                 ON DUPLICATE KEY UPDATE
                    auto_score = VALUES(auto_score),
                    max_score = VALUES(max_score),
                    summary = VALUES(summary)"
            )->execute([
                $submission_id,
                $sub['assignment_id'],
                $sub['student_id'],
                max(1, (int)$sub['attempts']),
                $source,
                $tcs ? $total : null,
                $tcs ? array_sum(
                    array_column($tcs, 'points')
                ) : null,
                $tcs ? judge_tom_tat(
                    array_column($results, 'status')
                ) : null,
                $sub['submitted_at']
            ]);
        } catch (Throwable $e) {
            // Giữ nguyên chính sách ghi lịch sử trước đây.
        }

        $pdo->commit();

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;

    } finally {
        rrmdir($workdir);
    }

    return [
        'total' => $total,
        'results' => $results
    ];
}

// =============================================
// CHẠY THỬ MỘT LẦN
// Không ghi CSDL, không trừ lượt nộp
// =============================================

/**
 * Chuẩn bị chương trình.
 */
function judge_prepare_program(
    $language,
    $source,
    $workdir,
    $time_limit = null
) {
    $compile_error = null;

    $time_limit = $time_limit === null
        ? JUDGE_DEFAULT_TIME_LIMIT
        : max(1, (int)$time_limit);

    if ($language === 'python') {
        file_put_contents(
            "$workdir/main.py",
            $source
        );

        $checker_path = realpath(
            __DIR__ . '/security_check.py'
        );

        $chk = run_with_timeout(
            [PYTHON_CMD, $checker_path, 'main.py'],
            $workdir,
            '',
            10
        );

        if ($chk['exit_code'] !== 0) {
            $err_msg = trim($chk['output'])
                ?: trim($chk['stderr']);

            $compile_error = an_duong_dan($err_msg)
                ?: 'Lỗi cú pháp hoặc vi phạm bảo mật.';
        }

        $cmd = judge_sandbox_argv(
            $time_limit,
            JUDGE_DEFAULT_MEMORY_MB,
            JUDGE_MAX_PROCESSES,
            [PYTHON_CMD, 'main.py']
        );

    } else {
        // C++
        $cpp_lower = strtolower($source);

        $pattern = '/(?:<fstream|windows\.h|unistd\.h|stdlib\.h|cstdlib|system\s*\(|popen\s*\(|fopen\s*\(|freopen\s*\()|#include\s*["<]\s*\.\./i';

        if (preg_match($pattern, $cpp_lower)) {
            $compile_error =
                "Lỗi bảo mật: Vi phạm từ khóa hoặc cú pháp bị cấm trong C++.";
        }

        if ($compile_error === null) {
            file_put_contents(
                "$workdir/main.cpp",
                $source
            );

            $compile_args = array_merge(
                [
                    GPP_CMD,
                    'main.cpp',
                    '-o',
                    'main.exe'
                ],
                judge_cpp_flags_argv()
            );

            $compile = judge_execute_sandbox(
                judge_sandbox_argv(
                    JUDGE_COMPILE_TIME,
                    JUDGE_COMPILE_MEMORY_MB,
                    JUDGE_COMPILE_MAX_PROCESSES,
                    $compile_args
                ),
                $workdir,
                '',
                JUDGE_COMPILE_TIME + 10
            );

            if (
                $compile['meta']['status'] !== 'ok' ||
                !file_exists("$workdir/main.exe")
            ) {
                $err = trim($compile['stderr']);

                if (
                    $err === '' &&
                    $compile['meta']['status'] === 'tle'
                ) {
                    $err = 'Biên dịch quá thời gian.';
                }

                if (
                    $err === '' &&
                    $compile['meta']['status'] === 'mle'
                ) {
                    $err = 'Biên dịch vượt bộ nhớ.';
                }

                $compile_error = an_duong_dan($err)
                    ?: 'Lỗi biên dịch.';
            }
        }

        $exe_name = IS_WINDOWS
            ? 'main.exe'
            : './main.exe';

        $cmd = judge_sandbox_argv(
            $time_limit,
            JUDGE_DEFAULT_MEMORY_MB,
            JUDGE_MAX_PROCESSES,
            [$exe_name]
        );
    }

    return [
        'cmd' => $cmd,
        'compile_error' => $compile_error
    ];
}

/**
 * Chạy thử chương trình đúng một lần.
 *
 * Trạng thái:
 * OK, CE, RE, TLE, MLE, SYS.
 */
function judge_run_once(
    $language,
    $source,
    $input,
    $timeout,
    $owner = 0
) {
    set_time_limit(120);

    $kq = [
        'status' => 'OK',
        'output' => '',
        'error' => '',
        'truncated' => false,
        'ms' => 0
    ];

    if (!in_array($language, ['python', 'cpp'], true)) {
        $kq['status'] = 'SYS';
        $kq['error'] =
            'Ngôn ngữ này không hỗ trợ chạy thử.';

        return $kq;
    }

    $base = __DIR__ . '/../uploads/tmp';

    if (!is_dir($base)) {
        @mkdir($base, 0777, true);
    }

    $workdir = $base
        . '/run_'
        . (int)$owner
        . '_'
        . bin2hex(random_bytes(4));

    if (!@mkdir($workdir, 0777, true)) {
        $kq['status'] = 'SYS';
        $kq['error'] =
            'Không tạo được thư mục chạy thử, hãy báo giáo viên.';

        return $kq;
    }

    try {
        $prep = judge_prepare_program(
            $language,
            (string)$source,
            $workdir,
            $timeout
        );

        if ($prep['compile_error'] !== null) {
            $kq['status'] = 'CE';

            $kq['error'] = mb_substr(
                mb_scrub(
                    $prep['compile_error'],
                    'UTF-8'
                ),
                0,
                RUN_MAX_OUTPUT_CHARS
            );

            return $kq;
        }

        $t0 = microtime(true);

        // Truyền input và lấy kết quả theo giao thức mới.
        $run = judge_execute_sandbox(
            $prep['cmd'],
            $workdir,
            (string)$input,
            max(1, (int)$timeout) + 10
        );

        $sandbox_res = $run['meta'];

        $kq['ms'] = $sandbox_res['time_ms']
            ?? (int)round(
                (microtime(true) - $t0) * 1000
            );

        $out = mb_scrub(
            (string)$run['stdout'],
            'UTF-8'
        );

        if (mb_strlen($out) > RUN_MAX_OUTPUT_CHARS) {
            $out = mb_substr(
                $out,
                0,
                RUN_MAX_OUTPUT_CHARS
            );

            $kq['truncated'] = true;
        }

        if (!empty($sandbox_res['out_truncated'])) {
            $kq['truncated'] = true;
        }

        $kq['output'] = $out;

        $kq['error'] = mb_substr(
            an_duong_dan(
                mb_scrub(
                    trim((string)$run['stderr']),
                    'UTF-8'
                )
            ),
            0,
            RUN_MAX_OUTPUT_CHARS
        );

        if ($sandbox_res['status'] === 'tle') {
            $kq['status'] = 'TLE';

        } elseif ($sandbox_res['status'] === 'mle') {
            $kq['status'] = 'MLE';

        } elseif ($sandbox_res['status'] === 're') {
            $kq['status'] = 'RE';

        } elseif ($sandbox_res['status'] === 'ole') {
            $kq['status'] = 'OLE';
            $kq['error'] =
                'Output vượt quá giới hạn cho phép.';

        } else {
            $kq['status'] = 'OK';
        }

        return $kq;

    } catch (RuntimeException $e) {
        // Không trả thông tin nội bộ cho học sinh.
        error_log(
            'CBTD sandbox: ' . $e->getMessage()
        );

        $kq['status'] = 'SYS';
        $kq['error'] =
            'Không thể chạy chương trình, hãy báo giáo viên.';

        return $kq;

    } finally {
        rrmdir($workdir);
    }
}
?>