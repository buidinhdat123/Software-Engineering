<?php
// =============================================
// QUẢN LÝ BÀI TẬP (giáo viên): tạo, sửa, khóa/mở, xóa, giao cho lớp
// - PHÂN QUYỀN: giáo viên thường chỉ thấy / sửa / khóa / xóa BÀI DO MÌNH TẠO và chỉ giao bài cho các LỚP ĐƯỢC
//   PHÂN CÔNG; quản trị viên thấy và quản lý tất cả (các hàm kiểm tra nằm trong includes/auth.php).
//   Kiểm tra ở máy chủ cho cả GET (?edit=) lẫn POST (sửa, khóa/mở, xóa), không chỉ lọc danh sách.
// - Ngôn ngữ và chế độ chấm CHỈ đổi được khi bài CHƯA có bài nộp nào
// - Bài CSS có ô "Trang HTML mẫu" (cột assignments.html_template): trang để CSS của học sinh được áp lên
//   khi xem trước và chấm. Ô này sửa được bất cứ lúc nào (kể cả khi đã có bài nộp). Chỉ lưu cho bài CSS;
//   đổi sang ngôn ngữ khác thì trang mẫu bị xóa. Để trống = hệ thống dùng trang mẫu có sẵn (includes/preview.php).
// Yêu cầu CSDL:
//   - assignments.max_attempts
//   - assignments.html_template (ALTER TABLE assignments ADD COLUMN html_template MEDIUMTEXT NULL AFTER description;)
//   - bảng assignment_classes (chạy giao_bai_theo_lop.sql)
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');
$u = current_user();

const LANGS = ['python', 'cpp', 'html', 'css'];
const MODES = ['auto', 'manual'];

// P1-02: Chỉ chấp nhận cặp ngôn ngữ/chế độ đúng với nghiệp vụ.
function cap_ngon_ngu_che_do_hop_le($language, $mode) {
    return ($mode === 'auto' && in_array($language, ['python', 'cpp'], true))
        || ($mode === 'manual' && in_array($language, ['html', 'css'], true));
}


// Chuyển giá trị datetime-local ("2026-10-10T14:30") sang DATETIME của MySQL; sai định dạng -> null
function parse_deadline($v) {
    $ts = strtotime(str_replace('T', ' ', trim((string)$v)));
    return $ts ? date('Y-m-d H:i:s', $ts) : null;
}

// Về lại trang danh sách (Post/Redirect/Get: F5 không tạo trùng bài tập)
function back_to_list() {
    header('Location: /chamdiem/teacher/assignments.php');
    exit;
}

// Ghi lại danh sách lớp được giao (xóa cũ, ghi mới). Gọi bên trong transaction.
// Quản trị viên: thay toàn bộ. Giáo viên thường: chỉ thay phần giao cho các lớp thuộc phạm vi của mình;
// các lớp khác (quản trị viên giao thêm, hoặc lớp mình không còn phụ trách) được giữ nguyên.
function luu_lop_duoc_giao(PDO $pdo, $aid, array $class_ids) {
    if (is_admin()) {
        $pdo->prepare("DELETE FROM assignment_classes WHERE assignment_id=?")->execute([$aid]);
    } else {
        $pdo->prepare("DELETE FROM assignment_classes WHERE assignment_id=? AND class_id IN " . sql_in_ids(lop_cua_giao_vien()))
            ->execute([$aid]);
    }
    $ins = $pdo->prepare("INSERT INTO assignment_classes (assignment_id, class_id) VALUES (?,?)");
    foreach ($class_ids as $cid) $ins->execute([$aid, $cid]);
}

