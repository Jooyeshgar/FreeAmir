<x-app-layout :title="__('Home')">
    <x-show-message-bags />

    <main class="home-dashboard w-full px-2 pb-6 text-sm sm:px-4 sm:text-base md:px-5 lg:px-6">
        @include('home._header', compact('homeVariant', 'hasPendingOnboarding', 'onboarding'))

        @includeWhen(!empty($onboarding), 'home._onboarding-checklist', ['onboarding' => $onboarding])

        @include('home._operational-summary')

        @can('ai.use')
            @php
                $sideDesk = trim(view('home._side-desk', get_defined_vars())->render());
            @endphp
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-12">
                <div @class([
                    'lg:grid',
                    'lg:col-span-12' => $sideDesk === '',
                    'lg:col-span-7 xl:col-span-8' => $sideDesk !== '',
                ])>
                    @include('home._ai-assistant')
                </div>
                @if ($sideDesk !== '')
                    <div class="lg:col-span-5 lg:grid xl:col-span-4">{!! $sideDesk !!}</div>
                @endif
            </div>
        @endcan

        @include('home._access-sections')
    </main>

    @push('scripts')
        <script>
            window.homeAiAssistant = function(config) {
                return {
                    messages: Array.isArray(config.history) ? config.history : [],
                    conversations: [],
                    currentConversation: '',
                    historyOpen: false,
                    historyLoading: false,
                    input: '',
                    streaming: false,
                    setupProposal: null,
                    errorMessage: '',
                    quota: config.quota,

                    formatQuota() {
                        if (!this.quota) {
                            return '';
                        }
                        const locale = config.isRtl ? 'fa-IR' : 'en-US';
                        return `${Number(this.quota.user_used).toLocaleString(locale)} / ${Number(this.quota.user_limit).toLocaleString(locale)}`;
                    },

                    quotaPercent() {
                        if (!this.quota || !this.quota.user_limit) {
                            return 0;
                        }
                        return Math.min(100, Math.round((this.quota.user_used / this.quota.user_limit) * 100));
                    },

                    init() {
                        this.scrollToBottom();
                    },

                    async toggleHistory() {
                        this.historyOpen = !this.historyOpen;
                        if (!this.historyOpen) {
                            return;
                        }
                        this.historyLoading = true;
                        try {
                            const response = await fetch(config.conversationsUrl, {
                                headers: {
                                    'Accept': 'application/json',
                                    'X-Requested-With': 'XMLHttpRequest'
                                }
                            });
                            const payload = await response.json();
                            this.conversations = payload.conversations || [];
                            this.currentConversation = payload.current || '';
                        } catch (error) {
                            this.conversations = [];
                        } finally {
                            this.historyLoading = false;
                        }
                    },

                    async resumeConversation(id) {
                        if (this.streaming) {
                            return;
                        }
                        this.errorMessage = '';
                        const csrfToken = document.querySelector('meta[name="csrf_token"]')?.content || '';
                        try {
                            const response = await fetch(config.resumeUrl.replace('__ID__', id), {
                                method: 'POST',
                                headers: {
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': csrfToken,
                                    'X-Requested-With': 'XMLHttpRequest'
                                },
                            });
                            if (!response.ok) {
                                throw new Error(@js(__('AI request failed.')));
                            }
                            const payload = await response.json();
                            this.messages = payload.messages || [];
                            this.setupProposal = null;
                            this.currentConversation = id;
                            this.historyOpen = false;
                            this.scrollToBottom();
                        } catch {
                            this.errorMessage = @js(__('AI request failed.'));
                        }
                    },

                    scrollToBottom() {
                        this.$nextTick(() => {
                            if (this.$refs.messagesBox) {
                                this.$refs.messagesBox.scrollTop = this.$refs.messagesBox.scrollHeight;
                            }
                        });
                    },

                    sendPrompt(text) {
                        if (this.streaming || !config.configured) {
                            return;
                        }
                        this.input = text;
                        this.submitForm();
                    },

                    async resetConversation() {
                        if (this.streaming) {
                            return;
                        }
                        this.messages = [];
                        this.setupProposal = null;
                        this.currentConversation = '';
                        this.errorMessage = '';
                        const csrfToken = document.querySelector('meta[name="csrf_token"]')?.content || '';
                        await fetch(config.resetUrl, {
                            method: 'POST',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrfToken,
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                        });
                    },

                    configAction(name) {
                        return config.setupActions[name] || name;
                    },

                    async reviewSetup(confirm) {
                        if (!this.setupProposal || this.streaming) {
                            return;
                        }

                        this.streaming = true;
                        this.errorMessage = '';
                        try {
                            const response = await fetch(config.setupReviewUrl, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'application/json',
                                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf_token"]')?.content || '',
                                },
                                body: JSON.stringify({ id: this.setupProposal.id, confirm }),
                            });
                            const result = await response.json();
                            if (response.status !== 429) {
                                this.setupProposal = null;
                            }
                            if (!response.ok) {
                                this.errorMessage = result.message || @js(__('AI request failed.'));
                                return;
                            }

                            this.messages.push({
                                role: 'user',
                                content: confirm ? @js(__('Confirm and save')) : @js(__('Cancel')),
                                tools: [],
                            }, {
                                role: 'assistant',
                                content: result.message,
                                tools: [],
                            });
                        } catch {
                            this.errorMessage = @js(__('AI request failed.'));
                        } finally {
                            this.streaming = false;
                            this.scrollToBottom();
                        }
                    },

                    async submitForm() {
                        const message = this.input.trim();
                        if (!message || this.streaming) {
                            return;
                        }

                        this.input = '';
                        this.setupProposal = null;
                        this.errorMessage = '';
                        this.streaming = true;

                        this.messages.push({
                            role: 'user',
                            content: message,
                            tools: []
                        });
                        const assistantIndex = this.messages.push({
                            role: 'assistant',
                            content: '',
                            tools: []
                        }) - 1;
                        this.scrollToBottom();

                        const responseFailureMessage = @js(__('AI assistant failed to respond. Please try again.'));
                        let failureMessage = responseFailureMessage;

                        try {
                            const csrfToken = document.querySelector('meta[name="csrf_token"]')?.content || '';
                            const response = await fetch(config.streamUrl, {
                                method: 'POST',
                                headers: {
                                    'Content-Type': 'application/json',
                                    'Accept': 'text/event-stream',
                                    'X-CSRF-TOKEN': csrfToken,
                                    'X-Requested-With': 'XMLHttpRequest',
                                },
                                body: JSON.stringify({
                                    message
                                }),
                            });

                            if (!response.ok) {
                                const payload = await response.json().catch(() => ({}));
                                if (payload.quota) {
                                    this.quota = payload.quota;
                                }
                                failureMessage = payload.message || @js(__('AI request failed.'));
                                throw new Error(failureMessage);
                            }

                            const reader = response.body.getReader();
                            const decoder = new TextDecoder();
                            let buffer = '';

                            while (true) {
                                const {
                                    done,
                                    value
                                } = await reader.read();
                                if (done) {
                                    break;
                                }

                                buffer += decoder.decode(value, {
                                    stream: true
                                });
                                const chunks = buffer.split('\n\n');
                                buffer = chunks.pop() || '';

                                for (const chunk of chunks) {
                                    const lines = chunk.split('\n');
                                    for (const line of lines) {
                                        if (!line.startsWith('data: ')) {
                                            continue;
                                        }
                                        const raw = line.slice(6).trim();
                                        if (!raw || raw === '[DONE]') {
                                            continue;
                                        }
                                        const event = JSON.parse(raw);
                                        if (event.type === 'delta') {
                                            this.messages[assistantIndex].content += event.delta || '';
                                            this.scrollToBottom();
                                        } else if (event.type === 'tool_call') {
                                            this.messages[assistantIndex].tools.push({
                                                name: event.tool_name,
                                                status: 'running'
                                            });
                                            this.scrollToBottom();
                                        } else if (event.type === 'tool_result') {
                                            const existing = [...this.messages[assistantIndex].tools].reverse().find((
                                                t) => t.name === event.tool_name && t.status === 'running');
                                            if (existing) {
                                                existing.status = event.successful ? 'done' : 'error';
                                            }
                                        } else if (event.type === 'setup_proposal') {
                                            this.setupProposal = event.proposal;
                                        } else if (event.type === 'done' && event.quota) {
                                            this.quota = event.quota;
                                        } else if (event.type === 'error') {
                                            this.errorMessage = event.message || responseFailureMessage;
                                        }
                                    }
                                }
                            }
                        } catch {
                            this.errorMessage = failureMessage;
                            if (!this.messages[assistantIndex].content) {
                                this.messages.pop();
                            }
                        } finally {
                            this.streaming = false;
                            this.scrollToBottom();
                        }
                    },
                };
            };
        </script>
    @endpush
</x-app-layout>
