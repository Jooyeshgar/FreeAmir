@if (session('number_order_warning'))
    {{-- Rendered inside the invoice form so the confirm button re-submits the restored fields with confirm_number_order=1. --}}
    <dialog class="modal modal-open" role="alertdialog" aria-labelledby="number-order-modal-title">
        <div class="modal-box">
            <h3 id="number-order-modal-title" class="text-lg font-bold">{{ __('Confirm invoice number') }}</h3>
            <p class="alert alert-warning mt-4" role="alert">{{ session('number_order_warning') }}</p>
            @if (session('number_order_approve'))
                <input type="hidden" name="approve" value="1">
            @endif
            <div class="modal-action justify-end">
                <button type="button" class="btn" onclick="this.closest('dialog').remove()">{{ __('cancel') }}</button>
                <button type="submit" class="btn btn-warning" name="confirm_number_order" value="{{ session('number_order_token') }}">{{ __('Confirm and save invoice') }}</button>
            </div>
        </div>
        <div class="modal-backdrop" onclick="this.closest('dialog').remove()"></div>
    </dialog>
@endif
