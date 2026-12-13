<?php

namespace App\Enums;

enum InventoryAdjustment: int
{
    case DEFECTIVE = 1;
    case BROKEN = 2;
    case LOST = 3;
    case COUNT_SHORTAGE = 4;
    case LOSS = 5;
    case DAMAGED_WAREHOUSE = 6;

    public static function reasons(): array
    {
        return [self::DEFECTIVE, self::BROKEN, self::LOST, self::COUNT_SHORTAGE];
    }

    public static function destinations(): array
    {
        return [self::LOSS, self::DAMAGED_WAREHOUSE];
    }

    public function label(): string
    {
        return match ($this) {
            self::DEFECTIVE => __('معیوب'),
            self::BROKEN => __('شکسته'),
            self::LOST => __('گمشده'),
            self::COUNT_SHORTAGE => __('کسری شمارش'),
            self::LOSS => __('ثبت زیان قطعی'),
            self::DAMAGED_WAREHOUSE => __('انبار معیوب'),
        };
    }
}
