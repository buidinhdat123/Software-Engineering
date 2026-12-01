<?php
// =============================================
// IMPORT DANH SÁCH HỌC SINH TỪ CSV
// Cột: username, ho_ten, ten_lop, [nam_hoc]   (nam_hoc không bắt buộc)
// Không cần thay đổi CSDL
// PHÂN QUYỀN: giáo viên thường chỉ nhập được vào các LỚP MÌNH PHỤ TRÁCH (quản trị viên: mọi lớp).
//   - Dòng có lớp không thuộc phạm vi của mình -> báo lỗi, không thêm.
//   - Bật "Tự tạo lớp nếu chưa có": lớp chưa tồn tại được tạo mới VÀ tự phân công cho người nhập.
//   - Lớp đã tồn tại nhưng thuộc giáo viên khác thì không "chiếm" được: nhờ quản trị viên phân công.
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');

const IMPORT_MAX_BYTES = 2 * 1024 * 1024;   // file tối đa 2MB
const IMPORT_MAX_ROWS  = 2000;              // tối đa 2000 học sinh mỗi lần

/** Các lớp có quyền GHI, khác với quyền xem toàn hệ thống của admin ủy quyền. */
function lop_duoc_import(PDO $pdo) {
    if (la_quan_tri_goc()) {
        return array_map('intval', $pdo->query('SELECT id FROM classes')->fetchAll(PDO::FETCH_COLUMN));
    }
    $st = $pdo->prepare('SELECT class_id FROM teacher_classes WHERE teacher_id=?');
    $st->execute([(int)$_SESSION['user_id']]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}


// ---- Tải file mẫu (tạo trực tiếp, không phụ thuộc file tĩnh) ----
if (isset($_GET['sample'])) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="mau_import.csv"');
    echo "\xEF\xBB\xBF"
       . "username,ho_ten,ten_lop,nam_hoc\r\n"
       . "hs002,Nguyễn Văn C,10A1,2026-2027\r\n"
       . "hs003,Lê Thị D,10A2,2026-2027\r\n";
    exit;
}

// Năm học hiện tại (từ tháng 8 tính là năm học mới), ví dụ "2026-2027"
function nam_hoc_hien_tai() {
    $y = (int)date('Y');
    if ((int)date('n') < 8) $y--;
    return $y . '-' . ($y + 1);
}

/**
 * Tìm lớp theo tên (+ năm học nếu có) trong PHẠM VI CỦA GIÁO VIÊN; không thấy và được phép thì tạo mới
 * và phân công luôn cho người nhập.
 * Trả về:
 *   mã lớp (> 0)  lớp dùng được (có sẵn trong phạm vi, hoặc vừa tạo -> $vua_tao = true)
 *   0             lớp có tồn tại nhưng KHÔNG thuộc phạm vi của mình
 *   null          không có lớp và không được tạo mới
 */
function tim_hoac_tao_lop(PDO $pdo, $name, $year, $duoc_tao, &$vua_tao) {
    $vua_tao = false;
    $trong = sql_in_ids(lop_duoc_import($pdo)); // quyền ghi, không dùng phạm vi xem

    // 1) Lớp có sẵn trong phạm vi của mình
    if ($year !== '') {
        $stmt = $pdo->prepare("SELECT id FROM classes WHERE name=? AND school_year=? AND id IN $trong LIMIT 1");
        $stmt->execute([$name, $year]);
    } else {
        $stmt = $pdo->prepare("SELECT id FROM classes WHERE name=? AND id IN $trong ORDER BY school_year DESC LIMIT 1");
        $stmt->execute([$name]);
    }
    $id = $stmt->fetchColumn();
    if ($id) return (int)$id;

    // 2) Có lớp cùng tên (+ năm học) nhưng ngoài phạm vi -> không dùng, cũng không tạo trùng
    if ($year !== '') {
        $stmt = $pdo->prepare("SELECT id FROM classes WHERE name=? AND school_year=? LIMIT 1");
        $stmt->execute([$name, $year]);
    } else {
        $stmt = $pdo->prepare("SELECT id FROM classes WHERE name=? LIMIT 1");
        $stmt->execute([$name]);
    }
    if ($stmt->fetchColumn()) return 0;

    // 3) Chưa có lớp nào: tạo mới nếu được phép
    if (!$duoc_tao || (is_admin() && !la_quan_tri_goc())) return null;

    $pdo->prepare("INSERT INTO classes (name, school_year) VALUES (?, ?)")
        ->execute([$name, $year !== '' ? $year : nam_hoc_hien_tai()]);
    $id = (int)$pdo->lastInsertId();
    gan_lop_cho_giao_vien($id);   // lớp mới thuộc về người nhập (quản trị viên thấy tất cả nên hàm bỏ qua)
    xoa_cache_quyen();            // để các dòng sau trong cùng file nhìn thấy lớp vừa tạo
    $vua_tao = true;
    return $id;
}

