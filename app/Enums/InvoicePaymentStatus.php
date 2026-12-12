<?php

namespace App\Enums;

enum InvoicePaymentStatus: string
{
    case UNPAID = 'unpaid';
    case PARTIALLY_PAID = 'partially_paid';
    case PAID = 'paid';
    case OVERPAID = 'overpaid';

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
