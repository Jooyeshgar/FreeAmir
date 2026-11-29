<?php

namespace App\Enums;

enum MoadianStatus: string
{
    case SUCCESS = 'SUCCESS';

    case FAILED = 'FAILED';

    case UNKNOWN = 'UNKNOWN';

    public static function fromData(?string $status): ?self
    {
        if ($status === null) {
            return null;
        }

        return self::tryFrom(strtoupper($status));
    }

    public static function fromHistory(array $data): ?self
    {
        $status = $data['status'] ?? null;
        $referenceNumber = $data['referenceNumber'] ?? null;

        if ($status === null && is_string($referenceNumber) && trim($referenceNumber) !== '') {
            return self::UNKNOWN;
        }

        return is_string($status) ? self::fromData($status) : null;
    }

    public function label(): string
    {
        return match ($this) {
            self::SUCCESS => __('SUCCESS'),
            self::FAILED => __('FAILED'),
            self::UNKNOWN => __('UNKNOWN'),
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::SUCCESS => 'badge-success',
            self::FAILED => 'badge-error',
            self::UNKNOWN => 'badge-warning',
        };
    }

    public function isSuccess(): bool
    {
        return $this === self::SUCCESS;
    }

    public function isSent(): bool
    {
        return $this === self::SUCCESS || $this === self::UNKNOWN;
    }

    public function isFailed(): bool
    {
        return $this === self::FAILED;
    }
}
