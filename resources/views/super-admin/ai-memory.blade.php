<x-platform-layout :title="__('AI Memory')" :management-only="true">
    <x-show-message-bags />

    <div class="mb-6 mt-2 flex flex-col justify-between gap-4 px-2 sm:flex-row sm:items-end">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-emerald-600 dark:text-emerald-400">{{ __('AI Assistant') }}</p>
            <div class="mt-1 flex flex-wrap items-center gap-2">
                <h1 class="text-2xl font-bold tracking-tight">{{ __('AI Memory') }}</h1>
                <span @class([
                    'badge gap-1.5',
                    'badge-success badge-outline' => $memoryEnabled,
                    'badge-ghost' => ! $memoryEnabled,
                ])>
                    <span @class([
                        'h-1.5 w-1.5 rounded-full',
                        'bg-success' => $memoryEnabled,
                        'bg-slate-400' => ! $memoryEnabled,
                    ])></span>
                    {{ $memoryEnabled ? __('Enabled') : __('Disabled') }}
                </span>
            </div>
            <p class="mt-2 max-w-2xl text-sm text-slate-500 dark:text-slate-400">
                {{ __('View, add, edit, or delete persistent assistant memory items for each user and fiscal year. Memory is never copied to a new fiscal year.') }}
            </p>
        </div>
        <a href="{{ route('management.ai-memory.create') }}" class="btn btn-primary gap-2 rounded-xl shadow-lg shadow-primary/15 whitespace-nowrap">
            <span class="text-lg leading-none">+</span>{{ __('Add memory item') }}
        </a>
    </div>

    @unless ($memoryEnabled)
        <div class="alert alert-warning mb-6 rounded-2xl text-sm">
            <span>{{ __('Built-in AI memory is currently disabled. Assistant memory tools, prompt injection, and the chat widget memory panel are hidden until it is enabled in AI Settings.') }}</span>
            <a href="{{ route('management.ai-settings.index') }}" class="btn btn-sm btn-ghost whitespace-nowrap">{{ __('AI Settings') }}</a>
        </div>
    @endunless

    <section class="mb-6 grid min-w-0 grid-cols-2 gap-3 lg:grid-cols-4" data-ai-memory-totals>
        <x-kpi-card :title="__('Total items')" :value="$totalCount" icon="M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25" />
        <x-kpi-card :title="__('Users with memory')" :value="$usersCount" icon="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm13 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75" icon-class="bg-indigo-50 text-indigo-600 dark:bg-indigo-950 dark:text-indigo-300" />
        <x-kpi-card :title="__('Fiscal years with memory')" :value="$yearsCount" icon="M3 5h18v16H3V5Zm4-3v6m10-6v6M3 11h18" icon-class="bg-sky-50 text-sky-600 dark:bg-sky-950 dark:text-sky-300" />
        <x-kpi-card :title="__('Item limit')" :value="$maxItems" :unit="__(':length characters each', ['length' => localizeNumber($maxItemLength)])" icon="M9 12l2 2 4-4m6 2a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" icon-class="bg-emerald-50 text-emerald-600 dark:bg-emerald-950 dark:text-emerald-300" />
    </section>

    <form method="GET" action="{{ route('management.ai-memory.index') }}"
        class="mb-6 grid items-end gap-3 overflow-visible rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900 sm:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto]"
        data-ai-memory-filters
        x-data="{ userId: @js((string) ($selectedUserId ?? '')), fiscalYearId: @js((string) ($selectedYearId ?? '')) }">
        <div class="form-control min-w-0">
            <span class="label">{{ __('User') }}</span>
            <x-select-box :options="[['headerGroup' => 'user', 'options' => $userOptions]]" :header-label="__('Users')" :placeholder="__('All users')"
                x-init="selectedValue = userId ? 'user-' + userId : ''" @selected="userId = String($event.detail.id)" />
            <input type="hidden" name="user_id" x-bind:value="userId">
        </div>
        <div class="form-control min-w-0">
            <span class="label">{{ __('Fiscal Year') }}</span>
            <x-select-box :options="[['headerGroup' => 'year', 'options' => $yearOptions]]" :header-label="__('Fiscal Year')" :placeholder="__('All fiscal years')"
                x-init="selectedValue = fiscalYearId ? 'year-' + fiscalYearId : ''" @selected="fiscalYearId = String($event.detail.id)" />
            <input type="hidden" name="fiscal_year_id" x-bind:value="fiscalYearId">
        </div>
        <div class="flex items-center gap-2">
            <button type="submit" class="btn btn-primary h-10 min-h-10 rounded-xl px-4 whitespace-nowrap">{{ __('Apply Filters') }}</button>
            <a href="{{ route('management.ai-memory.index') }}" class="btn btn-ghost h-10 min-h-10 rounded-xl whitespace-nowrap">{{ __('Reset') }}</a>
        </div>
    </form>

    <section class="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200/80 p-3 dark:border-slate-800">
            <h2 class="font-bold">{{ __('Saved memory items') }}</h2>
            <span class="whitespace-nowrap text-xs font-medium text-slate-500 dark:text-slate-400">
                {{ trans_choice(':count record|:count records', $memories->total(), ['count' => localizeNumber(number_format($memories->total()))]) }}
            </span>
        </div>
        <div class="overflow-x-auto">
            <table class="table table-lg w-full">
                <thead class="bg-slate-50/80 dark:bg-slate-950/30">
                    <tr>
                        <th>{{ __('User') }}</th>
                        <th>{{ __('Company') }}</th>
                        <th>{{ __('Fiscal year') }}</th>
                        <th>{{ __('Memory content') }}</th>
                        <th>{{ __('Updated at') }}</th>
                        <th class="text-center">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($memories as $memory)
                        <tr class="border-slate-100 transition-colors hover:bg-slate-50/70 dark:border-slate-800 dark:hover:bg-slate-800/30" data-ai-memory-row="{{ $memory->id }}">
                            <td class="min-w-48 whitespace-nowrap">
                                <p class="font-semibold text-slate-900 dark:text-white">{{ $memory->user->name }}</p>
                                <p class="mt-0.5 break-all text-xs text-slate-500" dir="ltr">{{ $memory->user->email }}</p>
                            </td>
                            <td class="min-w-36 whitespace-nowrap text-sm">{{ $memory->fiscalYear->company->name }}</td>
                            <td class="whitespace-nowrap"><span class="rounded-lg bg-slate-100 px-2.5 py-1 font-mono text-sm dark:bg-slate-800">{{ localizeNumber($memory->fiscalYear->year) }}</span></td>
                            <td class="min-w-64 max-w-xl">
                                <p class="whitespace-pre-wrap break-words text-start text-sm leading-6 text-slate-700 dark:text-slate-200">{{ $memory->content }}</p>
                            </td>
                            <td class="whitespace-nowrap text-xs text-slate-500 dark:text-slate-300">{{ formatDateTime($memory->updated_at) }}</td>
                            <td class="text-center whitespace-nowrap">
                                <div class="inline-flex items-center gap-1 whitespace-nowrap">
                                    <a href="{{ route('management.ai-memory.edit', $memory) }}" class="btn btn-ghost btn-sm rounded-lg">{{ __('Edit') }}</a>
                                    <form method="POST" action="{{ route('management.ai-memory.destroy', $memory) }}">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-ghost btn-sm rounded-lg text-error">{{ __('Delete') }}</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="py-20 text-center"><p class="font-semibold text-slate-600 dark:text-slate-300">{{ __('No memory items saved yet.') }}</p></td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($memories->hasPages())
            <div class="border-t border-slate-200/80 px-5 py-4 dark:border-slate-800">
                {{ $memories->links() }}
            </div>
        @endif
    </section>
</x-platform-layout>
