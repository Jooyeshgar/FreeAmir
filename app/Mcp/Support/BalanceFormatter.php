<?php

namespace App\Mcp\Support;

/**
 * Describes ledger balances for MCP responses.
 *
 * Transactions store credit as positive and debit as negative values, so a negative net value is a debtor balance.
 */
class BalanceFormatter
{
    /**
     * @return array{balance: float, balance_status: string, balance_status_code: string}
     */
    public static function describe(float|int $netValue): array
    {
        $netValue = round((float) $netValue, 2);
        [$status, $code] = match (true) {
            $netValue < 0 => [__('Debtor'), 'debtor'],
            $netValue > 0 => [__('Creditor'), 'creditor'],
            default => [__('Settled (zero)'), 'settled'],
        };

        return [
            'balance' => abs($netValue),
            'balance_status' => $status,
            'balance_status_code' => $code,
        ];
    }

    public static function jalaliDate(?string $date): ?string
    {
        if ($date === null || $date === '') {
            return null;
        }

        [$year, $month, $day] = gregorian_to_jalali((int) substr($date, 0, 4), (int) substr($date, 5, 2), (int) substr($date, 8, 2));

        return sprintf('%04d/%02d/%02d', $year, $month, $day);
    }
}
