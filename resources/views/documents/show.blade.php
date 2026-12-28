@php
    $sumCredit = $document->transactions->where('value', '>', 0)->sum('value');
    $sumDebit = $document->transactions->where('value', '<', 0)->reduce(fn($carry, $transaction) => $carry + abs($transaction->value), 0);
    $documentFiles = $document->documentFiles ?? collect();
    $canTransfer = auth()->user()->can('documents.transfer') && $fiscalYears->isNotEmpty() && ! $document->documentable_type && ! $fiscalYearClosed;
@endphp

<x-app-layout :title="__('Document') . ' #' . formatDocumentNumber($document->number)">
    <div class="card bg-base-100 shadow-xl">
        <div
            class="card-header bg-gradient-to-r from-blue-50 to-indigo-50 dark:text-white dark:from-gray-800 dark:to-gray-700 px-6 py-4 rounded-t-2xl border-b-2 border-primary/20">
            <div>
                <h2 class="text-2xl font-bold text-gray-800 dark:text-white">
                    {{ __('Document') }} #{{ formatDocumentNumber($document->number) }}
                    @if ($document->title)
                        - {{ $document->title }}
                    @endif
                    <x-user-guide-link source="accounting/document-list/accounting-documents.md" />
                </h2>
                <p class="mt-1 md:float-end">
                    {{ __('Issued on :date', ['date' => $document->date ? formatDate($document->date) : __('Unknown')]) }}
                </p>
            </div>
            <div class="flex flex-wrap gap-2 mt-2 whitespace-nowrap">
                <span class="badge badge-sm md:badge-md lg:badge-lg badge-primary gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M7 7h.01M7 3h10a2 2 0 012 2v4a2 2 0 01-.586 1.414l-7 7a2 2 0 01-2.828 0l-4.586-4.586A2 2 0 014 12V5a2 2 0 012-2z" />
                    </svg>
                    {{ __('Accounting Document') }}
                </span>
                @php
                    $documentableRoute = match (true) {
                        $document->documentable instanceof \App\Models\Invoice => [
                            'name' => 'invoices.show',
                            'params' => [$document->documentable->invoice_type->valueName(), $document->documentable],
                        ],
                        $document->documentable instanceof \App\Models\InventoryAdjustment && auth()->user()->can('inventory_adjustment.*') => [
                            'name' => 'inventory_adjustment.show',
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
                    <span class="badge badge-sm md:badge-md lg:badge-lg badge-info gap-2">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m2 8H7a2 2 0 01-2-2V6a2 2 0 012-2h7l5 5v9a2 2 0 01-2 2z" />
                        </svg>
                        <a href="{{ route($documentableRoute['name'], $documentableRoute['params']) }}" class="link link-hover">
                            {{ $documentableRoute['label'] ?? __(class_basename($document->documentable_type)) }}
                        </a>
                    </span>
                @endif
                <span class="badge badge-sm md:badge-md lg:badge-lg {{ $document->approved_at ? 'badge-outline' : 'badge-warning' }} gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                    </svg>
                    {{ $document->approved_at ? __('Approved') : __('unapproved') }}
                </span>
            </div>
        </div>

        <div class="card-body space-y-8">
            <x-show-message-bags />

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                <div
                    class="stats shadow bg-gradient-to-br from-blue-50 to-blue-100 border border-blue-200/60 dark:from-slate-800 dark:to-sky-950/40 dark:border-sky-500/20 dark:shadow-none dark:ring-1 dark:ring-white/5">
                    <div class="stat">
                        <div class="stat-title text-blue-500 dark:text-sky-300">{{ __('Total Debit') }}
                            ({{ config('amir.currency') ?? __('Rial') }})</div>
                        <div class="stat-value text-blue-600 dark:text-sky-200 text-3xl">{{ formatNumber($sumDebit) }}</div>
                        <div class="stat-desc text-blue-400 dark:text-sky-400/80">{{ __('Total debit in document') }}</div>
                    </div>
                </div>

                <div
                    class="stats shadow bg-gradient-to-br from-emerald-50 to-emerald-100 border border-emerald-200/60 dark:from-slate-800 dark:to-emerald-950/40 dark:border-emerald-500/20 dark:shadow-none dark:ring-1 dark:ring-white/5">
                    <div class="stat">
                        <div class="stat-title text-emerald-500 dark:text-emerald-300">{{ __('Total Credit') }}
                            ({{ config('amir.currency') ?? __('Rial') }})</div>
                        <div class="stat-value text-emerald-600 dark:text-emerald-200 text-3xl">{{ formatNumber($sumCredit) }}</div>
                        <div class="stat-desc text-emerald-400 dark:text-emerald-400/80">{{ __('Total credit in document') }}</div>
                    </div>
                </div>

                <div
                    class="stats shadow bg-gradient-to-br from-indigo-50 to-indigo-100 border border-indigo-200/60 dark:from-slate-800 dark:to-indigo-950/40 dark:border-indigo-500/20 dark:shadow-none dark:ring-1 dark:ring-white/5">
                    <div class="stat">
                        <div class="stat-title text-indigo-500 dark:text-indigo-300">{{ __('Transactions') }}</div>
                        <div class="stat-value text-indigo-600 dark:text-indigo-200 text-3xl">
                            {{ formatNumber($document->transactions->count()) }}</div>
                        <div class="stat-desc text-indigo-400 dark:text-indigo-400/80">{{ __('Entries in this document') }}</div>
                    </div>
                </div>
            </div>

            <div>
                <div class="divider text-lg font-semibold">{{ __('Transactions') }}</div>
                <div class="overflow-x-auto">
                    <table class="table w-full">
                        <thead>
                            <tr>
                                @if ($canTransfer)
                                    <th class="px-4 py-3"></th>
                                @endif
                                <th class="px-4 py-3">#</th>
                                <th class="px-4 py-3 text-right">{{ __('Code') }}</th>
                                <th class="px-4 py-3 text-right">{{ __('Account') }}</th>
                                <th class="px-4 py-3 text-right">{{ __('Description') }}</th>
                                <th class="px-4 py-3 text-right">{{ __('Debit') }}</th>
                                <th class="px-4 py-3 text-right">{{ __('Credit') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($document->transactions as $index => $transaction)
                                <tr class="hover:bg-base-300">
                                    @if ($canTransfer)
                                        <td class="px-4 py-3"><input type="checkbox" name="transaction_ids[]" value="{{ $transaction->id }}" form="document-transfer-form" class="transaction-checkbox checkbox checkbox-sm" aria-label="{{ __('Select entry :number', ['number' => localizeNumber($index + 1)]) }}" @checked(in_array($transaction->id, old('transaction_ids', [])))></td>
                                    @endif
                                    <td class="px-4 py-3">{{ localizeNumber($index + 1) }}</td>
                                    <td class="px-4 py-3">
                                        <a href="{{ route('transactions.index', ['subject_id' => $transaction->subject_id]) }}" class="link link-hover"
                                            title="{{ $transaction->subject?->fullname() }}">
                                            {{ $transaction->subject?->formattedCode() ?? '—' }}
                                        </a>
                                    </td>
                                    <td class="px-4 py-3">
                                        {{ $transaction->subject?->name ?? '—' }}
                                    </td>
                                    <td class="px-4 py-3 max-w-xs truncate" title="{{ $transaction->desc ?? '—' }}">{{ \Illuminate\Support\Str::limit($transaction->desc ?? '—', 50) }}</td>
                                    <td class="px-4 py-3 text-right">
                                        {{ $transaction->value < 0 ? formatNumber(abs($transaction->value)) : formatNumber(0) }}
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        {{ $transaction->value > 0 ? formatNumber($transaction->value) : formatNumber(0) }}
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ $canTransfer ? 7 : 6 }}" class="px-4 py-6 text-center text-gray-500 dark:text-slate-400">
                                        {{ __('There are no transactions in this document yet.') }}
                                    </td>
                                </tr>
                            @endforelse
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="{{ $canTransfer ? 4 : 3 }}" class="px-4 py-3 text-right text-sm text-gray-600 dark:text-slate-300">
                                    {{ __('Total entries: :count', ['count' => localizeNumber($document->transactions->count())]) }}
                                </td>
                                <td class="px-4 py-3 text-right text-sm text-gray-600 dark:text-slate-300">
                                    {{ __('Total Document:') }}
                                </td>
                                <td class="px-4 py-3 text-right text-sm text-gray-600 dark:text-slate-300">
                                    {{ formatNumber($sumDebit) }}
                                </td>
                                <td class="px-4 py-3 text-right text-sm text-gray-600 dark:text-slate-300">
                                    {{ formatNumber($sumCredit) }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            @if ($document->invoice)
                <div>
                    <div class="divider text-lg font-semibold">{{ __('Invoice') }}</div>
                    <div class="overflow-x-auto">
                        <table class="table w-full">
                            <thead>
                                <tr>
                                    <th class="px-4 py-3">{{ __('Invoice Number') }}</th>
                                    <th class="px-4 py-3">{{ __('Title') }}</th>
                                    <th class="px-4 py-3">{{ __('Type') }}</th>
                                    <th class="px-4 py-3">{{ __('Status') }}</th>
                                    <th class="px-4 py-3">{{ __('Date') }}</th>
                                    <th class="px-4 py-3 text-right">{{ __('Grand total') }}</th>
                                    <th class="px-4 py-3 text-center">{{ __('Action') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr class="hover:bg-base-300">
                                    <td class="px-4 py-3 font-semibold">
                                        <a href="{{ route('invoices.show', [$document->invoice->invoice_type->valueName(), $document->invoice]) }}" class="link link-hover">
                                            {{ formatDocumentNumber($document->invoice->number ?? $document->invoice->id) }}
                                        </a>
                                    </td>
                                    <td class="px-4 py-3">{{ $document->invoice->title ?? '—' }}</td>
                                    <td class="px-4 py-3">{{ $document->invoice->invoice_type?->label() ?? '—' }}</td>
                                    <td class="px-4 py-3">
                                        <span class="badge {{ $document->invoice->status?->isApproved() ? 'badge-success' : 'badge-ghost' }}">
                                            {{ $document->invoice->status?->label() ?? '—' }}
                                        </span>
                                    </td>
                                    <td class="px-4 py-3">
                                        {{ $document->invoice->date ? formatDate($document->invoice->date) : '—' }}
                                    </td>
                                    <td class="px-4 py-3 text-right">
                                        {{ formatNumber(($document->invoice->amount ?? 0) - ($document->invoice->subtraction ?? 0)) }}
                                    </td>
                                    <td class="px-4 py-3 text-center">
                                        <a href="{{ route('invoices.show', [$document->invoice->invoice_type->valueName(), $document->invoice]) }}" class="btn btn-sm btn-info">{{ __('Show') }}</a>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            @endif

            <div>
                <div class="divider text-lg font-semibold">{{ __('Document Files') }}</div>
                @if ($documentFiles->isNotEmpty())
                    <div class="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-6 gap-4">
                        @foreach ($documentFiles as $documentFile)
                            <div class="card bg-base-100 border border-gray-200 hover:shadow-md transition-shadow dark:border-slate-700 dark:shadow-none dark:ring-1 dark:ring-white/5">
                                <figure class="px-4 pt-4">
                                    <a href="{{ route('documents.files.view', [$document, $documentFile]) }}"
                                        class="block w-full h-48 overflow-hidden rounded-lg bg-gray-100 dark:bg-slate-800">
                                        @php
                                            $extension = strtolower(pathinfo($documentFile->path ?? '', PATHINFO_EXTENSION));
                                            $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'];
                                        @endphp
                                        @if (in_array($extension, $imageExtensions))
                                            <img src="{{ route('documents.files.view', [$document, $documentFile]) }}" alt="{{ $documentFile->title }}"
                                                class="w-full h-full object-cover">
                                        @else
                                            <div class="w-full h-full flex items-center justify-center bg-gradient-to-br from-gray-100 to-gray-200 dark:from-slate-800 dark:to-slate-900">
                                                @if ($extension === 'pdf')
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-20 w-20 text-red-500" fill="currentColor" viewBox="0 0 24 24">
                                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6z" />
                                                        <path
                                                            d="M14 2v6h6M9.5 11.5a1.5 1.5 0 1 1 0 3h-1v2h-1v-5h2zm0 2a.5.5 0 1 0 0-1h-1v1h1zm3.5-2h1.5a1 1 0 0 1 0 2H13v1h1.5a1 1 0 0 1 0 2H13v1h-1v-6zm1 2h.5a.5.5 0 1 0 0-1H14v1h.5zm3-2H18v5h-1v-2h-.5a1.5 1.5 0 0 1 0-3zm0 2h.5a.5.5 0 1 0 0-1H17v1z" />
                                                    </svg>
                                                @elseif (in_array($extension, ['doc', 'docx']))
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-20 w-20 text-blue-500" fill="currentColor" viewBox="0 0 24 24">
                                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6z" />
                                                        <path d="M14 2v6h6M10 14H8v4h2c1.1 0 2-.9 2-2s-.9-2-2-2zm0 3h-1v-2h1c.55 0 1 .45 1 1s-.45 1-1 1z" />
                                                    </svg>
                                                @elseif (in_array($extension, ['xls', 'xlsx']))
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-20 w-20 text-green-500" fill="currentColor" viewBox="0 0 24 24">
                                                        <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8l-6-6z" />
                                                        <path d="M14 2v6h6M9 15l2 2-2 2M15 15l-2 2 2 2" />
                                                    </svg>
                                                @else
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="h-20 w-20 text-gray-400" fill="none" viewBox="0 0 24 24"
                                                        stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                            d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z" />
                                                    </svg>
                                                @endif
                                            </div>
                                        @endif
                                    </a>
                                </figure>
                                <div class="card-body p-4">
                                    <h3 class="card-title text-base">{{ $documentFile->title ?? '—' }}</h3>
                                    <div class="text-sm text-gray-500 dark:text-slate-400 space-y-1">
                                        <p>{{ $documentFile->attachBy?->name ?? '—' }}, {{ formatDate($documentFile->created_at) ?? '—' }}</p>
                                    </div>
                                    <div class="card-actions justify-between mt-3">
                                        <a href="{{ route('documents.files.download', [$document, $documentFile]) }}" class="btn btn-sm btn-info gap-1"
                                            title="{{ __('Download') }}">
                                            <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                    d="M4 16v2a2 2 0 002 2h12a2 2 0 002-2v-2M7 10l5 5 5-5M12 15V3" />
                                            </svg>
                                            {{ __('Download') }}
                                        </a>
                                        <div class="flex gap-1">
                                            @if ($fiscalYearClosed)
                                                <button type="button" class="btn btn-sm btn-warning btn-square btn-disabled" disabled title="{{ __('This fiscal year is already closed.') }}">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                    </svg>
                                                </button>
                                            @else
                                                <a href="{{ route('documents.files.edit', [$document, $documentFile]) }}" class="btn btn-sm btn-warning btn-square"
                                                    title="{{ __('Edit') }}">
                                                <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                                </svg>
                                                </a>
                                            @endif
                                            <form action="{{ route('documents.files.destroy', [$document, $documentFile]) }}" method="POST" class="inline-block"
                                                onsubmit="return confirm('{{ __('Are you sure you want to delete this file?') }}')">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-error btn-square" @disabled($fiscalYearClosed) title="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Delete') }}">
                                                    <svg xmlns="http://www.w3.org/2000/svg" class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                                            d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                                    </svg>
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
                <div class="mt-4 flex justify-end">
                    @if ($fiscalYearClosed)
                        <button type="button" class="btn btn-primary gap-2 btn-disabled" disabled title="{{ __('This fiscal year is already closed.') }}">
                    @else
                        <a href="{{ route('documents.files.create', $document->id) }}" class="btn btn-primary gap-2">
                    @endif
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                        </svg>
                        {{ __('Add new file') }}
                    @if ($fiscalYearClosed)
                        </button>
                    @else
                        </a>
                    @endif
                </div>
            </div>

            <div class="card-actions justify-between mt-4">
                <a href="{{ route('documents.index', request()->query()) }}" class="btn btn-ghost gap-2">
                    <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                    </svg>
                    {{ __('Back') }}
                </a>

                <div class="flex flex-wrap gap-2">
                    @can('documents.transfer')
                        @if ($fiscalYears->isNotEmpty() && ! $document->documentable_type)
                            @if ($fiscalYearClosed)
                                <button type="button" class="btn gap-2 btn-disabled" disabled title="{{ __('This fiscal year is already closed.') }}">{{ __('Transfer to another Fiscal Year') }}</button>
                            @else
                            <button type="button" onclick="document.getElementById('doc-transfer-modal').showModal()" class="btn gap-2">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4" />
                                </svg>
                                {{ __('Transfer to another Fiscal Year') }}
                            </button>
                            @endif
                        @endif
                    @endcan

                    <a href="{{ route('documents.print', $document) }}" class="btn btn-outline gap-2" target="_blank" rel="noopener">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M7 8h10M7 12h10m-7 8h4m-7-4h10V8a2 2 0 00-2-2h-2V4a2 2 0 00-2-2h-2a2 2 0 00-2 2v2H9a2 2 0 00-2 2v8z" />
                        </svg>
                        {{ __('Print PDF') }}
                    </a>

                    @if ($fiscalYearClosed || $document->documentable)
                        <span class="tooltip"
                            data-tip="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Cannot edit this document because it is linked to') . ' ' . __(class_basename($document->documentable_type)) . '.' }}">
                            <button class="btn btn-primary gap-2 btn-disabled cursor-not-allowed" disabled>
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                </svg>
                                {{ __('Edit') }}
                            </button>
                        </span>
                    @else
                        <a href="{{ route('documents.edit', $document->id) }}" class="btn btn-primary gap-2">
                            <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                            </svg>
                            {{ __('Edit') }}
                        </a>
                    @endif

                    @if ($fiscalYearClosed || ($document->documentable && ! $document->isChequeDocument()))
                        <span class="tooltip"
                            data-tip="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Cannot change status of this document because it is linked to') . ' ' . __(class_basename($document->documentable_type)) . '.' }}">
                            <button class="btn btn-primary gap-2 btn-disabled cursor-not-allowed" disabled>
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                </svg>
                                {{ $document->approved_at ? __('Unapprove') : __('Approve') }}
                            </button>
                        </span>
                    @else
                        <form action="{{ route('documents.change-status', $document->id) }}" method="POST" class="inline-block">
                            @csrf
                            <button type="submit" class="btn btn-active gap-2">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                                </svg>
                                {{ $document->approved_at ? __('Unapprove') : __('Approve') }}
                            </button>
                        </form>
                    @endif

                    @if ($fiscalYearClosed || $document->documentable)
                        <span class="tooltip"
                            data-tip="{{ $fiscalYearClosed ? __('This fiscal year is already closed.') : __('Cannot delete this document because it is linked to') . ' ' . __(class_basename($document->documentable_type)) . '.' }}">
                            <button class="btn btn-error gap-2 btn-disabled cursor-not-allowed" disabled>
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                </svg>
                                {{ __('Delete') }}
                            </button>
                        </span>
                    @else
                        <form action="{{ route('documents.destroy', $document) }}" method="POST" class="inline-block"
                            onsubmit="return confirm('{{ __('Are you sure you want to delete this document?') }}')">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="btn btn-error gap-2">
                                <svg xmlns="http://www.w3.org/2000/svg" class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                                </svg>
                                {{ __('Delete') }}
                            </button>
                        </form>
                    @endif
                </div>
            </div>
        </div>
    </div>

    @can('documents.transfer')
        @if ($canTransfer)
            <dialog id="doc-transfer-modal" class="modal">
                <div class="modal-box">
                    <h3 class="font-bold text-lg">{{ __('Transfer to another Fiscal Year') }}</h3>
                    <p class="mt-2 text-sm">{{ __('You can transfer selected transactions instead of the whole document.') }}</p>
                    <form id="document-transfer-form" action="{{ route('documents.transfer', $document) }}" method="POST" class="mt-4" onsubmit="return confirmTransfer()">
                        @csrf
                        <div class="form-control w-full">
                            <label class="label">
                                <span class="label-text text-sm font-semibold">{{ __('Target Fiscal Year') }}</span>
                            </label>
                            <select name="target_fiscal_year_id" class="select select-bordered w-full" required>
                                <option value="">{{ __('-- Select fiscal year --') }}</option>
                                @foreach ($fiscalYears as $year)
                                    <option value="{{ $year->id }}">{{ $year->company->name }} - {{ $year->year }}</option>
                                @endforeach
                            </select>
                        </div>
                        <label class="label cursor-pointer justify-start gap-3 mt-3">
                            <input type="checkbox" name="remove_from_source" value="1" class="checkbox checkbox-sm" id="remove-from-source">
                            <span class="label-text text-sm">{{ __('Remove selected entries from source') }}</span>
                        </label>
                        <label class="label cursor-pointer justify-start gap-3">
                            <input type="checkbox" name="transfer_attachments" value="1" class="checkbox checkbox-sm">
                            <span class="label-text text-sm">{{ __('Transfer attachments') }}</span>
                        </label>
                        <div class="alert alert-warning mt-3 text-sm">
                            {{ __('Transferring entries can affect financial reports. Confirm that you reviewed the selected entries before continuing.') }}
                        </div>
                        <div class="modal-action">
                            <button type="button" onclick="document.getElementById('doc-transfer-modal').close()" class="btn btn-sm md:btn-sm lg:btn-md">{{ __('Cancel') }}</button>
                            <button type="submit" class="btn btn-sm md:btn-sm lg:btn-md btn-primary gap-2">{{ __('Transfer') }}</button>
                        </div>
                    </form>
                </div>
                <form method="dialog" class="modal-backdrop">
                    <button aria-label="{{ __('Close') }}"></button>
                </form>
            </dialog>
        @endif
    @endcan
    <script>
        document.getElementById('remove-from-source')?.addEventListener('change', (event) => {
            const alert = document.querySelector('#doc-transfer-modal .alert');
            if (alert) alert.textContent = event.target.checked
                ? @json(__('Transferring entries can affect financial reports. Selected source entries will be deleted and approval may be revoked. Confirm to continue.'))
                : @json(__('Transferring entries can affect financial reports. Confirm that you reviewed the selected entries before continuing.'));
        });
        function confirmTransfer() {
            return confirm(document.getElementById('remove-from-source')?.checked
                ? @json(__('This may affect financial reports. Selected source entries will be deleted and approval may be revoked. Continue?'))
                : @json(__('This may affect financial reports. Continue transferring the selected entries?')));
        }
    </script>
</x-app-layout>
