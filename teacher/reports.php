<?php
// =============================================
// BÁO CÁO - THỐNG KÊ (giáo viên)
// - Điểm quy về THANG 10 để so sánh được giữa các bài tập
//     + Bài chấm tự động: điểm / tổng điểm test case x 10
//       (điểm GV ghi đè trên bài tự động cũng được hiểu theo thang điểm test case)
//     + Bài chấm tay: lấy nguyên điểm GV nhập (coi như thang 10)
// - Lọc theo lớp: reports.php?class_id=3
// - Giao bài theo lớp:
//     + "Đã nộp x/y" và "Tỷ lệ nộp": y = số học sinh được giao bài đó (theo từng bài),
//       cộng học sinh đã nộp nhưng lớp đã bị bỏ khỏi bài (để x không lớn hơn y)
//     + Khi lọc theo lớp: chỉ liệt kê và đếm bài được giao cho lớp đó
//       (hoặc lớp đó đã có học sinh nộp), y chỉ tính học sinh của lớp đang lọc
// Yêu cầu CSDL: bảng assignment_classes (đã có trong chamdiem.sql)
// PHÂN QUYỀN: giáo viên thường chỉ thấy BÀI TẬP DO MÌNH TẠO, các LỚP MÌNH PHỤ TRÁCH và học sinh / bài nộp thuộc
//   các lớp đó (danh sách lớp, ô lọc lớp, số học sinh, bài tập, bài nộp, điểm trung bình, biểu đồ).
//   Quản trị viên: tất cả. Lọc theo lớp ngoài phạm vi (?class_id=) bị chặn 403.
// =============================================
require_once __DIR__ . '/../includes/auth.php';
require_role('teacher');

$class_filter = (int)($_GET['class_id'] ?? 0);
if ($class_filter > 0) require_quyen_lop($class_filter);   // chỉ lọc theo lớp mình phụ trách
$all_classes  = $pdo->query(
    "SELECT id, name, school_year FROM classes WHERE " . loc_lop_sql('id') . " ORDER BY school_year DESC, name"
)->fetchAll();

// ---- Hàm hỗ trợ ----
$fmt = fn($n) => $n === null ? '-' : rtrim(rtrim(number_format((float)$n, 2), '0'), '.');
$avg = fn(array $a) => $a ? array_sum($a) / count($a) : null;

// Điểm thang 10 của một bài nộp; null nếu chưa có điểm
function diem_thang_10($r) {
    $raw = $r['diem_tay'] ?? $r['diem_tu_dong'];          // ưu tiên điểm chấm tay
    if ($raw === null) return null;
    $raw = (float)$raw;
    if ($r['grading_mode'] === 'auto') {
        $max = (float)$r['diem_max'];
        return $max > 0 ? ($raw / $max) * 10 : null;       // chưa có test case -> không tính
    }
    return $raw;                                          // bài chấm tay: coi như thang 10
}

// ---- Danh sách lớp (kèm số học sinh) ----
$sql = "SELECT c.id, c.name, c.school_year,
               (SELECT COUNT(*) FROM users u WHERE u.class_id = c.id AND u.role = 'student') AS so_hs
        FROM classes c
        WHERE " . loc_lop_sql('c.id');
$params = [];
if ($class_filter > 0) { $sql .= " AND c.id = ?"; $params[] = $class_filter; }
$sql .= " ORDER BY c.school_year DESC, c.name";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$classes = $stmt->fetchAll();

// ---- Tổng số học sinh trong phạm vi báo cáo ----
if ($class_filter > 0) {
    $stmt = $pdo->prepare("SELECT COUNT(*) FROM users WHERE role='student' AND class_id=?");
    $stmt->execute([$class_filter]);
    $tong_hs = (int)$stmt->fetchColumn();
} else {
    $tong_hs = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role='student' AND " . loc_lop_sql('class_id'))->fetchColumn();
}

// ---- Mẫu số của từng bài: số học sinh được giao bài (trong phạm vi báo cáo) ----
$mau           = [];   // [mã bài] => số học sinh được giao
$so_lop        = [];   // [mã bài] => số lớp được giao (trong phạm vi báo cáo)
$trong_pham_vi = [];   // [mã bài] => true nếu bài thuộc phạm vi báo cáo (khi lọc lớp)
$cf_params = $class_filter > 0 ? [$class_filter] : [];

