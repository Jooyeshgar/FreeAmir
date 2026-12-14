<?php

namespace App\Mcp\Tools;

use App\Models\Activity;
use App\Models\Document;
use App\Models\FiscalYear;
use App\Services\ActivityLogService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Laravel\Mcp\Response;

class ListActivityLogsTool extends AccountingTool
{
    private const ACTIONS = ['created', 'updated', 'deleted', 'approved'];

    /** Friendly names that do not match a model class name. */
    private const MODEL_ALIASES = ['documentrow' => 'Transaction', 'documentrows' => 'Transaction', 'row' => 'Transaction', 'rows' => 'Transaction'];

    protected string $name = 'list_activity_logs';

    protected string $description = 'Search the audit log (لاگ فعالیت) of the selected authorized fiscal year, newest first, with pagination: who changed what and when, including deleted records. Each entry is one record change: activity_id, time, user, action (created, updated, deleted), model_type (e.g. Document, Transaction = document row, Invoice, InvoiceItem, Cheque, Subject, Customer, Product), model_id, model_number (the document or invoice number at the time), model_label, the changed fields with their old and new values (a created record has only new values, a deleted record only old values), and source: mcp when the change was made through the MCP tools, app otherwise (web application, console or import). Only changes recorded for the selected fiscal year are returned, and nothing is returned for records of other fiscal years or companies. Optional filters: model_type (class name such as Document, Invoice, Cheque, Subject, or document_row), model_id, document_number (changes of the document with that number, including after it was deleted), action (approved = a document whose approval date was set), user_id, inclusive Gregorian YYYY-MM-DD date_from / date_to. Example: action deleted, model_type Document, date_from one week ago lists documents deleted in the last week. Pagination counts changed records, not log rows. Recording can be disabled per company, so an empty result is not proof that nothing changed. Requires activity log list and details access. Read-only.';

    protected array $permissionGroups = [['activity-logs.index', 'activity-logs.details']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID whose changes are listed.'),
            'year' => $schema->integer()->min(1300)->max(1500)->description('Optional four-digit Jalali year.'),
            'model_type' => $schema->string()->max(100)->description('Model class name such as Document, Invoice, Cheque, Subject, Customer, Product, or document_row for document rows (Transaction).'),
            'model_id' => $schema->integer()->min(1)->description('ID of the changed record.'),
            'document_number' => $schema->number()->description('Document number: only changes of the document with this number.'),
            'action' => $schema->string()->enum(self::ACTIONS)->description('created, updated, deleted, or approved (a document whose approval date was set).'),
            'user_id' => $schema->integer()->min(1)->description('ID of the user who made the change.'),
            'date_from' => $schema->string()->description('Optional inclusive start date, Gregorian YYYY-MM-DD.'),
            'date_to' => $schema->string()->description('Optional inclusive end date, Gregorian YYYY-MM-DD.'),
            'page' => $schema->integer()->min(1)->description('Page number (default: 1).'),
            'limit' => $schema->integer()->min(1)->max(100)->description('Maximum number of entries per page (default: 25, max: 100).'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['sometimes', 'integer', 'min:1'],
            'year' => ['sometimes', 'integer', 'min:1300', 'max:1500'],
            'model_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'model_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'document_number' => ['sometimes', 'nullable', 'numeric'],
            'action' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::ACTIONS)],
            'user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $limit = isset($arguments['limit']) ? max(1, min(100, (int) $arguments['limit'])) : 25;
        $page = isset($arguments['page']) ? max(1, (int) $arguments['page']) : 1;

        if (! empty($arguments['date_from']) && ! empty($arguments['date_to']) && $arguments['date_from'] > $arguments['date_to']) {
            throw new InvalidArgumentException(__('Start date cannot be greater than end date.'));
        }

        $modelClass = filled($arguments['model_type'] ?? null) ? $this->resolveModelClass((string) $arguments['model_type']) : null;
        $documentNumber = isset($arguments['document_number']) ? (float) $arguments['document_number'] : null;
        if ($documentNumber !== null) {
            if ($modelClass !== null && $modelClass !== Document::class) {
                throw new InvalidArgumentException(__('document_number can only be combined with the Document model type.'));
            }
            $modelClass = Document::class;
        }
        $modelId = isset($arguments['model_id']) ? (int) $arguments['model_id'] : null;
        $action = $arguments['action'] ?? null;

        // The SQL filters only narrow the candidate log rows; every entry is checked again below.
        $query = Activity::query()->with('user:id,name')->whereIn('source', ['model', 'request']);
        app(ActivityLogService::class)->applyFilters($query, array_filter([
            'user_id' => $arguments['user_id'] ?? null,
            'model_type' => $modelClass,
            'fiscal_year_id' => (int) $fiscalYear->id,
            'date_from' => $arguments['date_from'] ?? null,
            'date_to' => $arguments['date_to'] ?? null,
        ], fn (mixed $value): bool => $value !== null));
        if ($modelId !== null) {
            $query->where(fn ($q) => $q->where('model_id', $modelId)->orWhereJsonContains('details->model_ids', $modelId));
        }

