<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PersonnelRequestStatus;
use App\Models\Document;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\MonthlyAttendance;
use App\Models\Payroll;
use App\Models\Product;
use App\Models\Service;
use App\Models\Subject;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;

class FiscalYearOverviewService
{
    public function __construct(private readonly SubjectService $subjectService) {}

    /**
     * Build a business-level overview across every fiscal-year record for the same company.
     *
     * @return array<string, mixed>
     */
    public function build(FiscalYear $fiscalYear): array
    {
        $fiscalYears = FiscalYear::query()
            ->where('company_id', $fiscalYear->company_id)
            ->select('fiscal_years.*')
            ->selectSub(
                Document::withoutGlobalScopes()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('documents.fiscal_year_id', 'fiscal_years.id'),
                'documents_count'
            )
            ->selectSub(
                Invoice::withoutGlobalScopes()
                    ->selectRaw('COUNT(*)')
                    ->whereColumn('invoices.fiscal_year_id', 'fiscal_years.id'),
                'invoices_count'
            )
            ->withCount('users')
            ->orderByDesc('year')
            ->orderByDesc('id')
            ->get();

        $fiscalYearIds = $fiscalYears->pluck('id');
        $users = User::query()
            ->whereHas('fiscalYears', fn ($query) => $query->whereIn('fiscal_years.id', $fiscalYearIds))
            ->with('roles:id,name')
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        return [
            'business' => $fiscalYears->firstOrFail(),
            'fiscalYears' => $fiscalYears,
            'users' => $users,
            'metrics' => [
                'fiscalYears' => $fiscalYears->count(),
                'openFiscalYears' => $fiscalYears->whereNull('closed_at')->count(),
                'users' => $users->count(),
                'documents' => (int) $fiscalYears->sum('documents_count'),
                'invoices' => (int) $fiscalYears->sum('invoices_count'),
            ],
        ];
    }

    /**
     * Total approved or settled purchases for the active fiscal year.
     */
    public function totalBuyAmount(): float
    {
        return (float) Invoice::query()->where('invoice_type', InvoiceType::BUY)->whereIn('status', InvoiceStatus::approvedOrSettled())->sum('amount');
    }

    public function totalWarehouseValue(): float
    {
        $total = 0.0;
        foreach (Product::whereNotNull('inventory_subject_id')->pluck('inventory_subject_id') as $inventorySubjectId) {
            $total += $this->subjectService->sumSubject($inventorySubjectId);
        }

        return $total;
    }

    /**
     * Build the personal portal payload for an employee user.
     *
     * Returns null when the user is not linked to an employee record.
     *
     * @return array{employee: Employee, recentLogs: Collection, requestsCount: array<string,int>, lastMonthlyAttendance: ?MonthlyAttendance, lastPayroll: ?Payroll}|null
     */
    public function employeePersonalData(User $user): ?array
    {
        $employee = $user->employee;

        if (! $employee) {
            return null;
        }

        $recentLogs = $employee->attendanceLogs()
            ->orderByDesc('log_date')
            ->limit(5)
            ->get();

        $requestsCount = collect(PersonnelRequestStatus::cases())->mapWithKeys(fn (PersonnelRequestStatus $status) => [
            $status->valueName() => $employee->personnelRequests()->where('status', $status)->count(),
        ])->toArray();

        $lastMonthlyAttendance = $employee->monthlyAttendances()
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first();

        $lastPayroll = $employee->payrolls()
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first();

        return compact('employee', 'recentLogs', 'requestsCount', 'lastMonthlyAttendance', 'lastPayroll');
    }

    public function getSellAmountPerProducts()
    {
        return $this->getInvoiceItemAmountsByType(InvoiceType::SELL);
    }

    public function getBuyAmountPerProducts()
    {
        return $this->getInvoiceItemAmountsByType(InvoiceType::BUY);
    }

    private function getInvoiceItemAmountsByType(InvoiceType $invoiceType)
    {
        $baseQuery = InvoiceItem::query()
            ->whereHas('invoice', fn ($q) => $q->where('invoice_type', $invoiceType)
                ->whereIn('status', InvoiceStatus::approvedOrSettled()))
            ->with('itemable')
            ->selectRaw('itemable_type, itemable_id, SUM(amount) as total_amount')
            ->groupBy('itemable_type', 'itemable_id');

        $totalAmount = (clone $baseQuery)->get()->sum('total_amount');

        $topFiveInvoiceItemsSellAmount = (clone $baseQuery)
            ->orderByDesc('total_amount')
            ->limit(5)
            ->get()
            ->map(fn ($item) => [
                'name' => $item->itemable->name ?? 'unknown',
                'amount' => (int) $item->total_amount,
                'type' => $item->itemable_type === Product::class ? __('Product') : __('Services'),
            ]);

        $sellInvoiceItemsTotalData = collect([[
            'name' => __('Other'),
            'amount' => $totalAmount - $topFiveInvoiceItemsSellAmount->sum('amount'),
            'type' => __('None'),
        ]]);

        return $sellInvoiceItemsTotalData->concat($topFiveInvoiceItemsSellAmount);
    }

