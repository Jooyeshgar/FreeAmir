<?php

use App\Models\FiscalYear;
use Carbon\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

function getActiveFiscalYear(): int
{
    $configuredFiscalYearId = config('active-fiscal-year-id');
    if ($configuredFiscalYearId !== null) {
        return (int) $configuredFiscalYearId;
    }

    $cookieFiscalYearId = Cookie::get('active-fiscal-year-id');
    if ($cookieFiscalYearId !== null) {
        return (int) $cookieFiscalYearId;
    }

    // During tests/CLI execution there may be no request cookie. Use the
    // first persisted fiscal year deterministically; fresh databases still use 1
    // until the fiscal years table is available.
    try {
        return (int) (FiscalYear::orderBy('id')->value('id') ?? 1);
    } catch (Throwable) {
        return 1;
    }
}

/**
 * Format a number with separators, parentheses for negatives,
 * and optionally convert to Farsi if the locale is Persian.
 *
 * @param  float|int  $number
 * @return string
 */
function formatNumber($number)
{
    $locale = App::getLocale();
    $isPersian = $locale === 'fa' || $locale === 'fa_IR';
    $formattedNumber = number_format(abs($number), 2);

    $formattedNumber = rtrim($formattedNumber, '0');
    $formattedNumber = rtrim($formattedNumber, '.');

    if ($isPersian) {
        $formattedNumber = convertToFarsi($formattedNumber);
    }

    if ($number < 0) {
        $formattedNumber = "($formattedNumber)";
    }

    return $formattedNumber;
}

/**
 * Format a monetary amount using a compact magnitude and the configured currency.
 *
 * @return array{value: string, unit: string, formatted: string}
 */
function formatCompactCurrencyParts(int|float|string $amount, ?string $currency = null): array
{
    $amount = (float) $amount;
    $absoluteAmount = abs($amount);
    [$scale, $magnitude] = match (true) {
        $absoluteAmount >= 1_000_000_000 => [1_000_000_000, 'Billion'],
        $absoluteAmount >= 1_000_000 => [1_000_000, 'Million'],
        $absoluteAmount >= 1_000 => [1_000, 'Thousand'],
        default => [1, null],
    };

    $currency ??= config('amir.currency') ?? __('Rial');
    $value = formatNumber($amount / $scale);
    $unit = $magnitude ? __($magnitude).' '.$currency : $currency;

    return [
        'value' => $value,
        'unit' => $unit,
        'formatted' => $value.' '.$unit,
    ];
}

/**
 * Format a monetary amount as a compact value and unit in one string.
 */
function formatCompactCurrency(int|float|string $amount, ?string $currency = null): string
{
    return formatCompactCurrencyParts($amount, $currency)['formatted'];
}

function formatDocumentNumber(int|float|string|null $number)
{
    // old() yields null when a form is redisplayed with an empty number field.
    if ($number === null || $number === '') {
        return '';
    }

    if (is_string($number) && preg_match('/^-?(?:0|[1-9]\d*)(?:\.\d{1,2})?$/D', $number)) {
        [$whole, $fraction] = explode('.', $number, 2) + [1 => ''];
        $formatted = (int) $fraction === 0 ? (string) (int) $whole : $whole.'/'.str_pad($fraction, 2, '0');

        return convertToFarsi($formatted);
    }

    $number = (float) $number;
    if (floor($number) == $number) {
        return convertToFarsi(intval($number));
    }

    $documentNumber = convertToFarsi(number_format($number, 2, '/', ''));

    return $documentNumber;
}

/**
 * Return the number of days in a Jalali month.
 */
function getDaysInJalaliMonth(int $jy, int $month): int
{
    if ($month < 1 || $month > 12) {
        throw new InvalidArgumentException(__('Month number must be between 1 and 12. Given: :month', ['month' => $month]));
    }

    if ($month <= 6) {
        return 31;
    }

    if ($month <= 11) {
        return 30;
    }

    return jcheckdate(12, 30, $jy) ? 30 : 29;
}

function formatDate(Carbon|string|null $date, $format = 'Y/m/d')
{
    if (is_null($date)) {
        return '';
    }
    if (is_string($date)) {
        try {
            $date = Carbon::parse($date);
        } catch (Exception $e) {
            $date = Carbon::createFromFormat('Y-m-d', $date);
        }
    }

    $locale = App::getLocale();
    if ($locale === 'fa' || $locale === 'fa_IR') {
        $timestamp = $date->timestamp ?? now()->timestamp;

        return jdate($format, $timestamp);
    }

    return $date->format($format);
}

