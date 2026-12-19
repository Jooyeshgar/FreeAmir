<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\ContextResolver;
use App\Models\FiscalYear;
use App\Services\MonthlyBudgetService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Response;

class GetMonthlyForecastsTool extends AccountingTool
{
    protected string $name = 'get_monthly_forecasts';

    protected string $description = 'Read the monthly income and expense workbench forecasts for the current open Jalali month and later months in the selected fiscal year. Includes signed totals, net profit or loss, subject details, and manual or system sources. Reading never creates forecasts.';

    protected array $permissionGroups = [['budgets.index']];

    public function schema(JsonSchema $schema): array
    {
        return [
            'fiscal_year_id' => $schema->integer()->min(1)->description('Authorized fiscal year ID. Defaults to the active fiscal year.'),
        ];
    }

    protected function rules(): array
    {
        return ['fiscal_year_id' => ['sometimes', 'integer', 'min:1']];
    }

    protected function report(array $arguments, FiscalYear $fiscalYear): Response
    {
        $service = new MonthlyBudgetService;
        $months = [];

        foreach (MonthlyBudgetService::MONTHS as $month => $name) {
            if ($fiscalYear->isClosed() || $service->monthIsCompleted($month)) {
                continue;
            }

            $analysis = $service->analysis($month);
            $months[] = [
                'month' => $month,
                'month_name' => __($name),
                'forecast_income' => $analysis['forecastIncome'],
                'forecast_expense' => $analysis['forecastExpense'],
                'forecast_profit' => $analysis['forecastIncome'] + $analysis['forecastExpense'],
                'subjects' => $analysis['budgetLines']->map(fn (array $line) => [
                    'subject_id' => (int) $line['subject']->id,
                    'subject_code' => $line['subject']->code,
                    'subject_name' => $line['subject']->name,
                    'parent_id' => $line['subject']->parent_id,
                    'type' => $line['type'],
                    'source' => $line['source'],
                    'forecast_amount' => $line['forecast'],
                    'system_forecast' => $line['systemForecast'],
                    'is_remainder' => $line['isRemainder'],
                    'included_in_summary' => $line['includedInSummary'],
                ])->all(),
            ];
        }

        return $this->success([
            'context' => ContextResolver::getCurrentContext($fiscalYear),
            'fiscal_year_closed' => $fiscalYear->isClosed(),
            'months' => $months,
        ]);
    }
}