    public function incomeData()
    {
        $incomeSubjectIds = [
            'service_revenue' => config('amir.service_revenue'),
            'sales_revenue' => config('amir.sales_revenue'),
        ];

        $incomes = [];
        foreach ($incomeSubjectIds as $index => $incomeSubjectId) {
            $subject = Subject::find($incomeSubjectId);
            $incomes[$index] = $subject ? $this->subjectService->sumSubject($subject) : 0;
        }

        return [$incomes['service_revenue'], $incomes['sales_revenue']];
    }

    public function costsData()
    {
        $payrollCostSubject = Subject::find(config('amir.payroll'));
        $payrollCost = 0;
        if (! is_null($payrollCostSubject)) {
            $payrollCost = $this->subjectService->sumSubject($payrollCostSubject);
        }

        $productCogSubjectIds = Product::pluck('cogs_subject_id')->all();
        $productsCogCost = 0;
        foreach ($productCogSubjectIds as $productCogSubjectId) {
            $productSubject = Subject::find($productCogSubjectId);
            if (! is_null($productSubject)) {
                $productsCogCost += $this->subjectService->sumSubject($productSubject);
            }
        }
        $serviceCogSubjectIds = Service::pluck('cogs_subject_id')->all();
        $servicesCogCost = 0;
        foreach ($serviceCogSubjectIds as $serviceCogSubjectId) {
            $serviceSubject = Subject::find($serviceCogSubjectId);
            $servicesCogCost += $this->subjectService->sumSubject($serviceSubject);
        }

        return [$payrollCost, $productsCogCost, $servicesCogCost];
    }

    /**
     * Build income and cost chart data from non-permanent (temporary) subjects.
     *
     * Fetches all leaf non-permanent subjects that have a non-zero balance.
     * Subjects with a positive balance are treated as income; negative as cost.
     *
     * @return array{incomeData: array<string, int>, costData: array<string, int>, profit: int}
     */
    public function profitFromNonPermanentSubjects(?string $startDate = null, ?string $endDate = null): array
    {
        // Get all root non-permanent subjects for the current fiscal year (applied via global scope)
        $nonPermanentSubjects = Subject::where('is_permanent', false)->whereIsRoot()->get();

        $incomeData = [];
        $costData = [];
        $profit = 0.0;

        /** @var Subject $subject */
        foreach ($nonPermanentSubjects as $subject) {
            $subjectIds = array_values(array_unique([
                (int) $subject->getKey(),
                ...$subject->getAllDescendantIds(),
            ]));

            $balance = (float) Transaction::query()
                ->join('documents', 'documents.id', '=', 'transactions.document_id')
                ->whereIn('transactions.subject_id', $subjectIds)
                ->when($startDate, fn ($query, string $date) => $query->where('documents.date', '>=', $date))
                ->when($endDate, fn ($query, string $date) => $query->where('documents.date', '<=', $date))
                ->sum('transactions.value');

            if ($balance === 0) {
                continue;
            }

            $name = $subject->name;

            if ($balance > 0) {
                $incomeData[$name] = ($incomeData[$name] ?? 0) + $balance;
                $costData[$name] = 0;
            } else {
                $costData[$name] = ($costData[$name] ?? 0) + abs($balance);
                $incomeData[$name] = 0;
            }

            $profit += $balance;
        }

        return compact('incomeData', 'costData', 'profit');
    }

    public function cashAndBanksBalances(string $type, int $duration)
    {
        if ($type === 'cash_book') {
            $subjectIds = Subject::where('parent_id', config('amir.cash_book'))->pluck('id')->all();
        } elseif ($type === 'bank') {
            $subjectIds = Subject::where('parent_id', config('amir.bank'))->pluck('id')->all();
        } elseif ($type === 'both') {
            $bankAccountSubjectIds = Subject::where('parent_id', config('amir.bank'))->pluck('id')->all();
            $cashBookSubjectIds = Subject::where('parent_id', config('amir.cash_book'))->pluck('id')->all();

            $subjectIds = array_merge($bankAccountSubjectIds, $cashBookSubjectIds);
        } else {
            return response()->json([]);
        }

        return $this->balanceForSubjectIds($subjectIds, $duration, true);
    }