function formatDateTime(Carbon|string|null $date)
{
    if (is_null($date)) {
        return '';
    }
    if (is_string($date)) {
        try {
            $date = Carbon::parse($date);
        } catch (Exception $e) {
            $date = Carbon::createFromFormat('Y-m-d H:i:s', $date);
        }
    }

    $locale = App::getLocale();
    if ($locale === 'fa' || $locale === 'fa_IR') {
        $jalaliDate = gregorian_to_jalali_date($date ?? now());
        $time = ($date ?? now())->format('H:i');

        return convertToFarsi($jalaliDate.' '.$time);
    }

    return $date->format('Y-m-d H:i');
}

function formatMinimalDate(?Carbon $date)
{
    if (is_null($date)) {
        return '';
    }

    $locale = App::getLocale();
    if ($locale === 'fa' || $locale === 'fa_IR') {
        return jdate('m/d', $date->timestamp ?? now());
    }

    return $date->format('m-d');
}

function formatCode(?string $code)
{
    if (is_null($code)) {
        return '';
    }

    $chunks = str_split($code, 3);

    $code = implode('/', $chunks);

    if (in_array(App::getLocale(), ['fa', 'fa_IR'])) {
        $code = convertToFarsi($code);
    }

    return $code;
}

/**
 * Format a minute count as H:i and localize digits for Persian locale.
 */
function formatMinutesAsTime($minutes, bool $allowNegative = false): string
{
    $rawMinutes = (int) $minutes;
    $isNegative = $allowNegative && $rawMinutes < 0;
    $totalMinutes = $allowNegative ? abs($rawMinutes) : max(0, $rawMinutes);

    if ($totalMinutes == 0) {
        $formatted = '0';
    } else {
        $formatted = ($isNegative ? '-' : '').sprintf('%02d:%02d', intdiv($totalMinutes, 60), $totalMinutes % 60);
    }

    if (in_array(App::getLocale(), ['fa', 'fa_IR'])) {
        return convertToFarsi($formatted);
    }

    return $formatted;
}

/**
 * Normalize structured CSV values without changing separators or leading zeros.
 */
function csvNumber(int|float|string|null $value): string
{
    return toEnglish((string) $value);
}

/**
 * Convert a number string to Farsi digits.
 *
 * @param  string  $number
 * @return string
 */
function convertToFarsi($number)
{
    $farsiDigits = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
    $englishDigits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    return str_replace($englishDigits, $farsiDigits, $number);
}

/**
 * Convert a number string to English digits.
 *
 * @param  string  $number
 * @return string
 */
function toEnglish($number)
{
    $farsiDigits = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
    $englishDigits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    return str_replace($farsiDigits, $englishDigits, $number);
}

/**
 * Localize a number's digits based on the current application locale.
 *
 * When the locale is Persian (fa/fa_IR) the digits are converted to Farsi,
 * otherwise they are normalized to English. Centralizes the digit-localization
 * logic that was previously scattered across views as direct convertToFarsi()
 * calls.
 *
 * @param  string|int|float|null  $number
 * @return string
 */
function localizeNumber($number)
{
    $locale = App::getLocale();

    if ($locale === 'fa' || $locale === 'fa_IR') {
        return convertToFarsi($number);
    }

    return toEnglish($number);
}

/**
 * Convert a string number from Persian or English to a float.
 *
 * @param  mixed  $number
 * @return float
 */
function convertToFloat($number)
{
    $farsiDigits = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', ','];
    $englishDigits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', ''];

    $convertedNumber = str_replace($farsiDigits, $englishDigits, $number);

    $cleanedNumber = preg_replace('/[^0-9\.-]/', '', $convertedNumber);

    $cleanedNumber = preg_replace('/\.(?=.*\.)/', '', $cleanedNumber);

    return floatval($cleanedNumber);
}

/**
 * Convert a string number from Persian or English to a int.
 *
 * @param  mixed  $number
 * @return float
 */
function convertToInt($number)
{
    $farsiDigits = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', ','];
    $englishDigits = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', ''];

    $convertedNumber = str_replace($farsiDigits, $englishDigits, $number);

    $cleanedNumber = preg_replace('/[^0-9\.-]/', '', $convertedNumber);

    $cleanedNumber = preg_replace('/\.(?=.*\.)/', '', $cleanedNumber);

    return intval($cleanedNumber);
}