// Phương án A: admin ủy quyền không được thay đổi bài liên quan đến lớp
// ngoài phân công (vì sửa đề, giới hạn, xóa bài hoặc đổi lớp có thể ảnh hưởng điểm).
function admin_duoc_sua_bai(PDO $pdo, int $aid): bool {
    if (la_quan_tri_goc() || !is_admin()) return true;
    $tk = giao_vien_hop_le();
    if (!$tk) return false;
    $q = $pdo->prepare("SELECT COUNT(*) FROM assignment_classes ac
                        LEFT JOIN teacher_classes tc
                          ON tc.class_id=ac.class_id AND tc.teacher_id=?
                        WHERE ac.assignment_id=? AND tc.class_id IS NULL");
    $q->execute([(int)$tk['id'], $aid]);
    if ((int)$q->fetchColumn() > 0) return false;
    $q = $pdo->prepare("SELECT COUNT(*) FROM submissions s
                        JOIN users u ON u.id=s.student_id
                        LEFT JOIN teacher_classes tc
                          ON tc.class_id=u.class_id AND tc.teacher_id=?
                        WHERE s.assignment_id=? AND tc.class_id IS NULL");
    $q->execute([(int)$tk['id'], $aid]);
    if ((int)$q->fetchColumn() > 0) return false;
    $q = $pdo->prepare("SELECT created_by, (SELECT COUNT(*) FROM assignment_classes ac WHERE ac.assignment_id=a.id) AS n
                        FROM assignments a WHERE a.id=?");
    $q->execute([$aid]);
    $r = $q->fetch();
    return $r && ((int)$r['n'] > 0 || (int)$r['created_by'] === (int)$tk['id']);
}

// Số bài nộp của một bài tập
function dem_bai_nop(PDO $pdo, $aid) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM submissions WHERE assignment_id=?");
    $stmt->execute([$aid]);
    return (int)$stmt->fetchColumn();
}

$err = null;      // lỗi hiển thị trong form
$old = [];        // dữ liệu vừa nhập, giữ lại khi có lỗi
$edit_id = (int)($_GET['edit'] ?? 0);
if ($edit_id > 0) require_quyen_bai_tap($edit_id);
if ($edit_id > 0 && !admin_duoc_sua_bai($pdo, $edit_id)) chan_truy_cap('Bạn chỉ được xem bài tập này.');   // chỉ mở được bài của mình (quản trị viên: mọi bài)

// ---- XỬ LÝ POST ----
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('csrf_verify')) csrf_verify();   // tự bật khi auth.php có CSRF
    $action = $_POST['action'] ?? '';
    $aid    = (int)($_POST['id'] ?? 0);
    if (in_array($action, ['edit', 'toggle_lock', 'delete'], true)) {
        require_quyen_bai_tap($aid);                  // bài phải thuộc mình (quản trị viên: mọi bài)
        if (!admin_duoc_sua_bai($pdo, $aid)) chan_truy_cap('Bài tập liên quan đến lớp ngoài phạm vi phụ trách; bạn chỉ được xem.');
    }

    // ---- TẠO MỚI / CẬP NHẬT ----
    if ($action === 'add' || $action === 'edit') {
        $old          = $_POST;
        $title        = trim($_POST['title'] ?? '');
        $description  = trim($_POST['description'] ?? '');
        $html_template = str_replace("\r\n", "\n", mb_convert_encoding((string)($_POST['html_template'] ?? ''), 'UTF-8', 'UTF-8'));
        $deadline     = parse_deadline($_POST['deadline'] ?? '');
        $time_limit   = max(1, min(30, (int)($_POST['time_limit'] ?? 5)));
        $memory_limit = max(32, min(1024, (int)($_POST['memory_limit'] ?? 256)));
        $max_attempts = max(1, min(1000, (int)($_POST['max_attempts'] ?? 1)));
        $class_ids    = array_values(array_unique(array_filter(
            array_map('intval', (array)($_POST['class_ids'] ?? [])), fn($v) => $v > 0
        )));

        if ($title === '')                    $err = 'Vui lòng nhập tiêu đề!';
        elseif (mb_strlen($title) > 200)      $err = 'Tiêu đề tối đa 200 ký tự!';
        elseif ($deadline === null)           $err = 'Hạn nộp không hợp lệ!';
        elseif (!$class_ids)                  $err = 'Vui lòng chọn ít nhất một lớp được giao bài!';
        elseif (strlen($html_template) > 204800) $err = 'Trang HTML mẫu quá lớn (tối đa 200KB)!';

        // Các lớp được chọn phải tồn tại VÀ thuộc phạm vi của giáo viên (quản trị viên: mọi lớp)
        if (!$err && is_admin() && !la_quan_tri_goc()) {
            $q = $pdo->prepare("SELECT class_id FROM teacher_classes WHERE teacher_id=?");
            $q->execute([(int)$u['id']]);
            $allowed = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
            if (array_diff($class_ids, $allowed)) {
                $err = 'Bạn chỉ được giao bài cho lớp mình được phân công!';
            }
        }
        if (!$err && array_diff($class_ids, lop_cua_giao_vien())) {
            $err = 'Có lớp được chọn không tồn tại hoặc không thuộc lớp bạn phụ trách!';
        }

        if ($action === 'add' && !$err) {
            $language = $_POST['language'] ?? '';
            $mode     = $_POST['grading_mode'] ?? '';
            if (!cap_ngon_ngu_che_do_hop_le($language, $mode)) {
                $err = 'Python/C++ phải chấm tự động; HTML/CSS phải chấm tay!';
            } else {
                // Trang HTML mẫu chỉ lưu cho bài CSS và khi có nội dung
                $tpl_luu = ($language === 'css' && trim($html_template) !== '') ? $html_template : null;
                try {
                    $pdo->beginTransaction();
                    $pdo->prepare(
                        "INSERT INTO assignments
                            (title, description, html_template, language, grading_mode, deadline, time_limit, memory_limit, max_attempts, created_by)
                         VALUES (?,?,?,?,?,?,?,?,?,?)"
                    )->execute([$title, $description, $tpl_luu, $language, $mode, $deadline, $time_limit, $memory_limit, $max_attempts, $u['id']]);
                    luu_lop_duoc_giao($pdo, (int)$pdo->lastInsertId(), $class_ids);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $err = 'Không lưu được bài tập, vui lòng thử lại!';
                }
                if (!$err) {
                    $_SESSION['flash'] = ['success', $mode === 'auto'
                        ? 'Đã tạo bài tập! Hãy vào "Test case" để thêm bộ test.'
                        : 'Đã tạo bài tập chấm tay!'];
                    back_to_list();
                }
            }
        }

        if ($action === 'edit' && !$err) {
            // Ngôn ngữ / chế độ chấm chỉ đổi được khi chưa có ai nộp bài
            $doi_ngon_ngu = false;
            $language = $mode = null;
            $q = $pdo->prepare("SELECT language FROM assignments WHERE id=?");
            $q->execute([$aid]);
            $ngon_ngu_hien_tai = (string)$q->fetchColumn();
            if (dem_bai_nop($pdo, $aid) === 0) {
                $language = $_POST['language'] ?? '';
                $mode     = $_POST['grading_mode'] ?? '';
                if (!cap_ngon_ngu_che_do_hop_le($language, $mode)) {
                    $err = 'Python/C++ phải chấm tự động; HTML/CSS phải chấm tay!';
                } else {
                    $doi_ngon_ngu = true;
                }
            }

            if (!$err) {
                // Ngôn ngữ sau khi lưu: ngôn ngữ mới nếu được đổi, không thì giữ nguyên.
                // Trang HTML mẫu chỉ giữ cho bài CSS (đổi sang ngôn ngữ khác thì xóa).
                $ngon_ngu_moi = $doi_ngon_ngu ? $language : $ngon_ngu_hien_tai;
                $tpl_luu = ($ngon_ngu_moi === 'css' && trim($html_template) !== '') ? $html_template : null;
                try {
                    $pdo->beginTransaction();
                    $pdo->prepare(
                        "UPDATE assignments
                         SET title=?, description=?, html_template=?, deadline=?, time_limit=?, memory_limit=?, max_attempts=? WHERE id=?"
                    )->execute([$title, $description, $tpl_luu, $deadline, $time_limit, $memory_limit, $max_attempts, $aid]);

                    if ($doi_ngon_ngu) {
                        // Điều kiện NOT EXISTS chặn trường hợp có học sinh vừa nộp bài giữa chừng
                        $up = $pdo->prepare(
                            "UPDATE assignments SET language=?, grading_mode=?
                             WHERE id=? AND NOT EXISTS (SELECT 1 FROM submissions WHERE assignment_id=?)"
                        );
                        $up->execute([$language, $mode, $aid, $aid]);
                    }
                    luu_lop_duoc_giao($pdo, $aid, $class_ids);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $err = 'Không lưu được thay đổi, vui lòng thử lại!';
                }
            }
            if (!$err) {
                $_SESSION['flash'] = ['success', 'Đã cập nhật bài tập!'];
                back_to_list();
            }
        }

        if ($action === 'edit') $edit_id = $aid;   // có lỗi -> ở lại form sửa
    }

    // ---- KHÓA / MỞ ----
    if ($action === 'toggle_lock') {
        $pdo->prepare("UPDATE assignments SET is_locked = 1 - is_locked WHERE id=?")->execute([$aid]);
        $_SESSION['flash'] = ['success', 'Đã đổi trạng thái khóa/mở!'];
        back_to_list();
    }

    // ---- XÓA ----
    if ($action === 'delete') {
        $files = [];
        $stmt = $pdo->prepare("SELECT input_file, output_file FROM testcases WHERE assignment_id=?");
        $stmt->execute([$aid]);
        foreach ($stmt->fetchAll() as $tc) array_push($files, $tc['input_file'], $tc['output_file']);

        // File bài nộp cũ (các bài nộp trước đây lưu file trên đĩa)
        $stmt = $pdo->prepare("SELECT file_path FROM submissions WHERE assignment_id=? AND file_path IS NOT NULL");
        $stmt->execute([$aid]);
        foreach ($stmt->fetchAll() as $s) $files[] = $s['file_path'];

        foreach ($files as $file) {
            $path = __DIR__ . '/../' . $file;
            if ($file && is_file($path)) @unlink($path);
        }
        $pdo->prepare("DELETE FROM assignments WHERE id=?")->execute([$aid]);   // CASCADE xóa test case, bài nộp, điểm, lớp được giao
        $_SESSION['flash'] = ['success', 'Đã xóa bài tập!'];
        back_to_list();
    }
}

