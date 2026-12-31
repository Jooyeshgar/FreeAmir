<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Reject prices that would overflow the decimal column that stores them.
 */
class FitsPriceColumn implements ValidationRule
{
    public const PRODUCT_MAX = 9999999999.99;   // decimal(12, 2)

    public const SERVICE_MAX = 99999999.99;     // decimal(10, 2)

    public function __construct(private readonly float $max) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (self::exceeds($value, $this->max)) {
            $fail('validation.max.numeric')->translate(['max' => number_format($this->max, 2)]);
        }
    }

    public static function exceeds(mixed $value, float $max): bool
    {
        // Arrays and other non-scalars are left to the type rules.
        if (! is_scalar($value)) {
            return false;
        }

        // The column rounds to two decimals, so compare the value as it would be stored.
        return round((float) str_replace(',', '', toEnglish((string) $value)), 2) > $max;
    }
}
