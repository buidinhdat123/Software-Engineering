<?php
// =============================================
// XEM TRƯỚC BÀI HTML / CSS (dùng chung cho học sinh và giáo viên)
// Đặt tại: includes/preview.php
//
// Mọi khung xem trước trong hệ thống đều đi qua file này, nên muốn đổi luật an toàn
// (cho phép ảnh ngoài, đổi chính sách bảo mật...) chỉ cần sửa ở đây.
//
// Cách làm:
//   - Trang xem trước chạy trong <iframe sandbox=""> (tắt JavaScript, form, popup, cookie).
//   - Ngoài ra chèn thẻ Content-Security-Policy NGAY ĐẦU tài liệu để chặn mọi tài nguyên tải từ ngoài
//     (script, CSS ngoài, font, ảnh, frame...). Chỉ cho CSS viết ngay trong trang (<style>, style="...")
//     và ảnh/font nhúng dạng data: URI. Nhờ vậy giáo viên không bị lộ IP và không vô tình mở
//     nội dung lạ từ internet khi chấm bài.
//   - Bài HTML : hiển thị đúng trang học sinh nộp (bỏ DOCTYPE của học sinh, dùng DOCTYPE HTML5 của hệ thống).
//   - Bài CSS  : ghép CSS của học sinh vào trang HTML mẫu của giáo viên (assignments.html_template).
//                Chưa có trang mẫu thì dùng một trang mẫu có sẵn (preview_default_template).
//
// Các hàm:
//   preview_supported($language)                 -> true nếu là 'html' hoặc 'css'
//   build_preview_html($language, $code, $tpl)   -> chuỗi HTML hoàn chỉnh cho khung xem trước (HÀM CHÍNH)
//   preview_iframe($language, $code, $tpl, ...)  -> thẻ <iframe> hoàn chỉnh (đã sandbox + escape srcdoc)
//   preview_parts_json($language, $tpl)          -> JSON cho JavaScript để xem trước trực tiếp khi gõ
//
// Xem trước trực tiếp bằng JavaScript (không gọi máy chủ), trong view_assignment.php:
//   const P = [kết quả của preview_parts_json($asg['language'], $asg['html_template']) in ra bằng thẻ echo];
//   function dung(code) {
//       if (P.strip_doctype) code = code.replace(/^\s*<!DOCTYPE[^>]*>/i, '');
//       if (P.escape_style)  code = code.replace(/<\/style/gi, '<\\/style');
//       return P.head + code + P.tail;
//   }
//   iframe.srcdoc = dung(textarea.value);
// (hai bước làm sạch trong dung() phải giống hệt build_preview_html() ở dưới)
// =============================================

// Cho phép ảnh tải từ internet (https) trong khung xem trước? Mặc định KHÔNG (an toàn hơn).
// Đổi thành true nếu học sinh hay dùng <img src="https://..."> và bạn chấp nhận rủi ro đó.
if (!defined('PREVIEW_ALLOW_REMOTE_IMAGES')) define('PREVIEW_ALLOW_REMOTE_IMAGES', false);

/** Bài thuộc loại nào có xem trước? */
function preview_supported($language) {
    return in_array($language, ['html', 'css'], true);
}

/** Giá trị của chính sách bảo mật (CSP) đặt trong khung xem trước. */
function preview_csp() {
    $img = "img-src data:" . (PREVIEW_ALLOW_REMOTE_IMAGES ? " https:" : "");
    return "default-src 'none'; style-src 'unsafe-inline'; $img; font-src data:; "
         . "form-action 'none'; base-uri 'none'";
}

/** Thẻ meta CSP, luôn đặt ngay sau DOCTYPE, trước mọi nội dung của học sinh. */
function preview_csp_meta() {
    return '<meta http-equiv="Content-Security-Policy" content="' . htmlspecialchars(preview_csp(), ENT_QUOTES) . '">';
}