// ---- DỮ LIỆU HIỂN THỊ ----
$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

// Bài đang sửa (nếu có ?edit=ID)
$edit = null;
if ($edit_id > 0) {
    $stmt = $pdo->prepare("SELECT * FROM assignments WHERE id=?");
    $stmt->execute([$edit_id]);
    $edit = $stmt->fetch() ?: null;
}

// Bài đang sửa đã có bài nộp chưa? Có rồi thì khóa ngôn ngữ + chế độ chấm
$edit_so_nop  = $edit ? dem_bai_nop($pdo, (int)$edit['id']) : 0;
$khoa_ngon_ngu = $edit && $edit_so_nop > 0;

// Giá trị điền sẵn cho form: dữ liệu vừa nhập > dữ liệu bài đang sửa > mặc định
// (select bị disabled không gửi lên server nên khi có lỗi phải lấy lại từ $edit)
$val = function ($key, $default = '') use ($old, $edit, $khoa_ngon_ngu) {
    if ($khoa_ngon_ngu && in_array($key, ['language', 'grading_mode'], true)) {
        return $edit[$key] ?? $default;
    }
    return $old[$key] ?? ($edit[$key] ?? $default);
};
$deadline_val = $old['deadline'] ?? ($edit ? date('Y-m-d\TH:i', strtotime($edit['deadline'])) : '');

