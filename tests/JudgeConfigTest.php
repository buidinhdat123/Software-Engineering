<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// Vị trí: chamdiem/tests/JudgeConfigTest.php
// Chức năng được kiểm thử: chuẩn hóa giới hạn thời gian / bộ nhớ khi giáo viên tạo bài tập
//   - judge_clamp_time($v)   : thời gian chạy mỗi test (giây)
//   - judge_clamp_memory($v) : bộ nhớ tối đa (MB)
// Nguồn: chamdiem/config/judge_config.php (hàm thuần, không gọi CSDL, không dùng session)
require_once dirname(__DIR__) . '/config/judge_config.php';

final class JudgeConfigTest extends TestCase
{
    // -----------------------------------------------------------------
    // Kiểm tra tính hợp lệ của cấu hình (min <= mặc định <= max)
    // -----------------------------------------------------------------

    public function testCauHinhThoiGianHopLe(): void
    {
        $this->assertLessThanOrEqual(JUDGE_MAX_TIME_LIMIT, JUDGE_DEFAULT_TIME_LIMIT);
        $this->assertGreaterThanOrEqual(JUDGE_MIN_TIME_LIMIT, JUDGE_DEFAULT_TIME_LIMIT);
    }

    public function testCauHinhBoNhoHopLe(): void
    {
        $this->assertLessThanOrEqual(JUDGE_MAX_MEMORY_MB, JUDGE_DEFAULT_MEMORY_MB);
        $this->assertGreaterThanOrEqual(JUDGE_MIN_MEMORY_MB, JUDGE_DEFAULT_MEMORY_MB);
    }

    // -----------------------------------------------------------------
    // judge_clamp_time()
    // -----------------------------------------------------------------

    #[DataProvider('thoiGianProvider')]
    public function testJudgeClampTime(mixed $input, int $expected): void
    {
        $this->assertSame($expected, judge_clamp_time($input));
    }

    public static function thoiGianProvider(): array
    {
        return [
            'giá trị nằm trong khoảng'          => [10, 10],
            'đúng bằng giá trị nhỏ nhất'        => [JUDGE_MIN_TIME_LIMIT, JUDGE_MIN_TIME_LIMIT],
            'đúng bằng giá trị lớn nhất'        => [JUDGE_MAX_TIME_LIMIT, JUDGE_MAX_TIME_LIMIT],
            'vượt giá trị lớn nhất 1 đơn vị'    => [JUDGE_MAX_TIME_LIMIT + 1, JUDGE_MAX_TIME_LIMIT],
            'vượt rất xa giá trị lớn nhất'      => [100000, JUDGE_MAX_TIME_LIMIT],
            'bằng 0 -> mặc định'                => [0, JUDGE_DEFAULT_TIME_LIMIT],
            'số âm -> mặc định'                 => [-3, JUDGE_DEFAULT_TIME_LIMIT],
            'null -> mặc định'                  => [null, JUDGE_DEFAULT_TIME_LIMIT],
            'chuỗi rỗng -> mặc định'            => ['', JUDGE_DEFAULT_TIME_LIMIT],
            'chuỗi chữ -> mặc định'             => ['abc', JUDGE_DEFAULT_TIME_LIMIT],
            'chuỗi số từ form'                  => ['10', 10],
            'chuỗi số vượt max'                 => ['999', JUDGE_MAX_TIME_LIMIT],
            'số thực bị cắt phần thập phân'     => [7.9, 7],
            'chuỗi bắt đầu bằng số'             => ['12abc', 12],
        ];
    }

    public function testJudgeClampTimeLuonTraVeSoNguyenTrongKhoang(): void
    {
        foreach ([-100, -1, 0, 1, 5, 30, 31, 500, null, '', 'x'] as $v) {
            $r = judge_clamp_time($v);
            $this->assertIsInt($r);
            $this->assertGreaterThanOrEqual(JUDGE_MIN_TIME_LIMIT, $r);
            $this->assertLessThanOrEqual(JUDGE_MAX_TIME_LIMIT, $r);
        }
    }

    // -----------------------------------------------------------------
    // judge_clamp_memory()
    // -----------------------------------------------------------------

    #[DataProvider('boNhoProvider')]
    public function testJudgeClampMemory(mixed $input, int $expected): void
    {
        $this->assertSame($expected, judge_clamp_memory($input));
    }

    public static function boNhoProvider(): array
    {
        return [
            'giá trị nằm trong khoảng'          => [512, 512],
            'đúng bằng giá trị nhỏ nhất'        => [JUDGE_MIN_MEMORY_MB, JUDGE_MIN_MEMORY_MB],
            'đúng bằng giá trị lớn nhất'        => [JUDGE_MAX_MEMORY_MB, JUDGE_MAX_MEMORY_MB],
            'thấp hơn nhỏ nhất 1 đơn vị'        => [JUDGE_MIN_MEMORY_MB - 1, JUDGE_MIN_MEMORY_MB],
            'cao hơn lớn nhất 1 đơn vị'         => [JUDGE_MAX_MEMORY_MB + 1, JUDGE_MAX_MEMORY_MB],
            'quá nhỏ (dương) -> nâng lên min'   => [1, JUDGE_MIN_MEMORY_MB],
            'quá lớn -> hạ xuống max'           => [999999, JUDGE_MAX_MEMORY_MB],
            'bằng 0 -> mặc định'                => [0, JUDGE_DEFAULT_MEMORY_MB],
            'số âm -> mặc định'                 => [-1, JUDGE_DEFAULT_MEMORY_MB],
            'null (bài cũ chưa có) -> mặc định' => [null, JUDGE_DEFAULT_MEMORY_MB],
            'chuỗi rỗng -> mặc định'            => ['', JUDGE_DEFAULT_MEMORY_MB],
            'chuỗi chữ -> mặc định'             => ['abc', JUDGE_DEFAULT_MEMORY_MB],
            'chuỗi số từ form'                  => ['128', 128],
            'số thực bị cắt phần thập phân'     => [64.7, 64],
        ];
    }

    public function testJudgeClampMemoryLuonTraVeSoNguyenTrongKhoang(): void
    {
        foreach ([-100, 0, 1, 31, 32, 256, 1024, 1025, 99999, null, '', 'x'] as $v) {
            $r = judge_clamp_memory($v);
            $this->assertIsInt($r);
            $this->assertGreaterThanOrEqual(JUDGE_MIN_MEMORY_MB, $r);
            $this->assertLessThanOrEqual(JUDGE_MAX_MEMORY_MB, $r);
        }
    }
}
