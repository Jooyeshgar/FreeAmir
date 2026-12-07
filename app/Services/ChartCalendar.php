<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\Carbon;

class ChartCalendar
{
    /** @return array<string, string> Gregorian month labels keyed by YYYY-MM. */
    public static function gregorianMonths(Carbon $from, Carbon $to): array
    {
        $months = [];

        for ($month = $from->copy()->startOfMonth(); $month->lte($to); $month->addMonth()) {
            $months[$month->format('Y-m')] = $month->format('M Y');
        }

        return $months;
    }

    /** @return array<string, array{0: string, 1: string}> Inclusive date ranges clipped to the selected period. */
    public static function gregorianMonthRanges(Carbon $from, Carbon $to): array
    {
        $ranges = [];

        for ($month = $from->copy()->startOfMonth(); $month->lte($to); $month->addMonth()) {
            $ranges[$month->format('Y-m')] = [
                $month->copy()->max($from)->toDateString(),
                $month->copy()->endOfMonth()->min($to)->toDateString(),
            ];
        }

        return $ranges;
    }

    /** @return array<string, int> Number of inclusive days in each Gregorian month. */
    public static function gregorianMonthDays(Carbon $from, Carbon $to): array
    {
        return array_map(
            fn (array $range) => (int) Carbon::parse($range[0])->diffInDays(Carbon::parse($range[1])) + 1,
            self::gregorianMonthRanges($from, $to),
        );
    }

    /** @return array<string, BigDecimal> Amount distributed by calendar days, with any rounding remainder in the final month. */
    public static function prorate(float|string $amount, array $daysByMonth): array
    {
        $days = array_sum($daysByMonth);
        $amount = BigDecimal::of($amount)->toScale(2, RoundingMode::HalfUp);
        $remaining = $amount;
        $shares = [];

        foreach ($daysByMonth as $month => $monthDays) {
            $share = $month === array_key_last($daysByMonth)
                ? $remaining
                : $amount->multipliedBy($monthDays)->dividedBy($days, 2, RoundingMode::HalfUp);
            $shares[$month] = $share;
            $remaining = $remaining->minus($share);
        }

        return $shares;
    }
}
