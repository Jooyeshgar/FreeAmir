<section class="rounded-xl border border-base-300 p-4 lg:p-5">
    <h3 class="mb-3 text-base font-bold">{{ __('Ancillary Costs') }}</h3>
    @if ($invoice->ancillaryCosts->isNotEmpty())
        <div class="mt-4 min-w-0 overflow-x-auto">
            <table class="table table-xs md:table-sm lg:table-md w-full">
                <thead>
                    <tr>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Ancillary Cost Number') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Doc Number') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Cost Type') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Status') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Amount') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('VAT') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">{{ __('Total') }}</th>
                        <th class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ __('Action') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($invoice->ancillaryCosts as $ancillaryCost)
                        <tr class="hover:bg-base-300">
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">
                                <a class="link" href="{{ route('invoices.ancillary-costs.show', [$invoice, $ancillaryCost]) }}">
                                    {{ formatDocumentNumber($ancillaryCost->number) }}
                                </a>
                            </td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">
                                @if ($ancillaryCost->document_id)
                                    @can('documents.show')
                                        <a href="{{ route('documents.show', $ancillaryCost->document_id) }}">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 lg:h-5 lg:w-5 inline" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                                            </svg>
                                        </a>&nbsp;
                                        <a class="link" href="{{ route('documents.edit', $ancillaryCost->document_id) }}">
                                            {{ formatDocumentNumber($ancillaryCost->document?->number ?? $ancillaryCost->document_id) }}</a>
                                    @else
                                        <span class="text-gray-500">{{ formatDocumentNumber($ancillaryCost->document?->number ?? $ancillaryCost->document_id) }}</span>
                                    @endcan
                                @endif
                            </td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ $ancillaryCost->type?->label() ?? '—' }}</td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">{{ $ancillaryCost->status?->label() ?? '—' }}</td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">
                                {{ formatNumber((float) ($ancillaryCost->amount ?? 0) - (float) ($ancillaryCost->vat ?? 0)) }}
                            </td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">
                                {{ formatNumber((float) ($ancillaryCost->vat ?? 0)) }}</td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3 text-right">
                                {{ formatNumber((float) ($ancillaryCost->amount ?? 0)) }}</td>
                            <td class="px-2 py-2 md:px-3 lg:px-4 lg:py-3">
                                @php
                                    $ancillaryChangeStatusValidation = \App\Services\AncillaryCostService::getChangeStatusValidation(
                                        $ancillaryCost,
                                    );
                                    $ancillaryEditDeleteStatus = \App\Services\AncillaryCostService::getEditDeleteStatus(
                                        $ancillaryCost,
                                    );
                                @endphp

                                <div class="flex flex-wrap gap-2 items-center whitespace-nowrap">
                                    @can('ancillary-costs.approve')
                                        @if (($ancillaryChangeStatusValidation['allowed'] ?? false) && !$fiscalYearClosed)
                                            <form method="POST"
                                                action="{{ route('ancillary-costs.change-status', [$ancillaryCost, $ancillaryCost->status?->isApproved() ? 'unapprove' : 'approve']) }}"
                                                class="inline-block">
                                                @csrf
                                                <button type="submit" x-data="{}"
                                                    class="btn btn-xs {{ $ancillaryCost->status?->isApproved() ? 'btn-warning' : 'btn-success' }}">
                                                    {{ __($ancillaryCost->status?->isApproved() ? 'Unapprove' : 'Approve') }}
                                                </button>
                                            </form>
                                        @else
                                            <span class="tooltip"
                                                data-tip="{{ $ancillaryChangeStatusValidation['reason'] ?? '' }}">
                                                <button
                                                    class="btn btn-xs {{ $ancillaryCost->status?->isApproved() ? 'btn-warning' : 'btn-success' }} btn-disabled cursor-not-allowed" disabled title="{{ $ancillaryChangeStatusValidation['reason'] ?? '' }}">
                                                    {{ __($ancillaryCost->status?->isApproved() ? 'Unapprove' : 'Approve') }}
                                                </button>
                                            </span>
                                        @endif
                                    @endcan

                                    @can('ancillary-costs.show')
                                        <a href="{{ route('invoices.ancillary-costs.show', [$invoice, $ancillaryCost]) }}"
                                            class="btn btn-xs btn-info">
                                            {{ __('Show') }}
                                        </a>
                                    @endcan

                                    @php
                                        $editDeleteAllowed =
                                            ($ancillaryEditDeleteStatus['allowed'] ?? false) &&
                                            !$ancillaryCost->status?->isApproved() &&
                                            !$fiscalYearClosed;
                                        $editDeleteDisabledReason = $ancillaryCost->status?->isApproved()
                                            ? null
                                            : $ancillaryEditDeleteStatus['reason'] ?? null;
                                        $editTooltip = $fiscalYearClosed
                                            ? $fiscalYearClosedMessage
                                            : ($ancillaryCost->status?->isApproved()
                                            ? __('Unapprove the ancillary cost first to edit')
                                            : $ancillaryEditDeleteStatus['reason'] ?? '');
                                        $deleteTooltip = $fiscalYearClosed
                                            ? $fiscalYearClosedMessage
                                            : ($ancillaryCost->status?->isApproved()
                                            ? __('Unapprove the ancillary cost first to delete')
                                            : $ancillaryEditDeleteStatus['reason'] ?? '');
                                    @endphp

                                    @can('ancillary-costs.edit')
                                        @if ($editDeleteAllowed)
                                            <a href="{{ route('invoices.ancillary-costs.edit', [$invoice, $ancillaryCost]) }}"
                                                class="btn btn-xs btn-info">
                                                {{ __('Edit') }}
                                            </a>
                                        @else
                                            <span class="tooltip tooltip-right" data-tip="{{ $editTooltip }}">
                                                <button
                                                    class="btn btn-xs btn-info btn-disabled cursor-not-allowed" disabled title="{{ $editTooltip }}">
                                                    {{ __('Edit') }}
                                                </button>
                                            </span>
                                        @endif
                                    @endcan

                                    @can('ancillary-costs.delete')
                                        @if ($editDeleteAllowed)
                                            <form class="inline-block"
                                                action="{{ route('invoices.ancillary-costs.destroy', [$invoice, $ancillaryCost]) }}"
                                                method="POST">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-xs btn-error">
                                                    {{ __('Delete') }}
                                                </button>
                                            </form>
                                        @else
                                            <span class="tooltip tooltip-right" data-tip="{{ $deleteTooltip }}">
                                                <button
                                                    class="btn btn-xs btn-error btn-disabled cursor-not-allowed" disabled title="{{ $deleteTooltip }}">
                                                    {{ __('Delete') }}
                                                </button>
                                            </span>
                                        @endif
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @else
        <div class="alert bg-base-200">
            <span>{{ __('No ancillary costs are attached to this invoice.') }}</span>
        </div>
    @endif
    @can('ancillary-costs.create')
        <div class="flex mt-2">
            @if ($canCreateAncillaryCost && !$fiscalYearClosed)
                <a href="{{ route('invoices.ancillary-costs.create', $invoice) }}"
                    class="btn btn-sm lg:btn-md btn-primary">
                    {{ __('Create Ancillary Cost') }}
                </a>
            @else
                <span class="tooltip"
                    data-tip="{{ $fiscalYearClosed ? $fiscalYearClosedMessage : __('Cannot add new ancillary cost for approved invoice because of COGS calculations.') }}">
                    <button
                        class="btn btn-sm lg:btn-md btn-primary btn-disabled cursor-not-allowed">{{ __('Create Ancillary Cost') }}</button>
                </span>
            @endif
        </div>
    @endcan
</section>
