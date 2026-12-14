<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\BalanceFormatter;
use App\Models\FiscalYear;
use App\Models\Subject;
use App\Services\SubjectService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;

class ListSubjectsTool extends AccountingTool
{
    protected string $name = 'list_subjects';

    protected string $description = 'Get the chart of accounts (subjects, سرفصل‌ها) of the selected authorized fiscal year with code, name, parent and current balance, searchable by name or code. The balance of a subject includes all its descendants. balance is always a positive amount; balance_status_code says debtor, creditor or settled. Use parent_id to browse one level of the tree. The closing document is excluded from balances. Requires chart of accounts and trial balance access. Pass a returned subject id to get_subject_ledger for its turnover. Read-only. Monetary values use the selected fiscal year company currency.';

    protected array $permissionGroups = [['subjects.index', 'reports.trial-balance']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID whose chart of accounts is returned.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'query' => $schema->string()->max(255)->description('Optional search text matching subject name or code (digits, with or without / separators).'),
            'parent_id' => $schema->integer()->min(1)->description('Optional parent subject ID; only its direct children are returned. Omit to search the whole chart.'),
            'page' => $schema->integer()->min(1)->description('Page number (default: 1).'),
            'limit' => $schema->integer()->min(1)->max(50)->description('Maximum number of subjects per page (default: 20, max: 50).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'query' => ['sometimes', 'nullable', 'string', 'max:255'],
            'parent_id' => ['sometimes', 'integer', 'min:1'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $currency = (string) ($fiscalYear->company?->currency ?: 'Rial');
        $search = isset($arguments['query']) ? trim((string) $arguments['query']) : '';
        $limit = isset($arguments['limit']) ? max(1, min(50, (int) $arguments['limit'])) : 20;
        $page = isset($arguments['page']) ? max(1, (int) $arguments['page']) : 1;

        $query = Subject::query()->orderBy('code')->orderBy('id');

        if (isset($arguments['parent_id'])) {
            $query->where('parent_id', (int) $arguments['parent_id']);
        }

        if ($search !== '') {
            $escaped = addcslashes($search, '%_\\');
            $codeSearch = addcslashes(str_replace('/', '', $search), '%_\\');
            $query->where(function ($q) use ($escaped, $codeSearch) {
                $q->where('name', 'like', "%{$escaped}%")
                    ->orWhere('code', 'like', "%{$codeSearch}%");
            });
        }

        $paginator = $query->paginate($limit, ['*'], 'page', $page);
        $parents = Subject::query()->whereIn('id', collect($paginator->items())->pluck('parent_id')->filter()->all())->get()->keyBy('id');
        $withChildren = Subject::query()->whereIn('parent_id', collect($paginator->items())->pluck('id')->all())->pluck('parent_id')->flip();

        $sums = SubjectService::sumSubjects(
            collect($paginator->items())->pluck('id')->all(),
            $fiscalYear->closing_document_id ? (int) $fiscalYear->closing_document_id : null,
        );

        $subjects = collect($paginator->items())->map(fn (Subject $subject): array => [
            'id' => (int) $subject->id,
            'code' => (string) $subject->code,
            'formatted_code' => $subject->formattedCode(),
            'name' => (string) $subject->name,
            'parent_id' => $subject->parent_id ? (int) $subject->parent_id : null,
            'parent_code' => $parents->get($subject->parent_id)?->code,
            'type' => $subject->type?->valueName(),
            'has_children' => $withChildren->has($subject->id),
        ] + BalanceFormatter::describe($sums[$subject->id] ?? 0))->values()->all();

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'currency' => $currency,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ],
            'subjects' => $subjects,
            'human_summary' => $paginator->total() === 0
                ? __('No subjects found in fiscal year :year.', ['year' => $fiscalYear->year])
                : __('Found :total matching subjects (showing page :page of :last_page).', [
                    'total' => $paginator->total(),
                    'page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                ]),
        ]);
    }
}
