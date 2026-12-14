@if (session('onboarding_wizard_fiscal_year_id'))
    <div class="alert alert-info mb-4 flex flex-wrap items-center justify-between gap-3 rounded-2xl shadow-sm" data-company-onboarding-prompt>
        <span class="text-sm font-medium">{{ __('Complete these quick steps to set up your workspace.') }}</span>
        <a href="{{ route('onboarding.wizard') }}" class="btn btn-sm btn-primary">
            {{ __('Opening & setup wizard') }}
        </a>
    </div>
@endif
