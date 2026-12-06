@php
    $operationalCards = collect([
        [
            'visible' => $operationalSummary['draft_invoices_count'] !== null,
            'key' => 'draft-invoices',
            'title' => __('Pending Invoices'),
            'count' => $operationalSummary['draft_invoices_count'],
            'dotClass' => 'bg-warning',
            'prompt' => __('List the pending or draft invoices that need review.'),
        ],
        [
            'visible' => $operationalSummary['upcoming_cheques_count'] !== null,
            'key' => 'upcoming-cheques',
            'title' => __('Cheques Due in 7 Days'),
            'count' => $operationalSummary['upcoming_cheques_count'],
            'dotClass' => 'bg-error',
            'prompt' => __('Which cheques are due within the next 7 days?'),
        ],
        [
            'visible' => $operationalSummary['unapproved_documents_count'] !== null,
            'key' => 'unapproved-documents',
            'title' => __('Unapproved Documents'),
            'count' => $operationalSummary['unapproved_documents_count'],
            'dotClass' => 'bg-primary',
            'prompt' => __('Show the unapproved accounting documents.'),
        ],
        [
            'visible' => $operationalSummary['low_stock_products_count'] !== null,
            'key' => 'low-stock-products',
            'title' => __('Low Stock Products'),
            'count' => $operationalSummary['low_stock_products_count'],
            'dotClass' => 'bg-success',
            'prompt' => __('Which products have reached or fallen below their warning stock level?'),
        ],
    ])->filter(fn (array $card) => $card['visible'])->values();
@endphp

@if ($operationalCards->isNotEmpty())
    <section aria-label="{{ __('Operational Summary') }}" class="grid grid-cols-2 gap-3 lg:grid-cols-4" data-home-operational-summary>
        @foreach ($operationalCards as $card)
            <button type="button"
                data-operational-card="{{ $card['key'] }}"
                @if ($aiConfigured)
                    onclick="window.dispatchEvent(new CustomEvent('ai-assistant-prompt', { detail: @js($card['prompt']) }))"
                @endif
                class="group rounded-2xl border border-base-300 bg-base-100 p-4 text-start shadow-sm transition hover:border-primary/50">
                <div class="flex items-center justify-between gap-2">
                    <span class="text-xs text-base-content/65">{{ $card['title'] }}</span>
                    <span class="size-2 rounded-full {{ $card['dotClass'] }}"></span>
                </div>
                <div class="mt-2 flex items-baseline justify-between gap-2">
                    <span class="text-2xl font-black tabular-nums text-base-content">{{ localizeNumber($card['count']) }}</span>
                    @if ($aiConfigured)
                        <span class="text-xs text-primary opacity-80 transition group-hover:opacity-100">
                            {{ __('Ask AI') }} {{ app()->isLocale('fa') ? '←' : '→' }}
                        </span>
                    @endif
                </div>
            </button>
        @endforeach
    </section>
@endif
