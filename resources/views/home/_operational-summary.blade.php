@php
    $user = auth()->user();
    $countValue = fn ($count) => $count === null ? null : localizeNumber($count);

    // Pool of cards; each user sees only those they have access to, the first six at most.
    $operationalCards = collect([
        [
            'key' => 'draft-invoices',
            'title' => __('Pending Invoices'),
            'value' => $countValue($operationalSummary['draft_invoices_count'] ?? null),
            'permission' => 'invoices.index',
            'href' => route('invoices.index'),
            'dotClass' => 'bg-warning',
            'prompt' => __('List the pending or draft invoices that need review.'),
        ],
        [
            'key' => 'upcoming-cheques',
            'title' => __('Cheques Due in 7 Days'),
            'value' => $countValue($operationalSummary['upcoming_cheques_count'] ?? null),
            'permission' => 'cheques.index',
            'href' => route('cheques.index'),
            'dotClass' => 'bg-error',
            'prompt' => __('Which cheques are due within the next 7 days?'),
        ],
        [
            'key' => 'unapproved-documents',
            'title' => __('Unapproved Documents'),
            'value' => $countValue($operationalSummary['unapproved_documents_count'] ?? null),
            'permission' => 'documents.index',
            'href' => route('documents.index', ['status' => 'unapproved']),
            'dotClass' => 'bg-primary',
            'prompt' => __('Show the unapproved accounting documents.'),
        ],
        [
            'key' => 'low-stock-products',
            'title' => __('Low Stock Products'),
            'value' => $countValue($operationalSummary['low_stock_products_count'] ?? null),
            'permission' => 'products.index',
            'href' => route('products.index', ['need_order' => 1]),
            'dotClass' => 'bg-success',
            'prompt' => __('Which products have reached or fallen below their warning stock level?'),
        ],
        [
            'key' => 'my-pending-requests',
            'title' => __('My Pending Requests'),
            'value' => $operationalSummary['my_pending_requests']['value'] ?? null,
            'hint' => $operationalSummary['my_pending_requests']['hint'] ?? null,
            'permission' => 'employee-portal.personnel-requests.index',
            'href' => route('employee-portal.personnel-requests.index'),
            'dotClass' => 'bg-warning',
            'prompt' => __('Show my personnel requests and their status.'),
        ],
        [
            'key' => 'my-leave-balance',
            'title' => __('Remaining Paid Leave'),
            'value' => $operationalSummary['my_leave_balance']['value'] ?? null,
            'hint' => $operationalSummary['my_leave_balance']['hint'] ?? null,
            'permission' => 'employee-portal.employee.show',
            'href' => route('employee-portal.employee.show'),
            'dotClass' => 'bg-success',
            'prompt' => __('How much paid leave do I have left?'),
        ],
        [
            'key' => 'my-month-attendance',
            'title' => __('Present Days (Latest Month)'),
            'value' => $operationalSummary['my_month_attendance']['value'] ?? null,
            'hint' => $operationalSummary['my_month_attendance']['hint'] ?? null,
            'permission' => 'employee-portal.monthly-attendances',
            'href' => route('employee-portal.monthly-attendances'),
            'dotClass' => 'bg-primary',
            'prompt' => __('Summarize my attendance for the latest month.'),
        ],
        [
            'key' => 'my-latest-payslip',
            'title' => __('Latest Payslip'),
            'value' => $operationalSummary['my_latest_payslip']['value'] ?? null,
            'hint' => $operationalSummary['my_latest_payslip']['hint'] ?? null,
            'permission' => 'employee-portal.payrolls',
            'href' => route('employee-portal.payrolls'),
            'dotClass' => 'bg-info',
            'prompt' => __('List my payslips.'),
        ],
    ])
        ->filter(fn (array $card) => $card['value'] !== null)
        ->map(function (array $card) use ($user) {
            $card['href'] = $user->can($card['permission']) ? $card['href'] : null;

            return $card;
        })
        ->take(6)
        ->values();

    $gridClass = match (true) {
        $operationalCards->count() >= 6 => 'lg:grid-cols-3 xl:grid-cols-6',
        $operationalCards->count() === 5 => 'lg:grid-cols-3 xl:grid-cols-5',
        $operationalCards->count() === 4 => 'lg:grid-cols-4',
        $operationalCards->count() === 3 => 'lg:grid-cols-3',
        default => '',
    };
@endphp

@if ($operationalCards->isNotEmpty())
    <section aria-label="{{ __('Operational Summary') }}" class="grid grid-cols-2 gap-3 {{ $gridClass }}" data-home-operational-summary>
        @foreach ($operationalCards as $card)
            <div data-operational-card="{{ $card['key'] }}"
                class="rounded-2xl border border-base-300 bg-base-100 p-4 text-start shadow-sm transition hover:border-primary/50">
                <div class="flex items-center justify-between gap-2">
                    @if ($card['href'])
                        <a href="{{ $card['href'] }}" class="text-xs text-base-content/65 transition hover:text-primary hover:underline">{{ $card['title'] }}</a>
                    @else
                        <span class="text-xs text-base-content/65">{{ $card['title'] }}</span>
                    @endif
                    <span class="size-2 shrink-0 rounded-full {{ $card['dotClass'] }}"></span>
                </div>
                <div class="mt-2 flex items-baseline justify-between gap-2">
                    <span class="text-2xl font-black tabular-nums text-base-content">{{ $card['value'] }}</span>
                    @if ($aiConfigured)
                        <button type="button" data-operational-ask="{{ $card['key'] }}"
                            onclick="window.dispatchEvent(new CustomEvent('ai-assistant-prompt', { detail: @js($card['prompt']) }))"
                            class="shrink-0 text-xs text-primary opacity-80 transition hover:opacity-100">
                            {{ __('Ask AI') }} {{ app()->isLocale('fa') ? '←' : '→' }}
                        </button>
                    @endif
                </div>
                @if (! empty($card['hint']))
                    <div class="mt-1 truncate text-xs text-base-content/55">{{ $card['hint'] }}</div>
                @endif
            </div>
        @endforeach
    </section>
@endif
