<?php

namespace App\Mcp\Tools;

use App\Models\FiscalYear;
use App\Models\Subject;
use App\Services\FiscalYearMutationGuard;
use App\Services\MonthlyBudgetService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;

class SaveMonthlyForecastTool extends AccountingTool
{
    protected string $name = 'save_monthly_forecast';

    protected string $description = 'Save a manual forecast only on explicit user request for a specific forecastable subject and open Jalali month. Income amounts are positive and expense amounts negative. If only a total is provided, ask for a subject breakdown. Set replace_existing to true only when the user explicitly requests replacing an existing manual forecast.';

    protected array $permissionGroups = [['budgets.store']];

    protected bool $readOnlyHint = false;

    protected bool $destructiveHint = true;

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->required(),
            'month' => $schema->integer()->min(1)->max(12)->required(),
            'subject_id' => $schema->integer()->min(1)->required()->description('Forecastable income or expense subject ID. Use list_forecast_subjects to find the appropriate subject.'),
            'forecast_amount' => $schema->number()->required()->description('Nonzero signed amount in the company currency, with up to two decimal places.'),
            'replace_existing' => $schema->boolean()->description('Defaults to false. True only on explicit user request to replace the existing manual forecast.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'month' => ['required', 'integer', 'between:1,12'],
            'subject_id' => ['required', 'integer', 'min:1'],
            'forecast_amount' => ['required', 'numeric', 'regex:/^-?\d+(\.\d{1,2})?$/', 'not_in:0', 'between:-9999999999999999.99,9999999999999999.99'],
            'replace_existing' => ['sometimes', 'boolean'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        app(FiscalYearMutationGuard::class)->ensureOpen($fiscalYear);
        $service = new MonthlyBudgetService;
        $month = (int) $arguments['month'];
        $subjectId = (int) $arguments['subject_id'];
        if ($service->monthIsCompleted($month)) {
            throw ValidationException::withMessages(['month' => __('Select the current or a future Jalali month.')]);
        }
        if (! in_array($subjectId, $service->forecastableSubjectIds(), true)) {
            throw ValidationException::withMessages(['subject_id' => __('Select a forecastable income or expense subject in the selected fiscal year.')]);
        }

        $subject = Subject::query()->findOrFail($subjectId);
        $forecast = $service->normalizeSignedForecast($subject, $arguments['forecast_amount']);
        $budget = $service->saveForecast($month, ['subject_id' => $subjectId] + $forecast, allowReplacement: (bool) ($arguments['replace_existing'] ?? false));

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'month' => $month,
            'subject_id' => $subjectId,
            'source' => 'manual',
            'forecast_amount' => ($budget->budget_type === 'expense' ? -1 : 1) * (float) $budget->forecast_amount,
            'currency' => $fiscalYear->company?->currency,
        ]);
    }
}
