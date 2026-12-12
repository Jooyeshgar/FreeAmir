<?php

namespace App\Enums;

enum InvoicePaymentStatus: int
{
    case UNPAID = 1;

    case PARTIALLY_PAID = 2;

    case PAID = 3;

    case OVERPAID = 4;

    public static function fromAmounts(float $paid, float $payable): self
    {
        return match (true) {
            $paid <= 0.0 => self::UNPAID,
            $paid + 0.001 < $payable => self::PARTIALLY_PAID,
            $paid - 0.001 > $payable => self::OVERPAID,
            default => self::PAID,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::UNPAID => __('Unpaid'),
            self::PARTIALLY_PAID => __('Partially paid'),
            self::PAID => __('Paid'),
            self::OVERPAID => __('Overpaid'),
        };
    }
}
