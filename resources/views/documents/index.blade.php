<x-app-layout :title="__('Documents')">
    <x-show-message-bags />

    {{-- Page Header --}}
    <div class="flex flex-col items-start justify-between gap-4 px-1 pb-5 md:flex-row md:items-center">
        <div class="min-w-48">
            <div class="flex items-center gap-2">
                <h1 class="text-xl font-bold text-base-content">{{ __('Documents') }}</h1>
                <x-user-guide-link source="accounting/document-list/accounting-documents.md" />
            </div>
            <p class="text-sm text-base-content/50 mt-0.5">{{ __('Manage your accounting documents') }}</p>
        </div>

        <div class="flex w-full flex-wrap items-center justify-start gap-2 md:w-auto">
            @if ($fiscalYearClosed)
                <button type="button" class="btn btn-primary btn-sm btn-disabled" disabled title="{{ __('This fiscal year is already closed.') }}">{{ __('Create Document') }}</button>
            @else
                <a href="{{ route('documents.create') }}" class="btn btn-primary btn-sm">{{ __('Create Document') }}</a>
            @endif
            @can('documents.approve')
                <form action="{{ route('documents.approve-all') }}" method="POST" class="inline-block" id="approve-all-form">
                    @csrf
                    <button type="submit" class="btn btn-success btn-sm" @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Approve All') }}">
                        {{ __('Approve All') }}
                    </button>
                </form>
            @endcan
            @can('documents.export')
                <a href="{{ route('documents.export') }}" class="btn btn-secondary btn-sm gap-1.5">{{ __('Receive Report') }}</a>
            @endcan
            @can('documents.import')
                @if ($fiscalYearClosed)
                    <button type="button" class="btn btn-accent btn-sm gap-1.5 btn-disabled" disabled title="{{ __('This fiscal year is already closed.') }}">{{ __('Import CSV') }}</button>
                @else
                    <a href="{{ route('documents.import') }}" class="btn btn-accent btn-sm gap-1.5">{{ __('Import CSV') }}</a>
                @endif
            @endcan
        </div>
    </div>

    @php $status = request('status') ?? 'all'; @endphp

    <div class="card bg-base-100 shadow-xl">
        <div class="card-body p-0">
            {{-- Card Header: title + filters --}}
            <div class="flex flex-col items-stretch justify-between gap-3 border-b border-base-200 px-4 py-4 md:px-5 lg:flex-row lg:items-center">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="text-base font-bold text-base-content">
                        @switch($status)
                            @case('approved')
                                {{ __('Approved Documents') }}
                                @break
                            @case('unapproved')
                                {{ __('Unapproved Documents') }}
                                @break
                            @default
                                {{ __('Document List') }}
                        @endswitch
                    </h2>
                    <span class="badge badge-ghost">
                        {{ localizeNumber($documents->total()) }} {{ __('records') }}
                    </span>
                    <a href="{{ route('documents.index', array_merge(request()->except('page'), ['status' => 'approved'])) }}"
                        class="badge {{ $status === 'approved' ? 'badge-success badge-outline' : 'badge-ghost' }}">
                        {{ __('Approved') }}: {{ localizeNumber($approvedDocumentsNumber) }}
                    </a>
                    <a href="{{ route('documents.index', array_merge(request()->except('page'), ['status' => 'unapproved'])) }}"
                        class="badge {{ $status === 'unapproved' ? 'badge-error badge-outline' : 'badge-ghost' }}">
                        {{ __('Not approved') }}: {{ localizeNumber($unapprovedDocumentsNumber) }}
                    </a>
                </div>

                <form action="{{ route('documents.index') }}" method="GET" class="grid grid-cols-2 items-center gap-2 md:grid-cols-4 lg:flex lg:flex-wrap">
                    <div class="relative min-w-0 [&_.input]:input-sm lg:w-32">
                        <x-input type="text" name="number" value="{{ request('number') }}" placeholder="{{ __('Doc Number') }}" />
                    </div>

                    <div class="min-w-0 [&_.input]:input-sm lg:w-36">
                        <x-date-picker name="date" placeholder="{{ __('date') }}" value="{{ request('date') }}" class="datePicker" />
                    </div>

                    <div class="relative col-span-2 min-w-0 [&_.input]:input-sm md:col-span-1 lg:w-72">
                        <x-input type="text" name="text" value="{{ request('text') }}" placeholder="{{ __('Search by document title or transaction description') }}" />
                    </div>

                    <select name="status" class="select select-sm w-full lg:w-30" onchange="this.form.submit()">
                        <option value="all" @selected($status === 'all')>{{ __('All Documents') }}</option>
                        <option value="approved" @selected($status === 'approved')>{{ __('Approved') }}</option>
                        <option value="unapproved" @selected($status === 'unapproved')>{{ __('Not approved') }}</option>
                    </select>

                    <div>
                        <button type="submit" class="btn btn-sm btn-neutral">{{ __('Search') }}</button>
                    </div>
                </form>
            </div>

            {{-- Table --}}
            @if ($documents->count())
            <div class="overflow-x-auto lg:overflow-x-hidden">
            <table class="table min-w-[72rem] w-full">
                <thead>
                    <tr>
                        <th class="p-2 w-12">{{ __('Doc Number') }}</th>
                        <th class="p-2">{{ __('Title') }}</th>
                        <th class="p-2 w-40">{{ __('Date') }}</th>
                        <th class="p-2 w-40">{{ __('Relation') }}</th>
                        <th class="p-2 w-40">{{ __('Approve date') }}</th>
                        <th class="p-2 w-40">{{ __('Approved By') }}</th>
                        <th class="p-2 w-60">{{ __('Action') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($documents as $document)
                        @php
                            $isBalance = $document->transactions->sum('value') !== 0.0;
                        @endphp
                        <tr class="{{ $isBalance ? 'text-red-500' : ($document->approved_at ? '' : 'text-gray-500') }}"
                            title="{{ $isBalance ? formatNumber($document->transactions->sum('value')) : '' }}" >
                            <td class="p-2">
                                <a href="{{ route('documents.show', $document->id) }}">
                                    {{ formatDocumentNumber($document->number) }}
                                </a>
                            </td>

                            <td class="p-2">
                                {{ $document->title ?? $document->transactions->first()?->desc . ' ...' }}
                            </td>

                            <td class="p-2">
                                {{ formatDate($document->date) }}
                            </td>

                            <td class="p-2">
                                @php
                                    $documentableRoute = match (true) {
                                        $document->documentable instanceof \App\Models\Invoice => [
                                            'name' => 'invoices.show',
                                            'params' => $document->documentable,
                                        ],
                                        $document->documentable instanceof \App\Models\InventoryAdjustment && auth()->user()->canAny(['invoices.inventory-adjustments.show', 'invoices.inventory-adjustments.*', 'invoices.*']) => [
                                            'name' => 'invoices.inventory-adjustments.show',
                                            'label' => __('Inventory Adjustment'),
                                            'params' => $document->documentable,
                                        ],
                                        $document->documentable instanceof \App\Models\AncillaryCost => [
                                            'name' => 'invoices.ancillary-costs.show',
                                            'params' => [$document->documentable->invoice_id ?? $document->documentable->invoice?->id, $document->documentable],
                                        ],
                                        default => null,
                                    };
                                @endphp
                                @if ($document->documentable && $documentableRoute)
                                    <a href="{{ route($documentableRoute['name'], $documentableRoute['params']) }}" class="link link-hover">
                                        {{ $documentableRoute['label'] ?? __(class_basename($document->documentable_type)) }} {{ localizeNumber($document->documentable->number ?? $document->documentable->id) }}
                                    </a>
                                @endif
                            </td>
                            <td class="p-2">{{ formatDate($document->approved_at) }}</td>
                            <td class="p-2">{{ $document->approver?->name }}</td>
                            <td class="p-2">
                                <div class="flex flex-nowrap gap-2">
                                    <a href="{{ route('documents.show', $document->id) }}" class="btn btn-sm btn-info btn-square" title="{{ __('View') }}">
                                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                        </svg>
                                    </a>
                                    @if ($fiscalYearClosed || $document->documentable)
                                        <span class="lg:tooltip lg:tooltip-right"
                                            data-tip="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Cannot edit this document because it is linked to') . ' ' . __(class_basename($document->documentable_type)) . '.' }}">
                                            <button class="btn btn-sm btn-info btn-square btn-disabled cursor-not-allowed" disabled
                                                title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Cannot edit this document because it is linked to another record.') }}">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                </svg>
                                            </button>
                                        </span>
                                    @else
                                        <a href="{{ route('documents.edit', $document->id) }}" class="btn btn-sm btn-warning btn-square" title="{{ __('Edit') }}">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                            </svg>
                                        </a>
                                    @endif

                                    @if ($fiscalYearClosed || ($document->documentable && ! $document->isChequeDocument()))
                                        <span class="lg:tooltip lg:tooltip-right" data-tip="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Cannot change status of this document because it created automatically.') }}">
                                            <button class="btn btn-sm btn-error btn-square btn-disabled cursor-not-allowed"
                                                title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Cannot change status of this document because it created automatically.') }}">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                </svg>
                                            </button>
                                        </span>
                                    @else
                                        <form action="{{ route('documents.change-status', $document->id) }}" method="POST" class="inline-block">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-square {{ $document->approved_at ? 'btn-error' : 'btn-success' }}"
                                                title="{{ $document->approved_at ? __('Unapprove') : __('Approve') }}">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                                </svg>
                                            </button>
                                        </form>
                                    @endif

                                    @if ($fiscalYearClosed)
                                        <button type="button" class="btn btn-sm btn-success btn-square btn-disabled cursor-not-allowed" disabled
                                            title="{{ __('This fiscal year is already closed.') }}">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24">
                                                <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 002 2v8a2 2 0 002 2z" />
                                            </svg>
                                        </button>
                                    @else
                                        <form action="{{ route('documents.duplicate', $document->id) }}" method="POST" class="inline-block">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-success btn-square" title="{{ __('Duplicate') }}">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                                                </svg>
                                            </button>
                                        </form>
                                    @endif

                                    @if ($fiscalYearClosed || $document->documentable)
                                        <span class="lg:tooltip lg:tooltip-right"
                                            data-tip="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Cannot delete this document because it is linked to') . ' ' . __(class_basename($document->documentable_type)) . '.' }}">
                                            <button class="btn btn-sm btn-error btn-square btn-disabled cursor-not-allowed" disabled
                                                title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Cannot delete this document because it is linked to another record.') }}">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                </svg>
                                            </button>
                                        </span>
                                    @elseif (!$document->approved_at)
                                        <form action="{{ route('documents.destroy', $document) }}" method="POST" class="inline-block delete-form">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-error btn-square" title="{{ __('Delete') }}">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                </svg>
                                            </button>
                                        </form>
                                    @else
                                        <span class="lg:tooltip lg:tooltip-right"
                                            data-tip="{{ __('Cannot delete this document because it is approved') . ' ' . __(class_basename($document->documentable_type)) . '.' }}">
                                            <button class="btn btn-sm btn-error btn-square btn-disabled cursor-not-allowed" disabled
                                                title="{{ __('Cannot delete this document because it is approved.') }}">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                </svg>
                                            </button>
                                        </span>
                                    @endif

                                </div>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
            @else
                @php
                    $hasDocumentFilters = ($status ?? 'all') !== 'all'
                        || request()->filled('number')
                        || request()->filled('date')
                        || request()->filled('text');
                @endphp
                <div class="p-4 sm:p-5">
                    <x-empty-state
                        :filtered="$hasDocumentFilters"
                        :filtered-title="__('No documents found.')"
                        :reset-url="route('documents.index')"
                        :title="__('No accounting documents yet')"
                        :description="__('Accounting documents record your balanced debit and credit entries. Documents are also generated automatically when you approve invoices.')"
                        :tip="__('Until you approve a document, you can edit or delete it at any time without worry.')"
                    >
                        <x-slot:icon>
                            <svg xmlns="http://www.w3.org/2000/svg" class="size-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.6" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" d="M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m0 12.75h7.5m-7.5 3H12M10.5 2.25H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z" />
                            </svg>
                        </x-slot:icon>
                        @if (auth()->user()?->can('invoices.create') || auth()->user()?->can('invoices.*'))
                            <x-slot:actions>
                                <x-closed-year-action-link :fiscal-year-closed="$fiscalYearClosed" href="{{ route('invoices.create', ['invoice_type' => 'sell']) }}" class="btn btn-outline btn-sm">
                                    {{ __('Create sell invoice') }}
                                </x-closed-year-action-link>
                            </x-slot:actions>
                        @endif
                    </x-empty-state>
                </div>
            @endif

            {{-- Pagination --}}
            @if ($documents->hasPages())
                <div class="overflow-x-auto border-t border-base-200 px-5 py-4">
                    {{ $documents->withQueryString()->links() }}
                </div>
            @endif
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const deleteForms = document.querySelectorAll('.delete-form');

            deleteForms.forEach(form => {
                form.addEventListener('submit', function(e) {
                    e.preventDefault();

                    if (confirm('{{ __('Are you sure you want to delete this document?') }}')) {
                        this.submit();
                    }
                });
            });

            const approveAllForm = document.getElementById('approve-all-form');
            if (approveAllForm) {
                approveAllForm.addEventListener('submit', function(e) {
                    e.preventDefault();

                    if (confirm('{{ __('Are you sure you want to approve all unapproved documents?') }}')) {
                        this.submit();
                    }
                });
            }
        });
    </script>
</x-app-layout>