$ketqua = [];                                 // mỗi phần tử: [loại, nội dung]
$dem = ['ok' => 0, 'skip' => 0, 'err' => 0];
$tong_ket = null;

// ---- XỬ LÝ IMPORT ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('csrf_verify')) csrf_verify();   // tự bật khi auth.php có CSRF

    $duoc_tao = isset($_POST['tao_lop']) && (!is_admin() || la_quan_tri_goc());
    $f = $_FILES['csv'] ?? null;
    $noi_dung = '';

    if (!$f || $f['error'] !== UPLOAD_ERR_OK) {
        $tong_ket = ['danger', 'Lỗi upload file, vui lòng thử lại!'];
    } elseif ($f['size'] > IMPORT_MAX_BYTES) {
        $tong_ket = ['danger', 'File quá lớn (tối đa 2MB)!'];
    } else {
        $noi_dung = (string)file_get_contents($f['tmp_name']);
        $noi_dung = preg_replace('/^\xEF\xBB\xBF/', '', $noi_dung);   // bỏ BOM UTF-8
        if (!mb_check_encoding($noi_dung, 'UTF-8')) {
            $tong_ket = ['danger', 'File không phải UTF-8. Trong Excel hãy chọn "Lưu dưới dạng" → "CSV UTF-8 (Comma delimited)".'];
            $noi_dung = '';
        }
    }

    if ($noi_dung !== '') {
        // Tự nhận dấu phân cách từ dòng đầu: dấu phẩy, chấm phẩy (Excel tiếng Việt) hoặc tab
        $dong_dau = strtok($noi_dung, "\n");
        $dem_dau  = [',' => substr_count($dong_dau, ','), ';' => substr_count($dong_dau, ';'), "\t" => substr_count($dong_dau, "\t")];
        arsort($dem_dau);
        $delim = array_key_first($dem_dau);

        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $noi_dung);
        rewind($fh);

        $mat_khau = password_hash('123456', PASSWORD_DEFAULT);   // chỉ băm 1 lần cho cả đợt
        $da_thay  = [];     // username đã xử lý trong file này (phát hiện trùng trong file)
        $so_dong  = 0;
        $kt_user  = $pdo->prepare("SELECT COUNT(*) FROM users WHERE username=?");
        $them_user = $pdo->prepare(
            "INSERT INTO users (username, password, fullname, role, class_id, must_change_password)
            VALUES (?,?,?,'student',?,1)"
        );

        while (($cols = fgetcsv($fh, 0, $delim)) !== false) {
            $so_dong++;
            if ($cols === [null]) continue;                    // dòng trống
            $cols = array_map(fn($c) => trim((string)$c), $cols);
            if ($so_dong === 1 && strtolower($cols[0]) === 'username') continue;   // dòng tiêu đề

            if ($so_dong > IMPORT_MAX_ROWS + 1) {
                $ketqua[] = ['err', 'Vượt quá ' . IMPORT_MAX_ROWS . ' dòng, các dòng còn lại bị bỏ qua.'];
                $dem['err']++;
                break;
            }

            [$username, $fullname, $class_name] = array_pad($cols, 3, '');
            $nam_hoc = $cols[3] ?? '';
            $nhan = "Dòng $so_dong ($username)";

            // ---- Kiểm tra dữ liệu ----
            if ($username === '' || $fullname === '' || $class_name === '') {
                $ketqua[] = ['err', "$nhan: thiếu username, họ tên hoặc tên lớp"]; $dem['err']++; continue;
            }
            if (!preg_match('/^[A-Za-z0-9._-]{3,50}$/', $username)) {
                $ketqua[] = ['err', "$nhan: username chỉ gồm chữ không dấu, số, . _ - (3–50 ký tự)"]; $dem['err']++; continue;
            }
            if (mb_strlen($fullname) > 100 || mb_strlen($class_name) > 100) {
                $ketqua[] = ['err', "$nhan: họ tên hoặc tên lớp quá dài (tối đa 100 ký tự)"]; $dem['err']++; continue;
            }
            if ($nam_hoc !== '' && (!preg_match('/^(\d{4})-(\d{4})$/', $nam_hoc, $m) || (int)$m[2] !== (int)$m[1] + 1)) {
                $ketqua[] = ['err', "$nhan: năm học phải có dạng 2026-2027"]; $dem['err']++; continue;
            }

            // ---- Trùng username ----
            $khoa = strtolower($username);
            if (isset($da_thay[$khoa])) {
                $ketqua[] = ['skip', "$nhan: bị lặp trong file, bỏ qua"]; $dem['skip']++; continue;
            }
            $da_thay[$khoa] = true;
            $kt_user->execute([$username]);
            if ($kt_user->fetchColumn() > 0) {
                $ketqua[] = ['skip', "$nhan: tên đăng nhập đã tồn tại, bỏ qua"]; $dem['skip']++; continue;
            }

            // ---- Thêm học sinh ----
            try {
                $vua_tao = false;
                $class_id = tim_hoac_tao_lop($pdo, $class_name, $nam_hoc, $duoc_tao, $vua_tao);
                if ($class_id === null) {
                    $ketqua[] = ['err', "$nhan: lớp \"$class_name\" chưa có (bật tùy chọn tự tạo lớp để thêm mới)"];
                    $dem['err']++; continue;
                }
                if ($class_id === 0) {
                    $ketqua[] = ['err', "$nhan: lớp \"$class_name\" không thuộc các lớp bạn phụ trách "
                        . "(hãy nhờ quản trị viên phân công, hoặc ghi rõ năm học nếu muốn tạo lớp của năm khác)"];
                    $dem['err']++; continue;
                }
                if ($vua_tao) $ketqua[] = ['info', "Đã tạo lớp mới: $class_name (đã phân công cho bạn)"];

                $them_user->execute([$username, $mat_khau, $fullname, $class_id]);
                $ketqua[] = ['ok', "$nhan: đã thêm vào lớp $class_name"]; $dem['ok']++;
            } catch (PDOException $e) {
                $ketqua[] = ['err', "$nhan: lỗi cơ sở dữ liệu"]; $dem['err']++;
            }
        }
        fclose($fh);

        $tong_ket = [$dem['err'] ? 'warning' : 'success',
            "Import hoàn tất: {$dem['ok']} thành công, {$dem['skip']} bỏ qua, {$dem['err']} lỗi."];
    }
}