        $skip = ($page - 1) * $limit;
        $total = 0;
        $entries = [];

        foreach ($query->lazyByIdDesc(200) as $activity) {
            foreach ($this->entriesOf($activity) as $entry) {
                if ($entry['fiscal_year_id'] !== (int) $fiscalYear->id
                    || ($modelClass !== null && $entry['_class'] !== $modelClass)
                    || ($modelId !== null && $entry['model_id'] !== $modelId)
                    || ($documentNumber !== null && (! is_numeric($entry['model_number']) || (float) $entry['model_number'] !== $documentNumber))
                    || ($action !== null && ! $this->matchesAction($entry, $action))) {
                    continue;
                }

                if ($total >= $skip && count($entries) < $limit) {
                    unset($entry['_class']);
                    $entries[] = $entry;
                }
                $total++;
            }
        }

        $lastPage = max(1, (int) ceil($total / $limit));

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'pagination' => ['current_page' => $page, 'per_page' => $limit, 'total' => $total, 'last_page' => $lastPage],
            'activity_logs' => $entries,
            'human_summary' => $total === 0
                ? __('No activity log entries matched the filters.')
                : __('Found :total activity log entries (showing page :page of :last_page).', ['total' => $total, 'page' => $page, 'last_page' => $lastPage]),
        ]);
    }

    /** @return class-string<Model> */
    private function resolveModelClass(string $input): string
    {
        $key = strtolower(preg_replace('/[^a-z0-9]/i', '', $input));
        $name = self::MODEL_ALIASES[$key] ?? Str::studly(str_replace(['-', ' '], '_', trim($input)));
        $class = 'App\\Models\\'.$name;

        if (! preg_match('/^[A-Za-z0-9]+$/', $name) || ! class_exists($class) || ! is_subclass_of($class, Model::class)) {
            throw new InvalidArgumentException(__('Unknown model type. Use a model class name such as Document, Invoice, Cheque or Subject, or document_row.'));
        }

        return $class;
    }

    /**
     * One entry per changed record: a model log row gives one, a request log row gives one per model it changed.
     *
     * @return list<array<string, mixed>>
     */
    private function entriesOf(Activity $activity): array
    {
        $details = $activity->details ?? collect();
        $records = $activity->source === 'request'
            ? collect($details->get('models', []))
            : collect([[
                'model_type' => $activity->model_type,
                'model_id' => $activity->model_id,
                'event' => $activity->action,
                'model_label' => $details->get('model_label'),
                'model_number' => $details->get('model_number'),
                'fiscal_year_id' => $details->get('fiscal_year_id'),
                'old' => $details->get('old', []),
                'attributes' => $details->get('attributes', []),
            ]]);

        $fromMcp = $details->get('channel') === 'mcp' || $details->get('route') === 'mcp.handle';
        $time = $activity->created_at?->copy()->setTimezone(config('app.timezone'));

        return $records->map(function (array $record) use ($activity, $details, $fromMcp, $time): array {
            $class = (string) ($record['model_type'] ?? '');
            $old = (array) ($record['old'] ?? []);
            $new = (array) ($record['attributes'] ?? []);
            $number = $record['model_number'] ?? ($new['number'] ?? $old['number'] ?? null);
            $fiscalYearId = $record['fiscal_year_id'] ?? $details->get('fiscal_year_id');

            return [
                'activity_id' => (int) $activity->id,
                'time' => $time?->toAtomString(),
                'user' => $activity->user ? ['id' => (int) $activity->user->id, 'name' => $activity->user->name] : null,
                'action' => (string) ($record['event'] ?? ''),
                'model_type' => class_basename($class),
                'model_id' => isset($record['model_id']) ? (int) $record['model_id'] : null,
                'model_number' => is_scalar($number) && (string) $number !== '' ? $number : null,
                'model_label' => $record['model_label'] ?? null,
                'fiscal_year_id' => $fiscalYearId !== null ? (int) $fiscalYearId : null,
                'source' => $fromMcp ? 'mcp' : 'app',
                'route' => $details->get('route'),
                'changes' => collect(array_keys($new + $old))
                    ->reject(fn (string $field): bool => array_key_exists($field, $old) && array_key_exists($field, $new) && (string) json_encode($old[$field]) === (string) json_encode($new[$field]))
                    ->map(fn (string $field): array => ['field' => $field, 'old' => $old[$field] ?? null, 'new' => $new[$field] ?? null])
                    ->values()->all(),
                '_class' => $class,
            ];
        })->all();
    }

    private function matchesAction(array $entry, string $action): bool
    {
        if ($action !== 'approved') {
            return $entry['action'] === $action;
        }

        return $entry['_class'] === Document::class
            && $entry['action'] === 'updated'
            && collect($entry['changes'])->contains(fn (array $change): bool => $change['field'] === 'approved_at' && filled($change['new']));
    }
}
