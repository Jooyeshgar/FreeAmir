{{-- Dialog for downloading, printing or emailing an invoice in the layouts its status offers. --}}
@props(['invoice', 'class' => 'btn btn-sm lg:btn-md btn-outline gap-2'])

@php
    $id = 'invoice-pdf-delivery-' . $invoice->id;
    $formats = \App\Enums\InvoicePrintFormat::availableFor($invoice);
    $isSelectable = count($formats) > 1;
@endphp

<button type="button" class="{{ $class }}" onclick="document.getElementById('{{ $id }}').showModal()">
    <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 lg:h-5 lg:w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v11m0 0-4-4m4 4 4-4M5 20h14" />
    </svg>
    {{ __('Receive and print') }}
</button>

<dialog id="{{ $id }}" class="modal" aria-labelledby="{{ $id }}-title"
    x-data="{
        formats: @js([$formats[0]->value]),
        print() {
            const query = new URLSearchParams(this.formats.map(format => ['formats[]', format]));
            window.open(@js(route('invoices.print', $invoice)) + '?' + query, '_blank', 'noopener');
        },
    }">
    <div class="modal-box max-w-lg text-start">
        <div class="flex items-center justify-between gap-3">
            <h3 id="{{ $id }}-title" class="text-lg font-bold">{{ __('Receive and print') }}</h3>
            <button type="button" class="btn btn-ghost btn-sm btn-square" aria-label="{{ __('Close') }}" onclick="document.getElementById('{{ $id }}').close()">
                <svg xmlns="http://www.w3.org/2000/svg" class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18 18 6M6 6l12 12" />
                </svg>
            </button>
        </div>

        <form action="{{ route('report') }}" method="POST" class="mt-4 space-y-4">
            @csrf
            <input type="hidden" name="export" value="invoice_pdf">
            <input type="hidden" name="filters[invoice_id]" value="{{ $invoice->id }}">

            <fieldset class="space-y-2.5">
                @if ($isSelectable)
                    <legend class="mb-2.5 text-sm text-base-content/70">{{ __('Choose one or both') }}</legend>
                @endif
                @foreach ($formats as $format)
                    <label class="flex items-center gap-3.5 rounded-xl border border-base-300 p-3.5 {{ $isSelectable ? 'cursor-pointer has-checked:border-primary' : '' }}">
                        @if ($isSelectable)
                            <input type="checkbox" name="filters[formats][]" value="{{ $format->value }}" x-model="formats"
                                class="checkbox checkbox-primary checkbox-sm" @checked($loop->first)>
                        @else
                            <input type="hidden" name="filters[formats][]" value="{{ $format->value }}">
                        @endif
                        <span class="min-w-0 flex-1">
                            <span class="block font-bold">{{ $format->label() }}</span>
                            <span class="mt-0.5 block text-xs leading-relaxed text-base-content/70">{{ $format->description() }}</span>
                        </span>
                        <span class="flex w-20 shrink-0 justify-center text-base-content/60" aria-hidden="true">
                            @if ($format === \App\Enums\InvoicePrintFormat::SIMPLE)
                                <svg class="h-14 w-10" viewBox="0 0 50 66" fill="none" stroke="currentColor">
                                    <rect x="1" y="1" width="48" height="64" />
                                    <path d="M15 9h20M7 58h16" stroke-width="3" />
                                    <path d="M7 20h36M7 28h36M7 36h36M7 44h36M7 52h36" opacity=".5" />
                                </svg>
                            @else
                                <svg class="h-14 w-20" viewBox="0 0 92 66" fill="none" stroke="currentColor">
                                    <rect x="1" y="1" width="90" height="64" />
                                    <path d="M30 8h32" stroke-width="3" />
                                    <path d="M1 14h90M1 26h90M1 38h90M1 46h90M1 54h90M20 38v16M38 38v16M56 38v16M74 38v16" />
                                    <path d="M50 20h34M50 32h34M8 20h20M8 32h20" stroke-width="2" opacity=".5" />
                                </svg>
                            @endif
                        </span>
                    </label>
                @endforeach
            </fieldset>

            <div class="grid grid-cols-2 gap-2.5">
                <button type="submit" name="delivery" value="download" formnovalidate :disabled="formats.length === 0" class="btn btn-primary">
                    <span x-show="formats.length < 2">{{ __('Download PDF') }}</span>
                    <span x-show="formats.length > 1" x-cloak>{{ __('Download both in one PDF') }}</span>
                </button>
                <button type="button" @click="print()" :disabled="formats.length === 0" class="btn btn-outline">{{ __('Print') }}</button>
            </div>

            <div class="border-t border-base-300 pt-4">
                <label for="{{ $id }}-email" class="text-sm">{{ __('Send to email') }}</label>
                <div class="mt-2 flex flex-wrap gap-2.5">
                    <input id="{{ $id }}-email" type="email" name="email" value="{{ old('email', auth()->user()->email) }}" required maxlength="255"
                        class="input input-bordered min-w-0 flex-1 basis-52" dir="ltr" autocomplete="email">
                    <button type="submit" name="delivery" value="email" :disabled="formats.length === 0" class="btn btn-outline">{{ __('Send') }}</button>
                </div>
                <p class="mt-2 text-xs leading-relaxed text-base-content/70">
                    {{ __('You can replace your email address to send this pdf to someone else. The email will identify you as the requester.') }}
                </p>
            </div>
        </form>
    </div>
    <div class="modal-backdrop">
        <button type="button" aria-label="{{ __('Close') }}" onclick="document.getElementById('{{ $id }}').close()"></button>
    </div>
</dialog>
