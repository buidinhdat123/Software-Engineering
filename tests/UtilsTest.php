<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

// Vị trí dự kiến: chamdiem/tests/UtilsTest.php
// Hàm được kiểm thử: chamdiem/judge/utils.php
require_once dirname(__DIR__) . '/judge/utils.php';

final class UtilsTest extends TestCase
{
    // -----------------------------------------------------------------
    // an_duong_dan(): chỉ ẩn phần thư mục dẫn đến file trong các
    // đường dẫn tạm có tên judge_* hoặc run_* theo logic hiện tại.
    // -----------------------------------------------------------------

    public function testAnDuongDanCheDuongDanWindows(): void
    {
        $error = 'File "D:\\Xampp\\htdocs\\chamdiem\\uploads\\tmp\\judge_2\\main.py", line 1';
        $this->assertSame('File "main.py", line 1', an_duong_dan($error));
    }

    public function testAnDuongDanCheDuongDanLinux(): void
    {
        $error = '/var/www/html/uploads/tmp/run_5_abcd123/main.cpp: In function main:';
        $this->assertSame('main.cpp: In function main:', an_duong_dan($error));
    }

    public function testAnDuongDanXuLyNhieuDuongDanTrongMotThongBao(): void
    {
        $error = 'File "C:\\temp\\judge_12\\main.py"; File "/tmp/run_7_a1b2/main.py"';
        $this->assertSame('File "main.py"; File "main.py"', an_duong_dan($error));
    }

    public function testAnDuongDanGiuNguyenThongBaoKhongCoDuongDan(): void
    {
        $error = 'SyntaxError: invalid syntax at line 3';
        $this->assertSame($error, an_duong_dan($error));
    }

    // -----------------------------------------------------------------
    // outputs_match(): so sánh output theo logic của judge/utils.php.
    // - Bỏ khoảng trắng cuối dòng và các dòng trống cuối output.
    // - Nếu không khớp nguyên văn sau chuẩn hóa, so sánh từng token.
    // - Token số được phép sai khác tuyệt đối tối đa 1e-5.
    // -----------------------------------------------------------------

    public function testOutputsMatchChuoiGiongNhau(): void
    {
        $this->assertTrue(outputs_match('Hello World', 'Hello World'));
    }

    public function testOutputsMatchBoQuaXuongDongCuoi(): void
    {
        $this->assertTrue(outputs_match("Hello World\n", 'Hello World'));
    }

    public function testOutputsMatchBoQuaKhoangTrangVaDongTrongCuoi(): void
    {
        $this->assertTrue(outputs_match("10 20  \n   \n", '10 20'));
    }

    public function testOutputsMatchChuanHoaXuongDongWindowsVaLinux(): void
    {
        $this->assertTrue(outputs_match("Dong 1\r\nDong 2\r\n", "Dong 1\nDong 2"));
    }

    public function testOutputsMatchBoQuaKhacBietKhoangTrangGiuaToken(): void
    {
        $this->assertTrue(outputs_match("10   20\n30", "10 20 30"));
    }

    public function testOutputsMatchChapNhanSaiSoThucNho(): void
    {
        $this->assertTrue(outputs_match('Diện tích là 3.141592', 'Diện tích là 3.14159'));
    }

    public function testOutputsMatchChapNhanSaiSoThucAmNho(): void
    {
        $this->assertTrue(outputs_match('-2.000004', '-2'));
    }

    public function testOutputsMatchTuChoiSaiSoThucLon(): void
    {
        $this->assertFalse(outputs_match('3.14', '3.14159'));
    }

    public function testOutputsMatchTuChoiSaiSoVuotNguong(): void
    {
        $this->assertFalse(outputs_match('1.00002', '1'));
    }

    public function testOutputsMatchChapNhanCachBieuDienSoKhacNhau(): void
    {
        $this->assertTrue(outputs_match('1e3', '1000.0'));
    }

    public function testOutputsMatchTuChoiSoTokenKhacNhau(): void
    {
        $this->assertFalse(outputs_match('10 20 30', '10 20'));
    }

    public function testOutputsMatchTuChoiGiaTriSoKhacNhau(): void
    {
        $this->assertFalse(outputs_match('10 21', '10 20'));
    }

    public function testOutputsMatchTuChoiVanBanKhacNhau(): void
    {
        $this->assertFalse(outputs_match('Accepted', 'Wrong Answer'));
    }

    public function testOutputsMatchPhanBietChuHoaChuThuong(): void
    {
        $this->assertFalse(outputs_match('Hello', 'hello'));
    }

    public function testOutputsMatchHoTroVanBanTiengViet(): void
    {
        $this->assertTrue(outputs_match("Xin chào\n", 'Xin chào'));
    }

    public function testOutputsMatchHaiOutputRong(): void
    {
        $this->assertTrue(outputs_match('', "  \n \n"));
    }

    public function testOutputsMatchChiMotOutputRong(): void
    {
        $this->assertFalse(outputs_match('', '1'));
    }

    // -----------------------------------------------------------------
    // judge_tom_tat(): đếm trạng thái theo thứ tự cố định của hệ thống.
    // OLE là trạng thái đã được bổ sung trong bản P2-01.
    // -----------------------------------------------------------------

    public function testJudgeTomTatDemDungCacTrangThai(): void
    {
        $statuses = ['AC', 'AC', 'WA', 'TLE', 'AC', 'MLE'];
        $this->assertSame('AC 3 · WA 1 · TLE 1 · MLE 1', judge_tom_tat($statuses));
    }

    public function testJudgeTomTatBaoGomOle(): void
    {
        $statuses = ['OLE', 'AC', 'RE', 'OLE', 'CE'];
        $this->assertSame('AC 1 · RE 1 · CE 1 · OLE 2', judge_tom_tat($statuses));
    }

    public function testJudgeTomTatSapXepTheoThuTuCoDinh(): void
    {
        $statuses = ['MLE', 'CE', 'RE', 'TLE', 'WA', 'AC', 'OLE'];
        $this->assertSame(
            'AC 1 · WA 1 · TLE 1 · RE 1 · CE 1 · MLE 1 · OLE 1',
            judge_tom_tat($statuses)
        );
    }

    public function testJudgeTomTatMangRong(): void
    {
        $this->assertSame('', judge_tom_tat([]));
    }

    public function testJudgeTomTatMotTrangThaiLapLai(): void
    {
        $this->assertSame('WA 3', judge_tom_tat(['WA', 'WA', 'WA']));
    }
}