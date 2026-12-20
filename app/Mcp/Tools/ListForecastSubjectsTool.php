<?php

namespace App\Mcp\Tools;

use App\Models\FiscalYear;
use App\Models\Subject;
use App\Services\MonthlyBudgetService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Response;

class ListForecastSubjectsTool extends AccountingTool
{
    protected string $name = 'list_forecast_subjects';

    protected string $description = 'Find forecastable income and expense subjects (roots and direct children), including subjects without a manual forecast. Search by name or code. Returns subject identifiers and normal balance directions for use with save_monthly_forecast. Read-only; requires budget access.';

    protected array $permissionGroups = [['budgets.index'], ['budgets.store']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->required(),
            'query' => $schema->string()->max(255)->description('Optional subject name or code, with or without / separators.'),
        ];
    }

    protected function rules(): array
    {
        return [
            'fiscal_year_id' => ['required', 'integer', 'min:1'],
            'query' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $query = trim($arguments['query'] ?? '');
        $subjects = (new MonthlyBudgetService)->selectableSubjects();
        $subjectsById = $subjects->keyBy('id');

        if ($query !== '') {
            $codeQuery = str_replace('/', '', toEnglish($query));
            $subjects = $subjects->filter(fn (Subject $subject) => Str::contains($subject->name, $query, ignoreCase: true)
                || ($codeQuery !== '' && Str::contains($subject->code, $codeQuery)));
        }

        return $this->success([
            'fiscal_year_id' => (int) $fiscalYear->id,
            'subjects' => $subjects->map(fn (Subject $subject) => [
                'id' => (int) $subject->id,
                'code' => $subject->code,
                'name' => $subject->name,
                'parent_id' => $subject->parent_id ? (int) $subject->parent_id : null,
                'parent_name' => $subjectsById->get($subject->parent_id)?->name,
                'type' => $subject->type?->valueName(),
            ])->values()->all(),
        ]);
    }
}
