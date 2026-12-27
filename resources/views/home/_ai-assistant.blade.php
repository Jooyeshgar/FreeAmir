@php
    $aiMemoryEnabled = app(\App\Services\AiMemoryService::class)->isEnabled();
    $suggestedPrompts = collect([
        ['perm' => 'ai.use', 'available' => $hasPendingOnboarding, 'label' => __('Set up company'), 'prompt' => __('Help me continue setting up my company and opening balances.')],
        ['perm' => 'invoices.index', 'label' => __('Pending invoices'), 'prompt' => __('List the pending or draft invoices that need review.')],
        ['perm' => 'cheques.index', 'label' => __('Upcoming cheques'), 'prompt' => __('Which cheques are due within the next 7 days?')],
        ['perm' => 'documents.show', 'label' => __('Unapproved documents'), 'prompt' => __('Show the unapproved accounting documents.')],
        ['perm' => 'products.index', 'label' => __('Low stock products'), 'prompt' => __('Which products have reached or fallen below their warning stock level?')],
        ['perm' => 'customers.create', 'label' => __('Create customer'), 'prompt' => __('Help me create a new customer.')],
        ['perm' => 'employee-portal.employee.show', 'label' => __('My leave balance'), 'prompt' => __('How much paid leave do I have left?')],
        ['perm' => 'employee-portal.payrolls', 'label' => __('My payslips'), 'prompt' => __('List my payslips.')],
        ['perm' => 'employee-portal.personnel-requests.index', 'label' => __('My requests'), 'prompt' => __('Show my personnel requests and their status.')],
        ['perm' => 'employee-portal.personnel-requests.store', 'label' => __('Request leave'), 'prompt' => __('I want to submit a leave request.')],
    ])->filter(fn (array $item) => ($item['available'] ?? true) && auth()->user()->can($item['perm']))->values();
@endphp

