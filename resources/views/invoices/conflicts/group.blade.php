<x-app-layout :title="__('Conflicts')">
    <x-show-message-bags />

    @php $fiscalYearClosed = $invoice->fiscalYear?->isClosed() ?? false; @endphp
    @if ($fiscalYearClosed)
        <div class="alert alert-warning mb-4">
            <span>{{ __('This fiscal year is already closed.') }} {{ __('Invoice and settlement operations are read-only.') }}</span>
        </div>
    @endif

    <div class="card bg-base-100 shadow-xl">
        <div class="card-body">
            <x-show-messages type="warning" message="{{ __('conflict_notice') }}" />
            @if ($sentToMoadian)
                <x-show-messages type="warning" message="{{ __('This invoice has been sent to Moadian. Resolving its conflicts deactivates invoices and may leave Amir inconsistent with the Moadian submission.') }}" />
            @endif

            @include('invoices.conflicts.header', ['invoice' => $invoice])

            @foreach ($conflicts as $type => $conflict)
                @if ($conflict->isEmpty())
                    @continue
                @endif

                @include('invoices.conflicts.table', [
                    'conflicts' => $conflict,
                    'invoice' => $invoice,
                    'type' => $type,
                ])

                @if ($conflict->hasPages())
                    <div class="px-4 py-2 text-center">
                        <tr>
                            <td colspan="8" class="text-center py-4">
                                <a href="{{ route('invoices.conflicts.more', [
                                    'invoice' => $invoice,
                                    'type' => $type,
                                ]) }}"
                                    class="btn btn-sm btn-primary">
                                    {{ __('Show All ' . ucfirst($type)) }} ({{ $conflict->total() }})
                                </a>
                            </td>
                        </tr>
                    </div>
                @endif
            @endforeach

            @if ($allowedToResolve)
                <div class="px-4 py-2 text-left">
                    <form method="POST" action="{{ route('invoices.group-action', $invoice) }}"
                        @if ($sentToMoadian) onsubmit="return confirm(@js(__('This invoice has been sent to Moadian. Are you sure you want to resolve its conflicts?')))" @endif>
                        @csrf
                        @if ($sentToMoadian)
                            <input type="hidden" name="confirm_moadian" value="1">
                        @endif
                        <button type="submit" class="btn btn-primary {{ $fiscalYearClosed ? 'btn-disabled cursor-not-allowed' : '' }}"
                            @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : '' }}">{{ $invoice->status->isApprovedOrSettled() ? __('Resolve conflicts and deactivate invoice') : __('Delete All Documents') }}</button>
                    </form>
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
