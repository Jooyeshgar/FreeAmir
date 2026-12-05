<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Subject;
use Illuminate\Validation\ValidationException;

trait ResolvesDocumentRows
{
    // transactions.value is DECIMAL(14, 2).
    private const MAX_ROW_AMOUNT = 999_999_999_999.99;

    /**
     * Resolve subjects and check each row and the balance, in hundredths so float noise never decides balance.
     *
     * @return array{rows: array<int, array{subject: Subject, desc: string, debit: float|int, credit: float|int, debit_minor_units: int, credit_minor_units: int}>, total_debit: int, total_credit: int}
     */
    protected function resolveRows(array $inputRows): array
    {
        $rows = [];
        $totalDebit = 0;
        $totalCredit = 0;
        foreach ($inputRows as $index => $row) {
            $subject = $this->resolveSubject($row, $index);
            // Compare in hundredths so float noise never decides balance.
            $debit = (int) round(((float) ($row['debit'] ?? 0)) * 100);
            $credit = (int) round(((float) ($row['credit'] ?? 0)) * 100);
            if (($debit > 0) === ($credit > 0)) {
                throw ValidationException::withMessages(["rows.$index" => __('Each row needs exactly one of debit or credit, greater than zero.')]);
            }
            $totalDebit += $debit;
            $totalCredit += $credit;
            $rows[] = [
                'subject' => $subject,
                'desc' => (string) $row['description'],
                'debit' => $debit / 100,
                'credit' => $credit / 100,
                'debit_minor_units' => $debit,
                'credit_minor_units' => $credit,
            ];
        }

        if ($totalDebit !== $totalCredit) {
            throw ValidationException::withMessages(['rows' => __('The document is not balanced: total debit :debit differs from total credit :credit.', [
                'debit' => $totalDebit / 100,
                'credit' => $totalCredit / 100,
            ])]);
        }

        return ['rows' => $rows, 'total_debit' => $totalDebit, 'total_credit' => $totalCredit];
    }

    protected function minorUnitsToDecimal(int $amount): string
    {
        $sign = $amount < 0 ? '-' : '';
        $amount = abs($amount);

        return $sign.intdiv($amount, 100).'.'.str_pad((string) ($amount % 100), 2, '0', STR_PAD_LEFT);
    }

    protected function resolveSubject(array $row, int $index): Subject
    {
        $hasId = isset($row['subject_id']);
        $code = isset($row['subject_code']) ? preg_replace('/[^0-9]/', '', (string) $row['subject_code']) : '';
        if ($hasId === ($code !== '')) {
            throw ValidationException::withMessages(["rows.$index.subject_id" => __('Provide exactly one of subject_id or subject_code for each row.')]);
        }

        // Subject is scoped to the selected fiscal year, so another company's subjects never resolve.
        $subject = $hasId ? Subject::query()->find((int) $row['subject_id']) : Subject::query()->where('code', $code)->first();
        if (! $subject) {
            throw ValidationException::withMessages(["rows.$index.subject_id" => __('The selected subject is invalid.')]);
        }

        return $subject;
    }
}