    public function getMonthlyCost()
    {
        $subject = Subject::find(config('amir.cost'));
        if (app()->isLocale('en')) {
            $fiscalYear = FiscalYear::findOrFail(getActiveFiscalYear());
            $totals = $this->subjectService->sumSubjectByGregorianMonth($subject, $fiscalYear);

            return $this->mapGregorianMonths($fiscalYear, array_map(fn (float $total) => 0.0 - $total, $totals));
        }

        return $this->mapMonths($this->subjectService->sumSubjectWithDateRange($subject));
    }

    public function getMonthlyIncome()
    {
        if (app()->isLocale('en')) {
            $fiscalYear = FiscalYear::findOrFail(getActiveFiscalYear());
            $subject = Subject::find(config('amir.income'));

            return $this->mapGregorianMonths($fiscalYear, $this->subjectService->sumSubjectByGregorianMonth($subject, $fiscalYear));
        }

        $incomeSubjectIds = [
            'service_revenue' => config('amir.service_revenue'),
            'sales_revenue' => config('amir.sales_revenue'),
            'income' => config('amir.income'), // other_icnome = income - (service_revenue + sales_revenue)
        ];

        $monthlyIncomes = [];
        foreach ($incomeSubjectIds as $index => $incomeSubjectId) {
            $subject = Subject::find($incomeSubjectId);
            $monthlyIncomes[$index] = $this->mapMonths($this->subjectService->sumSubjectWithDateRange($subject));
        }

        $other_income = [];
        foreach ($monthlyIncomes['income'] as $month => $total) {
            $other_income[$month] = $total - ($monthlyIncomes['service_revenue'][$month] + $monthlyIncomes['sales_revenue'][$month]);
        }

        foreach ($monthlyIncomes['income'] as $month => $total) {
            $monthlyIncomes['total'][$month] = $monthlyIncomes['service_revenue'][$month] + $monthlyIncomes['sales_revenue'][$month] + $other_income[$month];
        }

        return $monthlyIncomes['total'];
    }

    public function getMonthlyWarehouse()
    {
        $fiscalYear = FiscalYear::findOrFail(getActiveFiscalYear());
        [$startDate, $endDate] = $fiscalYear->range();

        $english = app()->isLocale('en');
        $invoiceItems = \DB::table('invoice_items')
            ->join('invoices', 'invoice_items.invoice_id', '=', 'invoices.id')
            ->select('invoices.date', 'invoice_items.itemable_id', 'invoice_items.quantity_at')
            ->where('invoice_items.itemable_type', Product::class)
            ->when($english, fn ($query) => $query->where('invoices.fiscal_year_id', $fiscalYear->id))
            ->whereBetween('invoices.date', [$startDate, $endDate])
            ->get();

        $latestMonthlyProductsInvoiceItems = [];
        foreach ($invoiceItems as $invoiceItem) {
            $month = $english ? substr($invoiceItem->date, 0, 7) : (int) toEnglish(jdate('m', strtotime($invoiceItem->date)));
            $product = $invoiceItem->itemable_id;

            if (! isset($latestMonthlyProductsInvoiceItems[$month][$product]) || $invoiceItem->date > $latestMonthlyProductsInvoiceItems[$month][$product]->date) {
                $latestMonthlyProductsInvoiceItems[$month][$product] = $invoiceItem;
            }
        }

        $monthlyWarehouse = array_map(fn (array $items) => array_sum(array_column($items, 'quantity_at')), $latestMonthlyProductsInvoiceItems);

        return $english ? $this->mapGregorianMonths($fiscalYear, $monthlyWarehouse) : $this->mapMonths($monthlyWarehouse);
    }

    public function getMonthlyProductsStat()
    {
        $productInventorySubjectIds = Product::pluck('inventory_subject_id')->all();
        $gregorianFiscalYear = app()->isLocale('en') ? FiscalYear::findOrFail(getActiveFiscalYear()) : null;
        $monthlyProductsStat = [];

        foreach ($productInventorySubjectIds as $productInventorySubjectId) {
            $productSubject = Subject::find($productInventorySubjectId);
            if (! is_null($productSubject)) {
                $monthlyProductsStat[] = $gregorianFiscalYear
                    ? $this->subjectService->sumSubjectByGregorianMonth($productSubject, $gregorianFiscalYear)
                    : $this->subjectService->sumSubjectWithDateRange($productSubject);
            }
        }

        $productsStat = [];
        foreach ($monthlyProductsStat as $monthlyProductStat) {
            if (empty($monthlyProductStat)) {
                continue;
            }

            foreach ($monthlyProductStat as $month => $stat) {
                if (! isset($productsStat[$month])) {
                    $productsStat[$month] = 0;
                }

                $productsStat[$month] += $stat;
            }
        }

        return $gregorianFiscalYear
            ? $this->mapGregorianMonths($gregorianFiscalYear, $productsStat)
            : $this->mapMonths($productsStat);
    }