// Danh sách lớp để chọn + các lớp đang được chọn trong form
$cho_phep_lop = lop_cua_giao_vien();   // lớp giáo viên được giao bài (quản trị viên: tất cả lớp)
$all_classes = $pdo->query(
    "SELECT id, name, school_year FROM classes WHERE " . loc_lop_sql('id') . " ORDER BY school_year DESC, name"
)->fetchAll();
$so_lop_ngoai = 0;   // số lớp bài này còn được giao nhưng nằm ngoài phạm vi của giáo viên (giữ nguyên khi lưu)
if ($edit) {
    $stmt = $pdo->prepare("SELECT class_id FROM assignment_classes WHERE assignment_id=?");
    $stmt->execute([$edit['id']]);
    $da_giao = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $trong_pham_vi = array_values(array_intersect($da_giao, $cho_phep_lop));
    $so_lop_ngoai  = count($da_giao) - count($trong_pham_vi);
}
if ($old) {
    $sel_classes = array_map('intval', (array)($old['class_ids'] ?? []));
} elseif ($edit) {
    $sel_classes = $trong_pham_vi;
} else {
    $sel_classes = [];
}

$assignments = $pdo->query(
    "SELECT a.*,
        (SELECT COUNT(*) FROM testcases t WHERE t.assignment_id=a.id) AS so_test,
        (SELECT COUNT(*) FROM submissions s WHERE s.assignment_id=a.id) AS so_nop,
        (SELECT GROUP_CONCAT(c.name ORDER BY c.name SEPARATOR ', ')
           FROM assignment_classes ac JOIN classes c ON c.id = ac.class_id
          WHERE ac.assignment_id = a.id AND " . loc_lop_sql('ac.class_id') . ") AS ds_lop
     FROM assignments a
     WHERE " . loc_bai_tap_sql('a.created_by') . "
     ORDER BY a.created_at DESC"
)->fetchAll();