// (a) Học sinh thuộc các lớp được giao bài
$stmt = $pdo->prepare(
    "SELECT ac.assignment_id, COUNT(DISTINCT ac.class_id) AS so_lop, COUNT(u.id) AS n
     FROM assignment_classes ac
     LEFT JOIN users u ON u.class_id = ac.class_id AND u.role = 'student'
     WHERE " . loc_lop_sql('ac.class_id') . ($class_filter > 0 ? " AND ac.class_id = ?" : "") . "
     GROUP BY ac.assignment_id"
);
$stmt->execute($cf_params);
foreach ($stmt as $r) {
    $mau[$r['assignment_id']]           = (int)$r['n'];
    $so_lop[$r['assignment_id']]        = (int)$r['so_lop'];
    $trong_pham_vi[$r['assignment_id']] = true;
}

// (b) Học sinh đã nộp nhưng lớp của em không (còn) được giao bài này
$stmt = $pdo->prepare(
    "SELECT s.assignment_id, COUNT(*) AS n
     FROM submissions s
     JOIN users u ON u.id = s.student_id AND u.role = 'student'
     WHERE NOT EXISTS (SELECT 1 FROM assignment_classes ac
                       WHERE ac.assignment_id = s.assignment_id AND ac.class_id = u.class_id)
       AND " . loc_lop_sql('u.class_id')
     . ($class_filter > 0 ? " AND u.class_id = ?" : "") . "
     GROUP BY s.assignment_id"
);
$stmt->execute($cf_params);
foreach ($stmt as $r) {
    $mau[$r['assignment_id']] = ($mau[$r['assignment_id']] ?? 0) + (int)$r['n'];
    $trong_pham_vi[$r['assignment_id']] = true;
}

// ---- Danh sách bài tập trong phạm vi báo cáo ----
$tat_ca_bai = $pdo->query("SELECT id, title, grading_mode FROM assignments WHERE " . loc_bai_tap_sql('created_by') . " ORDER BY deadline")->fetchAll();
$assignments = $class_filter > 0
    ? array_values(array_filter($tat_ca_bai, fn($a) => isset($trong_pham_vi[$a['id']])))
    : $tat_ca_bai;
$tong_bai = count($assignments);

// ---- Toàn bộ bài nộp trong phạm vi báo cáo (1 truy vấn duy nhất) ----
$sql = "SELECT s.assignment_id, u.class_id, a.grading_mode,
               mg.score AS diem_tay,
               (SELECT SUM(r.earned_points) FROM submission_results r WHERE r.submission_id = s.id) AS diem_tu_dong,
               (SELECT SUM(t.points) FROM testcases t WHERE t.assignment_id = s.assignment_id) AS diem_max
        FROM submissions s
        JOIN assignments a ON a.id = s.assignment_id
        JOIN users u       ON u.id = s.student_id AND u.role = 'student'
        LEFT JOIN manual_grades mg ON mg.assignment_id = s.assignment_id AND mg.student_id = s.student_id
        WHERE " . loc_bai_tap_sql('a.created_by') . " AND " . loc_lop_sql('u.class_id');
$params = [];
if ($class_filter > 0) { $sql .= " AND u.class_id = ?"; $params[] = $class_filter; }
$stmt = $pdo->prepare($sql);
$stmt->execute($params);

// ---- Gom số liệu trong PHP ----
$tong_nop = 0;
$all_diem = [];
$by_asg   = [];   // [mã bài] => ['nop' => n, 'diem' => [..]]
$by_class = [];   // [mã lớp] => ['nop' => n, 'diem' => [..]]
foreach ($stmt as $r) {
    $tong_nop++;
    $d = diem_thang_10($r);
    $a = $r['assignment_id'];
    $c = $r['class_id'];

    $by_asg[$a]['nop'] = ($by_asg[$a]['nop'] ?? 0) + 1;
    if ($c !== null) $by_class[$c]['nop'] = ($by_class[$c]['nop'] ?? 0) + 1;
    if ($d !== null) {
        $all_diem[] = $d;
        $by_asg[$a]['diem'][] = $d;
        if ($c !== null) $by_class[$c]['diem'][] = $d;
    }
}
$diem_tb_all = $avg($all_diem);

