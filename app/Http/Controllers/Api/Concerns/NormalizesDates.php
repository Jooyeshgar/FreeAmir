<?php

namespace App\Http\Controllers\Api\Concerns;

use Closure;

trait NormalizesDates
{
    /**
     * Validation rule accepting a Jalali (1405/08/10) or Gregorian (2026-11-01)
     * date filter. A four-digit year >= 1700 is Gregorian; smaller years are Jalali.
     */
    protected function apiDateFilterRule(): Closure
    {
        $invalid = fn (string $attribute) => __('The :attribute must be a valid date in Jalali (1405/08/10) or Gregorian (2026-11-01) format.', ['attribute' => $attribute]);

        return function (string $attribute, mixed $value, $fail) use ($invalid): void {
            if (! $this->isValidApiDate((string) $value)) {
                $fail($invalid($attribute));
            }
        };
    }

    /**
     * Whether a Jalali (1405/08/10) or Gregorian (2026-11-01) date input is a
     * real calendar date. A four-digit year >= 1700 is Gregorian; smaller years
     * are Jalali.
     */
    protected function isValidApiDate(string $date): bool
    {
        $normalized = toEnglish(str_replace('-', '/', trim($date)));

        if (! preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $normalized, $parts)) {
            return false;
        }

        [$year, $month, $day] = array_map('intval', explode('/', $normalized));

        return $year < 1700
            ? jcheckdate($month, $day, $year)
            : checkdate($month, $day, $year);
    }

    /**
     * Convert a validated Jalali/Gregorian date filter to a Gregorian 'Y-m-d' string,
     * or null when the value is blank or was not validated.
     */
    protected function normalizeApiDate(?string $date): ?string
    {
        $normalized = toEnglish(str_replace('-', '/', trim((string) $date)));

        if (! preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $normalized, $parts)) {
            return null;
        }

        [$year, $month, $day] = [(int) $parts[1], (int) $parts[2], (int) $parts[3]];

        if ($year < 1700) {
            return jalali_to_gregorian_date($normalized, '-');
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Convert a validated date input to a Jalali 'Y/m/d' string so shared
     * services with Jalali-first normalization receive a consistent format.
     */
    protected function apiDateToJalaliInput(?string $date): ?string
    {
        $normalized = toEnglish(str_replace('-', '/', trim((string) $date)));

        if (! preg_match('/^(\d{4})\/(\d{1,2})\/(\d{1,2})$/', $normalized, $parts)) {
            return null;
        }

        [$year, $month, $day] = [(int) $parts[1], (int) $parts[2], (int) $parts[3]];

        if ($year < 1700) {
            return $normalized;
        }

        $jalali = gregorian_to_jalali_date(sprintf('%04d-%02d-%02d', $year, $month, $day), '/', '-');

        return $jalali === '' ? null : $jalali;
    }
}
