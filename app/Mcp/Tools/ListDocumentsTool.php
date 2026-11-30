<?php

namespace App\Mcp\Tools;

use App\Models\Document;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Laravel\Mcp\Response;

class ListDocumentsTool extends AccountingTool
{
    protected string $name = 'list_documents';

    protected string $description = 'Search and list accounting documents (اسناد حسابداری) of the selected authorized fiscal year, newest first, with pagination. Per document: id, number, date, title, approval status, total debit and credit, and whether it is the fiscal year closing document. Optional filters: inclusive Gregorian YYYY-MM-DD date range, exact number or number range, text (matches the document title or any row description), subject_id (any row on that account or its descendants), min_amount / max_amount (on the document total, i.e. total debit), approval status, and exclude_closing_document. No filter is required; the fiscal year is always the scope. Use get_document to see all rows of one document. Requires documents list access. Read-only. Monetary values use the selected fiscal year company currency.';

    protected array $permissionGroups = [['documents.index']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID the documents are read from.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'start_date' => $schema->string()->description('Optional inclusive start date, Gregorian YYYY-MM-DD.'),
            'end_date' => $schema->string()->description('Optional inclusive end date, Gregorian YYYY-MM-DD.'),
            'number' => $schema->number()->description('Exact document number.'),
            'number_from' => $schema->number()->description('Minimum document number (inclusive).'),
            'number_to' => $schema->number()->description('Maximum document number (inclusive).'),
            'text' => $schema->string()->max(255)->description('Text to find in the document title or in any row description.'),
            'subject_id' => $schema->integer()->min(1)->description('Only documents with a row on this subject or its descendants (from list_subjects).'),
            'min_amount' => $schema->number()->min(0)->description('Minimum document total (total debit), company currency.'),
            'max_amount' => $schema->number()->min(0)->description('Maximum document total (total debit), company currency.'),
            'status' => $schema->string()->description('Approval status filter: all (default), approved, or unapproved.')->enum(['all', 'approved', 'unapproved']),
            'exclude_closing_document' => $schema->boolean()->description('Set true to leave out the fiscal year closing document.'),
            'page' => $schema->integer()->min(1)->description('Page number (default: 1).'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum number of documents per page (default: 20, max: 100).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'start_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'end_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'number' => ['sometimes', 'nullable', 'numeric'],
            'number_from' => ['sometimes', 'nullable', 'numeric'],
            'number_to' => ['sometimes', 'nullable', 'numeric'],
            'text' => ['sometimes', 'nullable', 'string', 'max:255'],
            'subject_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'min_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'status' => ['sometimes', 'nullable', 'string', 'in:all,approved,unapproved'],
            'exclude_closing_document' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $currency = (string) ($fiscalYear->company?->currency ?: 'Rial');
        $limit = isset($arguments['limit']) ? max(1, min(100, (int) $arguments['limit'])) : 20;
        $page = isset($arguments['page']) ? max(1, (int) $arguments['page']) : 1;

        if (! empty($arguments['start_date']) && ! empty($arguments['end_date']) && $arguments['start_date'] > $arguments['end_date']) {
            throw new InvalidArgumentException(__('Start date cannot be greater than end date.'));
        }

        $query = Document::query()->where('documents.fiscal_year_id', $fiscalYear->id);
        $this->applyFilters($query, $arguments, $fiscalYear);

        $total = (clone $query)->count();

        $documents = $query
            ->select('documents.*')
            ->selectSub(self::sumSubquery('<'), 'total_debit')
            ->selectSub(self::sumSubquery('>'), 'total_credit')
            ->orderByDesc('documents.date')->orderByDesc('documents.number')->orderByDesc('documents.id')
            ->forPage($page, $limit)
            ->get();

        $lastPage = max(1, (int) ceil($total / $limit));

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'currency' => $currency,
            'pagination' => ['current_page' => $page, 'per_page' => $limit, 'total' => $total, 'last_page' => $lastPage],
            'documents' => $documents->map(fn (Document $document): array => self::summary($document, $fiscalYear))->values()->all(),
            'human_summary' => $total === 0
                ? __('No documents matched the filters.')
                : __('Found :total documents (showing page :page of :last_page).', ['total' => $total, 'page' => $page, 'last_page' => $lastPage]),
        ]);
    }

    private function applyFilters(Builder $query, array $arguments, FiscalYear $fiscalYear): void
    {
        if (! empty($arguments['start_date'])) {
            $query->whereDate('documents.date', '>=', $arguments['start_date']);
        }
        if (! empty($arguments['end_date'])) {
            $query->whereDate('documents.date', '<=', $arguments['end_date']);
        }
        if (isset($arguments['number'])) {
            $query->where('documents.number', (float) $arguments['number']);
        }
        if (isset($arguments['number_from'])) {
            $query->where('documents.number', '>=', (float) $arguments['number_from']);
        }
        if (isset($arguments['number_to'])) {
            $query->where('documents.number', '<=', (float) $arguments['number_to']);
        }

        $text = trim((string) ($arguments['text'] ?? ''));
        if ($text !== '') {
            $like = '%'.strtr($text, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn (Builder $q) => $q
                ->whereRaw("documents.title LIKE ? ESCAPE '!'", [$like])
                ->orWhereExists(fn ($sub) => $sub->from('transactions')
                    ->whereColumn('transactions.document_id', 'documents.id')
                    ->whereRaw("transactions.desc LIKE ? ESCAPE '!'", [$like])));
        }

        if (isset($arguments['subject_id'])) {
            $subject = Subject::query()->find((int) $arguments['subject_id']);
            if (! $subject) {
                throw new InvalidArgumentException(__('Account not found in the selected fiscal year.'));
            }
            $subjectIds = $subject->getAllDescendantIds();
            $query->whereExists(fn ($sub) => $sub->from('transactions')->whereColumn('transactions.document_id', 'documents.id')->whereIn('transactions.subject_id', $subjectIds));
        }

        foreach (['min_amount' => '>=', 'max_amount' => '<='] as $key => $operator) {
            if (isset($arguments[$key])) {
                $totalDebit = self::sumSubquery('<');
                // SQLite can sum fractional rows as floats, and PDO binds fractional limits as text.
                $query->whereRaw(
                    'ROUND(('.$totalDebit->toSql().'), 2) '.$operator.' CAST(? AS DECIMAL(65, 30))',
                    [...$totalDebit->getBindings(), $arguments[$key]],
                );
            }
        }

        $status = $arguments['status'] ?? 'all';
        if ($status === 'approved') {
            $query->whereNotNull('documents.approved_at');
        } elseif ($status === 'unapproved') {
            $query->whereNull('documents.approved_at');
        }

        if (! empty($arguments['exclude_closing_document']) && $fiscalYear->closing_document_id) {
            $query->where('documents.id', '!=', $fiscalYear->closing_document_id);
        }
    }

    /** Sum of absolute row values: negative values are debits ('<'), positive values are credits ('>'). */
    public static function sumSubquery(string $operator): \Illuminate\Database\Query\Builder
    {
        $sign = $operator === '<' ? '-' : '';

        return Transaction::query()->getQuery()->newQuery()
            ->from('transactions')
            ->selectRaw("COALESCE(SUM({$sign}transactions.value), 0)")
            ->whereColumn('transactions.document_id', 'documents.id')
            ->where('transactions.value', $operator, 0);
    }

    /** Document header fields shared by list_documents and get_document. */
    public static function summary(Document $document, FiscalYear $fiscalYear): array
    {
        $date = $document->date?->toDateString();

        return [
            'id' => (int) $document->id,
            'number' => $document->number,
            'date' => $date,
            'jalali_date' => $date === null ? null : (gregorian_to_jalali_date($date, '/', '-') ?: null),
            'title' => $document->title,
            'approved' => $document->approved_at !== null,
            'approved_at' => $document->approved_at ? Carbon::parse($document->approved_at)->toDateString() : null,
            'is_closing_document' => $fiscalYear->closing_document_id !== null && (int) $fiscalYear->closing_document_id === (int) $document->id,
            'total_debit' => round((float) $document->total_debit, 2),
            'total_credit' => round((float) $document->total_credit, 2),
        ];
    }
}
