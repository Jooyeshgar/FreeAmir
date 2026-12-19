<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreTransactionRequest;
use App\Models\CommercialLedgerExport;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Payment;
use App\Models\Subject;
use App\Models\Transaction;
use App\Services\DocumentImportExport\DocumentImportExportService;
use App\Services\DocumentImportExport\DocumentImportFormatRegistry;
use App\Services\DocumentNumberService;
use App\Services\DocumentService;
use App\Services\FiscalYearMutationGuard;
use App\Services\FiscalYearTransferService;
use App\Services\ReportExportService;
use App\Services\SubjectService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function __construct(
        private readonly DocumentNumberService $documentNumberService,
        private readonly DocumentImportExportService $documentImportExportService,
        private readonly FiscalYearMutationGuard $fiscalYearMutationGuard
    ) {}

    public function index()
    {
        $query = Document::orderByDesc('date')->orderByDesc('number');

        if (request()->has('number') && request('number')) {
            $query->where('number', convertToFloat(request('number')));
        }

        if (request()->has('date') && request('date')) {
            $query->where('date', convertToGregorian(request('date')));
        }

        // Search by document title or transaction description
        if (request()->has('text') && request('text')) {
            $searchText = request('text');
            $query->where(function ($q) use ($searchText) {
                $q->where('title', 'like', '%'.$searchText.'%')
                    ->orWhereHas('transactions', function ($subQ) use ($searchText) {
                        $subQ->where('desc', 'like', '%'.$searchText.'%');
                    });
            });
        }

        // It would use query instead of Elequent
        $approvedDocumentsNumber = Document::whereNot('approved_at', null)->count();
        $unapprovedDocumentsNumber = Document::where('approved_at', null)->count();
        $fiscalYearClosed = FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false;

        if (request()->has('status') && request('status') && request('status') !== 'all') {
            $status = request('status');
            if ($status === 'approved') {
                $query->whereNotNull('approved_at');
            } elseif ($status === 'unapproved') {
                $query->whereNull('approved_at');
            }
        }

        $documents = $query->paginate(10);

        return view('documents.index', compact('documents', 'approvedDocumentsNumber', 'unapprovedDocumentsNumber', 'fiscalYearClosed'));
    }

    public function create()
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $subjects = Subject::whereIsRoot()->with('children')->orderBy('code')->limit(15)->get();

        $transactions = old('transactions')
                    ? self::prepareTransactions(old('transactions'))
                    : self::prepareTransactions([new Transaction]);

        $total = count($transactions);
        $document = new Document;
        if (request()->boolean('opening') && ! Document::where('number', 1)->exists()) {
            $document->title = __('Opening Document');
            $document->number = 1;
            $document->date = FiscalYear::find(getActiveFiscalYear())?->range()[0];
        }
        $previousDocumentNumber = Document::orderByDesc('number')->first()?->number ?? 0;

        return view('documents.create', compact('document', 'previousDocumentNumber', 'subjects', 'transactions', 'total'));
    }

    public function store(StoreTransactionRequest $request)
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        if ($prompt = $this->commercialLedgerPrompt($request->date)) {
            return redirect()->back()->withInput()->with('ledger_confirmation_prompt', $prompt);
        }

        $transactions = [];
        foreach ($request->input('transactions') as $transactionData) {
            $transactionData = (object) $transactionData;
            $transactions[] = [
                'subject_id' => $transactionData->subject_id,
                'value' => $transactionData->credit - $transactionData->debit,
                'desc' => $transactionData->desc,
            ];
        }

        DocumentService::createDocument(
            Auth::user(),
            [
                'title' => $request->title,
                'number' => $request->number,
                'date' => $request->date,
                'user_id' => Auth::id(),
            ],
            $transactions
        );

        if ($request->input('submit_action') === 'create_new') {
            return redirect()->route('documents.create')->with('success', __('Document created successfully.'));
        }

        return redirect()->route('documents.index')->with('success', __('Document created successfully.'));
    }

    public function searchAccountBalance(Request $request)
    {
        $data = $request->validate([
            'subject_id' => 'required|integer|exists:subjects,id',
        ]);

        $subject = Subject::findOrFail($data['subject_id']);
        $balance = SubjectService::sumSubject($subject);

        return response()->json([
            'id' => $subject->id,
            'name' => $subject->name,
            'code' => $subject->formattedCode(),
            'balance' => $balance,
            'formatted_balance' => formatNumber($balance),
        ]);
    }

    public function show(Document $document)
    {
        $fiscalYears = FiscalYear::whereHas('users', function ($q) {
            $q->where('users.id', Auth::id());
        })->where('id', '!=', getActiveFiscalYear())->whereNull('closed_at')->get();

        $fiscalYearClosed = FiscalYear::find($document->fiscal_year_id)?->isClosed() ?? false;

        return view('documents.show', compact('document', 'fiscalYears', 'fiscalYearClosed'));
    }

    public function print(Document $document)
    {
        return view('documents.print', compact('document'));
    }

    public function sortNumbers(Request $request)
    {
        $fiscalYearClosed = FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false;

        return view('documents.sort-numbers', [
            'statistics' => $this->documentNumberService->sortStats(),
            'progress' => $this->documentNumberService->getProgress($request->user()->id),
            'fiscalYearClosed' => $fiscalYearClosed,
        ]);
    }

    public function startSorting(Request $request)
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $stats = $this->documentNumberService->sortStats();

        if ((int) ($stats['unused_document_numbers_count'] ?? 0) === 0) {
            throw ValidationException::withMessages([
                'document_numbers' => __('No unused document number found to sort.'),
            ]);
        }

        $progress = $this->documentNumberService->initializeSorting($request->user()->id);

        if ($request->expectsJson()) {
            return response()->json($progress);
        }

        return redirect()->route('documents.sort-numbers')->with('success', __('Sorting process started successfully.'));
    }

    public function processSorting(Request $request)
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $progress = $this->documentNumberService->processNextSortingBatch($request->user()->id);

        if ($request->expectsJson()) {
            return response()->json($progress);
        }

        if (($progress['status'] ?? '') === 'completed') {
            return redirect()->route('documents.sort-numbers')->with('success', __('Sorting process completed successfully.'));
        }

        return redirect()->route('documents.sort-numbers');
    }

    public function edit($id)
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $document = Document::find($id);
        if ($document) {
            if ($document->documentable) {
                return redirect()->route('documents.index')->with('error', __('Cannot edit this document because it is linked to').' '.__(class_basename($document->documentable_type)).'.');
            }

            $transactionModels = $document->transactions()->with('subject')->get();

            $transactions = old('transactions')
                    ? self::prepareTransactions(old('transactions'))
                    : self::prepareTransactions($transactionModels);

            $total = -1;

            $subjectsById = $transactionModels->pluck('subject')->filter()->keyBy('id');

            $tParentIds = $subjectsById->pluck('parent_id')->unique();
            if ($subjectsById->isNotEmpty()) {
                $siblings = Subject::query()->where(function ($q) use ($tParentIds) {
                    $ids = $tParentIds->reject(null);
                    if ($ids->isNotEmpty()) {
                        $q->whereIn('parent_id', $ids);
                    }
                    if ($tParentIds->contains(null)) {
                        $q->orWhereNull('parent_id');
                    }
                })->limit(5)->get();

                foreach ($siblings as $sibling) {
                    $subjectsById->put($sibling->id, $sibling);
                }
            }

            $parentIdsToCheck = $subjectsById->pluck('parent_id')->filter()->unique();
            while ($parentIdsToCheck->isNotEmpty()) {
                $parents = Subject::whereIn('id', $parentIdsToCheck)->get();
                if ($parents->isEmpty()) {
                    break;
                }

                $parentIdsToCheck = collect();
                foreach ($parents as $parent) {
                    if (! $subjectsById->has($parent->id)) {
                        $subjectsById->put($parent->id, $parent);
                        if ($parent->parent_id) {
                            $parentIdsToCheck->push($parent->parent_id);
                        }
                    }
                }
                $parentIdsToCheck = $parentIdsToCheck->unique();
            }

            $subjects = $subjectsById->values();
            $subjects = (new SubjectService)->buildSubjectTreeFromCollection($subjects);

            $previousDocumentNumber = Document::where('number', '<', $document->number)->orderByDesc('number')->first()->number ?? 0;

            return view('documents.edit', compact('previousDocumentNumber', 'document', 'subjects', 'transactions', 'total'));
        } else {
            return redirect()->route('documents.index')->with('error', 'Document not found.');
        }
    }

    /**
     * Update the specified document and its transactions.
     *
     * @param  int  $id
     * @return RedirectResponse
     */
    public function update(StoreTransactionRequest $request, $id)
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $document = Document::findOrFail($id);

        if ($document->documentable_type && $document->documentable_id) {
            throw ValidationException::withMessages([
                'document' => __('Cannot edit this document because it is linked to another record.'),
            ]);
        }

        if ($prompt = $this->commercialLedgerPrompt($request->date)) {
            return redirect()->back()->withInput()->with('ledger_confirmation_prompt', $prompt);
        }

        DB::transaction(function () use ($document, $request) {
            DocumentService::updateDocument($document, $request->safe()->only(['title', 'number', 'date']));
            DocumentService::updateDocumentTransactions($document->id, $request->input('transactions'));
        });

        return redirect()->route('documents.index')->with('success', __('Document updated successfully.'));
    }

    public function destroy(int $documentId)
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $this->ensureDocumentIsNotAnOrdinaryPayment(Document::findOrFail($documentId));
        DocumentService::deleteDocument($documentId);

        return redirect()->route('documents.index')->with('success', __('Document deleted successfully.'));
    }

    /**
     * Duplicate the specified document with all its transactions.
     *
     * @param  int  $id
     * @return RedirectResponse
     */
    public function duplicate($id)
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $originalDocument = Document::with('transactions')->findOrFail($id);

        // Get the next document number
        $nextDocumentNumber = Document::orderBy('id', 'desc')->first()->number + 1;

        // Prepare transactions data
        $transactions = [];
        foreach ($originalDocument->transactions as $transaction) {
            $transactions[] = [
                'subject_id' => $transaction->subject_id,
                'value' => $transaction->value,
                'desc' => $transaction->desc,
            ];
        }

        // Create the duplicated document
        $newDocument = DocumentService::createDocument(
            Auth::user(),
            [
                'title' => $originalDocument->title.' ('.__('Copy').')',
                'number' => $nextDocumentNumber,
                'date' => $originalDocument->date,
                'user_id' => Auth::id(),
            ],
            $transactions
        );

        return redirect()->route('documents.edit', $newDocument->id)
            ->with('success', __('Document duplicated successfully.'));
    }

    public function exportForm()
    {
        return view('documents.export');
    }

    public function export(Request $request, ReportExportService $reportExportService): StreamedResponse
    {
        return $reportExportService->downloadResponse('documents_csv', $request->all());
    }

    public function importForm()
    {
        $formats = (new DocumentImportFormatRegistry)->options();
        $fiscalYearClosed = FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false;

        return view('documents.import', compact('formats', 'fiscalYearClosed'));
    }

    public function import(Request $request): RedirectResponse
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $this->documentImportExportService->validateImportRequest($request);

        $file = $request->file('file');
        $user = $request->user();

        $result = $this->documentImportExportService->importCsv($file, $user, $request->input('format'));
        ['type' => $type, 'lines' => $lines] = $this->documentImportExportService->buildImportFeedback($result);

        return redirect()->route('documents.index')->with($type, $lines);
    }

    public function fields($customers): array
    {
        return [
            'code' => ['label' => 'code', 'type' => 'text'],
            'date' => ['label' => 'date', 'type' => 'date'],
            'bill' => ['label' => 'bill', 'type' => 'number'],
            'customer_id' => ['label' => 'customer', 'type' => 'select', 'options' => $customers],
            'addition' => ['label' => 'addition', 'type' => 'number'],
            'subtraction' => ['label' => 'subtraction', 'type' => 'number'],
            'tax' => ['label' => 'tax', 'type' => 'number'],
            'payable_amount' => ['label' => 'payable_amount', 'type' => 'number'],
            'cash_payment' => ['label' => 'cash_payment', 'type' => 'number'],
            'destination' => ['label' => 'destination', 'type' => 'text'],
            'ship_date' => ['label' => 'ship_date', 'type' => 'date'],
            'ship_via' => ['label' => 'ship_via', 'type' => 'date'],
            'permanent' => ['label' => 'permanent', 'type' => 'checkbox'],
            'description' => ['label' => 'description', 'type' => 'textarea'],
            'sell' => ['label' => 'sell', 'type' => 'checkbox'],
            'activated' => ['label' => 'activated', 'type' => 'checkbox'],
        ];
    }

    /**
     * Prepares a collection of transaction data for further display.
     *
     * @param  iterable  $transactions
     * @return Collection
     */
    private static function prepareTransactions($transactions)
    {
        $transactions = collect($transactions);

        return $transactions->map(function ($t, $i) {
            $isModel = is_object($t);

            return [
                'id' => $i + 1,
                'transaction_id' => $isModel ? $t->id : ($t['transaction_id'] ?? null),
                'subject_id' => $isModel ? $t->subject_id : ($t['subject_id'] ?? ''),
                'subject' => $isModel ? ($t->subject?->name ?? '') : ($t['subject'] ?? ''),
                'code' => $isModel ? ($t->subject?->code ?? '') : ($t['code'] ?? ''),
                'desc' => $isModel ? ($t->desc ?? '') : ($t['desc'] ?? ''),
                'credit' => $isModel ? ($t->credit ?? 0) : ($t['credit'] ?? 0),
                'debit' => $isModel ? ($t->debit ?? 0) : ($t['debit'] ?? 0),
            ];
        });
    }

    public function transfer(Request $request, Document $document): RedirectResponse
    {
        $data = $request->validate([
            'target_fiscal_year_id' => 'required|integer|exists:fiscal_years,id',
            'transaction_ids' => 'nullable|array',
            'transaction_ids.*' => ['required', 'integer', 'distinct', Rule::exists('transactions', 'id')->where('document_id', $document->id)],
            'remove_from_source' => 'sometimes|boolean',
            'transfer_attachments' => 'sometimes|boolean',
        ]);

        if (! Auth::user()->fiscalYears()->whereKey($request->integer('target_fiscal_year_id'))->exists()) {
            abort(403);
        }

        if ((int) $request->target_fiscal_year_id === getActiveFiscalYear()) {
            return redirect()->route('documents.show', $document)->with('error', __('Cannot transfer to the same fiscal year.'));
        }

        $this->fiscalYearMutationGuard->ensureOpen($document, $request->integer('target_fiscal_year_id'));

        $result = FiscalYearTransferService::transferDocument(
            $document,
            $request->integer('target_fiscal_year_id'),
            $request->user(),
            ($data['transaction_ids'] ?? []) ?: null,
            $request->boolean('remove_from_source'),
            $request->boolean('transfer_attachments'),
        );

        if (! $result['success']) {
            return redirect()->route('documents.show', $document)->withErrors($result['errors']);
        }

        $redirect = ($result['source_deleted'] ? redirect()->route('documents.index') : redirect()->route('documents.show', $document))
            ->with('success', __('Document transferred successfully to the target fiscal year.'));

        if (! empty($result['warnings'])) {
            $redirect = $redirect->with('warning', $result['warnings']);
        }

        return $redirect;
    }

    public function changeStatus(Document $document, Request $request)
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $this->ensureDocumentStatusCanBeChanged($document);
        $status = $document->approved_at ? 'unapproved' : 'approved';
        DocumentService::changeDocumentStatus($document, $request->user(), $status);

        return redirect()->route('documents.index')->with('success', __('Document status changed successfully.'));
    }

    private function ensureDocumentStatusCanBeChanged(Document $document): void
    {
        if ($document->documentable && ! $document->isChequeDocument()) {
            abort(
                403,
                __('Cannot change status of this document because it is linked to').' '.
                __(class_basename($document->documentable_type)).'.'
            );
        }

        $this->ensureDocumentIsNotAnOrdinaryPayment($document);
    }

    private function ensureDocumentIsNotAnOrdinaryPayment(Document $document): void
    {
        abort_if(
            Payment::where('document_id', $document->id)->whereNull('cheque_id')->exists(),
            403,
            __('Manage this accounting document through the payment status.')
        );
    }

    public function approveAll(Request $request)
    {
        $this->fiscalYearMutationGuard->ensureOpen();

        $result = DocumentService::approveAll($request->user());

        $message = trans_choice(
            ':approved documents approved successfully.|:approved documents approved successfully.',
            $result['approved'],
            ['approved' => $result['approved']]
        );

        if ($result['skipped'] > 0) {
            $message .= ' '.__(':skipped documents were skipped because their transactions are not balanced.', ['skipped' => $result['skipped']]);
        }

        return redirect()->route('documents.index')->with('success', $message);
    }

    private function commercialLedgerPrompt(string $date): ?string
    {
        $ledger = CommercialLedgerExport::query()->where('from_date', '<=', $date)->where('to_date', '>=', $date)->latest('id')->first();

        if ($ledger && ! request()->boolean('ledger_confirmation')) {
            return __('A commercial ledger already exists for this date (:from to :to). Do you want to continue?', [
                'from' => formatDate($ledger->from_date),
                'to' => formatDate($ledger->to_date),
            ]);
        }

        return null;
    }
}