    public function balanceForSubjectIds(array $subjectIds, int $duration, bool $inverse = true)
    {
        $fiscalYear = FiscalYear::findOrFail(getActiveFiscalYear());
        [$firstDayOfFiscalYear, $lastDayOfFiscalYear] = $fiscalYear->range();

        $endDate = now();
        if ($endDate->isAfter($lastDayOfFiscalYear)) {
            $endDate = $lastDayOfFiscalYear;
        }

        $transactionQuery = Transaction::query()->whereIn('subject_id', $subjectIds);

        $startDate = (clone $endDate)->subMonths($duration * 3);

        if ($startDate->isBefore($firstDayOfFiscalYear)) {
            $startDate = $firstDayOfFiscalYear;
        }

        $initialBalance = (int) (clone $transactionQuery)
            ->whereHas('document', fn ($q) => $q->where('date', '<', $startDate))
            ->sum('value');

        $dailyTransactions = (clone $transactionQuery)
            ->join('documents', 'documents.id', '=', 'transactions.document_id')
            ->whereBetween('documents.date', [$startDate, $endDate])
            ->selectRaw('DATE(documents.date) as date, SUM(transactions.value) as total')
            ->groupBy('date')
            ->orderBy('date')
            ->pluck('total', 'date')
            ->map(fn ($v) => (int) $v);

        $dailyBalances = [formatDate($startDate) => $initialBalance];
        $runningBalance = $initialBalance;

        foreach ($dailyTransactions as $date => $dailyChange) {
            $runningBalance += $dailyChange;
            $dailyBalances[formatDate($date)] = $runningBalance;
        }

        $dailyBalances[formatDate($endDate)] = $runningBalance;
        $values = array_values($dailyBalances);

        if ($inverse) {
            $values = array_map(fn ($value) => $value * -1, $values);
        }

        return response()->json([
            'labels' => array_keys($dailyBalances),
            'datas' => $values,
            'sum' => $runningBalance,
            'start_date' => toEnglish(formatDate($startDate)),
            'end_date' => toEnglish(formatDate($endDate)),
        ]);
    }

    public function popularProductsAndServices()
    {
        return InvoiceItem::whereHas('invoice', fn ($q) => $q->where('invoice_type', InvoiceType::SELL)
            ->whereIn('status', InvoiceStatus::approvedOrSettled())
        )->with('itemable')
            ->selectRaw('itemable_type, itemable_id, SUM(quantity) as total_quantity')
            ->groupBy('itemable_type', 'itemable_id')
            ->orderByDesc('total_quantity')
            ->limit(10)
            ->get()
            ->map(fn ($item) => [
                'id' => $item->itemable_id,
                'name' => $item->itemable->name ?? 'unknown',
                'code' => $item->itemable->code ?? '-',
                'selling_price' => $item->itemable->selling_price ?? null,
                'average_cost' => $item->itemable->average_cost ?? null,
                'quantity' => (int) $item->total_quantity,
                'type' => $item->itemable_type === Product::class ? 'products' : 'services',
            ]);
    }

    public function topTenBanksAccountBalances()
    {
        $bankAccounts = Subject::where('parent_id', config('amir.bank'))->get();

        $bankAccountBalances = Transaction::query()
            ->whereIn('subject_id', $bankAccounts->pluck('id'))
            ->selectRaw('subject_id, SUM(value) as balance')
            ->groupBy('subject_id')
            ->pluck('balance', 'subject_id')
            ->map(fn ($v) => (int) $v)
            ->toArray();

        foreach ($bankAccounts as $bankAccount) {
            $bankAccountBalances[$bankAccount->id] = $bankAccountBalances[$bankAccount->id] ?? 0;
        }

        asort($bankAccountBalances);

        return [$bankAccounts, array_slice($bankAccountBalances, 0, 10, true)];
    }

    private function mapGregorianMonths(FiscalYear $fiscalYear, array $data): array
    {
        $result = [];
        foreach (ChartCalendar::gregorianMonths(...$fiscalYear->range()) as $key => $label) {
            $result[$label] = $data[$key] ?? 0;
        }

        return $result;
    }

    private function mapMonths(array $data): array
    {
        $months = [
            1 => 'فروردین',
            2 => 'اردیبهشت',
            3 => 'خرداد',
            4 => 'تیر',
            5 => 'مرداد',
            6 => 'شهریور',
            7 => 'مهر',
            8 => 'آبان',
            9 => 'آذر',
            10 => 'دی',
            11 => 'بهمن',
            12 => 'اسفند',
        ];

        $result = [];

        foreach ($months as $number => $name) {
            $result[$name] = (int) abs($data[$number] ?? 0);
        }

        return $result;
    }
}
