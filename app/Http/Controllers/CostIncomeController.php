<?php

namespace App\Http\Controllers;

use App\Models\FiscalYear;
use App\Services\CostIncomeService;
use App\Services\MonthlyBudgetService;
use App\Services\SubjectService;
use Illuminate\Support\Arr;

class CostIncomeController extends Controller
{
    public function __construct(
        private readonly CostIncomeService $service,
        private readonly MonthlyBudgetService $monthlyBudgetService,
        private readonly SubjectService $subjectService,
    ) {}

    public function index()
    {
        $summary = $this->service->summary();
        $topCustomers = $this->service->topCustomers();
        $invoices = $this->service->invoiceSummary();
        $fullYearAnalysis = $this->monthlyBudgetService->fullYearAnalysis();
        $forecastChart = $fullYearAnalysis['chart'];
        $forecastTotals = $fullYearAnalysis['totals'];
        $forecastProfit = $forecastTotals['forecastIncome'] + $forecastTotals['forecastExpense'];
        $actualCompletedProfit = $forecastTotals['actualIncome'] + $forecastTotals['actualExpense'];
        $profitCompletionPercent = $forecastProfit > 0 ? max(0, min(100, round($actualCompletedProfit / $forecastProfit * 100))) : 0;
        $english = app()->isLocale('en');
        $incomeValues = fn (int|float|null $value): float => $english ? (float) $value : abs((float) $value);
        $expenseValues = fn (int|float|null $value): float => $english ? 0.0 - (float) $value : abs((float) $value);
        $monthlyIncome = array_combine($forecastChart['labels'], array_map($incomeValues, $forecastChart['actualIncome']));
        $monthlyCost = array_combine($forecastChart['labels'], array_map($expenseValues, $forecastChart['actualExpense']));
        $forecastIncome = array_combine($forecastChart['labels'], array_map($incomeValues, $forecastChart['forecastIncome']));
        $forecastExpense = array_combine($forecastChart['labels'], array_map($expenseValues, $forecastChart['forecastExpense']));
        $forecastMonths = $this->monthlyBudgetService->translatedMonths();
        $fiscalYear = (int) (config('active-company-fiscal-year') ?? toEnglish(jdate('Y')));
        $currentYear = (int) toEnglish(jdate('Y'));
        $firstDefaultForecastMonth = $fiscalYear === $currentYear ? (int) toEnglish(jdate('n')) : 1;
        $defaultForecastMonths = range($firstDefaultForecastMonth, 12);
        $forecastSubjects = $this->subjectService->buildSubjectTreeFromCollection($this->monthlyBudgetService->selectableSubjects());
        $jalaliMonths = $forecastChart['jalaliMonths'] ?? [];
        $monthlyBudgetLinks = array_map(fn (int $month) => route('budgets.index', ['month' => $month]), $jalaliMonths ?: array_keys(MonthlyBudgetService::MONTHS));
        $monthlyBudgetLinkLabels = array_map(fn (int $month) => "Open the {$forecastMonths[$month]} {$fiscalYear} workbench", $jalaliMonths);
        $monthsWithoutDocuments = collect($forecastChart['labels'])->filter(fn (string $label, int $index) => ($forecastChart['documentCounts'][$index] ?? 0) === 0)->values()->all();
        $monthsWithoutDocumentsLabel = Arr::join($monthsWithoutDocuments, config('app.locale') === 'fa' ? '، ' : ', ', ' '.__('and').' ');

        return view('reports.cost-income.index', [
            'fiscalYearClosed' => FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false,
            'totalIncome' => $summary['totalIncome'],
            'totalCost' => $summary['totalCost'],
            'profit' => $summary['profit'],
            'forecastProfit' => $forecastProfit,
            'actualCompletedProfit' => $actualCompletedProfit,
            'profitCompletionPercent' => $profitCompletionPercent,
            'margin' => $summary['margin'],
            'incomeBreakdown' => $summary['incomeBreakdown'],
            'costBreakdown' => $summary['costBreakdown'],
            'monthlyIncome' => $monthlyIncome,
            'monthlyCost' => $monthlyCost,
            'forecastIncome' => $forecastIncome,
            'forecastExpense' => $forecastExpense,
            'forecastMonths' => $forecastMonths,
            'defaultForecastMonths' => $defaultForecastMonths,
            'forecastSubjects' => $forecastSubjects,
            'currency' => config('amir.currency') ?? __('Rial'),
            'monthlyBudgetLinks' => $monthlyBudgetLinks,
            'monthlyBudgetLinkLabels' => $monthlyBudgetLinkLabels,
            'monthsWithoutDocuments' => $monthsWithoutDocuments,
            'monthsWithoutDocumentsLabel' => $monthsWithoutDocumentsLabel,
            'debtors' => $topCustomers['debtors'],
            'creditors' => $topCustomers['creditors'],
            'invoices' => $invoices,
        ]);
    }
}