$page_title = 'Quản lý bài tập';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<!-- CÁC THƯ VIỆN BỔ SUNG: CodeMirror, Marked.js, KaTeX -->
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.css">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/theme/dracula.min.css">
<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.css">
<style>
    /* Chỉnh sửa giao diện CodeMirror và Markdown */
    .CodeMirror { border-radius: 0.375rem; border: 1px solid #dee2e6; font-size: 14px; font-family: 'Consolas', 'Monaco', monospace; }
    .markdown-render img { max-width: 100%; height: auto; border-radius: 4px; }
    .markdown-render table { width: 100%; margin-bottom: 1rem; color: #212529; border-collapse: collapse; }
    .markdown-render th, .markdown-render td { padding: 0.5rem; vertical-align: top; border: 1px solid #dee2e6; }
    .markdown-render th { background-color: #f8f9fa; }
    .markdown-render pre { background: #f8f9fa; padding: 10px; border-radius: 4px; overflow-x: auto; }
    .markdown-render code { color: #d63384; word-wrap: break-word; font-family: monospace; }
    .markdown-render pre code { color: inherit; }
    
    /* Giao diện 2 cột của Mô tả đề bài */
    .desc-container { display: flex; gap: 15px; }
    .desc-editor-col, .desc-preview-col { flex: 1; min-width: 0; }
    #descPreview { height: 100%; min-height: 250px; max-height: 400px; overflow-y: auto; background-color: #f8f9fa; border: 1px solid #dee2e6; border-radius: 0.375rem; padding: 15px; }
</style>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/codemirror.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/xml/xml.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/css/css.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/javascript/javascript.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/mode/htmlmixed/htmlmixed.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/closebrackets.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/codemirror/5.65.16/addon/edit/matchbrackets.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/marked/marked.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/katex.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/katex@0.16.9/dist/contrib/auto-render.min.js"></script>

<h3>Quản lý bài tập</h3>
<?php if ($flash): ?>
    <div class="alert alert-<?= htmlspecialchars($flash[0]) ?>"><?= htmlspecialchars($flash[1]) ?></div>
<?php endif; ?>

<!-- FORM TẠO / SỬA BÀI TẬP -->
<div class="card mb-4"><div class="card-body">
    <h5 class="card-title">
        <?= $edit ? 'Sửa bài tập: ' . htmlspecialchars($edit['title']) : 'Tạo bài tập mới' ?>
    </h5>
    <?php if ($err): ?><div class="alert alert-danger"><?= htmlspecialchars($err) ?></div><?php endif; ?>

    <form method="POST" class="row g-3">
        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
        <input type="hidden" name="action" value="<?= $edit ? 'edit' : 'add' ?>">
        <?php if ($edit): ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>"><?php endif; ?>

        <div class="col-md-8">
            <label class="form-label">Tiêu đề</label>
            <input type="text" name="title" class="form-control" maxlength="200"
                   value="<?= htmlspecialchars($val('title')) ?>" placeholder="Bài 1: Tính tổng 2 số" required>
        </div>
        <div class="col-md-2">
            <label class="form-label">Ngôn ngữ</label>
            <select name="language" class="form-select" id="selLang" <?= $khoa_ngon_ngu ? 'disabled' : '' ?>>
                <?php foreach (['python' => 'Python', 'cpp' => 'C/C++', 'html' => 'HTML', 'css' => 'CSS'] as $k => $label): ?>
                    <option value="<?= $k ?>" <?= $val('language', 'python') === $k ? 'selected' : '' ?>><?= $label ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-2">
            <label class="form-label">Chế độ chấm</label>
            <select name="grading_mode" class="form-select" id="selMode" <?= $khoa_ngon_ngu ? 'disabled' : '' ?>>
                <option value="auto"   <?= $val('grading_mode', 'auto') === 'auto' ? 'selected' : '' ?>>Tự động</option>
                <option value="manual" <?= $val('grading_mode', 'auto') === 'manual' ? 'selected' : '' ?>>Chấm tay</option>
            </select>
        </div>
        <?php if ($khoa_ngon_ngu): ?>
            <div class="col-12 text-muted small">
                Ngôn ngữ và chế độ chấm đã bị khóa vì bài này đã có <strong><?= $edit_so_nop ?></strong> bài nộp
                (tránh lệch với các bài đã nộp). Muốn đổi, hãy tạo bài mới.
            </div>
        <?php elseif ($edit): ?>
            <div class="col-12 text-muted small">
                Bài này chưa có bài nộp nên vẫn đổi được ngôn ngữ và chế độ chấm.
                Sau khi có học sinh nộp bài, hai mục này sẽ bị khóa.
            </div>
        <?php endif; ?>

        <div class="col-12">
            <label class="form-label">Mô tả đề bài <span class="text-muted small">(Hỗ trợ Markdown và công thức Toán LaTeX)</span></label>
            <div class="desc-container flex-column flex-md-row">
                <div class="desc-editor-col">
                    <textarea id="descEditor" name="description" class="form-control font-monospace" rows="10"
                        placeholder="Đề bài, ví dụ: Cho 2 số **a** và **b**, in ra tổng của chúng bằng công thức $a+b$..."><?= htmlspecialchars($val('description')) ?></textarea>
                </div>
                <div class="desc-preview-col">
                    <div id="descPreview" class="markdown-render"></div>
                </div>
            </div>
        </div>

        <!-- TRANG HTML MẪU (chỉ bài CSS): hiện khi chọn ngôn ngữ CSS, sửa được cả khi đã có bài nộp -->
        <div class="col-12" id="boxTemplate"
             style="<?= $val('language', 'python') === 'css' ? '' : 'display:none' ?>">
            <label class="form-label">Trang HTML mẫu <span class="text-muted small">(chỉ dùng cho bài CSS)</span></label>
            <textarea id="htmlTemplateEditor" name="html_template" class="form-control font-monospace" rows="9"
                placeholder="&lt;!DOCTYPE html&gt;&#10;&lt;html&gt;&#10;&lt;head&gt;&lt;meta charset=&quot;utf-8&quot;&gt;&lt;/head&gt;&#10;&lt;body&gt;...&lt;/body&gt;&#10;&lt;/html&gt;"><?= htmlspecialchars($val('html_template')) ?></textarea>
            <div class="form-text">
                Học sinh chỉ nộp file CSS; CSS đó được áp lên trang này khi học sinh xem trước và khi bạn chấm.
                Trang mẫu chỉ cần HTML (có thể kèm thẻ &lt;style&gt; riêng); JavaScript, ảnh và CSS từ internet không chạy
                trong khung xem trước. Để trống thì hệ thống dùng một trang mẫu có sẵn. Tối đa 200KB.
                <?php if ($edit): ?>Ô này vẫn sửa được dù bài đã có bài nộp.<?php endif; ?>
            </div>
        </div>

        <!-- GIAO CHO LỚP -->
        <div class="col-12">
            <label class="form-label">Giao cho lớp <span class="text-muted small">(chọn ít nhất một lớp)</span></label>
            <?php if ($all_classes): ?>
                <div class="d-flex flex-wrap gap-3">
                    <?php foreach ($all_classes as $c): ?>
                        <div class="form-check">
                            <input class="form-check-input cb-lop" type="checkbox" name="class_ids[]"
                                   value="<?= (int)$c['id'] ?>" id="lop<?= (int)$c['id'] ?>"
                                   <?= in_array((int)$c['id'], $sel_classes, true) ? 'checked' : '' ?>>
                            <label class="form-check-label" for="lop<?= (int)$c['id'] ?>">
                                <?= htmlspecialchars($c['name']) ?>
                                <small class="text-muted">(<?= htmlspecialchars($c['school_year']) ?>)</small>
                            </label>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="d-flex gap-2 mt-2">
                    <button type="button" class="btn btn-sm btn-outline-primary" id="btnChonLop">Chọn tất cả</button>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="btnBoChonLop">Bỏ chọn tất cả</button>
                </div>
                <?php if ($edit): ?>
                    <div class="text-muted small">
                        Bỏ chọn một lớp: học sinh lớp đó không còn thấy bài trong danh sách và không nộp thêm được
                        (bài đã nộp vẫn được giữ).
                    </div>
                    <?php if ($so_lop_ngoai > 0): ?>
                        <div class="text-muted small">
                            Bài này còn được giao cho <?= $so_lop_ngoai ?> lớp khác ngoài các lớp bạn phụ trách;
                            phần đó được giữ nguyên khi bạn lưu.
                        </div>
                    <?php endif; ?>
                <?php endif; ?>
            <?php else: ?>
                <div class="alert alert-warning py-2 mb-0">
                    Bạn chưa phụ trách lớp nào. <a href="/chamdiem/teacher/classes.php">Hãy tạo lớp</a>
                    hoặc nhờ quản trị viên phân công lớp cho bạn.
                </div>
            <?php endif; ?>
        </div>

        <div class="col-md-3">
            <label class="form-label">Hạn nộp</label>
            <input type="datetime-local" name="deadline" class="form-control"
                   value="<?= htmlspecialchars($deadline_val) ?>" required>
        </div>
        <div class="col-md-2">
            <label class="form-label">Thời gian chạy (s)</label>
            <input type="number" name="time_limit" class="form-control"
                   value="<?= (int)$val('time_limit', 5) ?>" min="1" max="30">
        </div>
        <div class="col-md-2">
            <label class="form-label">Bộ nhớ (MB)</label>
            <input type="number" name="memory_limit" class="form-control"
                   value="<?= (int)$val('memory_limit', 256) ?>" min="32" max="1024">
        </div>
        <div class="col-md-2">
            <label class="form-label">Lần nộp tối đa</label>
            <input type="number" name="max_attempts" class="form-control"
                   value="<?= (int)$val('max_attempts', 3) ?>" min="1" max="1000" required>
        </div>
        <div class="col-md-3 d-flex align-items-end gap-2">
            <button class="btn btn-primary" <?= $all_classes ? '' : 'disabled' ?>><?= $edit ? 'Lưu thay đổi' : 'Tạo bài tập' ?></button>
            <?php if ($edit): ?>
                <a href="/chamdiem/teacher/assignments.php" class="btn btn-outline-secondary">Hủy</a>
            <?php endif; ?>
        </div>
    </form>
</div></div>

<!-- DANH SÁCH BÀI TẬP -->
<table class="table table-bordered table-hover bg-white">
    <thead class="table-dark">
        <tr>
            <th>Tiêu đề</th><th>Ngôn ngữ</th><th>Chế độ</th><th>Giao cho lớp</th><th>Hạn nộp</th>
            <th>Test</th><th>Đã nộp</th><th>Lần nộp</th><th>Trạng thái</th><th width="330">Hành động</th>
        </tr>
    </thead>
    <tbody>
    <?php foreach ($assignments as $a): ?>
        <tr class="<?= $a['is_locked'] ? 'table-secondary' : '' ?>">
            <td><?= htmlspecialchars($a['title']) ?></td>
            <td>
                <?= strtoupper($a['language']) ?>
                <?php if ($a['language'] === 'css' && trim((string)($a['html_template'] ?? '')) === ''): ?>
                    <div><span class="badge bg-warning text-dark"
                               title="Chưa nhập trang HTML mẫu: đang dùng trang mẫu có sẵn của hệ thống">chưa có trang mẫu</span></div>
                <?php endif; ?>
            </td>
            <td><?= $a['grading_mode'] === 'auto' ? 'Tự động' : 'Chấm tay' ?></td>
            <td><?= $a['ds_lop'] !== null ? htmlspecialchars($a['ds_lop']) : '<span class="text-danger">Chưa giao</span>' ?></td>
            <td><?= date('d/m/Y H:i', strtotime($a['deadline'])) ?></td>
            <td><?= $a['grading_mode'] === 'auto' ? $a['so_test'] : '-' ?></td>
            <td><?= $a['so_nop'] ?></td>
            <td><?= (int)$a['max_attempts'] ?></td>
            <td><?= $a['is_locked'] ? '<span class="badge bg-danger">Đã khóa</span>' : '<span class="badge bg-success">Mở</span>' ?></td>
            <td>
                <div class="d-flex flex-wrap gap-1">
                    <a href="/chamdiem/teacher/assignment_submissions.php?assignment_id=<?= $a['id'] ?>"
                       class="btn btn-sm btn-primary">Bài nộp</a>
                    <?php if ($a['grading_mode'] === 'auto'): ?>
                        <a href="/chamdiem/teacher/testcases.php?assignment_id=<?= $a['id'] ?>"
                           class="btn btn-sm btn-info">Test case</a>
                    <?php endif; ?>
                    <?php if (admin_duoc_sua_bai($pdo, (int)$a['id'])): ?>
                    <a href="/chamdiem/teacher/assignments.php?edit=<?= $a['id'] ?>"
                       class="btn btn-sm btn-outline-secondary">Sửa</a>
                    <form method="POST" class="d-inline">
                        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                        <input type="hidden" name="action" value="toggle_lock">
                        <input type="hidden" name="id" value="<?= $a['id'] ?>">
                        <button class="btn btn-sm btn-warning"><?= $a['is_locked'] ? 'Mở' : 'Khóa' ?></button>
                    </form>
                    <form method="POST" class="d-inline"
                          onsubmit="return confirm('Xóa bài tập này? Toàn bộ test case, bài nộp và điểm cũng bị xóa!')">
                        <?php if (function_exists('csrf_field')) echo csrf_field(); ?>
                        <input type="hidden" name="action" value="delete">
                        <input type="hidden" name="id" value="<?= $a['id'] ?>">
                        <button class="btn btn-sm btn-danger">Xóa</button>
                    </form>
                    <?php else: ?><span class="text-muted small">Chỉ xem</span><?php endif; ?>
                </div>
            </td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$assignments): ?>
        <tr><td colspan="10" class="text-center text-muted">Chưa có bài tập nào.</td></tr>
    <?php endif; ?>
    </tbody>
</table>

<script>
// Tự động chọn chế độ chấm theo ngôn ngữ: html/css -> chấm tay, python/cpp -> tự động
// (chạy khi tạo mới, hoặc khi sửa bài chưa có bài nộp)
const selLang = document.getElementById('selLang');
if (selLang && !selLang.disabled) {
    selLang.addEventListener('change', function () {
        const manual = ['html', 'css'].includes(this.value);
        document.getElementById('selMode').value = manual ? 'manual' : 'auto';
    });
}
// Nút "Chọn tất cả" / "Bỏ chọn tất cả" các lớp
function datTatCaLop(checked) {
    document.querySelectorAll('.cb-lop').forEach(cb => cb.checked = checked);
}
const btnChonLop = document.getElementById('btnChonLop');
const btnBoChonLop = document.getElementById('btnBoChonLop');
if (btnChonLop)   btnChonLop.addEventListener('click', () => datTatCaLop(true));
if (btnBoChonLop) btnBoChonLop.addEventListener('click', () => datTatCaLop(false));

// ---- NÂNG CẤP CODEMIRROR VÀ MARKDOWN PREVIEW ----
let htmlEditor = null;

document.addEventListener("DOMContentLoaded", function() {
    // 1. Live Preview Markdown & KaTeX cho Đề bài
    const descEditor = document.getElementById('descEditor');
    const descPreview = document.getElementById('descPreview');

    function renderMarkdown() {
        if (!descEditor || !descPreview) return;
        const text = descEditor.value;
        descPreview.innerHTML = marked.parse(text);
        renderMathInElement(descPreview, {
            delimiters: [
                {left: '$$', right: '$$', display: true},
                {left: '\\[', right: '\\]', display: true},
                {left: '$', right: '$', display: false},
                {left: '\\(', right: '\\)', display: false}
            ],
            throwOnError: false
        });
    }

    if (descEditor) {
        descEditor.addEventListener('input', renderMarkdown);
        renderMarkdown(); // Render ngay khi tải trang
    }

    // 2. Khởi tạo CodeMirror cho Trang HTML Mẫu
    const taHtml = document.getElementById('htmlTemplateEditor');
    if (taHtml) {
        htmlEditor = CodeMirror.fromTextArea(taHtml, {
            mode: 'htmlmixed',
            theme: 'dracula',
            lineNumbers: true,
            autoCloseBrackets: true,
            matchBrackets: true,
            indentUnit: 4,
            tabSize: 4,
            lineWrapping: true
        });
        htmlEditor.setSize(null, '300px');
    }

    // 3. Xử lý Ẩn/Hiện box HTML Template và refresh CodeMirror
    const boxTemplate = document.getElementById('boxTemplate');
    function capNhatOTrangMau() {
        if (!selLang || !boxTemplate) return;
        const isCss = selLang.value === 'css';
        boxTemplate.style.display = isCss ? '' : 'none';
        
        // CodeMirror bị lỗi hiển thị nếu được khởi tạo lúc bị ẩn (display: none)
        // Cần gọi refresh() ngay sau khi hiện lên
        if (isCss && htmlEditor) {
            setTimeout(() => htmlEditor.refresh(), 10);
        }
    }
    
    if (selLang) {
        selLang.addEventListener('change', capNhatOTrangMau);
        capNhatOTrangMau();
    }
});

// Đồng bộ dữ liệu từ CodeMirror vào textarea trước khi submit form
const formBaiTap = document.querySelector('form');
if (formBaiTap) {
    formBaiTap.addEventListener('submit', function() {
        if (htmlEditor) {
            htmlEditor.save();
        }
    });
}
</script>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>