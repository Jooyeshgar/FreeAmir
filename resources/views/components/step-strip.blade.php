{{--
    Row of arrow-shaped steps. Each step: key, title, state (completed|current|pending|skipped|rejected) and an optional url.
    `name` prefixes the data attributes, e.g. data-onboarding-step / data-onboarding-state.
    The two columns are an arbitrary value because app.css collapses `grid-cols-2` to one column on phones.
--}}
@props(['steps', 'label', 'name' => 'progress'])

<ol {{ $attributes->class('grid grid-cols-[repeat(2,minmax(0,1fr))] gap-1.5 md:grid-cols-[repeat(var(--step-count),minmax(0,1fr))] md:gap-0') }}
    style="--step-count: {{ count($steps) }};" aria-label="{{ $label }}">
    @foreach ($steps as $step)
        @php
            $state = $step['state'];
            $url = $step['url'] ?? null;

            $colorClasses = match ($state) {
                'completed' => 'bg-emerald-500/16 text-emerald-700 dark:bg-emerald-500/20 dark:text-emerald-300',
                'current' => 'bg-info font-bold text-info-content',
                'rejected' => 'bg-error/15 font-bold text-red-800 dark:text-red-300',
                default => 'bg-base-200 text-base-content/75',
            };

            $shapeClasses = match (true) {
                $loop->count === 1 => '',
                $loop->first => 'md:rounded-none md:rounded-s-xl md:ltr:[clip-path:polygon(0_0,calc(100%-12px)_0,100%_50%,calc(100%-12px)_100%,0_100%)] md:rtl:[clip-path:polygon(12px_0,100%_0,100%_100%,12px_100%,0_50%)]',
                $loop->last => 'md:-ms-2 md:rounded-none md:rounded-e-xl md:ltr:[clip-path:polygon(0_0,100%_0,100%_100%,0_100%,12px_50%)] md:rtl:[clip-path:polygon(0_0,100%_0,calc(100%-12px)_50%,100%_100%,0_100%)]',
                default => 'md:-ms-2 md:rounded-none md:ltr:[clip-path:polygon(0_0,calc(100%-12px)_0,100%_50%,calc(100%-12px)_100%,0_100%,12px_50%)] md:rtl:[clip-path:polygon(12px_0,100%_0,calc(100%-12px)_50%,100%_100%,12px_100%,0_50%)]',
            };
        @endphp
        <li class="min-w-0" data-{{ $name }}-step="{{ $step['key'] }}" data-{{ $name }}-state="{{ $state }}"
            @if (in_array($state, ['current', 'rejected'], true)) aria-current="step" @endif>
            <{{ $url ? 'a' : 'span' }} @if ($url) href="{{ $url }}" @endif
                class="flex min-h-10 items-center justify-center gap-1.5 rounded-xl px-3 text-xs font-medium leading-tight sm:text-sm md:px-5 {{ $colorClasses }} {{ $shapeClasses }} {{ $url ? 'transition-opacity hover:opacity-85' : '' }}">
                @if ($state === 'completed')
                    <svg xmlns="http://www.w3.org/2000/svg" class="size-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="m4.5 12.75 6 6 9-13.5" />
                    </svg>
                @elseif ($state === 'rejected')
                    <svg xmlns="http://www.w3.org/2000/svg" class="size-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18 18 6M6 6l12 12" />
                    </svg>
                @else
                    <span class="inline-flex size-5 shrink-0 items-center justify-center rounded-full bg-current/14 text-xs font-bold" aria-hidden="true"><span>{{ formatNumber($loop->iteration) }}</span></span>
                @endif
                <span class="min-w-0 md:truncate">{{ $step['title'] }}</span>
            </{{ $url ? 'a' : 'span' }}>
        </li>
    @endforeach
</ol>
