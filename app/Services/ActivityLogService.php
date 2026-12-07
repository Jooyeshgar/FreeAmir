<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\AiChatMessage;
use App\Models\AiConversation;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class ActivityLogService
{
    private const HIDDEN_ATTRIBUTE_PATTERN = '/password|passphrase|remember_token|token|secret|private_key|certificate/i';

    private const IGNORED_MODEL_ATTRIBUTES = ['created_at', 'updated_at'];

    private const NUMERIC_COLUMN_TYPES = [
        'tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint',
        'decimal', 'numeric', 'float', 'double', 'real',
    ];

    /** @var array<class-string<Model>, array<string, string>> */
    private array $columnTypesByModel = [];

    private ?User $cachedActor = null;

    private bool $actorCached = false;

    private ?Request $actorRequest = null;

    private int|string|null $actorAuthenticatedUserId = null;

    /** @var array<string, array<string, mixed>> */
    private array $pendingModelEvents = [];

    private ?Request $activeRequest = null;

    private ?User $requestAuthenticatedUser = null;

    /** Entry point recorded with model events made outside the web UI (for example 'mcp'); null means the web application. */
    private ?string $channel = null;

    /**
     * Update matching models without bypassing Eloquent model events.
     *
     * @param  Builder<Model>  $query
     * @param  array<string, mixed>  $attributes
     */
    public function updateModels(Builder $query, array $attributes): int
    {
        $updated = 0;

        $query->eachById(function (Model $model) use ($attributes, &$updated): void {
            if ($model->update($attributes)) {
                $updated++;
            }
        });

        return $updated;
    }

    /**
     * Delete matching models without bypassing Eloquent model events.
     *
     * @param  Builder<Model>  $query
     */
    public function deleteModels(Builder $query): int
    {
        $deleted = 0;

        $query->eachById(function (Model $model) use (&$deleted): void {
            if ($model->delete()) {
                $deleted++;
            }
        });

        return $deleted;
    }

    public function resolveActor(?User $authenticatedUser = null): ?User
    {
        $authenticatedUser ??= auth()->user();
        $currentRequest = app()->bound('request') ? request() : null;
        $authenticatedUserId = $authenticatedUser?->getAuthIdentifier();

        if ($this->actorCached && $this->actorRequest === $currentRequest && $this->actorAuthenticatedUserId === $authenticatedUserId) {
            return $this->cachedActor;
        }

        $this->cachedActor = $authenticatedUser;
        $this->actorCached = true;
        $this->actorRequest = $currentRequest;
        $this->actorAuthenticatedUserId = $authenticatedUserId;

        return $this->cachedActor;
    }

    /**
     * Run a callback while model events are recorded as coming from the given channel.
     */
    public function withChannel(string $channel, callable $callback): mixed
    {
        $previous = $this->channel;
        $this->channel = $channel;

        try {
            return $callback();
        } finally {
            $this->channel = $previous;
        }
    }

    public function beginRequest(Request $request): void
    {
        $this->endRequest();
        $this->activeRequest = $request;
        $this->requestAuthenticatedUser = $request->user();
    }

    public function endRequest(): void
    {
        $this->pendingModelEvents = [];
        $this->activeRequest = null;
        $this->requestAuthenticatedUser = null;
    }

    /**
     * Record a successful state-changing HTTP request.
     */
    public function recordRequest(Request $request, ?User $actor = null, ?User $authenticatedUser = null): void
    {
        $authenticatedUser ??= $this->requestAuthenticatedUser ?? $request->user();
        $actor ??= $this->resolveActor($authenticatedUser);

        if (! $actor || ! config('activitylog.enabled')) {
            return;
        }

        $routeName = $request->route()?->getName();
        $method = strtoupper($request->method());
        $models = array_values($this->pendingModelEvents);
        $modelTypes = collect($models)->pluck('model_type')->filter()->unique()->values()->all();
        $modelIds = collect($models)->pluck('model_id')->filter(fn (mixed $id): bool => $id !== null)->unique()->values()->all();
        $modelNumbers = collect($models)->pluck('model_number')->filter(fn (mixed $number): bool => $number !== null && $number !== '')->unique()->values()->all();
        $fiscalYearIds = collect($models)->pluck('fiscal_year_id')->filter()->unique()->values()->all();

        activity('request')->causedBy($actor)->event(strtolower($method))->withProperties([
            'route' => $routeName,
            'method' => $method,
            'path' => '/'.ltrim($request->path(), '/'),
            'fiscal_year_id' => $this->requestFiscalYearId($request),
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 500, '…'),
            'request_input' => $this->sanitize($request->all()),
            'models' => $models,
            'model_types' => $modelTypes,
            'model_ids' => $modelIds,
            'model_numbers' => $modelNumbers,
            'fiscal_year_ids' => $fiscalYearIds,
            'request_time' => now()->toAtomString(),
        ])->log(trim($method.' '.($routeName ?: '/'.ltrim($request->path(), '/'))));
    }

    /**
     * Record an application model create, update, or delete event.
     */
    public function recordModelEvent(string $event, Model $model, ?Request $request = null): void
    {
        $authenticatedUser = $this->requestAuthenticatedUser ?? auth()->user();

        if (! config('activitylog.enabled') || ! $authenticatedUser || $model instanceof Activity || ! str_starts_with($model::class, 'App\\Models\\')) {
            return;
        }

        // AI transcripts have their own UUID-based log. This activity log uses integer model IDs.
        if ($model instanceof AiConversation || $model instanceof AiChatMessage) {
            return;
        }

        $changes = $this->modelChanges($event, $model);

        if ($event === 'updated' && $changes['attributes'] === []) {
            return;
        }

        $request ??= request();

        if ($request === $this->activeRequest) {
            $this->bufferModelEvent($event, $model, $changes, $request);

            return;
        }

        $actor = $this->resolveActor($authenticatedUser);

        if (! $actor) {
            return;
        }

        activity('model')->causedBy($actor)->performedOn($model)->event($event)->withProperties(array_filter([
            ...$changes,
            'model_label' => $this->modelLabel($model),
            'model_number' => $this->modelNumber($model),
            'fiscal_year_id' => $this->modelFiscalYearId($model, $request),
            'company_id' => $model instanceof Company ? (int) $model->getKey() : null,
            'route' => $request->route()?->getName(),
            'method' => $request->method(),
            'ip_address' => $request->ip(),
            'channel' => $this->channel,
        ], fn (mixed $value) => $value !== null))->log($event);
    }

    /**
     * Build the filtered workspace audit-log payload.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function index(array $filters): array
    {
        $fiscalYears = $this->visibleFiscalYears();
        $scope = new WorkspaceActivityScope($fiscalYears);
        $metrics = ['total' => 0, 'today' => 0, 'model' => 0, 'request' => 0];
        $userIds = [];
        $modelTypes = [];
        $rows = $fiscalYears->isEmpty() ? [] : $this->visibleHistory($scope, $filters, $metrics, $userIds, $modelTypes);
        $activities = $this->paginateGroupedActivities($rows, $scope);
        $impersonatedUserIds = $activities->getCollection()
            ->map(fn (Activity $activity) => $activity->details?->get('impersonated_user_id'))->filter()->unique();

        return [
            'activities' => $activities,
            'metrics' => $metrics,
            'users' => User::query()->whereIntegerInRaw('id', array_keys($userIds))->orderBy('name')->get(['id', 'name', 'email']),
            'impersonatedUsers' => User::query()->whereIn('id', $impersonatedUserIds)->get(['id', 'name', 'email'])->keyBy('id'),
            'fiscalYears' => $fiscalYears,
            'modelTypes' => collect(array_keys($modelTypes))->sort()->values(),
            'filters' => $filters,
        ];
    }

    public function visibleFiscalYears(): Collection
    {
        return auth()->user()?->fiscalYears()->with('company:id,name')->orderByDesc('year')
            ->get(['fiscal_years.id', 'company_id', 'year']) ?? collect();
    }

    public function restrictDetails(Activity $activity, Collection $fiscalYears): void
    {
        $scope = new WorkspaceActivityScope($fiscalYears);
        $details = $activity->details ?? collect();
        $visibility = $scope->visibility($activity, $details);
        abort_if($visibility === null, 404);

        if ($activity->source === 'request') {
            $activity->setAttribute('details', $scope->restrictRequest($activity, $details, $visibility));
        }
    }

    private function visibleHistory(WorkspaceActivityScope $scope, array $filters, array &$metrics, array &$userIds, array &$modelTypes): iterable
    {
        $query = Activity::query()->whereIn('source', ['request', 'model'])
            ->select(['id', 'source', 'user_id', 'model_id', 'model_type', 'created_at'])
            ->selectRaw($this->historyMetadataSql());

        // Reuse the SQL filters for fully visible records. For a partial request
        // only its visible model summaries and named route may match text filters.
        $this->selectFilterMatch($query, 'base_match', array_diff_key($filters, array_flip(['search', 'model_reference', 'model_type', 'fiscal_year_id'])));
        $this->selectFilterMatch($query, 'text_match', array_intersect_key($filters, array_flip(['search', 'model_reference'])));
        $today = Carbon::today()->toDateString();

        foreach ($query->toBase()->lazyByIdDesc(500) as $activity) {
            $activity->details = $this->detailsCollection($activity->details);
            $models = $this->detailsCollection($activity->models)->sortBy('position')->all();
            if (count($models) !== (int) $activity->model_count) {
                continue;
            }
            $activity->details->put('models', array_values($models));
            $visibility = $scope->visibility($activity, $activity->details);

            if ($visibility === null) {
                continue;
            }

            $types = $activity->source === 'model'
                ? array_filter([$activity->model_type])
                : array_filter(array_column($visibility['models'], 'model_type'));

            $metrics['total']++;
            $metrics['today'] += substr((string) $activity->created_at, 0, 10) === $today ? 1 : 0;
            $metrics['model'] += $activity->source === 'model' || $visibility['models'] !== [] ? 1 : 0;
            $metrics['request'] += $activity->source === 'request' ? 1 : 0;
            if ($activity->user_id !== null) {
                $userIds[$activity->user_id] = true;
            }
            foreach ($types as $type) {
                $modelTypes[$type] = true;
            }

            if (! $activity->base_match
                || (isset($filters['model_type']) && ! in_array($filters['model_type'], $types, true))
                || (isset($filters['fiscal_year_id']) && ! in_array((int) $filters['fiscal_year_id'], $visibility['years'], true))
                || ! ($visibility['partial'] ? $this->matchesVisibleText($activity, $visibility['models'], $filters) : $activity->text_match)) {
                continue;
            }

            $activity->visibility = $visibility;
            $activity->created_at = $activity->created_at ? Carbon::parse($activity->created_at) : null;

            yield $activity;
        }
    }

    private function selectFilterMatch(Builder $query, string $alias, array $filters): void
    {
        if (array_filter($filters) === []) {
            $query->selectRaw("1 AS {$alias}");

            return;
        }

        $matching = Activity::query()->select('id');
        $this->applyFilters($matching, $filters);
        $query->selectRaw("activity_log.id IN ({$matching->toSql()}) AS {$alias}", $matching->getBindings());
    }

    private function matchesVisibleText(object $activity, array $models, array $filters): bool
    {
        $references = collect($models)->flatMap(fn (array $model) => array_values(array_intersect_key($model, array_flip(['model_id', 'model_type', 'model_label', 'model_number']))))->filter();
        $matches = fn (Collection $values, string $needle): bool => $values->contains(
            fn ($value) => Str::contains((string) $value, trim($needle), ignoreCase: true)
        );
        $searchable = $references->concat([$activity->details->get('route')]);

        return (! filled($filters['search'] ?? null) || $matches($searchable, $filters['search']))
            && (! filled($filters['model_reference'] ?? null) || $matches($references, $filters['model_reference']));
    }

    private function historyMetadataSql(): string
    {
        // Only ownership and display metadata cross the database boundary during the scan.
        $details = <<<'SQL'
            JSON_OBJECT(
                'route', JSON_EXTRACT(details, '$.route'),
                'fiscal_year_id', JSON_EXTRACT(details, '$.fiscal_year_id'),
                'fiscal_year_ids', JSON_EXTRACT(details, '$.fiscal_year_ids'),
                'company_id', JSON_EXTRACT(details, '$.company_id'),
                'attributes', JSON_OBJECT('fiscal_year_id', COALESCE(JSON_EXTRACT(details, '$.attributes.fiscal_year_id'), JSON_EXTRACT(details, '$.new_data.fiscal_year_id'))),
                'old', JSON_OBJECT('fiscal_year_id', COALESCE(JSON_EXTRACT(details, '$.old.fiscal_year_id'), JSON_EXTRACT(details, '$.old_data.fiscal_year_id')))
            ) AS details
            SQL;
        $fields = [
            'model_type' => 'VARCHAR(255)', 'model_id' => 'BIGINT', 'event' => 'VARCHAR(32)',
            'model_number' => 'VARCHAR(255)', 'model_label' => 'VARCHAR(255)',
            'fiscal_year_id' => 'BIGINT', 'company_id' => 'BIGINT',
            'new_year' => 'BIGINT', 'old_year' => 'BIGINT', 'legacy_new_year' => 'BIGINT', 'legacy_old_year' => 'BIGINT',
        ];
        $paths = ['new_year' => 'attributes.fiscal_year_id', 'old_year' => 'old.fiscal_year_id',
            'legacy_new_year' => 'new_data.fiscal_year_id', 'legacy_old_year' => 'old_data.fiscal_year_id'];
        $sqlite = (new Activity)->getConnection()->getDriverName() === 'sqlite';
        $position = $sqlite ? 'CAST(entry.key AS INTEGER)' : 'entry.position';
        $values = [];
        $columns = ['position FOR ORDINALITY'];
        foreach ($fields as $field => $sqlType) {
            $path = $paths[$field] ?? $field;
            $values[$field] = $sqlite ? "JSON_EXTRACT(entry.value, '$.{$path}')" : "entry.{$field}";
            $columns[] = "{$field} {$sqlType} PATH '$.{$path}'";
        }
        foreach (['attributes' => 'new_year', 'old' => 'old_year'] as $key => $field) {
            $values[$key] = "JSON_OBJECT('fiscal_year_id', COALESCE({$values[$field]}, {$values['legacy_'.$field]}))";
            unset($values[$field], $values['legacy_'.$field]);
        }
        $values['position'] = $position;
        $columns = implode(', ', $columns);
        $entries = $sqlite ? "JSON_EACH(details, '$.models')" : "JSON_TABLE(COALESCE(details, '{}'), '$.models[*]' COLUMNS ({$columns}))";
        $aggregate = $sqlite ? 'JSON_GROUP_ARRAY' : 'JSON_ARRAYAGG';
        $values = collect($values)->map(fn (string $value, string $key) => "'{$key}', {$value}")->implode(', ');
        $length = $sqlite ? 'JSON_ARRAY_LENGTH' : 'JSON_LENGTH';

        return "{$details}, COALESCE({$length}(JSON_EXTRACT(details, '$.models')), 0) AS model_count,
            (SELECT {$aggregate}(JSON_OBJECT({$values})) FROM {$entries} AS entry) AS models";
    }

    /**
     * @param  Builder<Activity>  $query
     * @param  array<string, mixed>  $filters
     */
    public function applyFilters(Builder $query, array $filters): void
    {
        $query->when($filters['search'] ?? null, function ($query, string $search) {
            $query->where(function ($query) use ($search) {
                $query->where('description', 'like', "%{$search}%")
                    ->orWhere('model_type', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($user) => $user
                        ->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%"));
            });
        })
            ->when($filters['action'] ?? null, function ($query, string $action) {
                $actions = match ($action) {
                    'created' => ['created', 'post'],
                    'updated' => ['updated', 'put', 'patch'],
                    'deleted' => ['deleted', 'delete'],
                    default => [$action],
                };

                $query->whereIn('action', $actions);
            })
            ->when($filters['user_id'] ?? null, fn ($query, int|string $userId) => $query->where('user_id', $userId))
            ->when($filters['model_type'] ?? null, fn ($query, string $modelType) => $query->where(function ($query) use ($modelType) {
                $query->where('model_type', $modelType)->orWhereJsonContains('details->model_types', $modelType);
            }))
            ->when($filters['model_reference'] ?? null, function ($query, string $reference) {
                $reference = trim($reference);

                $query->where(function ($query) use ($reference) {
                    $query->where('model_id', 'like', "%{$reference}%")
                        ->orWhereRaw('CAST(details AS CHAR) LIKE ?', ["%{$reference}%"]);
                });
            })
            ->when($filters['fiscal_year_id'] ?? null, fn ($query, int|string $fiscalYearId) => $query->where(function ($query) use ($fiscalYearId) {
                $query->where('details->fiscal_year_id', (int) $fiscalYearId)->orWhereJsonContains('details->fiscal_year_ids', (int) $fiscalYearId);
            }))
            ->when($filters['date_from'] ?? null, fn ($query, string $date) => $query->whereDate('created_at', '>=', $date))
            ->when($filters['date_to'] ?? null, fn ($query, string $date) => $query->whereDate('created_at', '<=', $date));
    }

    private function paginateGroupedActivities(iterable $rows, WorkspaceActivityScope $scope): LengthAwarePaginator
    {
        $perPage = 25;
        $page = Paginator::resolveCurrentPage();
        $firstItem = ($page - 1) * $perPage;
        $lastItem = $firstItem + $perPage;
        $selected = [];
        $groupCount = 0;
        $pendingRequest = null;
        $pendingModels = collect();

        $addGroup = function (Collection $group) use (&$groupCount, $firstItem, $lastItem, &$selected): void {
            if ($groupCount >= $firstItem && $groupCount < $lastItem) {
                $group->each(function (object $activity) use (&$selected): void {
                    $selected[$activity->id] = $activity->visibility;
                });
            }

            $groupCount++;
        };

        $flushRequest = function () use (&$pendingRequest, &$pendingModels, $addGroup): void {
            if (! $pendingRequest) {
                return;
            }

            $pendingModels = $pendingModels->sortByDesc(fn (object $activity): int => $activity->created_at?->getTimestamp() ?? 0)->values();

            $relatedIndexes = $pendingModels->keys()
                ->filter(fn (int $index): bool => $this->belongsToRequest($pendingRequest, $pendingModels[$index]));

            if ($relatedIndexes->isEmpty()) {
                $addGroup(collect([$pendingRequest]));
                $pendingModels->each(fn (object $activity) => $addGroup(collect([$activity])));
            } else {
                $firstRelatedIndex = $relatedIndexes->first();
                $relatedActivities = $relatedIndexes->map(fn (int $index): object => $pendingModels[$index]);
                $requestActivity = $pendingRequest;

                $pendingModels->each(function (object $activity, int $index) use ($addGroup, $firstRelatedIndex, $relatedIndexes, $relatedActivities, $requestActivity): void {
                    if ($index === $firstRelatedIndex) {
                        $addGroup(collect([$requestActivity])->concat($relatedActivities));
                    }

                    if (! $relatedIndexes->contains($index)) {
                        $addGroup(collect([$activity]));
                    }
                });
            }

            $pendingRequest = null;
            $pendingModels = collect();
        };

        foreach ($rows as $activity) {
            if ($activity->source === 'request') {
                $flushRequest();
                $pendingRequest = $activity;

                continue;
            }

            if ($pendingRequest) {
                $pendingModels->push($activity);
            } else {
                $addGroup(collect([$activity]));
            }
        }

        $flushRequest();
        $selectedById = Activity::query()->whereIntegerInRaw('id', array_keys($selected))
            ->select(['id', 'source', 'user_id', 'action', 'description', 'model_id', 'model_type', 'created_at'])
            ->selectRaw("CASE WHEN source = 'request' THEN JSON_REMOVE(details, '$.models', '$.request_input') ELSE details END AS details")
            ->with('user:id,name,email')->get()->keyBy('id');
        $selectedActivities = new EloquentCollection(collect($selected)->map(function (array $visibility, int $id) use ($selectedById, $scope) {
            $activity = $selectedById->get($id);
            if ($activity?->source === 'request') {
                $visibility['models'] = array_map(fn (array $model) => array_intersect_key($model, array_flip([
                    'model_type', 'model_id', 'model_label', 'model_number', 'event',
                ])), $visibility['models']);
                $details = $scope->restrictRequest($activity, $activity->details ?? collect(), $visibility);
                $activity->setAttribute('details', $details);
            }

            return $activity;
        })->filter()->values()->all());

        return (new LengthAwarePaginator(
            $selectedActivities,
            $groupCount,
            $perPage,
            $page,
            ['path' => Paginator::resolveCurrentPath(), 'pageName' => 'page'],
        ))->withQueryString();
    }

    private function detailsCollection(mixed $details): Collection
    {
        if ($details instanceof Collection) {
            return $details;
        }

        if (is_string($details)) {
            $details = json_decode($details, true);
        }

        return collect(is_array($details) ? $details : []);
    }

    private function belongsToRequest(object $requestActivity, object $modelActivity): bool
    {
        $requestRoute = $requestActivity->details?->get('route');

        return filled($requestRoute)
            && $modelActivity->user_id === $requestActivity->user_id
            && $modelActivity->details?->get('route') === $requestRoute
            && abs(($modelActivity->created_at?->getTimestamp() ?? 0) - ($requestActivity->created_at?->getTimestamp() ?? 0)) <= 10;
    }

    /**
     * @return array{attributes: array<string, mixed>, old?: array<string, mixed>}
     */
    private function modelChanges(string $event, Model $model): array
    {
        if ($event === 'created') {
            return ['attributes' => $this->sanitizeModelAttributes($model->getAttributes())];
        }

        if ($event === 'deleted') {
            return ['old' => $this->sanitizeModelAttributes($model->getAttributes())];
        }

        // `getChanges()` can contain an attribute that was assigned during a
        // request even though it still represents the same persisted value
        // (the common example is assigning null to an already-null column).
        // Build the diff from the model's original values and compare the
        // sanitized values as a final guard, so those assignments never reach
        // the audit log.
        $attributes = collect($model->getChanges())
            ->filter(fn (mixed $value, string $key): bool => ! $model->originalIsEquivalent($key))
            ->map(fn (mixed $value) => $this->sanitizeValue($value))
            ->all();
        $old = [];

        foreach (array_keys($attributes) as $key) {
            $oldValue = $this->sanitizeValue($model->getRawOriginal($key));

            if ($this->valuesAreEquivalent($model::class, $key, $oldValue, $attributes[$key])) {
                unset($attributes[$key]);

                continue;
            }

            $old[$key] = $oldValue;
        }

        return ['attributes' => $this->sanitizeModelAttributes($attributes), 'old' => $this->sanitizeModelAttributes($old)];
    }

    /**
     * @param  array{attributes: array<string, mixed>, old?: array<string, mixed>}  $changes
     */
    private function bufferModelEvent(string $event, Model $model, array $changes, Request $request): void
    {
        $key = $model::class.'#'.$model->getKey();
        $incoming = [
            'model_type' => $model::class,
            'model_id' => $model->getKey(),
            'event' => $event,
            'model_label' => $this->modelLabel($model),
            'model_number' => $this->modelNumber($model),
            'fiscal_year_id' => $this->modelFiscalYearId($model, $request),
            'company_id' => $model instanceof Company ? (int) $model->getKey() : null,
            'old' => $changes['old'] ?? [],
            'attributes' => $changes['attributes'] ?? [],
        ];

        if (! isset($this->pendingModelEvents[$key])) {
            $this->pendingModelEvents[$key] = $incoming;

            return;
        }

        $existing = $this->pendingModelEvents[$key];

        if ($existing['event'] === 'created' && $event === 'deleted') {
            unset($this->pendingModelEvents[$key]);

            return;
        }

        $old = $existing['old'];
        if ($existing['event'] !== 'created') {
            foreach ($incoming['old'] as $attribute => $value) {
                if (! array_key_exists($attribute, $old)) {
                    $old[$attribute] = $value;
                }
            }
        }

        $attributes = $existing['attributes'];
        foreach ($incoming['attributes'] as $attribute => $value) {
            $attributes[$attribute] = $value;
        }

        if ($existing['event'] === 'created') {
            $old = [];
        } elseif ($event === 'deleted') {
            $old = $existing['event'] === 'created' ? [] : [...$incoming['old'], ...$old];
            $attributes = [];
        } elseif ($existing['event'] !== 'created') {
            foreach (array_keys($attributes) as $attribute) {
                if (array_key_exists($attribute, $old) && $this->valuesAreEquivalent($model::class, $attribute, $old[$attribute], $attributes[$attribute])) {
                    unset($old[$attribute], $attributes[$attribute]);
                }
            }
        }

        $this->pendingModelEvents[$key] = [
            ...$incoming,
            'event' => $existing['event'] === 'created' ? 'created' : $event,
            'old' => $old,
            'attributes' => $attributes,
        ];

        if ($this->pendingModelEvents[$key]['event'] === 'updated' && $attributes === []) {
            unset($this->pendingModelEvents[$key]);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function sanitizeModelAttributes(array $attributes): array
    {
        return collect($attributes)->except(self::IGNORED_MODEL_ATTRIBUTES)
            ->reject(fn (mixed $value, string $key) => preg_match(self::HIDDEN_ATTRIBUTE_PATTERN, $key) === 1)
            ->map(fn (mixed $value) => $this->sanitizeValue($value))
            ->all();
    }

    private function modelLabel(Model $model): string
    {
        foreach (['name', 'title', 'number', 'code', 'email'] as $attribute) {
            $value = $model->getAttribute($attribute);

            if (is_scalar($value) && (string) $value !== '') {
                return Str::limit((string) $value, 150, '…');
            }
        }

        return class_basename($model).' #'.$model->getKey();
    }

    private function modelNumber(Model $model): int|float|string|null
    {
        $number = $model->getAttribute('number');

        return is_scalar($number) && (string) $number !== '' ? $number : null;
    }

    private function modelFiscalYearId(Model $model, Request $request): ?int
    {
        if ($model instanceof FiscalYear) {
            return (int) $model->getKey();
        }

        if (array_key_exists('fiscal_year_id', $model->getAttributes())) {
            $fiscalYearId = $model->getAttribute('fiscal_year_id');

            return $fiscalYearId ? (int) $fiscalYearId : null;
        }

        return $model instanceof Company ? null : $this->requestFiscalYearId($request);
    }

    private function requestFiscalYearId(Request $request): ?int
    {
        $fiscalYearId = config('active-fiscal-year-id') ?? $request->cookie('active-fiscal-year-id');

        return $fiscalYearId ? (int) $fiscalYearId : null;
    }

    private function sanitize(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && preg_match(self::HIDDEN_ATTRIBUTE_PATTERN, $key) === 1) {
            return '[REDACTED]';
        }

        if ($value instanceof UploadedFile) {
            return ['file' => $value->getClientOriginalName(), 'mime_type' => $value->getClientMimeType()];
        }

        if (is_array($value)) {
            return collect($value)->take(50)->map(fn (mixed $item, int|string $itemKey) => $this->sanitize($item, (string) $itemKey))->all();
        }

        return $this->sanitizeValue($value);
    }

    private function sanitizeValue(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format(DATE_ATOM);
        }

        if (is_string($value)) {
            return Str::limit($value, 500, '…');
        }

        if (is_scalar($value) || $value === null) {
            return $value;
        }

        return Str::limit(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: (string) $value, 500, '…');
    }

    public function valuesAreEquivalent(?string $modelType, string $attribute, mixed $old, mixed $new): bool
    {
        if ($old === $new || (is_scalar($old) && is_scalar($new) && (string) $old === (string) $new)) {
            return true;
        }

        return is_numeric($old) && is_numeric($new)
            && $this->normalizeNumber($old) === $this->normalizeNumber($new)
            && $this->hasNumericColumn($modelType, $attribute);
    }

    private function hasNumericColumn(?string $modelType, string $attribute): bool
    {
        if ($modelType === null || ! is_subclass_of($modelType, Model::class)) {
            return false;
        }

        if (! isset($this->columnTypesByModel[$modelType])) {
            $model = new $modelType;
            $columns = $model->getConnection()->getSchemaBuilder()->getColumns($model->getTable());
            $this->columnTypesByModel[$modelType] = array_column($columns, 'type_name', 'name');
        }

        return in_array($this->columnTypesByModel[$modelType][$attribute] ?? null, self::NUMERIC_COLUMN_TYPES, true);
    }

    private function normalizeNumber(int|float|string $value): string
    {
        if (! preg_match('/^([+-]?)(\d*)(?:\.(\d*))?(?:[eE]([+-]?\d+))?$/D', trim((string) $value), $parts)) {
            return (string) $value;
        }

        $fraction = $parts[3] ?? '';
        $digits = ltrim($parts[2].$fraction, '0');
        if ($digits === '') {
            return '0';
        }

        $significant = rtrim($digits, '0');
        $exponent = (int) ($parts[4] ?? 0) - strlen($fraction) + strlen($digits) - strlen($significant);

        return ($parts[1] === '-' ? '-' : '').$significant.'e'.$exponent;
    }
}
