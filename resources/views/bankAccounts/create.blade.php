<x-app-layout :title="__('Create Bank Account')">
    <div class="card bg-base-100 shadow-xl">
        <form action="{{ route('bank-accounts.store') }}" method="POST">
            @csrf
            @if ($returnTo = \App\Services\OnboardingService::safeReturnUrl(old('return_to', request('return_to'))))
                <input type="hidden" name="return_to" value="{{ $returnTo }}">
            @endif
            <div class="card-body">
                <div class="card-title">{{ __('Add bank account') }}</div>
                <x-show-message-bags />
                @if ($returnTo)
                    <div class="alert alert-info alert-soft mb-2 text-xs">
                        <span>{{ __('After saving, you will be redirected back to the previous page.') }}</span>
                    </div>
                @endif

                @include('bankAccounts.form')
                <div class="card-actions">
                    <button type="submit" class="btn btn-pr"> {{ __('Create') }} </button>
                </div>
            </div>
        </form>
    </div>
</x-app-layout>
