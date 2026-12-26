@php
    $closedReason = $fiscalYearClosed ? __('This fiscal year is already closed.') : null;
    $linkedReason = fn (string $message): ?string => $closedReason
        ?? ($document->documentable ? $message . ' ' . __(class_basename($document->documentable_type)) . '.' : null);

    $editDisabledReason = $linkedReason(__('Cannot edit this document because it is linked to'));
    $deleteDisabledReason = $linkedReason(__('Cannot delete this document because it is linked to'));
    $statusDisabledReason = $document->isChequeDocument() ? $closedReason : $linkedReason(__('Cannot change status of this document because it is linked to'));
    $isApproved = (bool) $document->approved_at;
@endphp

<x-action-bar :back-url="route('documents.index', request()->query())">
    <x-slot:menu>
        @can('documents.transfer')
            @if ($fiscalYears->isNotEmpty() && ! $document->documentable_type)
                <x-action-menu-item :disabled-reason="$closedReason"
                    onclick="document.getElementById('doc-transfer-modal').showModal()">{{ __('Transfer to another Fiscal Year') }}</x-action-menu-item>
            @endif
        @endcan
        @if ($isApproved || $statusDisabledReason)
            <x-action-menu-item :disabled-reason="$statusDisabledReason"
                :action="route('documents.change-status', $document)">{{ $isApproved ? __('Unapprove') : __('Approve') }}</x-action-menu-item>
        @endif
        <x-action-menu-item danger :disabled-reason="$deleteDisabledReason" :action="route('documents.destroy', $document)" method="DELETE"
            :confirm="__('Are you sure you want to delete this document?')">{{ __('Delete') }}</x-action-menu-item>
    </x-slot:menu>

    <a href="{{ route('documents.print', $document) }}" class="btn btn-sm lg:btn-md btn-outline" target="_blank" rel="noopener">{{ __('Print PDF') }}</a>

    @if ($editDisabledReason)
        <span class="tooltip" data-tip="{{ $editDisabledReason }}">
            <button type="button" disabled class="btn btn-sm lg:btn-md btn-disabled cursor-not-allowed">{{ __('Edit') }}</button>
        </span>
    @else
        <a href="{{ route('documents.edit', $document) }}" class="btn btn-sm lg:btn-md btn-outline">{{ __('Edit') }}</a>
    @endif

    @if (! $isApproved && ! $statusDisabledReason)
        <form action="{{ route('documents.change-status', $document) }}" method="POST">
            @csrf
            <button type="submit" class="btn btn-sm lg:btn-md btn-primary">{{ __('Approve') }}</button>
        </form>
    @endif
</x-action-bar>