/**
 * Convert a date from Jalali to Gregorian based on locale.
 *
 * @param  string  $date  Date in 'YYYY/MM/DD' or 'YYYY-MM-DD' format
 * @return string Converted date in Gregorian format (if locale is Persian), otherwise original date
 */
function convertToGregorian($date)
{
    $locale = App::getLocale();

    if ($locale === 'fa' || $locale === 'fa_IR') {
        return jalali_to_gregorian_date($date);
    }

    return $date;
}

/**
 * Parse a Jalali (or Gregorian) date input from a form field and return a 'Y-m-d' Gregorian string.
 *
 * The calendar is detected from the value itself: a four-digit year >= 1700 is Gregorian,
 * smaller years are Jalali. Throws a ValidationException when the input is empty or cannot
 * be parsed, so the error is surfaced as a standard form error.
 *
 * @param  string|null  $date  Raw input value (Jalali 'YYYY/MM/DD' or Gregorian 'YYYY-MM-DD').
 * @param  string  $field  The request field name used in the validation error bag.
 * @return string Gregorian date in 'Y-m-d' format.
 *
 * @throws ValidationException
 */
function jalaliInputToGregorian(?string $date, string $field = 'date'): string
{
    if (empty($date)) {
        throw ValidationException::withMessages([
            $field => [__('validation.required', ['attribute' => $field])],
        ]);
    }

    $normalized = toEnglish(str_replace('-', '/', trim($date)));

    if (! preg_match('/^\d{4}\/\d{1,2}\/\d{1,2}$/', $normalized)) {
        throw ValidationException::withMessages([
            $field => [__('validation.date', ['attribute' => $field])],
        ]);
    }

    [$year, $month, $day] = array_map('intval', explode('/', $normalized));

    // The calendar is detected from the value itself (a four-digit year >= 1700
    // is Gregorian), not from the active locale, so results are identical
    // regardless of the application language.
    if ($year < 1700) {
        if (! jcheckdate($month, $day, $year)) {
            throw ValidationException::withMessages([
                $field => [__('validation.date', ['attribute' => $field])],
            ]);
        }

        $gregorian = jalali_to_gregorian_date($normalized);
    } else {
        if (! checkdate($month, $day, $year)) {
            throw ValidationException::withMessages([
                $field => [__('validation.date', ['attribute' => $field])],
            ]);
        }

        $gregorian = $normalized;
    }

    if (empty($gregorian)) {
        throw ValidationException::withMessages([
            $field => [__('validation.date', ['attribute' => $field])],
        ]);
    }

    try {
        return Carbon::createFromFormat('Y/m/d', $gregorian)->format('Y-m-d');
    } catch (Exception) {
        throw ValidationException::withMessages([
            $field => [__('validation.date', ['attribute' => $field])],
        ]);
    }
}

/**
 * Convert a date from Gregorian to Jalali based on locale.
 *
 * Accepts a Carbon instance or a date string in 'YYYY-MM-DD' or 'YYYY/MM/DD'.
 * When locale is Persian, returns a Jalali date string.
 * Optionally formats output as YYYY/MM/DD.
 *
 * @param  Carbon|string|null  $date
 * @param  bool  $padding  Whether to return Jalali date with padding (YYYY/MM/DD)
 * @return string
 */
function convertToJalali($date, $padding = false)
{
    $locale = App::getLocale();

    if ($locale !== 'fa' && $locale !== 'fa_IR') {
        return $date instanceof Carbon ? $date->format('Y-m-d') : (string) $date;
    }

    if (! $date) {
        $date = now();
    }

    if (! $date instanceof Carbon) {
        $date = Carbon::parse($date);
    }

    [$y, $m, $d] = gregorian_to_jalali($date->year, $date->month, $date->day);

    if ($padding) {
        return sprintf('%04d/%02d/%02d', $y, $m, $d);
    }

    return "$y/$m/$d";
}

if (! function_exists('model_route')) {
    /**
     * Convert a model class or instance to a route name.
     *
     * @param  string|object  $model  The model class name or instance
     * @param  string  $action  The action for the route (default: 'index')
     * @param  bool  $plural  Whether to pluralize the route name (default: true)
     * @return string The route name
     */
    function model_route($model, string $action = 'index', bool $plural = true): string
    {
        $routeName = is_object($model) ? class_basename($model) : $model;
        $routeName = Str::snake($routeName, '-');

        if ($plural) {
            $routeName = Str::plural($routeName);
        }

        return $routeName.'.'.$action;
    }
}
