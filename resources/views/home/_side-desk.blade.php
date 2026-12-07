@php
    $user = auth()->user();
    $deskActions = collect([
        ['permission' => 'invoices.create', 'label' => __('Create Sell Invoice'), 'href' => route('invoices.create', ['invoice_type' => 'sell']), 'tone' => 'success'],
        ['permission' => 'documents.create', 'label' => __('Create Document'), 'href' => route('documents.create'), 'tone' => 'primary'],
        ['permission' => 'cheques.index', 'label' => __('Cheques'), 'href' => route('cheques.index'), 'tone' => 'warning'],
        ['permission' => 'customers.create', 'label' => __('Create Customer'), 'href' => route('customers.create'), 'tone' => 'accent'],
        ['permission' => 'products.create', 'label' => __('Create Product'), 'href' => route('products.create'), 'tone' => 'primary'],
        ['permission' => 'warehouse.dashboard', 'label' => __('Warehouse Dashboard'), 'href' => route('warehouse.dashboard'), 'tone' => 'success'],
        ['permission' => 'employee-portal.personnel-requests.create', 'label' => __('New Leave Request'), 'href' => route('employee-portal.personnel-requests.create'), 'tone' => 'success'],
        ['permission' => 'employee-portal.payrolls', 'label' => __('Payroll'), 'href' => route('employee-portal.payrolls'), 'tone' => 'primary'],
        ['permission' => 'employee-portal.attendance-logs', 'label' => __('Attendance'), 'href' => route('employee-portal.attendance-logs'), 'tone' => 'warning'],
        ['permission' => 'employee-portal.monthly-attendances', 'label' => __('Monthly Attendance'), 'href' => route('employee-portal.monthly-attendances'), 'tone' => 'accent'],
        ['permission' => 'employee-portal.employee.show', 'label' => __('Employment Profile'), 'href' => route('employee-portal.employee.show'), 'tone' => 'primary'],
    ])->filter(fn (array $action) => $user->can($action['permission']))->take(6)->values();

    $toneClasses = [
        'success' => 'bg-success/15 text-success',
        'primary' => 'bg-primary/15 text-primary',
        'warning' => 'bg-warning/15 text-warning',
        'accent' => 'bg-accent/15 text-accent',
    ];

    $recentActivity = collect($quickAccessRecentData ?? [])
        ->flatten(1)
        ->concat($employeeRecentRequests ?? [])
        ->sortByDesc(fn (array $item) => (string) ($item['date'] ?? ''))
        ->take(\App\Services\HomeService::RECENT_ACTIVITY_LIMIT)
        ->values();

    $invoiceTypeThemes = [
        'buy' => 'bg-info/15 text-info',
        'sell' => 'bg-success/15 text-success',
        'return_buy' => 'bg-warning/15 text-warning',
        'return_sell' => 'bg-warning/15 text-warning',
        'void' => 'bg-error/15 text-error',
        'documentable' => 'bg-primary/15 text-primary',
        'manual_document' => 'bg-base-300 text-base-content/70',
        'pending' => 'bg-warning/15 text-warning',
        'approved' => 'bg-success/15 text-success',
        'rejected' => 'bg-error/15 text-error',
    ];
@endphp

@if ($deskActions->isNotEmpty() || $recentActivity->isNotEmpty())
<aside class="flex flex-col gap-4 lg:[&>section:last-child]:grow" aria-label="{{ __('Operational Side Desk') }}" data-home-side-desk>
    @if ($deskActions->isNotEmpty())
        <section class="rounded-3xl border border-base-300 bg-base-100 p-4 shadow-sm">
            <div class="mb-3 flex items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-base-content">{{ __('Quick Operational Actions') }}</h2>
                <span class="text-xs text-base-content/60">{{ __('Based on your permissions') }}</span>
            </div>
            <div class="grid grid-cols-2 gap-2">
                @foreach ($deskActions as $action)
                    <a href="{{ $action['href'] }}" data-side-action
                        class="flex items-center gap-2 rounded-xl border border-base-300 bg-base-200/40 p-2.5 text-xs font-medium transition hover:border-primary/60">
                        <span class="inline-flex size-7 shrink-0 items-center justify-center rounded-lg font-bold {{ $toneClasses[$action['tone']] }}">+</span>
                        <span class="truncate">{{ $action['label'] }}</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if ($recentActivity->isNotEmpty())
        <section class="flex flex-col rounded-3xl border border-base-300 bg-base-100 p-4 shadow-sm">
            <div class="mb-3 flex shrink-0 items-center justify-between gap-2">
                <h2 class="text-sm font-bold text-base-content">{{ __('Recent Operational Activity') }}</h2>
                <span class="text-xs text-base-content/60">{{ __('Latest records') }}</span>
            </div>
            <div class="max-h-80 grow divide-y divide-base-300 overflow-y-auto text-xs lg:min-h-48 lg:max-h-none lg:[contain:size]">
                @foreach ($recentActivity as $item)
                    <div class="flex items-center justify-between gap-2 py-2.5" data-side-activity>
                        <div class="min-w-0">
                            @if (isset($item['href']))
                                <a href="{{ $item['href'] }}" class="block truncate font-semibold text-base-content hover:text-primary" title="{{ $item['label'] }}">{{ $item['label'] }}</a>
                            @else
                                <span class="block truncate font-semibold text-base-content" title="{{ $item['label'] }}">{{ $item['label'] }}</span>
                            @endif
                            @if (! empty($item['date']))
                                <span class="mt-0.5 block text-base-content/60">{{ formatDate($item['date']) }}</span>
                            @endif
                        </div>
                        @if (isset($item['type']))
                            <span class="shrink-0 rounded-md px-2 py-0.5 {{ $invoiceTypeThemes[$item['typeKey'] ?? ''] ?? 'bg-base-300 text-base-content/70' }}">{{ $item['type'] }}</span>
                        @endif
                    </div>
                @endforeach
            </div>
        </section>
    @endif
</aside>
@endif
