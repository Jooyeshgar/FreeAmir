<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\Cheque;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BankAccountService
{
    public function __construct(private readonly SubjectService $subjectService) {}

    public function create(array $data): BankAccount
    {
        app(FiscalYearMutationGuard::class)->ensureOpen();

        return DB::transaction(function () use ($data): BankAccount {
            $bankAccount = BankAccount::create($data);
            $subject = $this->subjectService->createSubject([
                'name' => $bankAccount->name,
                'parent_id' => config('amir.bank'),
            ]);

            $bankAccount->subject()->save($subject);
            $bankAccount->subject_id = $subject->id;
            $bankAccount->saveQuietly();

            return $bankAccount;
        });
    }

    public function update(BankAccount $account, array $data): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($account);

        DB::transaction(function () use ($account, $data): void {
            $account->update($data);
            $account->subject->update(['name' => $data['name']]);
        });
    }

    public function delete(BankAccount $account): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($account);

        DB::transaction(function () use ($account): void {
            $account = BankAccount::query()->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $subject = $account->subject;

            if ($account->chequebooks()->exists()
                || Cheque::withoutGlobalScopes()->where('bank_account_id', $account->id)->exists()
                || ($subject && ($subject->transactions()->exists() || $subject->children()->exists()
                    || Payment::where('settlement_subject_id', $subject->id)->exists()))) {
                throw ValidationException::withMessages([
                    'bank_account' => __('Cannot delete a bank account with related records.'),
                ]);
            }

            $account->delete();
            $subject?->delete();
        });
    }
}