// Số liệu từng bài tập (dùng cho bảng và biểu đồ)
$per_assignment = [];
foreach ($assignments as $a) {
    $ds = $by_asg[$a['id']]['diem'] ?? [];
    $per_assignment[] = [
        'title'    => $a['title'],
        'so_nop'   => $by_asg[$a['id']]['nop'] ?? 0,
        'so_hs'    => $mau[$a['id']] ?? 0,        // mẫu số: số học sinh được giao bài này
        'so_lop'   => $so_lop[$a['id']] ?? 0,
        'diem_tb'  => $avg($ds),
        'diem_cao' => $ds ? max($ds) : null,
        'diem_thap'=> $ds ? min($ds) : null,
    ];
}

$page_title = 'Báo cáo - Thống kê';
require_once __DIR__ . '/../includes/header.php';
require_once __DIR__ . '/../includes/sidebar.php';
?>

<h3>Báo cáo - Thống kê</h3>
<p class="text-muted small mb-3">
    Điểm được quy về <strong>thang 10</strong> để so sánh giữa các bài tập
    (bài tự động: điểm đạt / tổng điểm test × 10; bài chấm tay: lấy điểm giáo viên nhập).
    "Đã nộp" và "Tỷ lệ nộp" tính trên số học sinh của các lớp được giao từng bài
    <?= $class_filter > 0 ? '(chỉ tính học sinh của lớp đang chọn, và chỉ liệt kê bài được giao cho lớp này)' : '' ?>.
</p>

<!-- LỌC THEO LỚP -->
<form method="GET" class="mb-3" style="max-width:320px">
    <select name="class_id" class="form-select" onchange="this.form.submit()">
        <option value="">-- Tất cả lớp --</option>
        <?php foreach ($all_classes as $c): ?>
            <option value="<?= $c['id'] ?>" <?= $class_filter === (int)$c['id'] ? 'selected' : '' ?>>
                <?= htmlspecialchars($c['name']) ?> (<?= htmlspecialchars($c['school_year']) ?>)</option>
        <?php endforeach; ?>
    </select>
</form>

<!-- THẺ TỔNG QUAN HIỆN ĐẠI -->
<div class="row g-3 mb-4">
    <!-- Học sinh -->
    <div class="col-md-3">
        <div class="stat-card d-flex align-items-center justify-content-between">
            <div>
                <div class="stat-number"><?= $tong_hs ?></div>
                <div class="stat-label">Học sinh</div>
            </div>
            <div class="stat-icon icon-blue">
                <i class="bi bi-people"></i>
            </div>
        </div>
    </div>

    <!-- Bài tập -->
    <div class="col-md-3">
        <div class="stat-card d-flex align-items-center justify-content-between">
            <div>
                <div class="stat-number"><?= $tong_bai ?></div>
                <div class="stat-label"><?= $class_filter > 0 ? 'Bài tập được giao' : 'Bài tập' ?></div>
            </div>
            <div class="stat-icon icon-green">
                <i class="bi bi-journal-code"></i>
            </div>
        </div>
    </div>

    <!-- Lượt nộp bài -->
    <div class="col-md-3">
        <div class="stat-card d-flex align-items-center justify-content-between">
            <div>
                <div class="stat-number"><?= $tong_nop ?></div>
                <div class="stat-label">Lượt nộp bài</div>
            </div>
            <div class="stat-icon icon-amber">
                <i class="bi bi-send-check"></i>
            </div>
        </div>
    </div>

    <!-- Điểm trung bình -->
    <div class="col-md-3">
        <div class="stat-card d-flex align-items-center justify-content-between">
            <div>
                <div class="stat-number"><?= $fmt($diem_tb_all) ?></div>
                <div class="stat-label">Điểm TB (thang 10)</div>
            </div>
            <div class="stat-icon icon-purple">
                <i class="bi bi-award"></i>
            </div>
        </div>
    </div>
</div>

<!-- NÚT CHỌN ĐỊNH DẠNG XUẤT BẢNG ĐIỂM -->
<div class="dropdown d-inline-block mb-3">
    <button class="btn btn-success dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
        <i class="bi bi-file-earmark-arrow-down"></i> Xuất bảng điểm
    </button>
    <ul class="dropdown-menu shadow-sm">
        <li>
            <a class="dropdown-item d-flex align-items-center" 
               href="/chamdiem/teacher/export_grades.php?type=excel<?= $class_filter > 0 ? '&class_id=' . $class_filter : '' ?>">
                <i class="bi bi-file-earmark-excel text-success me-2 fs-5"></i>
                <div>
                    <div class="fw-semibold">Xuất Microsoft Excel (.xlsx)</div>
                    <small class="text-muted">Tệp Excel chuẩn, có bộ lọc và định dạng tiêu đề</small>
                </div>
            </a>
        </li>
        <li><hr class="dropdown-divider"></li>
        <li>
            <a class="dropdown-item d-flex align-items-center" 
               href="/chamdiem/teacher/export_grades.php?type=csv<?= $class_filter > 0 ? '&class_id=' . $class_filter : '' ?>">
                <i class="bi bi-filetype-csv text-primary me-2 fs-5"></i>
                <div>
                    <div class="fw-semibold">Xuất file CSV (.csv)</div>
                    <small class="text-muted">Dữ liệu dạng text phân tách bởi dấu phẩy</small>
                </div>
            </a>
        </li>
    </ul>
