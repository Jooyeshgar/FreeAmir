<?php

namespace App\Services;

use App\Models\Company;
use App\Models\FiscalYear;
use Illuminate\Support\Collection;

class WorkspaceActivityScope
{
    private array $yearIds;

    private array $yearsByCompany;

    /** @param Collection<int, FiscalYear> $fiscalYears */
    public function __construct(Collection $fiscalYears)
    {
        $this->yearIds = $fiscalYears->pluck('id')->map(fn ($id) => (int) $id)->all();
        $this->yearsByCompany = $fiscalYears->groupBy('company_id')
            ->map(fn (Collection $years) => $years->pluck('id')->map(fn ($id) => (int) $id)->all())->all();
    }

    /**
     * Authorize from recorded ownership, including snapshots of deleted records.
     *
     * @return array{years: list<int>, models: array, partial: bool}|null
     */
    public function visibility(object $activity, Collection $details): ?array
    {
        if ($activity->source === 'model') {
            $years = $this->modelYears($activity->model_type, $activity->model_id, $details->all());

            return $years === [] ? null : ['years' => $years, 'models' => [], 'partial' => false];
        }

        if ($activity->source !== 'request') {
            return null;
        }

        $contextYears = $this->ids([$details->get('fiscal_year_id'), ...(array) $details->get('fiscal_year_ids', [])]);
        $visibleContext = array_values(array_intersect($contextYears, $this->yearIds));
        $models = $details->get('models', []);
        $partial = $contextYears !== $visibleContext;

        if ($models === []) {
            return $visibleContext === [] || $partial ? null : ['years' => $visibleContext, 'models' => [], 'partial' => false];
        }

        $visibleModels = [];
        $years = [];
        foreach ($models as $model) {
            $modelYears = is_array($model)
                ? $this->modelYears($model['model_type'] ?? null, $model['model_id'] ?? null, $model)
                : [];
            if ($modelYears !== []) {
                $visibleModels[] = $model;
                $years = [...$years, ...$modelYears];
            }
        }

        return $visibleModels === [] ? null : [
            'years' => $this->ids([...$visibleContext, ...$years]),
            'models' => $visibleModels,
            'partial' => $partial || count($models) !== count($visibleModels),
        ];
    }

    public function restrictRequest(object $activity, Collection $details, array $visibility): Collection
    {
        if ($visibility['partial']) {
            // A shared request payload may include values from any affected workspace.
            $details = $details->only(['route', 'method']);
            $activity->description = $details->get('route') ?? __('Activity');
        }

        return $details->put('models', $visibility['models']);
    }

    private function modelYears(?string $type, int|string|null $id, array $details): array
    {
        if ($type === Company::class) {
            return $this->yearsByCompany[$id ?? $details['company_id'] ?? 0] ?? [];
        }

        $years = $type === FiscalYear::class
            ? $this->ids([$id])
            : $this->ids([
                $details['fiscal_year_id'] ?? null,
                data_get($details, 'attributes.fiscal_year_id') ?? data_get($details, 'new_data.fiscal_year_id'),
                data_get($details, 'old.fiscal_year_id') ?? data_get($details, 'old_data.fiscal_year_id'),
            ]);

        return array_diff($years, $this->yearIds) === [] ? $years : [];
    }

    private function ids(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($value) => filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), $values))));
    }
}
