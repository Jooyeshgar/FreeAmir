<?php

namespace Tests\Unit;

use App\Services\ChartCalendar;
use Brick\Math\BigDecimal;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

class ChartCalendarTest extends TestCase
{
    public function test_month_ranges_include_february_29_and_clip_both_ends(): void
    {
        $from = Carbon::parse('2024-01-31 16:00:00', 'Asia/Tehran');
        $to = Carbon::parse('2024-03-01 09:00:00', 'Asia/Tehran');

        $this->assertSame([
            '2024-01' => ['2024-01-31', '2024-01-31'],
            '2024-02' => ['2024-02-01', '2024-02-29'],
            '2024-03' => ['2024-03-01', '2024-03-01'],
        ], ChartCalendar::gregorianMonthRanges($from, $to));
        $this->assertSame(['2024-01' => 1, '2024-02' => 29, '2024-03' => 1], ChartCalendar::gregorianMonthDays($from, $to));
        $this->assertSame(['2024-01' => 'Jan 2024', '2024-02' => 'Feb 2024', '2024-03' => 'Mar 2024'], ChartCalendar::gregorianMonths($from, $to));
    }

    #[TestWith(['0.05', '0.03', '0.02'])]
    #[TestWith(['-0.05', '-0.03', '-0.02'])]
    public function test_proration_assigns_the_rounding_difference_to_the_last_month(string $amount, string $first, string $last): void
    {
        $shares = ChartCalendar::prorate($amount, ['2024-12' => 1, '2025-01' => 1]);

        $this->assertSame(['2024-12' => $first, '2025-01' => $last], array_map(strval(...), $shares));
        $this->assertSame($amount, (string) BigDecimal::sum(...array_values($shares)));
    }
}
