<?php

namespace App\Enums;

enum PaymentStatus: int
{
    case PENDING = 1;

    case APPROVED = 2;

    case UNAPPROVED = 3;

    public function label(): string
    {
        return match ($this) {
            self::PENDING => __('Payment awaiting approval'),
            self::APPROVED => __('Payment approved'),
            self::UNAPPROVED => __('Payment unapproved'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::PENDING => 'warning',
            self::APPROVED => 'success',
            self::UNAPPROVED => 'error',
        };
    }
}