<section aria-labelledby="ai-assistant-title"
    data-home-ai-assistant
    x-data="homeAiAssistant(@js([
        'streamUrl' => route('ai.chat.stream'),
        'setupReviewUrl' => route('ai.chat.setup.review'),
        'setupActions' => [
            'create_bank_account' => __('Create bank account'),
            'create_customer' => __('Create customer'),
            'create_product' => __('Create product'),
            'create_subject' => __('Create subject'),
            'create_invoice' => __('Create invoice'),
            'create_document' => __('Create document'),
            'set_company_setup_step' => __('Update setup step'),
        ],
        'resetUrl' => route('ai.chat.reset'),
        'conversationsUrl' => route('ai.chat.conversations'),
        'resumeUrl' => route('ai.chat.resume', ['conversation' => '__ID__']),
        'memoryIndexUrl' => route('ai.chat.memory.index'),
        'memoryStoreUrl' => route('ai.chat.memory.store'),
        'memoryUpdateUrl' => route('ai.chat.memory.update', ['memory' => '__ID__']),
        'memoryDeleteUrl' => route('ai.chat.memory.destroy', ['memory' => '__ID__']),
        'memoryMaxItems' => app(\App\Services\AiMemoryService::class)->maxItems(),
        'memoryMaxLength' => app(\App\Services\AiMemoryService::class)->maxItemLength(),
        'activeFiscalYearId' => $activeFiscalYear?->id,
        'history' => $aiHistory ?? [],
        'configured' => $aiConfigured,
        'quota' => $aiQuota,
        'isRtl' => app()->isLocale('fa'),
    ]))"
    @ai-assistant-prompt.window="sendPrompt($event.detail)"
    class="flex flex-col rounded-3xl border border-base-300 bg-base-100 shadow-sm">
    <div class="relative" @click.outside="memoryOpen = false; historyOpen = false; cancelEditMemory()" @keydown.escape.window="memoryOpen = false; historyOpen = false; cancelEditMemory()">
        <header class="flex flex-wrap items-center justify-between gap-3 rounded-t-3xl border-b border-base-300 px-4 py-3 sm:px-5">
            <div class="flex min-w-0 items-center gap-3">
                <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary">
                    <svg xmlns="http://www.w3.org/2000/svg" class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09ZM18.259 8.715 18 9.75l-.259-1.035a3.375 3.375 0 0 0-2.455-2.456L14.25 6l1.036-.259a3.375 3.375 0 0 0 2.455-2.456L18 2.25l.259 1.035a3.375 3.375 0 0 0 2.456 2.456L21.75 6l-1.035.259a3.375 3.375 0 0 0-2.456 2.456Z" />
                    </svg>
                </span>
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-2">
                        <h2 id="ai-assistant-title" class="text-sm font-bold text-base-content sm:text-base">{{ __('Accounting AI Assistant') }}</h2>
                        <span class="badge badge-sm badge-success badge-outline">{{ __('Streaming') }}</span>
                        <span class="badge badge-sm badge-ghost">{{ __(':count authorized tools', ['count' => localizeNumber($aiToolCount)]) }}</span>
                    </div>
                    <p class="mt-0.5 text-xs text-base-content/60">
                        {{ __('Uses your active permissions and company fiscal year context.') }}
                    </p>
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <template x-if="quota">
                    <div class="rounded-xl border border-base-300 bg-base-200/50 px-3 py-1.5 text-xs">
                        <div class="flex items-center justify-between gap-3">
                            <span class="text-base-content/60">{{ __('Daily token quota') }}</span>
                            <span class="font-mono font-semibold tabular-nums" dir="ltr" x-text="formatQuota()"></span>
                        </div>
                        <div class="mt-1 h-1.5 w-32 overflow-hidden rounded-full bg-base-300">
                            <div class="h-full rounded-full bg-primary transition-all duration-300" :style="'width: ' + quotaPercent() + '%'"></div>
                        </div>
                    </div>
                </template>
                @if ($aiMemoryEnabled)
                    <button type="button" @click="toggleMemory()" :disabled="streaming" :aria-expanded="memoryOpen" class="btn btn-outline btn-xs sm:btn-sm" data-ai-memory-toggle>
                        {{ __('Memory') }}
                    </button>
                @endif
                <button type="button" @click="toggleHistory()" :disabled="streaming" :aria-expanded="historyOpen" class="btn btn-outline btn-xs sm:btn-sm" data-ai-history-toggle>
                    {{ __('Chat history') }}
                </button>
                <button type="button" @click="resetConversation()" :disabled="streaming" class="btn btn-outline btn-xs sm:btn-sm">
                    {{ __('New chat') }}
                </button>
            </div>
        </header>

        @if ($aiMemoryEnabled)
        <div x-show="memoryOpen" x-cloak x-transition
            class="max-h-96 overflow-y-auto border-b border-base-300 bg-base-100 p-3 sm:px-5 lg:absolute lg:end-4 lg:top-full lg:z-30 lg:mt-2 lg:w-96 lg:rounded-2xl lg:border lg:p-3 lg:shadow-lg" data-ai-memory-panel>
            <div class="mb-2 flex items-center justify-between gap-2">
                <div>
                    <h3 class="text-xs font-bold text-base-content">{{ __('Assistant memory') }}</h3>
                    <p class="text-[11px] text-base-content/55">{{ __('Scoped to this fiscal year only.') }}</p>
                </div>
                <span class="badge badge-ghost badge-sm font-mono tabular-nums" dir="ltr" x-text="formatMemoryCount()"></span>
            </div>
            <form @submit.prevent="addMemory()" class="mb-3 space-y-2">
                <textarea x-model="memoryInput" :maxlength="memoryLimits.max_item_length" rows="2"
                    placeholder="{{ __('Short working rule or preference for this fiscal year...') }}"
                    class="textarea textarea-bordered textarea-sm w-full text-xs"></textarea>
                <div class="flex justify-end">
                    <button type="submit" :disabled="memorySaving || memoryReloadRequired || !memoryInput.trim()" class="btn btn-primary btn-xs">{{ __('Save memory') }}</button>
                </div>
            </form>
            <div x-show="memoryError" x-cloak class="mb-2 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-error/30 bg-error/10 px-2.5 py-1.5 text-[11px] text-error" data-ai-memory-error>
                <span x-text="memoryError"></span>
                <button type="button" x-show="memoryReloadRequired" x-cloak @click="window.location.reload()" class="btn btn-error btn-outline btn-xs" data-ai-memory-reload>
                    {{ __('Reload page') }}
                </button>
            </div>
            <template x-if="memoryLoading">
                <div class="p-3 text-center text-xs text-base-content/60">{{ __('Loading...') }}</div>
            </template>
            <template x-if="!memoryLoading && memories.length === 0">
                <div class="rounded-xl border border-dashed border-base-300 p-3 text-center text-xs text-base-content/60">{{ __('No memory items saved yet.') }}</div>
            </template>
            <div class="space-y-2">
                <template x-for="item in memories" :key="item.id">
                    <div class="rounded-xl border border-base-300 bg-base-200/30 p-2.5 text-xs">
                        <template x-if="memoryEditId !== item.id">
                            <div>
                                <p class="whitespace-pre-wrap break-words leading-5 text-base-content" x-text="item.content"></p>
                                <div class="mt-2 flex items-center justify-between gap-2">
                                    <span class="text-[10px] text-base-content/50" x-text="item.updated_at"></span>
                                    <div class="flex gap-1">
                                        <button type="button" @click="startEditMemory(item)" :disabled="memorySaving || memoryReloadRequired" class="btn btn-ghost btn-xs">{{ __('Edit') }}</button>
                                        <button type="button" @click="deleteMemory(item.id)" :disabled="memorySaving || memoryReloadRequired" class="btn btn-ghost btn-xs text-error">{{ __('Delete') }}</button>
                                    </div>
                                </div>
                            </div>
                        </template>
                        <template x-if="memoryEditId === item.id">
                            <form @submit.prevent="updateMemory(item.id)" class="space-y-2">
                                <textarea x-model="memoryEditInput" :maxlength="memoryLimits.max_item_length" rows="2"
                                    class="textarea textarea-bordered textarea-sm w-full text-xs"></textarea>
                                <div class="flex justify-end gap-1">
                                    <button type="button" @click="cancelEditMemory()" class="btn btn-ghost btn-xs">{{ __('Cancel') }}</button>
                                    <button type="submit" :disabled="memorySaving || memoryReloadRequired || !memoryEditInput.trim()" class="btn btn-primary btn-xs">{{ __('Save') }}</button>
                                </div>
                            </form>
                        </template>
                    </div>
                </template>
            </div>
        </div>
        @endif

        <div x-show="historyOpen" x-cloak x-transition
            class="max-h-80 overflow-y-auto border-b border-base-300 bg-base-100 p-1.5 sm:px-3 lg:absolute lg:end-4 lg:top-full lg:z-30 lg:mt-2 lg:w-72 lg:rounded-2xl lg:border lg:p-1.5 lg:shadow-lg" data-ai-history-list>
            <template x-if="historyLoading">
                <div class="p-3 text-center text-xs text-base-content/60">{{ __('Loading...') }}</div>
            </template>
            <template x-if="!historyLoading && conversations.length === 0">
                <div class="p-3 text-center text-xs text-base-content/60">{{ __('No previous chats yet.') }}</div>
            </template>
            <template x-for="item in conversations" :key="item.id">
                <button type="button" @click="resumeConversation(item.id)"
                    :class="item.id === currentConversation ? 'bg-primary/10' : 'hover:bg-base-200'"
                    class="block w-full rounded-xl px-3 py-2 text-start text-xs transition">
                    <span class="block truncate font-medium text-base-content" x-text="item.title || '—'"></span>
                    <span class="mt-0.5 block text-[11px] text-base-content/55" x-text="item.last_at"></span>
                </button>
            </template>
        </div>
    </div>

    @if (! $aiConfigured)
        <div class="rounded-b-3xl p-6 text-center text-xs text-base-content/70 sm:text-sm">
            <p>{{ __('AI assistant is not configured yet. Ask a super administrator to set the AI provider and token in management settings.') }}</p>
            @can('access-super-admin-panel')
                <a href="{{ route('management.ai-settings.index') }}" class="btn btn-primary btn-sm mt-3">{{ __('Configure AI Settings') }}</a>
            @endcan
        </div>
    @else
        <div class="flex flex-wrap items-center gap-1.5 border-b border-base-300 bg-base-200/40 px-4 py-2 text-xs text-base-content/65">
            <svg xmlns="http://www.w3.org/2000/svg" class="size-3.5 shrink-0 text-primary" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75 11.25 15 15 9.75m-3-7.036A11.959 11.959 0 0 1 3.598 6 11.99 11.99 0 0 0 3 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285Z" /></svg>
            <span>
                {{ $activeFiscalYear?->company?->name }}
                @if ($activeFiscalYear) • {{ __('Fiscal Year') }} {{ localizeNumber($activeFiscalYear->year) }} @endif
                — {{ __('Direct access based on your user permissions') }}
            </span>
        </div>

        <div x-ref="messagesBox" class="max-h-[460px] min-h-[340px] grow space-y-3 overflow-y-auto p-4 sm:p-5">
            <template x-if="messages.length === 0">
                <div class="rounded-2xl border border-dashed border-base-300 bg-base-200/30 p-5 text-center text-xs text-base-content/65 sm:text-sm">
                    {{ __('Ask a question or request an accounting, invoice, cheque, customer, or inventory action.') }}
                </div>
            </template>

            <template x-for="(msg, index) in messages" :key="index">
                <div :class="msg.role === 'user' ? 'flex justify-start' : 'flex justify-end'">
                    <div :class="msg.role === 'user'
                        ? 'max-w-[85%] rounded-2xl rounded-tr-sm bg-primary px-4 py-2.5 text-sm text-primary-content'
                        : 'w-full max-w-[92%] space-y-2 rounded-2xl rounded-tl-sm border border-base-300 bg-base-200/40 p-3.5 text-sm text-base-content'">
                        <template x-if="msg.tools && msg.tools.length > 0">
                            <div class="flex flex-wrap items-center gap-1.5">
                                <template x-for="(tool, toolIndex) in msg.tools" :key="toolIndex">
                                    <span class="inline-flex items-center gap-1 rounded-lg border border-base-300 bg-base-100 px-2 py-0.5 font-mono text-[11px] text-base-content/75">
                                        <span :class="tool.status === 'done' ? 'text-success' : (tool.status === 'error' ? 'text-error' : 'text-warning')"
                                            x-text="tool.status === 'done' ? '✓' : (tool.status === 'error' ? '!' : '…')"></span>
                                        <span x-text="tool.name"></span>
                                    </span>
                                </template>
                            </div>
                        </template>
                        <template x-if="msg.role === 'user'">
                            <div class="whitespace-pre-wrap leading-6" x-text="msg.content"></div>
                        </template>
                        <template x-if="msg.role !== 'user'">
                            <x-ai-markdown x-html="window.renderAiMarkdown(msg.content)" />
                        </template>
                    </div>
                </div>
            </template>
        </div>

        <template x-if="setupProposal">
            <section aria-label="{{ __('Review setup action') }}" class="space-y-2 border-t border-base-300 bg-base-200/40 p-3">
                <h3 class="text-sm font-semibold" x-text="configAction(setupProposal.tool)"></h3>
                <p class="text-xs">{{ __('Review these details before saving in the active company and fiscal year.') }}</p>
                <pre dir="ltr" class="max-h-40 overflow-auto whitespace-pre-wrap break-all rounded bg-base-100 p-2 text-xs" x-text="JSON.stringify(setupProposal.arguments, null, 2)"></pre>
                <div class="flex gap-2">
                    <button type="button" class="btn btn-primary btn-sm" :disabled="streaming" @click="reviewSetup(true)">{{ __('Confirm and save') }}</button>
                    <button type="button" class="btn btn-ghost btn-sm" :disabled="streaming" @click="reviewSetup(false)">{{ __('Cancel') }}</button>
                </div>
            </section>
        </template>

        @if ($suggestedPrompts->isNotEmpty())
            <div class="flex items-center gap-2 overflow-x-auto whitespace-nowrap border-t border-base-300 bg-base-200/30 px-4 py-2">
                <span class="shrink-0 text-xs text-base-content/60">{{ __('Suggestions:') }}</span>
                @foreach ($suggestedPrompts as $item)
                    <button type="button" @click="sendPrompt(@js($item['prompt']))" :disabled="streaming"
                        class="rounded-full border border-base-300 bg-base-100 px-3 py-1 text-xs transition hover:border-primary">
                        {{ $item['label'] }}
                    </button>
                @endforeach
            </div>
        @endif

        <div x-show="errorMessage" x-cloak class="border-t border-error/30 bg-error/10 px-4 py-2 text-xs text-error" x-text="errorMessage"></div>

        <form @submit.prevent="submitForm()" class="mt-auto flex items-center gap-2 rounded-b-3xl border-t border-base-300 bg-base-100 p-3 sm:px-4">
            <input type="text" x-model="input" :disabled="streaming"
                placeholder="{{ __('Type your accounting question or task...') }}"
                class="input input-bordered flex-1 bg-base-200/40 text-sm">
            <button type="submit" :disabled="streaming || !input.trim()" class="btn btn-primary shrink-0">
                <span x-show="!streaming">{{ __('Send') }}</span>
                <span x-show="streaming">{{ __('Streaming...') }}</span>
            </button>
        </form>
    @endif
</section>
