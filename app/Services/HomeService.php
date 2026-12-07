<?php

namespace App\Services;

use App\Enums\ChequeType;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PersonnelRequestStatus;
use App\Models\Activity;
use App\Models\AncillaryCost;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Document;
use App\Models\Employee;
use App\Models\FiscalYear;
use App\Models\Invoice;
use App\Models\MonthlyAttendance;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\PersonnelRequest;
use App\Models\Product;
use App\Models\Subject;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class HomeService
{
    public const RECENT_ACTIVITY_LIMIT = 10;

    public function __construct(private readonly SubjectService $subjectService) {}

    /**
     * Build the platform-wide dashboard payload for authorized administrators.
     */
    public function superAdminOverview(): array
    {
        $statistics = function (): array {
            $now = Carbon::now();
            $currentPeriodStart = $now->copy()->subDays(29)->startOfDay();
            $previousPeriodStart = $currentPeriodStart->copy()->subDays(30);
            $newUsers = User::query()->where('created_at', '>=', $currentPeriodStart)->count();
            $previousNewUsers = User::query()
                ->whereBetween('created_at', [$previousPeriodStart, $currentPeriodStart->copy()->subSecond()])
                ->count();

            $userGrowthRate = match (true) {
                $previousNewUsers > 0 => round((($newUsers - $previousNewUsers) / $previousNewUsers) * 100, 1),
                $newUsers > 0 => 100.0,
                default => 0.0,
            };

            $userGrowthStart = $now->copy()->startOfMonth()->subMonths(5);
            $monthExpression = DB::connection()->getDriverName() === 'sqlite'
                ? "strftime('%Y-%m', created_at)"
                : "DATE_FORMAT(created_at, '%Y-%m')";
            $usersByMonth = User::query()
                ->where('created_at', '>=', $userGrowthStart)
                ->selectRaw("{$monthExpression} as period, COUNT(*) as aggregate_count")
                ->groupBy('period')
                ->pluck('aggregate_count', 'period');
            $companiesByMonth = User::query()
                ->join('fiscal_year_user', 'users.id', '=', 'fiscal_year_user.user_id')
                ->join('fiscal_years', 'fiscal_year_user.fiscal_year_id', '=', 'fiscal_years.id')
                ->where('users.created_at', '>=', $userGrowthStart)
                ->selectRaw("{$monthExpression} as period, COUNT(DISTINCT fiscal_years.company_id) as aggregate_count")
                ->groupBy('period')
                ->pluck('aggregate_count', 'period');
            $documentsByMonth = Document::withoutGlobalScopes()
                ->where('created_at', '>=', $userGrowthStart)
                ->selectRaw("{$monthExpression} as period, COUNT(*) as aggregate_count")
                ->groupBy('period')
                ->pluck('aggregate_count', 'period');
            $userGrowth = collect(range(0, 5))->map(function (int $offset) use ($userGrowthStart, $usersByMonth, $companiesByMonth, $documentsByMonth): array {
                $month = $userGrowthStart->copy()->addMonths($offset);
                $key = $month->format('Y-m');

                return [
                    'key' => $key,
                    'label' => $key,
                    'count' => $usersByMonth->get($key, 0),
                    'companies' => $companiesByMonth->get($key, 0),
                    'documents' => $documentsByMonth->get($key, 0),
                ];
            });

            $activityStart = $now->copy()->subDays(6)->startOfDay();
            $activitiesByDay = Activity::query()
                ->where('created_at', '>=', $activityStart)
                ->selectRaw('DATE(created_at) as period, COUNT(*) as aggregate_count')
                ->groupBy('period')
                ->pluck('aggregate_count', 'period');
            $activityTrend = collect(range(0, 6))->map(function (int $offset) use ($activityStart, $activitiesByDay): array {
                $day = $activityStart->copy()->addDays($offset);

                return [
                    'date' => $day->toDateString(),
                    'label' => $day->toDateString(),
                    'count' => $activitiesByDay->get($day->toDateString(), 0),
                ];
            });

            $activeUsers = static fn (Carbon $since): int => Activity::query()
                ->whereNotNull('user_id')
                ->where('created_at', '>=', $since)
                ->distinct()
                ->count('user_id');
            $dailyActiveUsers = $activeUsers($now->copy()->startOfDay());
            $weeklyActiveUsers = $activeUsers($now->copy()->subDays(6)->startOfDay());
            $monthlyActiveUsers = $activeUsers($currentPeriodStart);
            $previousMonthlyActiveUsers = $activeUsers($previousPeriodStart);
            $churnedUsers = max(0, $previousMonthlyActiveUsers - $monthlyActiveUsers);
            $activationRate = $newUsers > 0
                ? round((User::query()->where('created_at', '>=', $currentPeriodStart)->has('fiscalYears')->count() / $newUsers) * 100, 1)
                : 0.0;
            $newUsersQuery = User::query()->where('created_at', '>=', $currentPeriodStart);
            $verifiedNewUsers = (clone $newUsersQuery)->whereNotNull('email_verified_at')->count();
            $companyCreatedNewUsers = (clone $newUsersQuery)->has('fiscalYears')->count();
            $firstDocumentNewUsers = (clone $newUsersQuery)
                ->whereHas('fiscalYears', fn ($fiscalYearQuery) => $fiscalYearQuery->whereHas('documents', fn ($documentQuery) => $documentQuery->withoutGlobalScopes()))
                ->count();
            $monthlyDocuments = Document::withoutGlobalScopes()->where('created_at', '>=', $currentPeriodStart)->count();
            $monthlyInvoices = Invoice::withoutGlobalScopes()->where('created_at', '>=', $currentPeriodStart)->count();
            $activeBusinesses = Company::query()->whereHas('fiscalYears', fn ($query) => $query->whereNull('closed_at'))->count();
            $usageByCompany = Document::withoutGlobalScopes()
                ->join('fiscal_years', 'documents.fiscal_year_id', '=', 'fiscal_years.id')
                ->join('companies', 'fiscal_years.company_id', '=', 'companies.id')
                ->where('documents.created_at', '>=', $previousPeriodStart)
                ->select('companies.id', 'companies.name')
                ->selectRaw('SUM(CASE WHEN documents.created_at >= ? THEN 1 ELSE 0 END) as current_count', [$currentPeriodStart])
                ->selectRaw('SUM(CASE WHEN documents.created_at < ? THEN 1 ELSE 0 END) as previous_count', [$currentPeriodStart])
                ->groupBy('companies.id', 'companies.name')
                ->get();
            $topUsageCompanies = $usageByCompany
                ->filter(fn ($company): bool => (int) $company->current_count > 0)
                ->sortByDesc(fn ($company): int => (int) $company->current_count)
                ->take(5)
                ->values();
            $highestCompanyUsage = max(1, (int) $topUsageCompanies->max('current_count'));
            $topUsageCompanies = $topUsageCompanies->map(fn ($company): array => [
                'name' => $company->name,
                'id' => $company->id,
                'documents' => (int) $company->current_count,
                'percentage' => round(((int) $company->current_count / $highestCompanyUsage) * 100, 1),
            ]);
            $fallingUsageCompanies = $usageByCompany
                ->filter(fn ($company): bool => (int) $company->previous_count > 0
                    && (int) $company->current_count < (int) $company->previous_count)
                ->map(fn ($company): array => [
                    'name' => $company->name,
                    'id' => $company->id,
                    'current' => (int) $company->current_count,
                    'previous' => (int) $company->previous_count,
                    'drop' => round((((int) $company->previous_count - (int) $company->current_count) / (int) $company->previous_count) * 100, 1),
                ])
                ->sortByDesc('drop')
                ->take(5)
                ->values();

            return [
                'metrics' => [
                    'businesses' => Company::query()->count(),
                    'activeBusinesses' => $activeBusinesses,
                    'openFiscalYears' => FiscalYear::query()->whereNull('closed_at')->count(),
                    'closedFiscalYears' => FiscalYear::query()->whereNotNull('closed_at')->count(),
                    'users' => User::query()->count(),
                    'verifiedUsers' => User::query()->whereNotNull('email_verified_at')->count(),
                    'unassignedUsers' => User::query()->doesntHave('fiscalYears')->count(),
                    'newUsers' => $newUsers,
                    'userGrowthRate' => $userGrowthRate,
                    'activationRate' => $activationRate,
                    'verifiedNewUsers' => $verifiedNewUsers,
                    'companyCreatedNewUsers' => $companyCreatedNewUsers,
                    'firstDocumentNewUsers' => $firstDocumentNewUsers,
                    'dailyActiveUsers' => $dailyActiveUsers,
                    'weeklyActiveUsers' => $weeklyActiveUsers,
                    'monthlyActiveUsers' => $monthlyActiveUsers,
                    'churnRate' => $previousMonthlyActiveUsers > 0 ? round(($churnedUsers / $previousMonthlyActiveUsers) * 100, 1) : 0.0,
                    'monthlyDocuments' => $monthlyDocuments,
                    'monthlyInvoices' => $monthlyInvoices,
                    'documentsPerActiveBusiness' => $activeBusinesses > 0 ? round($monthlyDocuments / $activeBusinesses, 1) : 0.0,
                ],
                'userGrowth' => $userGrowth,
                'activityTrend' => $activityTrend,
                'topUsageCompanies' => $topUsageCompanies,
                'fallingUsageCompanies' => $fallingUsageCompanies,
                'activityMetrics' => [
                    'total' => Activity::query()->count(),
                ],
            ];
        };

        $statistics = app()->environment('testing')
            ? $statistics()
            : Cache::remember('dashboard.super-admin-overview.v3.'.app()->getLocale(), now()->addMinutes(5), $statistics);

        $dashboard = $statistics + [
            'recentCompanies' => Company::query()
                ->with(['fiscalYears' => fn ($query) => $query->with('users')->orderByDesc('year')])
                ->orderByDesc('id')
                ->limit(5)
                ->get(),
            'recentUsers' => User::query()
                ->with('roles:id,name')
                ->withCount('fiscalYears')
                ->latest()
                ->limit(4)
                ->get(),
            'roles' => Role::query()
                ->withCount('users')
                ->orderByDesc('users_count')
                ->orderBy('name')
                ->get(),
        ];

        $metrics = $dashboard['metrics'];
        $newUsers = $metrics['newUsers'];

        $dashboard['viewModel'] = [
            'growthLabels' => $dashboard['userGrowth']->pluck('label')->map(fn (string $label): string => $this->localizedMonthLabel($label))->all(),
            'growthTabs' => [
                'registrations' => ['datasets' => [['label' => __('Registration'), 'data' => $dashboard['userGrowth']->pluck('count')->all()]]],
                'companies' => ['datasets' => [['label' => __('New companies'), 'data' => $dashboard['userGrowth']->pluck('companies')->all()]]],
                'documents' => ['datasets' => [['label' => __('Documents'), 'data' => $dashboard['userGrowth']->pluck('documents')->all()]]],
            ],
            'activationSteps' => [
                ['label' => __('Registration'), 'count' => $newUsers, 'percentage' => 100],
                ['label' => __('Email verification'), 'count' => $metrics['verifiedNewUsers'], 'percentage' => $this->percentage($metrics['verifiedNewUsers'], $newUsers)],
                ['label' => __('Company creation'), 'count' => $metrics['companyCreatedNewUsers'], 'percentage' => $this->percentage($metrics['companyCreatedNewUsers'], $newUsers)],
                ['label' => __('First document'), 'count' => $metrics['firstDocumentNewUsers'], 'percentage' => $this->percentage($metrics['firstDocumentNewUsers'], $newUsers)],
            ],
            'activeUserSegments' => [
                $metrics['dailyActiveUsers'],
                max(0, $metrics['weeklyActiveUsers'] - $metrics['dailyActiveUsers']),
                max(0, $metrics['monthlyActiveUsers'] - $metrics['weeklyActiveUsers']),
                max(0, $metrics['users'] - $metrics['monthlyActiveUsers']),
            ],
            'roleChartData' => $dashboard['roles']->mapWithKeys(fn (Role $role): array => [$role->name => $role->users_count])->all(),
            'activityLabels' => $dashboard['activityTrend']->pluck('label')->map(fn (string $label): string => $this->localizedDayLabel($label))->all(),
            'maximumActivity' => max(1, $dashboard['activityTrend']->max('count')),
        ];

        return $dashboard;
    }

    private function percentage(int $value, int $total): int
    {
        return $total > 0 ? (int) round(($value / $total) * 100) : 0;
    }

    private function localizedMonthLabel(string $period): string
    {
        $date = Carbon::createFromFormat('Y-m-d', $period.'-01');

        return app()->isLocale('fa')
            ? jdate('F', $date->timestamp, '', 'Asia/Tehran', 'fa')
            : $date->locale(app()->getLocale())->translatedFormat('M');
    }

    private function localizedDayLabel(string $date): string
    {
        $carbon = Carbon::parse($date);

        return app()->isLocale('fa')
            ? jdate('D', $carbon->timestamp, '', 'Asia/Tehran', 'fa')
            : $carbon->locale(app()->getLocale())->translatedFormat('D');
    }

    /**
     * Build the personal portal payload for an employee user. Returns null when the user is not linked to an employee record.
     */
    public function employeePersonalData(User $user): ?array
    {
        $employee = $user->employee;

        if (! $employee) {
            return null;
        }

        $requestsCount = collect(PersonnelRequestStatus::cases())->mapWithKeys(fn (PersonnelRequestStatus $status) => [
            $status->valueName() => $employee->personnelRequests()->where('status', $status)->count(),
        ])->toArray();

        return compact('employee', 'requestsCount');
    }

    /**
     * Return the most recent records shown in each visible quick-access area.
     */
    public function latestQuickAccessData(array $areas): array
    {
        $data = [];

        if (in_array('accounting', $areas, true)) {
            $data['accounting'] = Document::query()
                ->with('documentable')
                ->whereNotNull('approved_at')
                ->latest('date')
                ->orderByDesc('id')
                ->limit(self::RECENT_ACTIVITY_LIMIT)
                ->get(['id', 'number', 'title', 'date', 'documentable_id', 'documentable_type'])
                ->map(fn (Document $document) => [
                    'label' => $document->title ?: __('Document').' #'.$document->number,
                    'date' => $document->date,
                    'type' => $document->documentable_type ? __('Automatic document') : __('Manual document'),
                    'typeKey' => $document->documentable_type ? 'documentable' : 'manual_document',
                    'typeHref' => $this->documentableHref($document),
                    'href' => route('documents.show', $document),
                ]);
        }

        if (in_array('sales', $areas, true)) {
            $data['sales'] = Invoice::query()
                ->whereIn('status', InvoiceStatus::approvedOrSettled())
                ->orderByDesc('date')
                ->orderByDesc('number')
                ->limit(self::RECENT_ACTIVITY_LIMIT)
                ->get(['id', 'number', 'date', 'invoice_type'])
                ->map(fn (Invoice $invoice) => [
                    'label' => __('Invoice').' #'.$invoice->number,
                    'date' => $invoice->date,
                    'type' => $invoice->invoice_type->label(),
                    'typeKey' => $invoice->invoice_type->valueName(),
                    'href' => route('invoices.show', $invoice),
                ]);
        }

        return $data;
    }

    /**
     * Resolve the most useful show page for an automatic document's source.
     */
    private function documentableHref(Document $document): ?string
    {
        return match (true) {
            $document->documentable instanceof Invoice => route('invoices.show', $document->documentable),
            $document->documentable instanceof AncillaryCost => route('invoices.ancillary-costs.show', [$document->documentable->invoice_id, $document->documentable]),
            $document->documentable instanceof Cheque => route('cheques.show', $document->documentable),
            $document->documentable instanceof Payment && $document->documentable->invoice_id => route('invoices.show', $document->documentable->invoice_id),
            $document->documentable instanceof Payment && $document->documentable->cheque_id => route('cheques.show', $document->documentable->cheque_id),
            default => null,
        };
    }

    /**
     * Build income and cost chart data from non-permanent (temporary) subjects.
     * Fetches all leaf non-permanent subjects that have a non-zero balance.
     * Subjects with a positive balance are treated as income; negative as cost.
     */
    public function profitFromNonPermanentSubjects(): array
    {
        // Get all root non-permanent subjects for the current fiscal year (applied via global scope)
        $nonPermanentSubjects = Subject::where('is_permanent', false)->whereIsRoot()->get();

        $incomeData = [];
        $costData = [];
        $profit = 0.0;

        /** @var Subject $subject */
        foreach ($nonPermanentSubjects as $subject) {
            $balance = $this->subjectService->sumSubject($subject);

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

    public function totalWarehouseValue(): float
    {
        $total = 0.0;
        foreach (Product::whereNotNull('inventory_subject_id')->pluck('inventory_subject_id') as $inventorySubjectId) {
            $total += $this->subjectService->sumSubject($inventorySubjectId);
        }

        return $total;
    }

    /**
     * Total approved or settled sales for the active company and fiscal year.
     */
    public function totalSellAmount(): float
    {
        return (float) Invoice::query()->where('invoice_type', InvoiceType::SELL)->whereIn('status', InvoiceStatus::approvedOrSettled())->sum('amount');
    }

    /**
     * Total approved or settled purchases for the active company and fiscal year.
     */
    public function totalBuyAmount(): float
    {
        return (float) Invoice::query()->where('invoice_type', InvoiceType::BUY)->whereIn('status', InvoiceStatus::approvedOrSettled())->sum('amount');
    }

    public function averageSellAmount(): float
    {
        return (float) Invoice::query()->where('invoice_type', InvoiceType::SELL)->whereIn('status', InvoiceStatus::approvedOrSettled())->avg('amount');
    }

    public function averageBuyAmount(): float
    {
        return (float) Invoice::query()->where('invoice_type', InvoiceType::BUY)->whereIn('status', InvoiceStatus::approvedOrSettled())->avg('amount');
    }

    public function totalWarehouseRetailValue(): float
    {
        return (float) Product::query()->get(['quantity', 'selling_price'])->sum(
            fn (Product $product) => (float) $product->quantity * (float) $product->selling_price
        );
    }

    public function averageWarehouseUnitCost(): float
    {
        return (float) Product::query()->avg('average_cost');
    }

    public function averageWarehouseSellingPrice(): float
    {
        return (float) Product::query()->avg('selling_price');
    }

    /**
     * Return private values from the employee's latest payroll.
     *
     * @return array{net_payment: float, total_earnings: float, total_deductions: float, income_tax_amount: float}
     */
    public function employeePayrollSummary(User $user): array
    {
        $emptySummary = [
            'net_payment' => 0.0,
            'total_earnings' => 0.0,
            'total_deductions' => 0.0,
            'income_tax_amount' => 0.0,
        ];

        if (! $user->employee) {
            return $emptySummary;
        }

        $payroll = Payroll::query()
            ->where('employee_id', $user->employee->id)
            ->orderByDesc('year')
            ->orderByDesc('month')
            ->first();

        return $payroll ? [
            'net_payment' => (float) ($payroll?->net_payment ?? 0),
            'total_earnings' => (float) ($payroll?->total_earnings ?? 0),
            'total_deductions' => (float) ($payroll?->total_deductions ?? 0),
            'income_tax_amount' => (float) ($payroll?->income_tax_amount ?? 0),
        ] : $emptySummary;
    }

    /**
     * Return count-only operational indicators scoped to the user's permissions (no financial totals).
     *
     * @return array{
     *     draft_invoices_count: ?int,
     *     upcoming_cheques_count: ?int,
     *     unapproved_documents_count: ?int,
     *     low_stock_products_count: ?int,
     * }
     */
    public function operationalSummary(User $user): array
    {
        $draftInvoicesCount = $user->can('invoices.index')
            ? Invoice::query()
                ->whereIn('status', [
                    InvoiceStatus::PENDING,
                    InvoiceStatus::PRE_INVOICE,
                    InvoiceStatus::READY_TO_APPROVE,
                    InvoiceStatus::UNAPPROVED,
                ])
                ->count()
            : null;

        $upcomingChequesCount = $user->can('cheques.index')
            ? Cheque::query()
                ->whereNotIn('status', [
                    ChequeType::CLEARED,
                    ChequeType::CANCELLED,
                    ChequeType::RETURNED,
                ])
                ->whereBetween('due_date', [today()->toDateString(), today()->addDays(7)->toDateString()])
                ->count()
            : null;

        $unapprovedDocumentsCount = $user->can('documents.show')
            ? Document::query()->whereNull('approved_at')->count()
            : null;

        $lowStockProductsCount = $user->can('products.index')
            ? Product::query()
                ->whereNotNull('quantity_warning')
                ->where('quantity_warning', '>', 0)
                ->whereColumn('quantity', '<=', 'quantity_warning')
                ->count()
            : null;

        return [
            'draft_invoices_count' => $draftInvoicesCount,
            'upcoming_cheques_count' => $upcomingChequesCount,
            'unapproved_documents_count' => $unapprovedDocumentsCount,
            'low_stock_products_count' => $lowStockProductsCount,
        ] + $this->employeeSummary($user);
    }

    /**
     * Personal self-service figures for an employee (no salary amounts); a key is null when the
     * user lacks the matching employee-portal permission or an employee record.
     *
     * @return array<string, array{value: string, hint: ?string}|null>
     */
    private function employeeSummary(User $user): array
    {
        $employee = $user->employee;
        $allowed = fn (string $permission): bool => $employee !== null && $user->can($permission);

        $pending = $allowed('employee-portal.personnel-requests.index')
            ? PersonnelRequest::where('employee_id', $employee->id)->where('status', PersonnelRequestStatus::PENDING)->count()
            : null;

        $attendance = $allowed('employee-portal.monthly-attendances')
            ? MonthlyAttendance::where('employee_id', $employee->id)->orderByDesc('year')->orderByDesc('month')->first()
            : false;

        $payroll = $allowed('employee-portal.payrolls')
            ? Payroll::where('employee_id', $employee->id)->orderByDesc('year')->orderByDesc('month')->first()
            : false;

        return [
            'my_pending_requests' => $pending === null ? null : ['value' => localizeNumber($pending), 'hint' => null],
            'my_leave_balance' => $allowed('employee-portal.employee.show')
                ? ['value' => formatMinutesAsTime($employee->leave_remain, true), 'hint' => null]
                : null,
            'my_month_attendance' => $attendance === false ? null : [
                'value' => $attendance ? localizeNumber($attendance->present_days).' / '.localizeNumber($attendance->work_days) : '—',
                'hint' => $attendance ? (MonthlyAttendance::MONTH_NAMES[$attendance->month] ?? null) : null,
            ],
            'my_latest_payslip' => $payroll === false ? null : [
                'value' => $payroll ? (MonthlyAttendance::MONTH_NAMES[$payroll->month] ?? (string) $payroll->month) : '—',
                'hint' => $payroll?->status?->label(),
            ],
        ];
    }

    /**
     * The employee's latest personnel requests for the home side desk.
     *
     * @return list<array<string, mixed>>
     */
    public function employeeRecentRequests(User $user, int $limit = self::RECENT_ACTIVITY_LIMIT): array
    {
        $employee = $user->employee;

        if ($employee === null || ! $user->can('employee-portal.personnel-requests.index')) {
            return [];
        }

        return PersonnelRequest::where('employee_id', $employee->id)
            ->orderByDesc('start_date')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (PersonnelRequest $row) => [
                'label' => $row->request_type->label(),
                'date' => $row->start_date,
                'type' => $row->status?->label(),
                'typeKey' => $row->status?->valueName(),
                'href' => route('employee-portal.personnel-requests.index'),
            ])->all();
    }
}
