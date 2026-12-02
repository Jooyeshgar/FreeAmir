<?php

namespace App\Mcp\Tools;

use App\Enums\ChequeType;
use App\Models\Cheque;
use App\Models\FiscalYear;
use App\Services\ChequeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use InvalidArgumentException;
use Laravel\Mcp\Response;

class ListChequesTool extends AccountingTool
{
    private const DIRECTIONS = ['received' => ChequeType::RECEIVABLE, 'issued' => ChequeType::PAYABLE];

    /** Statuses after which a cheque no longer counts as overdue, as on the cheques page. */
    private const CLOSED_STATUSES = [ChequeType::CLEARED, ChequeType::CANCELLED, ChequeType::RETURNED];

    protected string $name = 'list_cheques';

    protected string $description = 'Search and list the cheques (چک) of the selected authorized fiscal year, latest due date first, with pagination. Per cheque: id, title, cheque number, serial, Sayad number, direction (received = دریافتی, issued = پرداختی), purpose, status (registered, deposited, cleared, bounced, returned, endorsed, issued, cancelled, guarantee_received, guarantee_given), amount, write and due dates, whether it is overdue, the counterparty (customer), the endorsed-to customer, the bank account and the chequebook ID. Optional filters: direction, status, inclusive Gregorian YYYY-MM-DD due date range, customer_id (counterparty), cheque_number (partial match), min_amount / max_amount. No filter is required; the fiscal year is always the scope. Use get_cheque for the chequebook, linked accounting documents and status history of one cheque. Requires cheque list access. Read-only. Monetary values use the selected fiscal year company currency.';

    protected array $permissionGroups = [['cheques.index']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID the cheques are read from.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'direction' => $schema->string()->enum(array_keys(self::DIRECTIONS))->description('received (دریافتی) or issued (پرداختی).'),
            'status' => $schema->string()->enum(self::statusNames())->description('Current cheque status.'),
            'due_from' => $schema->string()->description('Optional inclusive minimum due date, Gregorian YYYY-MM-DD.'),
            'due_to' => $schema->string()->description('Optional inclusive maximum due date, Gregorian YYYY-MM-DD.'),
            'customer_id' => $schema->integer()->min(1)->description('Counterparty customer ID (from list_customers).'),
            'cheque_number' => $schema->string()->max(100)->description('Cheque number, partial match.'),
            'min_amount' => $schema->number()->min(0)->description('Minimum cheque amount, company currency.'),
            'max_amount' => $schema->number()->min(0)->description('Maximum cheque amount, company currency.'),
            'page' => $schema->integer()->min(1)->description('Page number (default: 1).'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum number of cheques per page (default: 20, max: 100).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'direction' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', array_keys(self::DIRECTIONS))],
            'status' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::statusNames())],
            'due_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'due_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'customer_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'cheque_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'min_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_amount' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $currency = (string) ($fiscalYear->company?->currency ?: 'Rial');
        $limit = isset($arguments['limit']) ? max(1, min(100, (int) $arguments['limit'])) : 20;
        $page = isset($arguments['page']) ? max(1, (int) $arguments['page']) : 1;

        if (! empty($arguments['due_from']) && ! empty($arguments['due_to']) && $arguments['due_from'] > $arguments['due_to']) {
            throw new InvalidArgumentException(__('Start date cannot be greater than end date.'));
        }
        if (isset($arguments['min_amount'], $arguments['max_amount']) && (float) $arguments['min_amount'] > (float) $arguments['max_amount']) {
            throw new InvalidArgumentException(__('The minimum amount cannot be greater than the maximum amount.'));
        }

        $query = app(ChequeService::class)->filteredQuery([
            'direction' => isset($arguments['direction']) ? self::DIRECTIONS[$arguments['direction']]->value : null,
            'status' => isset($arguments['status']) ? ChequeType::fromName($arguments['status'])->value : null,
            'customer_id' => $arguments['customer_id'] ?? null,
            'amount_min' => $arguments['min_amount'] ?? null,
            'amount_max' => $arguments['max_amount'] ?? null,
            'due_from' => $arguments['due_from'] ?? null,
            'due_to' => $arguments['due_to'] ?? null,
        ])->where('cheques.fiscal_year_id', $fiscalYear->id);

        $number = trim((string) ($arguments['cheque_number'] ?? ''));
        if ($number !== '') {
            $like = '%'.strtr($number, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->whereRaw("cheques.cheque_number LIKE ? ESCAPE '!'", [$like]);
        }

        $total = (clone $query)->count();
        $cheques = $query->with(['customer:id,name', 'endorsedTo:id,name', 'bankAccount.bank'])
            ->orderByDesc('cheques.due_date')->orderByDesc('cheques.id')
            ->forPage($page, $limit)
            ->get();

        $lastPage = max(1, (int) ceil($total / $limit));

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'currency' => $currency,
            'pagination' => ['current_page' => $page, 'per_page' => $limit, 'total' => $total, 'last_page' => $lastPage],
            'cheques' => $cheques->map(fn (Cheque $cheque): array => self::summary($cheque))->values()->all(),
            'human_summary' => $total === 0
                ? __('No cheques matched the filters.')
                : __('Found :total cheques (showing page :page of :last_page).', ['total' => $total, 'page' => $page, 'last_page' => $lastPage]),
        ]);
    }

    /** @return list<string> */
    public static function statusNames(): array
    {
        return array_map(fn (ChequeType $status) => $status->valueName(), ChequeType::statuses());
    }

    /** Cheque fields shared by list_cheques and get_cheque. */
    public static function summary(Cheque $cheque): array
    {
        $dueDate = $cheque->due_date?->toDateString();
        $writeDate = $cheque->write_date?->toDateString();

        return [
            'id' => (int) $cheque->id,
            'title' => $cheque->title,
            'cheque_number' => $cheque->cheque_number,
            'serial' => $cheque->serial,
            'sayad_number' => $cheque->sayad_number,
            'direction' => $cheque->direction === ChequeType::PAYABLE ? 'issued' : 'received',
            'purpose' => $cheque->purpose?->valueName(),
            'status' => $cheque->status?->valueName(),
            'status_label' => $cheque->status?->label(),
            'amount' => round((float) $cheque->amount, 2),
            'write_date' => $writeDate,
            'jalali_write_date' => $writeDate === null ? null : (gregorian_to_jalali_date($writeDate, '/', '-') ?: null),
            'due_date' => $dueDate,
            'jalali_due_date' => $dueDate === null ? null : (gregorian_to_jalali_date($dueDate, '/', '-') ?: null),
            'is_overdue' => $cheque->due_date !== null && $cheque->due_date->isPast() && ! in_array($cheque->status, self::CLOSED_STATUSES, true),
            'counterparty' => $cheque->customer ? ['id' => (int) $cheque->customer->id, 'name' => $cheque->customer->name] : null,
            'endorsed_to' => $cheque->endorsedTo ? ['id' => (int) $cheque->endorsedTo->id, 'name' => $cheque->endorsedTo->name] : null,
            'bank_account' => $cheque->bankAccount ? [
                'id' => (int) $cheque->bankAccount->id,
                'name' => $cheque->bankAccount->name,
                'account_number' => $cheque->bankAccount->number !== null ? (string) $cheque->bankAccount->number : null,
                'bank_name' => $cheque->bankAccount->bank?->name,
            ] : null,
            'chequebook_id' => $cheque->chequebook_id !== null ? (int) $cheque->chequebook_id : null,
        ];
    }
}
