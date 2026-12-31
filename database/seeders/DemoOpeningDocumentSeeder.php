<?php

namespace Database\Seeders;

use App\Models\BankAccount;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Models\User;
use App\Services\DocumentService;
use Illuminate\Database\Seeder;

class DemoOpeningDocumentSeeder extends Seeder
{
    private const BANK_BALANCE = 200_000_000;

    private const CASH_BALANCE = 50_000_000;

    public function run(): void
    {
        $fiscalYearId = (int) getActiveFiscalYear();
        if (Document::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->where('number', 1)->exists()) {
            return;
        }

        $user = User::query()->orderBy('id')->first();
        $subjects = Subject::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->whereIn('code', ['011001', '030001'])->get()->keyBy('code');
        if (! $user || $subjects->count() !== 2) {
            return;
        }

        $title = __('Opening document');
        // A negative value is a debit and a positive value a credit.
        $rows = BankAccount::withoutGlobalScopes()->where('fiscal_year_id', $fiscalYearId)->whereNotNull('subject_id')->orderBy('id')->get()
            ->map(fn (BankAccount $account): array => ['subject_id' => $account->subject_id, 'value' => -self::BANK_BALANCE, 'desc' => $title])
            ->all();
        $rows[] = ['subject_id' => $subjects['011001']->id, 'value' => -self::CASH_BALANCE, 'desc' => $title];
        $rows[] = ['subject_id' => $subjects['030001']->id, 'value' => -array_sum(array_column($rows, 'value')), 'desc' => $title];

        DocumentService::createDocument($user, [
            'number' => 1,
            'title' => $title,
            'date' => FiscalYear::findOrFail($fiscalYearId)->range()[0]->toDateString(),
            'fiscal_year_id' => $fiscalYearId,
            'approved_at' => now(),
            'approver_id' => $user->id,
        ], $rows);
    }
}