$mau_lop = ['ok' => 'success', 'skip' => 'warning', 'err' => 'danger', 'info' => 'info'];

$page_title = 'Import học sinh';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<h3>Import danh sách học sinh</h3>

<?php if ($tong_ket): ?>
    <div class="alert alert-<?= $tong_ket[0] ?>"><?= htmlspecialchars($tong_ket[1]) ?></div>
<?php endif; ?>

<div class="card mb-3"><div class="card-body">
    <p><strong>Định dạng file CSV</strong> (lưu từ Excel bằng "CSV UTF-8", hoặc soạn bằng Notepad):</p>
    <pre class="bg-light p-2">username,ho_ten,ten_lop,nam_hoc
hs002,Nguyễn Văn C,10A1,2026-2027
hs003,Lê Thị D,10A2,2026-2027</pre>
    <ul class="small text-muted">
        <li>Cột <code>nam_hoc</code> không bắt buộc; bỏ trống thì dùng lớp có năm học mới nhất cùng tên.</li>
        <li>Chấp nhận dấu phân cách <code>,</code> hoặc <code>;</code> hoặc tab (Excel tiếng Việt thường dùng <code>;</code>).</li>
        <li>Mật khẩu mặc định: <code>123456</code>. Tên đăng nhập đã tồn tại sẽ bị bỏ qua, không ghi đè.</li>
        <?php if (!la_quan_tri_goc()): ?>
            <li>Bạn chỉ nhập được vào <strong>các lớp bạn phụ trách</strong>. Lớp nào chưa có thì tick "Tự tạo lớp" bên dưới:
                giáo viên thường được tự tạo lớp mới; admin ủy quyền phải nhờ admin gốc phân công. Lớp đã có ngoài phạm vi không được import.</li>
        <?php endif; ?>
    </ul>
    <form method="POST" enctype="multipart/form-data">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <input type="file" name="csv" accept=".csv,.txt" class="form-control mb-2" required>
        <div class="form-check mb-3">
            <input type="checkbox" name="tao_lop" id="tao_lop" class="form-check-input" <?= is_admin() && !la_quan_tri_goc() ? 'disabled' : 'checked' ?>>
            <label for="tao_lop" class="form-check-label">Tự tạo lớp nếu chưa có<?= is_admin() && !la_quan_tri_goc() ? ' (admin ủy quyền không được tự tạo lớp)' : '' ?></label>
        </div>
        <button class="btn btn-success">Import</button>
        <a href="/chamdiem/teacher/import.php?sample=1" class="btn btn-outline-secondary">Tải file mẫu</a>
        <a href="/chamdiem/teacher/students.php" class="btn btn-outline-primary">← Quản lý học sinh</a>
    </form>
</div></div>

<?php if ($ketqua): ?>
    <h5>Kết quả chi tiết:</h5>
    <ul class="list-group mb-4">
        <?php foreach ($ketqua as [$loai, $noi_dung_dong]): ?>
            <li class="list-group-item list-group-item-<?= $mau_lop[$loai] ?>"><?= htmlspecialchars($noi_dung_dong) ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>