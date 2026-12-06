<?php

namespace App\Enums;

use ValueError;

enum InvoiceStatus: int
{
    case PENDING = 1;

    case PRE_INVOICE = 2;

    case APPROVED = 3;

    case UNAPPROVED = 4;

    case APPROVED_INACTIVE = 5;

    case REJECTED = 6;

    case READY_TO_APPROVE = 7;

    case PARTIALLY_PAID = 8;

    case PAID = 9;

    public function label(): string
    {
        return match ($this) {
            self::PENDING => __('pending'),
            self::PRE_INVOICE => __('Pre Invoice'),
            self::APPROVED => __('approved'),
            self::UNAPPROVED => __('unapproved'),
            self::APPROVED_INACTIVE => __('approved inactive'),
            self::REJECTED => __('rejected'),
            self::READY_TO_APPROVE => __('ready to approve'),
            self::PARTIALLY_PAID => __('Partially paid'),
            self::PAID => __('Paid'),
        };
    }

    public function valueName(): string
    {
        return match ($this) {
            self::PENDING => 'pending',
            self::PRE_INVOICE => 'pre_invoice',
            self::APPROVED => 'approved',
            self::UNAPPROVED => 'unapproved',
            self::APPROVED_INACTIVE => 'approved_inactive',
            self::REJECTED => 'rejected',
            self::READY_TO_APPROVE => 'ready_to_approve',
            self::PARTIALLY_PAID => 'partially_paid',
            self::PAID => 'paid',
        };
    }

    public static function valueNames(): array
    {
        return array_map(fn (self $case) => $case->valueName(), self::cases());
    }

    public static function fromName(self|int|string $value): self
    {
        return self::tryFromName($value) ?? throw new ValueError(sprintf('"%s" is not a valid %s', (string) $value, self::class));
    }

    public static function tryFromName(self|int|string|null $value): ?self
    {
        if ($value instanceof self) {
            return $value;
        }

        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return self::tryFrom((int) $value);
        }

        foreach (self::cases() as $case) {
            if ($case->valueName() === $value || $case->name === $value) {
                return $case;
            }
        }

        return null;
    }

    public const AWAITING_APPROVAL_ALIAS = 'awaiting_approval';

    /**
     * Statuses of invoices that are not approved yet.
     *
     * @return list<self>
     */
    public static function awaitingApproval(): array
    {
        return [self::PENDING, self::PRE_INVOICE, self::READY_TO_APPROVE, self::UNAPPROVED];
    }

    /**
     * Parse a comma-separated status filter (names, numeric values or the awaiting_approval alias).
     *
     * @return list<self>|null null when empty or any part is not a valid status
     */
    public static function resolveMany(string $value): ?array
    {
        $statuses = [];

        foreach (array_filter(array_map('trim', explode(',', $value)), fn (string $part) => $part !== '') as $part) {
            if (strtolower($part) === self::AWAITING_APPROVAL_ALIAS) {
                array_push($statuses, ...self::awaitingApproval());

                continue;
            }

            $status = self::tryFromName($part);
            if ($status === null) {
                return null;
            }

            $statuses[] = $status;
        }

        return $statuses === [] ? null : array_values(array_unique($statuses, SORT_REGULAR));
    }

    /**
     * Description of the status filter shared by the invoice MCP tools.
     */
    public static function filterDescription(): string
    {
        return 'One or several comma-separated values from: '.implode(', ', self::valueNames()).'. The alias "'.self::AWAITING_APPROVAL_ALIAS.'" means every invoice not yet approved ('
            .implode(', ', array_map(fn (self $status) => $status->valueName(), self::awaitingApproval())).'); use it for questions about unapproved or pending invoices. Numeric status values are also accepted.';
    }

    public static function approvedOrSettled(): array
    {
        return [self::APPROVED, self::PARTIALLY_PAID, self::PAID];
    }

    public function isApprovedOrSettled(): bool
    {
        return in_array($this, self::approvedOrSettled(), true);
    }

    public function isPartiallyPaid(): bool
    {
        return $this === self::PARTIALLY_PAID;
    }

    public function isPaid(): bool
    {
        return $this === self::PAID;
    }

    public function isPending(): bool
    {
        return $this === self::PENDING;
    }

    public function isReadyToApprove(): bool
    {
        return $this === self::READY_TO_APPROVE;
    }

    public function isPreInvoice(): bool
    {
        return $this === self::PRE_INVOICE;
    }

    public function isRejected(): bool
    {
        return $this === self::REJECTED;
    }

    public function isApprovedInactive(): bool
    {
        return $this === self::APPROVED_INACTIVE;
    }

    public function isApproved(): bool
    {
        return $this === self::APPROVED;
    }

    public function isUnapproved(): bool
    {
        return $this === self::UNAPPROVED;
    }
}
