<?php

namespace App\Enums;

enum InventoryAdjustmentReason: int
{
    case DEFECTIVE = 1;
    case BROKEN = 2;
    case LOST = 3;
    case COUNT_SHORTAGE = 4;
    case LOSS = 5;
    case DAMAGED_WAREHOUSE = 6;
    case TRANSFER = 7;

    public static function reasons(): array
    {
        return [self::DEFECTIVE, self::BROKEN, self::LOST, self::COUNT_SHORTAGE, self::TRANSFER];
    }

    public static function destinations(): array
    {
        return [self::LOSS, self::DAMAGED_WAREHOUSE, self::TRANSFER];
    }

    public function label(): string
    {
        return match ($this) {
            self::DEFECTIVE => __('Defective'),
            self::BROKEN => __('Broken'),
            self::LOST => __('Lost'),
            self::COUNT_SHORTAGE => __('Count Shortage'),
            self::LOSS => __('Recognize final loss'),
            self::DAMAGED_WAREHOUSE => __('Damaged Warehouse'),
            self::TRANSFER => __('Transfer'),
        };
    }
}
