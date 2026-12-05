<?php

namespace App\Mcp\Tools;

use App\Models\Chequebook;
use App\Models\FiscalYear;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;

class ListChequebooksTool extends AccountingTool
{
    protected string $name = 'list_chequebooks';

    protected string $description = 'List existing chequebooks (دسته‌چک) of the selected authorized fiscal year with pagination. Per chequebook: id, serial_prefix, first_leaf, last_leaf, next_leaf, remaining_leaves, is_exhausted, cheques_count, description, and bank_account. Optional filters: bank_account_id, availability (all, available, exhausted), and serial_prefix (partial match). Use the returned chequebook ID when calling create_cheque for an issued cheque. Requires chequebook list access. Read-only.';

    protected array $permissionGroups = [['chequebooks.index']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID the chequebooks are read from.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'bank_account_id' => $schema->integer()->min(1)->description('Filter by bank account ID (from list_bank_accounts).'),
            'availability' => $schema->string()->enum(['all', 'available', 'exhausted'])->description('Filter by leaf availability: all (default), available (has unused leaves), or exhausted.'),
            'serial_prefix' => $schema->string()->max(50)->description('Optional serial prefix, partial match.'),
            'page' => $schema->integer()->min(1)->description('Page number (default: 1).'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum number of chequebooks per page (default: 20, max: 100).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'bank_account_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'availability' => ['sometimes', 'nullable', 'string', 'in:all,available,exhausted'],
            'serial_prefix' => ['sometimes', 'nullable', 'string', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $limit = isset($arguments['limit']) ? max(1, min(100, (int) $arguments['limit'])) : 20;
        $page = isset($arguments['page']) ? max(1, (int) $arguments['page']) : 1;

        $query = Chequebook::query()
            ->where('chequebooks.fiscal_year_id', $fiscalYear->id)
            ->with('bankAccount.bank')
            ->withCount('cheques');

        if (filled($arguments['bank_account_id'] ?? null)) {
            $query->where('chequebooks.bank_account_id', (int) $arguments['bank_account_id']);
        }

        $availability = $arguments['availability'] ?? 'all';
        if ($availability === 'available') {
            $query->whereColumn('chequebooks.next_leaf', '<=', 'chequebooks.last_leaf');
        } elseif ($availability === 'exhausted') {
            $query->whereColumn('chequebooks.next_leaf', '>', 'chequebooks.last_leaf');
        }

        $prefix = trim((string) ($arguments['serial_prefix'] ?? ''));
        if ($prefix !== '') {
            $like = '%'.strtr($prefix, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("chequebooks.serial_prefix LIKE ? ESCAPE '!'", [$like]);
        }

        $total = (clone $query)->count();
        $chequebooks = $query->orderByDesc('chequebooks.id')
            ->forPage($page, $limit)
            ->get();

        $lastPage = max(1, (int) ceil($total / $limit));

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'pagination' => [
                'current_page' => $page,
                'per_page' => $limit,
                'total' => $total,
                'last_page' => $lastPage,
            ],
            'chequebooks' => $chequebooks->map(function (Chequebook $chequebook): array {
                $remainingLeaves = max(0, (int) $chequebook->last_leaf - (int) $chequebook->next_leaf + 1);

                return [
                    'id' => (int) $chequebook->id,
                    'serial_prefix' => $chequebook->serial_prefix,
                    'first_leaf' => (int) $chequebook->first_leaf,
                    'last_leaf' => (int) $chequebook->last_leaf,
                    'next_leaf' => (int) $chequebook->next_leaf,
                    'remaining_leaves' => $remainingLeaves,
                    'is_exhausted' => $remainingLeaves === 0,
                    'cheques_count' => (int) ($chequebook->cheques_count ?? 0),
                    'description' => $chequebook->desc,
                    'bank_account' => $chequebook->bankAccount ? [
                        'id' => (int) $chequebook->bankAccount->id,
                        'name' => $chequebook->bankAccount->name,
                        'account_number' => $chequebook->bankAccount->number !== null ? (string) $chequebook->bankAccount->number : null,
                        'bank_name' => $chequebook->bankAccount->bank?->name,
                    ] : null,
                ];
            })->values()->all(),
            'human_summary' => $total === 0
                ? __('No chequebooks found.')
                : __('Found :total chequebooks (showing page :page of :last_page).', ['total' => $total, 'page' => $page, 'last_page' => $lastPage]),
        ]);
    }
}
