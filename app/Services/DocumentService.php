<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentFile;
use App\Models\InventoryAdjustment;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DocumentService
{
    /**
     * Create a new document.
     *
     * @return Document
     */
    public static function createDocument(User $user, array $data, array $transactions)
    {

        $validator = Validator::make($data, [
            'number' => 'nullable|decimal:0,2',
            'title' => 'nullable|string',
            'date' => 'required|date',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $data['creator_id'] = $user->id;
        if (empty($data['number'])) {
            $data['number'] = Document::max('number') + 1;
        }

        $data['fiscal_year_id'] = isset($data['fiscal_year_id']) ? $data['fiscal_year_id'] : getActiveFiscalYear();
        app(FiscalYearMutationGuard::class)->ensureOpen($data['fiscal_year_id']);

        $document = null;
        DB::transaction(function () use ($data, $transactions, $user, &$document) {

            $document = Document::create($data);
            self::syncDocumentable($document, $data['documentable'] ?? null);
            if (! empty($data['approved_at']) && ! empty($data['approver_id'])) {
                self::approveDocument($user, $document);
            }
            foreach ($transactions as $transactionData) {
                DocumentService::createTransaction($document, $transactionData);
            }
        });

        return $document;
    }

    private static function approveDocument(User $user, Document $document): void
    {
        $sum = $document->transactions()->sum('value');

        if ($sum != 0) {
            throw ValidationException::withMessages([
                'transactions' => [__('The sum of transactions must be zero.')],
            ]);
        }

        $document->approved_at = now();
        $document->approver_id = $user->id;
        $document->save();
    }

    private static function unapproveDocument(User $user, Document $document): void
    {
        $document->approved_at = null;
        $document->approver_id = $user->id;
        $document->save();
    }

    /**
     * Associate a document with a documentable entity.
     */
    public static function syncDocumentable(Document $document, $documentable = null): void
    {
        $document->documentable()->associate($documentable);
        if ($document->isDirty(['documentable_id', 'documentable_type'])) {
            $document->save();
        }
    }

    /**
     * Update an existing document.
     *
     * @return Document
     */
    public static function updateDocument(Document $document, array $data)
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($document);
        self::ensureNotInventoryAdjustment($document);

        $validator = Validator::make($data, [
            'number' => 'nullable|decimal:0,2',
            'title' => 'nullable|string|min:3|max:255',
            'date' => 'date',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $document->fill($data);

        self::syncDocumentable($document, $data['documentable'] ?? null);

        $document->save();

        return $document;
    }

    /**
     * Create a new transaction for a document.
     *
     * @return Transaction
     */
    public static function createTransaction(Document $document, array $data)
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($document);

        $validator = Validator::make($data, [
            'subject_id' => 'required|integer',
            'desc' => 'nullable|string',
            'value' => 'required|decimal:0,2',
            'created_at' => 'nullable|date',
            'updated_at' => 'nullable|date',
        ]);
        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $transaction = new Transaction;
        $data['user_id'] ??= Auth::id();
        $transaction->fill($data);
        $transaction->document_id = $document->id;
        $transaction->save();

        return $transaction;
    }

    /**
     * Update an existing transaction.
     *
     * @return Transaction
     */
    public static function updateTransaction(Transaction $transaction, array $data)
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($transaction);

        $validator = Validator::make($data, [
            'subject_id' => 'integer',
            'user_id' => 'integer',
            'desc' => 'string',
            'value' => 'integer',
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $transaction->fill($data);
        $transaction->save();

        return $transaction;
    }

    public static function updateDocumentTransactions(int $documentId, array $transactionsData): void
    {
        $document = Document::findOrFail($documentId);
        app(FiscalYearMutationGuard::class)->ensureOpen($document);
        self::ensureNotInventoryAdjustment($document);

        DB::transaction(function () use ($documentId, $transactionsData) {
            $existingTransactionIds = [];
            foreach ($transactionsData as $transactionData) {
                $transaction = Transaction::updateOrCreate(
                    ['id' => $transactionData['transaction_id'] ?? null],
                    [
                        'document_id' => $documentId,
                        'subject_id' => $transactionData['subject_id'],
                        'desc' => $transactionData['desc'],
                        'value' => self::normalizeDecimal($transactionData['value']),
                    ]
                );
                $existingTransactionIds[] = $transaction->id;
            }
            app(ActivityLogService::class)->deleteModels(
                Transaction::where('document_id', $documentId)->whereNotIn('id', $existingTransactionIds)
            );
        });
    }

    public static function rebuildInvoicePosting(User $user, Document $document, array $data, array $transactions): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($document);

        DB::transaction(function () use ($user, $document, $data, $transactions) {
            $document->update(['date' => $data['date'], 'title' => $data['title']]);
            app(ActivityLogService::class)->deleteModels(Transaction::where('document_id', $document->id));
            foreach ($transactions as $transaction) {
                self::createTransaction($document, $transaction);
            }
            self::approveDocument($user, $document);
        });
    }

    private static function normalizeDecimal(string|int|float $value): string
    {
        $value = (string) $value;

        if (! preg_match('/^(-?)(\d+)(?:\.(\d{1,2}))?$/', $value, $matches)) {
            throw ValidationException::withMessages(['amount' => __('Invalid transaction amount.')]);
        }

        $whole = $matches[2];
        $fraction = str_pad($matches[3] ?? '', 2, '0');

        return ($matches[1] ?? '').$whole.'.'.$fraction;
    }

    public static function deleteDocument(int $documentId): void
    {
        $document = Document::findOrFail($documentId);
        app(FiscalYearMutationGuard::class)->ensureOpen($document);
        self::ensureNotInventoryAdjustment($document);

        self::deletePosting($documentId);
    }

    public static function deleteInventoryAdjustmentPosting(InventoryAdjustment $adjustment, Document $document): void
    {
        if ($document->documentable_type !== $adjustment->getMorphClass()
            || (int) $document->documentable_id !== $adjustment->id || $adjustment->approved_at !== null) {
            throw ValidationException::withMessages(['document' => __('This document is managed by its inventory adjustment.')]);
        }

        app(FiscalYearMutationGuard::class)->ensureOpen($document);
        self::deletePosting($document->id);
    }

    private static function deletePosting(int $documentId): void
    {
        DB::transaction(function () use ($documentId) {
            $documentFiles = DocumentFile::where('document_id', $documentId)->get();
            foreach ($documentFiles as $documentFile) {
                app(DocumentFileService::class)->delete($documentFile);
            }

            app(ActivityLogService::class)->deleteModels(Transaction::where('document_id', $documentId));
            app(ActivityLogService::class)->deleteModels(Document::where('id', $documentId));
        });
    }

    public static function changeDocumentStatus(Document $document, User $user, string $status): void
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($document);
        self::ensureNotInventoryAdjustment($document);

        DB::transaction(function () use ($document, $user, $status) {
            match ($status) {
                'approved' => self::approveDocument($user, $document),
                'unapproved' => self::unapproveDocument($user, $document),
                default => throw ValidationException::withMessages(['status' => __('Invalid status')]),
            };
        });
    }

    private static function ensureNotInventoryAdjustment(Document $document): void
    {
        if ($document->documentable_type === (new InventoryAdjustment)->getMorphClass()) {
            throw ValidationException::withMessages(['document' => __('This document is managed by its inventory adjustment.')]);
        }
    }

    /**
     * Approve all unapproved documents that have balanced transactions (sum = 0).
     *
     * @return array{approved: int, skipped: int}
     */
    public static function approveAll(User $user): array
    {
        $approved = 0;
        $skipped = 0;

        Document::whereNull('approved_at')
            ->with('transactions')
            ->each(function (Document $document) use ($user, &$approved, &$skipped) {
                $sum = $document->transactions->sum('value');
                if ($sum != 0) {
                    $skipped++;

                    return;
                }

                DB::transaction(function () use ($document, $user) {
                    $document->approved_at = now();
                    $document->approver_id = $user->id;
                    $document->save();
                });

                $approved++;
            });

        return ['approved' => $approved, 'skipped' => $skipped];
    }
}
