<x-platform-layout :title="$memory ? __('Edit memory item') : __('Add memory item')" :management-only="true">
    <x-show-message-bags />

    <div class="mb-6 mt-2 flex flex-col justify-between gap-4 px-2 sm:flex-row sm:items-end">
        <div>
            <p class="text-xs font-bold uppercase tracking-[0.16em] text-emerald-600 dark:text-emerald-400">
                {{ __('AI Assistant') }}</p>
            <h1 class="mt-1 text-2xl font-bold tracking-tight">
                {{ $memory ? __('Edit memory item') : __('Add memory item') }}</h1>
            @if ($memory)
                <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">{{ $memory->user->name }} —
                    {{ $memory->fiscalYear->company->name }} ({{ localizeNumber($memory->fiscalYear->year) }})</p>
            @endif
        </div>
        <a href="{{ route('management.ai-memory.index') }}"
            class="btn btn-ghost whitespace-nowrap">{{ __('AI Memory') }}</a>
    </div>

    @include('super-admin._ai-memory-form', ['memory' => $memory])
</x-platform-layout>
