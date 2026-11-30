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
}