</div>

<!-- BIỂU ĐỒ -->
<div class="card mb-4"><div class="card-body">
    <h5>Điểm trung bình theo bài tập (thang 10)</h5>
    <?php if ($per_assignment): ?>
        <canvas id="chartDiem" height="90"></canvas>
    <?php else: ?>
        <p class="text-muted mb-0">Chưa có bài tập nào.</p>
    <?php endif; ?>
</div></div>

<!-- THEO BÀI TẬP -->
<h5>Chi tiết theo bài tập</h5>
<table class="table table-bordered table-hover bg-white mb-4">
    <thead class="table-dark">
        <tr><th>Bài tập</th><th>Đã nộp</th><th>Tỷ lệ nộp</th><th>Điểm TB</th><th>Cao nhất</th><th>Thấp nhất</th></tr>
    </thead>
    <tbody>
    <?php foreach ($per_assignment as $r): ?>
        <tr>
            <td><?= htmlspecialchars($r['title']) ?></td>
            <?php if ($class_filter === 0 && $r['so_lop'] === 0 && $r['so_hs'] === 0): ?>
                <td colspan="2"><span class="text-danger">Chưa giao lớp nào</span></td>
            <?php else: ?>
                <td>
                    <?= $r['so_nop'] ?>/<?= $r['so_hs'] ?>
                    <?php if ($class_filter === 0): ?><span class="text-muted small">(<?= $r['so_lop'] ?> lớp)</span><?php endif; ?>
                </td>
                <td><?= $r['so_hs'] > 0 ? round($r['so_nop'] / $r['so_hs'] * 100) . '%' : '-' ?></td>
            <?php endif; ?>
            <td><?= $fmt($r['diem_tb']) ?></td>
            <td><?= $fmt($r['diem_cao']) ?></td>
            <td><?= $fmt($r['diem_thap']) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$per_assignment): ?>
        <tr><td colspan="6" class="text-center text-muted">
            <?= $class_filter > 0 ? 'Lớp này chưa được giao bài tập nào.' : 'Chưa có bài tập nào.' ?>
        </td></tr>
    <?php endif; ?>
    </tbody>
</table>

<!-- THEO LỚP -->
<h5>Chi tiết theo lớp</h5>
<table class="table table-bordered table-hover bg-white">
    <thead class="table-dark">
        <tr><th>Lớp</th><th>Năm học</th><th>Số HS</th><th>Lượt nộp</th><th>Điểm TB</th></tr>
    </thead>
    <tbody>
    <?php foreach ($classes as $c): ?>
        <tr>
            <td><?= htmlspecialchars($c['name']) ?></td>
            <td><?= htmlspecialchars($c['school_year']) ?></td>
            <td><?= (int)$c['so_hs'] ?></td>
            <td><?= $by_class[$c['id']]['nop'] ?? 0 ?></td>
            <td><?= $fmt($avg($by_class[$c['id']]['diem'] ?? [])) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$classes): ?>
        <tr><td colspan="5" class="text-center text-muted">Chưa có lớp nào.</td></tr>
    <?php endif; ?>
    </tbody>
</table>

<?php if ($per_assignment): ?>
<!-- Chart.js: biểu đồ cột điểm TB -->
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>
<script>
new Chart(document.getElementById('chartDiem'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_column($per_assignment, 'title'), JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>,
        datasets: [{
            label: 'Điểm trung bình',
            // bài chưa có điểm để null (không vẽ cột), tránh hiểu nhầm là 0 điểm
            data: <?= json_encode(array_map(fn($r) => $r['diem_tb'] === null ? null : round($r['diem_tb'], 2), $per_assignment)) ?>,
            backgroundColor: '#1d4ed8'
        }]
    },
    options: { scales: { y: { beginAtZero: true, max: 10 } } }
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/../includes/footer.php'; ?>