@php
    $n = fn ($value) => localizeNumber(number_format((int) $value));
@endphp

<x-super-admin-layout :title="__('AI Conversation')">
    <x-show-message-bags />

    <section class="mb-6 flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
        <div>
            <a href="{{ route('management.ai-usage.index') }}" class="text-xs text-primary hover:underline">{{ __('Back to AI Usage') }}</a>
            <h1 class="mt-1 text-2xl font-bold tracking-tight">{{ __('AI Conversation') }}</h1>
            <p class="mt-2 text-sm text-slate-500 dark:text-slate-400">
                {{ $first->user?->name }} ({{ $first->user?->email }}) — {{ $first->company?->name }} — {{ formatDateTime($first->created_at) }}
            </p>
        </div>
        <div class="flex gap-2 text-xs">
            <span class="badge badge-outline">{{ __('Prompt Tokens') }}: <span class="mx-1 font-mono">{{ $n($promptTokens) }}</span></span>
            <span class="badge badge-outline">{{ __('Completion Tokens') }}: <span class="mx-1 font-mono">{{ $n($completionTokens) }}</span></span>
        </div>
    </section>

    <section class="space-y-3" data-ai-conversation>
        @foreach ($messages as $message)
            <div class="flex {{ $message->role === 'user' ? 'justify-start' : 'justify-end' }}" data-ai-message="{{ $message->role }}">
                <div @class([
                    'max-w-[88%] rounded-2xl border p-3.5 text-sm',
                    'border-primary/30 bg-primary/10' => $message->role === 'user',
                    'border-slate-200 bg-white dark:border-slate-800 dark:bg-slate-900' => $message->role !== 'user',
                ])>
                    @if ($message->role !== 'user' && ! empty($message->tools))
                        <div class="mb-2 flex flex-wrap gap-1.5">
                            @foreach ($message->tools as $tool)
                                <span class="rounded-lg border border-slate-200 px-2 py-0.5 font-mono text-[11px] dark:border-slate-700">{{ $tool }}</span>
                            @endforeach
                        </div>
                    @endif
                    @if ($message->role === 'user')
                        <div class="whitespace-pre-wrap leading-6">{{ $message->content }}</div>
                    @else
                        <div class="ai-markdown leading-6">{!! \Illuminate\Support\Str::markdown($message->content, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}</div>
                    @endif
                    <div class="mt-2 flex flex-wrap items-center gap-2 text-[11px] text-slate-500">
                        <span>{{ formatDateTime($message->created_at) }}</span>
                        @if ($message->role !== 'user')
                            <span class="font-mono">{{ $n($message->prompt_tokens + $message->completion_tokens) }} {{ __('tokens') }}</span>
                            @if ($message->failed)<span class="text-error">{{ __('Failed') }}</span>@endif
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </section>
</x-super-admin-layout>
