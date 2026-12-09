@php
    $card = 'overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900';
    $n = fn ($value) => localizeNumber(number_format((int) $value));
    $rangeLabels = ['today' => __('Today'), '7d' => __('Last 7 days'), '30d' => __('Last 30 days'), 'all' => __('All time')];
@endphp

<x-super-admin-layout :title="__('AI Usage & Conversations')">
    <x-show-message-bags />

    <section class="mb-6">
        <p class="text-xs font-bold uppercase tracking-[0.16em] text-emerald-600 dark:text-emerald-400">{{ __('AI Assistant') }}</p>
        <h1 class="mt-1 text-2xl font-bold tracking-tight">{{ __('AI Usage & Conversations') }}</h1>
        <p class="mt-2 max-w-2xl text-sm text-slate-500 dark:text-slate-400">
            {{ __('Review consumed tokens per user, company and day, and read the stored assistant conversations.') }}
        </p>
    </section>

    <form method="GET" action="{{ route('management.ai-usage.index') }}" class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-ai-usage-filters>
        <select name="range" class="select select-bordered w-full bg-white text-sm dark:bg-slate-900">
            @foreach ($ranges as $item)
                <option value="{{ $item }}" @selected($range === $item)>{{ $rangeLabels[$item] }}</option>
            @endforeach
        </select>
        <select name="company_id" class="select select-bordered w-full bg-white text-sm dark:bg-slate-900">
            <option value="">{{ __('All companies') }}</option>
            @foreach ($companies as $company)
                <option value="{{ $company->id }}" @selected($companyId === $company->id)>{{ $company->name }}</option>
            @endforeach
        </select>
        <select name="user_id" class="select select-bordered w-full bg-white text-sm dark:bg-slate-900">
            <option value="">{{ __('All users') }}</option>
            @foreach ($users as $user)
                <option value="{{ $user->id }}" @selected($userId === $user->id)>{{ $user->name }} ({{ $user->email }})</option>
            @endforeach
        </select>
        <button type="submit" class="btn btn-primary">{{ __('Apply Filters') }}</button>
    </form>

    <section class="mb-6 grid grid-cols-2 gap-3 lg:grid-cols-4" data-ai-usage-totals>
        @foreach ([
            [__('Requests'), $report['totals']['requests']],
            [__('Prompt Tokens'), $report['totals']['prompt_tokens']],
            [__('Completion Tokens'), $report['totals']['completion_tokens']],
            [__('Total Tokens'), $report['totals']['total_tokens']],
        ] as [$label, $value])
            <div class="{{ $card }} p-4">
                <div class="text-xs text-slate-500 dark:text-slate-400">{{ $label }}</div>
                <div class="mt-2 font-mono text-2xl font-black tabular-nums">{{ $n($value) }}</div>
            </div>
        @endforeach
    </section>

    <div class="mb-6 grid gap-6 lg:grid-cols-2">
        <section class="{{ $card }}">
            <header class="border-b border-slate-200/80 px-5 py-4 dark:border-slate-800"><h2 class="font-bold">{{ __('Usage by User') }}</h2></header>
            <div class="overflow-x-auto">
                <table class="table table-sm w-full">
                    <thead><tr><th>{{ __('User') }}</th><th>{{ __('Company') }}</th><th>{{ __('Requests') }}</th><th>{{ __('Total Tokens') }}</th></tr></thead>
                    <tbody>
                        @forelse ($report['by_user'] as $row)
                            <tr data-usage-user-row>
                                <td>{{ $row->user_name }}</td>
                                <td>{{ $row->company_name }}</td>
                                <td class="font-mono">{{ $n($row->requests) }}</td>
                                <td class="font-mono">{{ $n($row->total_tokens) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="py-6 text-center text-slate-500">{{ __('No usage recorded for this filter.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="{{ $card }}">
            <header class="border-b border-slate-200/80 px-5 py-4 dark:border-slate-800"><h2 class="font-bold">{{ __('Usage by Day') }}</h2></header>
            <div class="overflow-x-auto">
                <table class="table table-sm w-full">
                    <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Requests') }}</th><th>{{ __('Prompt Tokens') }}</th><th>{{ __('Completion Tokens') }}</th><th>{{ __('Total Tokens') }}</th></tr></thead>
                    <tbody>
                        @forelse ($report['by_day'] as $row)
                            <tr data-usage-day-row>
                                <td>{{ formatDate($row->usage_date) }}</td>
                                <td class="font-mono">{{ $n($row->requests) }}</td>
                                <td class="font-mono">{{ $n($row->prompt_tokens) }}</td>
                                <td class="font-mono">{{ $n($row->completion_tokens) }}</td>
                                <td class="font-mono">{{ $n($row->total_tokens) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="py-6 text-center text-slate-500">{{ __('No usage recorded for this filter.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="{{ $card }}">
        <header class="border-b border-slate-200/80 px-5 py-4 dark:border-slate-800"><h2 class="font-bold">{{ __('Conversations') }}</h2></header>
        <div class="overflow-x-auto">
            <table class="table table-sm w-full">
                <thead><tr><th>{{ __('First message') }}</th><th>{{ __('User') }}</th><th>{{ __('Company') }}</th><th>{{ __('Messages') }}</th><th>{{ __('Total Tokens') }}</th><th>{{ __('Last activity') }}</th></tr></thead>
                <tbody>
                    @forelse ($conversations as $conversation)
                        <tr data-conversation-row>
                            <td class="max-w-xs truncate">
                                <a href="{{ route('management.ai-usage.show', $conversation->conversation_id) }}" class="font-medium text-primary hover:underline">{{ $conversation->title }}</a>
                            </td>
                            <td>{{ $conversation->user_name }}</td>
                            <td>{{ $conversation->company_name }}</td>
                            <td class="font-mono">{{ $n($conversation->messages_count) }}</td>
                            <td class="font-mono">{{ $n($conversation->tokens) }}</td>
                            <td>{{ formatDateTime($conversation->last_at) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-6 text-center text-slate-500">{{ __('No conversations stored for this filter.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($conversations->hasPages())
            <div class="border-t border-slate-200/80 p-3 dark:border-slate-800">{{ $conversations->links() }}</div>
        @endif
    </section>
</x-super-admin-layout>
