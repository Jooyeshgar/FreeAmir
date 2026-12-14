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
                {{ $conversation->user?->name }} ({{ $conversation->user?->email }}) — {{ $conversation->company?->name }} — {{ formatDateTime($conversation->created_at) }}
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
                        <div class="mb-3 space-y-1.5" data-ai-tool-calls>
                            @foreach ($message->tools as $tool)
                                @php
                                    $tool = is_array($tool) ? $tool : ['name' => (string) $tool];
                                    $ok = $tool['successful'] ?? null;
                                @endphp
                                <details class="rounded-xl border border-slate-200 bg-slate-50 text-xs dark:border-slate-700 dark:bg-slate-800/50" data-ai-tool-call>
                                    <summary class="flex cursor-pointer flex-wrap items-center gap-2 px-3 py-1.5 font-mono">
                                        <span @class(['text-emerald-600' => $ok === true, 'text-rose-600' => $ok === false, 'text-amber-600' => $ok === null])>{{ $ok === true ? '✓' : ($ok === false ? '!' : '…') }}</span>
                                        <span>{{ $tool['name'] }}</span>
                                        <span class="font-sans text-slate-500">#{{ $loop->iteration }}</span>
                                    </summary>
                                    <div class="space-y-2 border-t border-slate-200 p-3 dark:border-slate-700" dir="ltr">
                                        @if (array_key_exists('arguments', $tool))
                                            <div>
                                                <div class="mb-1 font-sans font-semibold text-slate-500">{{ __('Arguments') }}</div>
                                                <pre class="max-h-60 overflow-auto whitespace-pre-wrap break-words rounded-lg bg-white p-2 font-mono text-[11px] dark:bg-slate-900">{{ json_encode($tool['arguments'] ?: new \stdClass, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) }}</pre>
                                            </div>
                                        @endif
                                        @if (! empty($tool['result']))
                                            <div>
                                                <div class="mb-1 font-sans font-semibold text-slate-500">{{ __('Result') }}</div>
                                                <pre class="max-h-72 overflow-auto whitespace-pre-wrap break-words rounded-lg bg-white p-2 font-mono text-[11px] dark:bg-slate-900">{{ $tool['result'] }}</pre>
                                            </div>
                                        @endif
                                    </div>
                                </details>
                            @endforeach
                        </div>
                    @endif
                    @if ($message->role === 'user')
                        <div class="whitespace-pre-wrap leading-6">{{ $message->content }}</div>
                    @else
                        <x-ai-markdown>{!! \Illuminate\Support\Str::markdown($message->content, ['html_input' => 'escape', 'allow_unsafe_links' => false]) !!}</x-ai-markdown>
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
