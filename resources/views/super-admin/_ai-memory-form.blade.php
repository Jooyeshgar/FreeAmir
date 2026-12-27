<form method="POST"
    action="{{ $memory ? route('management.ai-memory.update', $memory) : route('management.ai-memory.store') }}"
    class="space-y-6"
    @if (!$memory) x-data="{ userId: @js((string) old('user_id', '')), fiscalYearId: @js((string) old('fiscal_year_id', '')) }" @endif>
    @csrf
    @if ($memory)
        @method('PUT')
    @endif

    <section
        class="overflow-visible rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="font-bold">{{ __('Memory scope') }}</h2>
            <span class="badge badge-outline whitespace-nowrap px-3 py-3 text-xs">
                {{ __('Limit: :items items, :length characters each', ['items' => localizeNumber($maxItems), 'length' => localizeNumber($maxItemLength)]) }}
            </span>
        </div>

        @if ($memory)
            <dl class="mt-4 grid gap-3 sm:grid-cols-3">
                <div class="rounded-xl bg-slate-50 p-4 dark:bg-slate-950/50">
                    <dt class="text-xs font-medium text-slate-500 dark:text-slate-400">{{ __('User') }}</dt>
                    <dd class="mt-2 text-sm font-semibold text-slate-800 dark:text-slate-100">{{ $memory->user->name }}
                    </dd>
                    <dd class="mt-0.5 break-all text-xs text-slate-500" dir="ltr">{{ $memory->user->email }}</dd>
                </div>
                <div class="rounded-xl bg-slate-50 p-4 dark:bg-slate-950/50">
                    <dt class="text-xs font-medium text-slate-500 dark:text-slate-400">{{ __('Company') }}</dt>
                    <dd class="mt-2 text-sm font-semibold text-slate-800 dark:text-slate-100">
                        {{ $memory->fiscalYear->company->name }}</dd>
                </div>
                <div class="rounded-xl bg-slate-50 p-4 dark:bg-slate-950/50">
                    <dt class="text-xs font-medium text-slate-500 dark:text-slate-400">{{ __('Fiscal Year') }}</dt>
                    <dd class="mt-2 font-mono text-sm font-semibold text-slate-800 dark:text-slate-100">
                        {{ localizeNumber($memory->fiscalYear->year) }}</dd>
                </div>
            </dl>
        @else
            <div class="mt-4 grid gap-6 sm:grid-cols-2">
                <div class="form-control min-w-0">
                    <span class="label">{{ __('User') }}</span>
                    <x-select-box :options="[['headerGroup' => 'user', 'options' => $userOptions]]" :header-label="__('Users')" :placeholder="__('Select user')" x-init="selectedValue = userId ? 'user-' + userId : ''"
                        @selected="userId = String($event.detail.id)" />
                    <input type="hidden" name="user_id" x-bind:value="userId">
                    @error('user_id')
                        <p class="mt-1 text-xs text-rose-700">{{ $message }}</p>
                    @enderror
                </div>
                <div class="form-control min-w-0">
                    <span class="label">{{ __('Fiscal Year') }}</span>
                    <x-select-box :options="[['headerGroup' => 'year', 'options' => $yearOptions]]" :header-label="__('Fiscal Year')" :placeholder="__('Select Fiscal Year')" x-init="selectedValue = fiscalYearId ? 'year-' + fiscalYearId : ''"
                        @selected="fiscalYearId = String($event.detail.id)" />
                    <input type="hidden" name="fiscal_year_id" x-bind:value="fiscalYearId">
                    @error('fiscal_year_id')
                        <p class="mt-1 text-xs text-rose-700">{{ $message }}</p>
                    @enderror
                </div>
            </div>
        @endif
    </section>

    <section
        class="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-sm dark:border-slate-800 dark:bg-slate-900">
        <h2 class="font-bold">{{ __('Memory content') }}</h2>
        <div class="mt-4 form-control w-full">
            <label for="memory_content" class="label">{{ __('Memory content') }}</label>
            <textarea id="memory_content" name="content" rows="4" maxlength="{{ $maxItemLength }}" required
                class="textarea textarea-bordered w-full bg-white text-sm dark:bg-slate-900"
                placeholder="{{ __('Short working rule or preference for this user and fiscal year...') }}">{{ old('content', $memory?->content ?? '') }}</textarea>
            @error('content')
                <p class="mt-1 text-xs text-rose-700">{{ $message }}</p>
            @enderror
        </div>
    </section>

    <div class="flex justify-end gap-2">
        <a href="{{ route('management.ai-memory.index') }}" class="btn btn-ghost">{{ __('Cancel') }}</a>
        <button type="submit" class="btn btn-primary min-w-32"
            @if (!$memory) :disabled="!userId || !fiscalYearId" @endif>
            {{ $memory ? __('Save changes') : __('Add memory item') }}
        </button>
    </div>
</form>
