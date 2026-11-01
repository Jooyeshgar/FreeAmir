<?php

namespace App\Services;

use App\Enums\ChequeType;
use App\Enums\InvoiceStatus;
use App\Enums\InvoiceType;
use App\Enums\PersonnelRequestStatus;
use App\Models\AncillaryCost;
use App\Models\Cheque;
use App\Models\Company;
use App\Models\Document;
use App\Models\Employee;
use App\Models\Invoice;
use App\Models\MonthlyAttendance;
use App\Models\Payment;
use App\Models\Payroll;
use App\Models\PersonnelRequest;
use App\Models\Product;
use App\Models\Subject;
use App\Models\User;

class HomeService
{
    public function __construct(private readonly SubjectService $subjectService) {}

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
                ->limit(10)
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
                ->where('status', InvoiceStatus::APPROVED)
                ->orderByDesc('date')
                ->orderByDesc('number')
                ->limit(10)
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
        return (float) Invoice::query()->where('invoice_type', InvoiceType::SELL)->where('status', InvoiceStatus::APPROVED)->sum('amount');
    }

    /**
     * Total approved or settled purchases for the active company and fiscal year.
     */
    public function totalBuyAmount(): float
    {
        return (float) Invoice::query()->where('invoice_type', InvoiceType::BUY)->where('status', InvoiceStatus::APPROVED)->sum('amount');
    }

    public function averageSellAmount(): float
    {
        return (float) Invoice::query()->where('invoice_type', InvoiceType::SELL)->where('status', InvoiceStatus::APPROVED)->avg('amount');
    }

    public function averageBuyAmount(): float
    {
        return (float) Invoice::query()->where('invoice_type', InvoiceType::BUY)->where('status', InvoiceStatus::APPROVED)->avg('amount');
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
    public function employeeRecentRequests(User $user, int $limit = 10): array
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