/** Trang HTML mẫu dùng khi bài CSS chưa có trang mẫu của giáo viên. */
function preview_default_template() {
    return <<<'HTML'
<!DOCTYPE html>
<html lang="vi">
<head>
<meta charset="utf-8">
<title>Trang mẫu</title>
</head>
<body>
<header>
    <h1>Tiêu đề chính của trang</h1>
    <nav><a href="#">Trang chủ</a> | <a href="#">Giới thiệu</a> | <a href="#">Liên hệ</a></nav>
</header>
<main>
    <h2>Tiêu đề phụ</h2>
    <p>Đây là một đoạn văn bản mẫu có <a href="#">một liên kết</a>, <strong>chữ đậm</strong> và <em>chữ nghiêng</em>.</p>
    <ul>
        <li>Mục thứ nhất</li>
        <li>Mục thứ hai</li>
        <li>Mục thứ ba</li>
    </ul>
    <div class="box">Một khối div có class "box"</div>
    <table border="1">
        <tr><th>Cột A</th><th>Cột B</th></tr>
        <tr><td>Ô 1</td><td>Ô 2</td></tr>
    </table>
</main>
<footer><p>Chân trang</p></footer>
</body>
</html>
HTML;
}

/**
 * Chia tài liệu xem trước thành 3 phần: head + (code của học sinh đã làm sạch) + tail.
 * Trả về null nếu loại bài không có xem trước.
 *   head, tail    : chuỗi đặt trước / sau code
 *   strip_doctype : true -> phải bỏ DOCTYPE đầu code (bài HTML)
 *   escape_style  : true -> phải thay "</style" trong code bằng "<\/style" (bài CSS, không cho thoát khỏi thẻ <style>)
 */
function preview_parts($language, $template = null) {
    $doctype = '<!DOCTYPE html>';
    $meta    = preview_csp_meta();

    if ($language === 'html') {
        return [
            'head'          => $doctype . $meta . "\n",
            'tail'          => '',
            'strip_doctype' => true,
            'escape_style'  => false,
        ];
    }

    if ($language === 'css') {
        $tpl = trim((string)$template) !== '' ? (string)$template : preview_default_template();
        $tpl = preg_replace('/^\s*<!DOCTYPE[^>]*>/i', '', $tpl);   // dùng DOCTYPE của hệ thống

        // CSS của học sinh đặt cuối <head> của trang mẫu (để được ưu tiên hơn CSS có sẵn trong trang mẫu).
        // Trang mẫu không có </head> thì đặt ở cuối tài liệu.
        if (preg_match('/<\/head\s*>/i', $tpl, $m, PREG_OFFSET_CAPTURE)) {
            $pos  = $m[0][1];
            $head = $doctype . $meta . substr($tpl, 0, $pos) . "<style>\n";
            $tail = "\n</style>" . substr($tpl, $pos);
        } else {
            $head = $doctype . $meta . $tpl . "<style>\n";
            $tail = "\n</style>";
        }
        return ['head' => $head, 'tail' => $tail, 'strip_doctype' => false, 'escape_style' => true];
    }

    return null;
}

/** Cùng nội dung với preview_parts() nhưng ở dạng JSON an toàn để nhúng vào thẻ <script>. */
function preview_parts_json($language, $template = null) {
    return json_encode(
        preview_parts($language, $template),
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
    );
}

/**
 * HÀM CHÍNH: dựng chuỗi HTML hoàn chỉnh để đưa vào khung xem trước (thuộc tính srcdoc).
 * $language 'html' | 'css'; $code là code học sinh nộp; $template là trang mẫu (chỉ bài CSS).
 * Loại bài không hỗ trợ -> trả về chuỗi rỗng.
 */
function build_preview_html($language, $code, $template = null) {
    $p = preview_parts($language, $template);
    if ($p === null) return '';

    $code = (string)$code;
    if ($p['strip_doctype']) $code = preg_replace('/^\s*<!DOCTYPE[^>]*>/i', '', $code);
    if ($p['escape_style'])  $code = str_ireplace('</style', '<\\/style', $code);

    return $p['head'] . $code . $p['tail'];
}

/**
 * Thẻ <iframe> hoàn chỉnh cho khung xem trước: luôn có sandbox="" và srcdoc đã escape.
 * $style: CSS của khung (mặc định rộng 100%, cao 420px); $id: id của thẻ (để JavaScript cập nhật srcdoc).
 */
function preview_iframe($language, $code, $template = null,
                        $style = 'width:100%; height:420px; border:1px solid #dee2e6; background:#fff;', $id = '') {
    if (!preview_supported($language)) return '';
    $doc = build_preview_html($language, $code, $template);
    return '<iframe'
        . ($id !== '' ? ' id="' . htmlspecialchars($id, ENT_QUOTES) . '"' : '')
        . ' title="Xem trước" sandbox="" referrerpolicy="no-referrer"'
        . ' style="' . htmlspecialchars($style, ENT_QUOTES) . '"'
        . ' srcdoc="' . htmlspecialchars($doc, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></iframe>';
}