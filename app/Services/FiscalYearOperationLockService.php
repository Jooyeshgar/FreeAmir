<?php

namespace App\Services;

use App\Models\Config;
use App\Models\FiscalYear;
use Closure;
use Illuminate\Support\Facades\DB;

class FiscalYearOperationLockService
{
    /**
     * Acquire the requested scopes before the operation reads or locks its records.
     * External-reference uniqueness always precedes inventory posting.
     * A null fiscal year resolves the active year inside the transaction.
     */
    public static function transaction(?int $fiscalYearId, Closure $operation, bool $inventoryPosting = true, bool $externalReference = false, int $attempts = 1): mixed
    {
        return DB::transaction(function () use ($fiscalYearId, $operation, $inventoryPosting, $externalReference) {
            if ($externalReference || $inventoryPosting) {
                $fiscalYearId ??= getActiveFiscalYear();
            }

            if ($externalReference) {
                self::lockExternalReferenceScope($fiscalYearId);
            }
            if ($inventoryPosting) {
                self::lockInventoryPostingScope($fiscalYearId);
            }

            return $operation();
        }, $attempts);
    }

    /**
     * Serialize external_reference_id checks and writes within a fiscal year.
     */
    public static function lockExternalReferenceScope(int $fiscalYearId): void
    {
        self::lockFiscalYearOperation($fiscalYearId, 'external_reference');
    }

    public static function lockInventoryPostingScope(int $fiscalYearId): void
    {
        self::lockFiscalYearOperation($fiscalYearId, 'inventory_posting');
    }

    private static function lockFiscalYearOperation(int $fiscalYearId, string $scope): void
    {
        // Keep fiscal-year closure serialized without blocking foreign-key checks on draft inserts.
        $fiscalYear = FiscalYear::withoutGlobalScopes()->whereKey($fiscalYearId)->sharedLock()->firstOrFail();
        app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);

        // Reserved config rows provide transaction-scoped write locks even in an empty fiscal year.
        DB::table('configs')->upsert(
            [
                'fiscal_year_id' => $fiscalYearId,
                'key' => 'operation_lock_'.$scope,
                'value' => '',
                'type' => 'internal',
                'category' => Config::OPERATION_LOCK_CATEGORY,
            ],
            ['key', 'fiscal_year_id'],
            ['key'],
        );
    }
}
