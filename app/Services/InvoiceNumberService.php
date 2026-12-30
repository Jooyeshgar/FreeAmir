<?php

namespace App\Services;

use App\DTO\DomainValidationMessage;
use App\Enums\InvoiceType;
use App\Models\FiscalYear;
use App\Models\Invoice;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InvoiceNumberService
{
    public const GROUPS = ['sales', 'purchases', 'beginning_inventory', 'inventory_adjustments'];

    public static function decimalNumber(int|float|string $number): string
    {
        if (is_float($number)) {
            return sprintf('%.2F', $number);
        }

        [$whole, $fraction] = explode('.', (string) $number, 2) + [1 => ''];

        return (string) (int) $whole.'.'.str_pad($fraction, 2, '0');
    }

    /** Confirmation applies to the submitted type, number, date, and invoice. */
    public function confirmationToken(string $type, int|string $number, string $date, ?int $invoiceId): string
    {
        return hash_hmac('sha256', implode('|', [$type, $number, $date, $invoiceId ?? '']), (string) config('app.key'));
    }

    /** Return the conflict text as a hard error for callers without an interactive confirmation (void, fiscal-year transfer); the text is worded as a warning. */
    public function orderViolation(InvoiceType|string $type, int|float $number, string $date, ?int $fiscalYearId = null, ?int $exceptInvoiceId = null, ?int $returnedInvoiceId = null): ?string
    {
        $conflict = $this->orderConflict($type, $number, $date, $fiscalYearId, $exceptInvoiceId, $returnedInvoiceId);

        return $conflict?->type === 'warning'
            ? $conflict->text.' '.__('If existing numbers are out of order, use the "Sort numbers" button on the invoices list.')
            : $conflict?->text;
    }

    /**
     * Check that giving an invoice this number and date keeps its sequence date-ordered: a higher number never has an earlier date.
     * Purchases (buy, return_buy) and sales (sell, return_sell) are separate sequences; a void belongs to the sequence of the invoice it references.
     * Conflicts with invoices sent to Moadian are blocking; other conflicts can be confirmed in the invoice form.
     */
    public function orderConflict(InvoiceType|string $type, int|float|string $number, string $date, ?int $fiscalYearId = null, ?int $exceptInvoiceId = null, ?int $returnedInvoiceId = null): ?DomainValidationMessage
    {
        $type = $type instanceof InvoiceType ? $type : InvoiceType::fromName($type);
        $referenceType = $type === InvoiceType::VOID ? Invoice::withoutGlobalScopes()->find($returnedInvoiceId)?->invoice_type : $type;
        $sequenceTypes = $this->sequenceTypes($referenceType);
        if ($sequenceTypes === null) {
            return null;
        }

        $fiscalYearId ??= (int) getActiveFiscalYear();
        $date = str_replace('/', '-', substr($date, 0, 10));
        $sequence = $this->sequenceQuery($sequenceTypes, $fiscalYearId)
            ->with('moadianHistories')
            ->when($exceptInvoiceId, fn ($query) => $query->whereKeyNot($exceptInvoiceId));
        $operand = $this->numberOperand($number);

        $conflicts = (clone $sequence)->where(fn ($query) => $query
            ->where(fn ($lower) => $lower->where('number', '<', $operand)->whereDate('date', '>', $date))
            ->orWhere(fn ($higher) => $higher->where('number', '>', $operand)->whereDate('date', '<', $date)))
            ->orderBy('number')->get();

        if ($conflicts->isEmpty()) {
            return null;
        }

        $sent = $conflicts->first(fn (Invoice $invoice) => $invoice->isSentToMoadian());
        if ($sent) {
            return new DomainValidationMessage('error', __('Invoice number :number would break the date order of the numbering sequence because invoice :other (dated :date) was sent to Moadian and keeps its number.', [
                'number' => $this->localizedNumber($number), 'other' => $this->localizedNumber($sent->number), 'date' => formatDate($sent->date, 'Y/m/d'),
            ]));
        }

        $other = $conflicts->first();

        return new DomainValidationMessage('warning', __('The invoice number you are saving or changing (:number) conflicts in order with invoice :other dated :date. A higher number should belong to a later date.', [
            'number' => $this->localizedNumber($number), 'other' => $this->localizedNumber($other->number), 'date' => formatDate($other->date, 'Y/m/d'),
        ]));
    }

    public function numberIsTaken(InvoiceType $type, float|string $number, int $fiscalYearId, ?int $returnedInvoiceId): bool
    {
        $referenceType = $type === InvoiceType::VOID ? Invoice::withoutGlobalScopes()->find($returnedInvoiceId)?->invoice_type : $type;
        $sequenceTypes = $this->sequenceTypes($referenceType);
        $operand = $this->numberOperand($number);

        if ($sequenceTypes && $this->sequenceQuery($sequenceTypes, $fiscalYearId)->where('number', $operand)->exists()) {
            return true;
        }

        return Invoice::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)
            ->where('invoice_type', $type)->where('number', $operand)->exists();
    }

    private function numberOperand(int|float|string $number): int|float|Closure
    {
        // Comparing a DECIMAL column with a string in MySQL can coerce both to floating point.
        return is_string($number)
            ? fn ($query) => $query->selectRaw('cast(? as decimal(16, 2))', [$number])
            : $number;
    }

    private function localizedNumber(int|float|string $number): string
    {
        return localizeNumber(rtrim(rtrim(self::decimalNumber($number), '0'), '.'));
    }

    /**
     * Default number for a new invoice of the given type (voids included in the sequence). Beginning inventory keeps its own per-type numbering.
     * With a date, the number follows the last invoice dated on or before it, so it never ranks above a later-dated invoice (e.g. a void with a manually high number);
     * when that number is already taken, or no date is given, it is the next number after the highest one in the sequence.
     */
    public function nextNumber(InvoiceType|string $type, ?int $fiscalYearId = null, ?string $date = null, ?int $returnedInvoiceId = null): int
    {
        $type = $type instanceof InvoiceType ? $type : InvoiceType::fromName($type);
        $fiscalYearId ??= (int) getActiveFiscalYear();
        // A void is numbered in the sequence of the invoice it references.
        $referenceType = $type === InvoiceType::VOID && $returnedInvoiceId ? Invoice::withoutGlobalScopes()->find($returnedInvoiceId)?->invoice_type : $type;
        $sequenceTypes = $this->sequenceTypes($referenceType);
        $query = fn () => $sequenceTypes
            ? $this->sequenceQuery($sequenceTypes, $fiscalYearId)
            : Invoice::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->where('invoice_type', $type->value);

        $highest = ((int) floor((float) ($query()->max('number') ?? 0))) + 1;
        if ($date === null || $sequenceTypes === null) {
            return $highest;
        }

        $date = str_replace('/', '-', substr($date, 0, 10));
        $candidate = ((int) floor((float) ($query()->whereDate('date', '<=', $date)->max('number') ?? 0))) + 1;

        return $query()->where('number', $candidate)->exists() ? $highest : $candidate;
    }

    /** @param list<InvoiceType> $sequenceTypes */
    private function sequenceQuery(array $sequenceTypes, int $fiscalYearId)
    {
        $typeValues = array_map(fn (InvoiceType $t) => $t->value, $sequenceTypes);

        return Invoice::withoutGlobalScopes()
            ->where('fiscal_year_id', $fiscalYearId)
            ->where(function ($query) use ($typeValues) {
                $query->whereIn('invoice_type', $typeValues)
                    ->orWhere(fn ($void) => $void->where('invoice_type', InvoiceType::VOID->value)
                        ->whereIn('returned_invoice_id', Invoice::withoutGlobalScopes()->select('id')->whereIn('invoice_type', $typeValues)));
            });
    }

    /** @return list<InvoiceType>|null */
    private function sequenceTypes(?InvoiceType $type): ?array
    {
        return match ($type) {
            InvoiceType::SELL, InvoiceType::RETURN_SELL => [InvoiceType::SELL, InvoiceType::RETURN_SELL],
            InvoiceType::BUY, InvoiceType::RETURN_BUY => [InvoiceType::BUY, InvoiceType::RETURN_BUY],
            default => null,
        };
    }

    /** Preview the new invoice number ranges per group in the active fiscal year without modifying any records. */
    public function preview(): array
    {
        $invoices = Invoice::query()->with('moadianHistories')->orderBy('date')->orderBy('id')->get();

        return $this->plan($invoices)['ranges'];
    }

    /** Reassign invoice numbers in the active fiscal year by date and reference relationships. Numbering is intentionally explicit and never automatic. */
    public function sort(array $groups, array $previewTokens): array
    {
        return DB::transaction(function () use ($groups, $previewTokens): array {
            $fiscalYear = FiscalYear::query()->whereKey(getActiveFiscalYear())->lockForUpdate()->firstOrFail();
            app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);
            $invoices = Invoice::query()->with('moadianHistories')->lockForUpdate()->orderBy('date')->orderBy('id')->get();
            $plan = $this->plan($invoices, $groups);

            // Validate every selected group under lock before changing even temporary numbers.
            foreach ($plan['ranges'] as $key => $range) {
                if (! hash_equals($range['token'], $previewTokens[$key] ?? '')) {
                    throw ValidationException::withMessages([
                        'preview_tokens' => __('The invoice numbering preview is out of date. Preview the numbers again before confirming.'),
                    ]);
                }
            }

            $temporaryNumber = (int) ceil($invoices->max(fn (Invoice $invoice) => abs((float) $invoice->number)) ?? 0) + $invoices->count() + 1;
            // Invoice numbers are unique within a type. Clear the old values first so a reorder can never collide with an existing number.
            foreach ($plan['targets'] as [$invoice]) {
                Invoice::whereKey($invoice->id)->toBase()->update(['number' => $temporaryNumber++]);
            }

            foreach ($plan['targets'] as [$invoice, $number]) {
                $invoice->update(['number' => $number]);
            }

            return $plan['counts'];
        });
    }

    /**
     * Build target assignments, group counts, and resulting min/max number ranges for the given invoices.
     *
     * @return array{targets: list<array{0: Invoice, 1: int}>, counts: array<string, int>, ranges: array<string, array{count: int, from: int|string|null, to: int|string|null, token: string}>}
     */
    private function plan(Collection $invoices, array $selectedGroups = self::GROUPS): array
    {
        $byId = $invoices->keyBy('id');
        $groups = ['sales' => collect(), 'purchases' => collect(), 'beginning_inventory' => collect(), 'inventory_adjustments' => collect()];
        foreach ($invoices as $invoice) {
            $type = $invoice->invoice_type;
            $referenceType = $type === InvoiceType::VOID ? $byId->get($invoice->returned_invoice_id)?->invoice_type : $type;

            if (in_array($referenceType, [InvoiceType::SELL, InvoiceType::RETURN_SELL], true)) {
                $groups['sales']->push($invoice);
            } elseif (in_array($referenceType, [InvoiceType::BUY, InvoiceType::RETURN_BUY], true)) {
                $groups['purchases']->push($invoice);
            } elseif ($type === InvoiceType::BEGINNING_INVENTORY) {
                $groups['beginning_inventory']->push($invoice);
            } elseif ($type === InvoiceType::INVENTORY_ADJUSTMENT) {
                $groups['inventory_adjustments']->push($invoice);
            }
        }

        // A void belongs to the same sequence as its referenced invoice. It is assigned by the traversal and must not also be treated as a root.
        $orderedGroups = [
            'sales' => $this->orderedSequence($groups['sales'], [InvoiceType::SELL, InvoiceType::RETURN_SELL]),
            'purchases' => $this->orderedSequence($groups['purchases'], [InvoiceType::BUY, InvoiceType::RETURN_BUY]),
            'beginning_inventory' => $groups['beginning_inventory']->values(),
            'inventory_adjustments' => $groups['inventory_adjustments']->values(),
        ];

        $targets = [];
        $counts = [];
        $ranges = [];
        foreach ($orderedGroups as $key => $ordered) {
            if (! in_array($key, $selectedGroups, true)) {
                continue;
            }

            $counts[$key] = $ordered->count();
            if ($ordered->isEmpty()) {
                $ranges[$key] = ['count' => 0, 'from' => null, 'to' => null, 'token' => $this->previewToken($key, [])];

                continue;
            }

            // Invoices sent to Moadian keep their numbers; everything else fills the remaining numbers starting from the earliest invoice in the group.
            $kept = $ordered->filter(fn (Invoice $invoice) => $invoice->isSentToMoadian())->map(fn (Invoice $invoice) => (float) $invoice->number)->all();
            $first = $ordered->first();
            $firstNumber = (float) $first->number;
            $keepFirst = ! $first->isSentToMoadian()
                && $firstNumber > 0
                && floor($firstNumber) !== $firstNumber
                && ! in_array($firstNumber, $kept, true);
            $next = max(1, (int) floor($firstNumber));
            $assignments = [];

            foreach ($ordered as $invoice) {
                $sent = $invoice->isSentToMoadian();
                if ($sent || ($keepFirst && $invoice->id === $first->id)) {
                    $number = $invoice->number;
                    $next = max($next, (int) floor((float) $number) + 1);
                } else {
                    while (in_array((float) $next, $kept, true)) {
                        $next++;
                    }
                    $number = $next++;
                    if ((float) $invoice->number !== (float) $number) {
                        $targets[] = [$invoice, $number];
                    }
                }
                $assignments[$invoice->id] = [$invoice->number, $number, $sent];
            }

            $resultingNumbers = array_column($assignments, 1);

            $ranges[$key] = [
                'count' => $counts[$key],
                'from' => $this->normalizeRangeNumber(min($resultingNumbers)),
                'to' => $this->normalizeRangeNumber(max($resultingNumbers)),
                'token' => $this->previewToken($key, $assignments),
            ];
        }

        return ['targets' => $targets, 'counts' => $counts, 'ranges' => $ranges];
    }

    private function previewToken(string $group, array $assignments): string
    {
        $payload = json_encode([getActiveFiscalYear(), $group, $assignments], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    private function normalizeRangeNumber(int|float|string $number): int|string
    {
        $float = (float) $number;

        return floor($float) === $float ? (int) $float : self::decimalNumber($number);
    }

    /** Order roots by date, then place each void immediately after its reference and all returns immediately after the root in return-date order. */
    private function orderedSequence(Collection $invoices, array $rootTypes): Collection
    {
        $children = $invoices->groupBy('returned_invoice_id');
        $ordered = collect();
        $visited = [];

        $append = function (Invoice $invoice) use (&$append, &$ordered, &$visited, $children): void {
            if (isset($visited[$invoice->id])) {
                return;
            }

            $visited[$invoice->id] = true;
            $ordered->push($invoice);

            $children->get($invoice->id, collect())->each(function (Invoice $child) use (&$append): void {
                if ($child->invoice_type === InvoiceType::VOID) {
                    $append($child);
                }
            });

            $children->get($invoice->id, collect())->filter(fn (Invoice $child) => $child->invoice_type !== InvoiceType::VOID)
                ->sortBy([['date', 'asc'], ['id', 'asc']])->each($append);
        };

        $invoices->filter(fn (Invoice $invoice) => in_array($invoice->invoice_type, $rootTypes, true))->sortBy([['date', 'asc'], ['id', 'asc']])->each($append);

        // Keep malformed or legacy records in the sequence instead of silently leaving them unnumbered.
        $invoices->sortBy([['date', 'asc'], ['id', 'asc']])->each($append);

        return $ordered->values();
    }
}
