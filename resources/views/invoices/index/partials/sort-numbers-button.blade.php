@php
    $fiscalYearClosed = $fiscalYearClosed ?? (\App\Models\FiscalYear::find(getActiveFiscalYear())?->isClosed() ?? false);
    $fiscalYearClosedMessage = __('This fiscal year is already closed.');
@endphp
@canany(['invoices.sort-numbers', 'invoices.*'])
    @if ($fiscalYearClosed)
        <span class="tooltip" data-tip="{{ $fiscalYearClosedMessage }}" tabindex="0" aria-label="{{ $fiscalYearClosedMessage }}">
            <button type="button" class="btn btn-secondary btn-disabled cursor-not-allowed" disabled>{{ __('Sort invoice numbers') }}</button>
        </span>
    @else
        <div class="inline-block"
            data-preview-url="{{ route('invoices.sort-numbers.preview', ['fiscal_year_id' => getActiveFiscalYear()]) }}"
            data-request-failed-message="{{ __('Request failed.') }}"
            x-data="{
            loading: false,
            error: '',
            groups: [],
            selectedGroups: [],
            requestId: 0,
            async openPreview() {
                const currentRequest = ++this.requestId;
                this.loading = true;
                this.error = '';
                this.groups = [];
                this.selectedGroups = [];
                this.$refs.sortNumbersModal.showModal();
                try {
                    const response = await fetch(this.$root.dataset.previewUrl, {
                        headers: { 'Accept': 'application/json' },
                    });
                    const data = await response.json().catch(() => null);
                    if (currentRequest !== this.requestId) return;
                    if (!response.ok) {
                        this.error = data?.errors?.fiscal_year?.[0] || data?.message || this.$root.dataset.requestFailedMessage;
                        return;
                    }
                    this.groups = Array.isArray(data?.groups) ? data.groups : [];
                } catch {
                    if (currentRequest === this.requestId) {
                        this.error = this.$root.dataset.requestFailedMessage;
                    }
                } finally {
                    if (currentRequest === this.requestId) {
                        this.loading = false;
                    }
                }
            },
            closePreview() {
                this.requestId++;
                this.$refs.sortNumbersModal.close();
            }
        }">
            <button class="btn btn-secondary" type="button" @click="openPreview()">
                {{ __('Sort invoice numbers') }}
            </button>
            <dialog x-ref="sortNumbersModal" class="modal" aria-labelledby="sort-numbers-modal-title" @close="requestId++">
                <div class="modal-box max-w-2xl text-start">
                    <h3 id="sort-numbers-modal-title" class="text-lg font-bold">{{ __('Sort invoice numbers') }}</h3>
                    <p class="mt-1 text-sm font-medium">
                        {{ config('active-company-name') }} · {{ __('Fiscal Year') }} {{ localizeNumber(config('active-company-fiscal-year')) }}
                    </p>
                    <p class="mt-3 text-sm text-base-content/80">
                        {{ __('Select the invoice groups to sort in the active fiscal year. Existing printed invoice numbers in the selected groups may change.') }}
                    </p>
                    <p class="mt-2 text-sm text-base-content/80">
                        {{ __('Invoices sent to Moadian will keep their existing numbers.') }}
                    </p>

                    <div x-show="loading" class="mt-4 flex items-center gap-2 text-sm text-base-content/70">
                        <span class="loading loading-spinner loading-sm"></span>
                        <span>{{ __('Loading...') }}</span>
                    </div>

                    <div x-show="!loading && error" x-cloak class="alert alert-error mt-4 text-sm" role="alert" x-text="error"></div>

                    <form method="POST" action="{{ route('invoices.sort-numbers') }}">
                        @csrf
                        <div x-show="!loading && !error" x-cloak class="mt-4 overflow-x-auto">
                            <table class="table table-zebra table-sm w-full">
                                <thead>
                                    <tr>
                                        <th>{{ __('Group') }}</th>
                                        <th>{{ __('From number') }}</th>
                                        <th>{{ __('To number') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="group in groups" :key="group.key">
                                        <tr>
                                            <td>
                                                <input type="hidden" :name="'preview_tokens[' + group.key + ']'" :value="group.token" :disabled="!selectedGroups.includes(group.key)">
                                                <label class="flex items-center gap-2">
                                                    <input type="checkbox" name="groups[]" class="checkbox checkbox-sm shrink-0" :value="group.key" x-model="selectedGroups" :disabled="group.count === 0 || !group.token">
                                                    <span x-text="group.label"></span>
                                                </label>
                                                <p x-show="group.error" x-text="group.error" class="mt-1 whitespace-normal text-error"></p>
                                            </td>
                                            <td x-text="group.from_formatted"></td>
                                            <td x-text="group.to_formatted"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <div class="modal-action">
                            <button type="button" class="btn" @click="closePreview()">{{ __('cancel') }}</button>
                            <button type="submit" class="btn btn-secondary" :disabled="loading || Boolean(error) || selectedGroups.length === 0">
                                {{ __('Confirm') }}
                            </button>
                        </div>
                    </form>
                </div>
                <form method="dialog" class="modal-backdrop">
                    <button aria-label="{{ __('Close') }}"></button>
                </form>
            </dialog>
        </div>
    @endif
@endcanany
