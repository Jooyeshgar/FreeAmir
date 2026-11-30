<x-app-layout :title="__('Companies')">
    <x-show-message-bags />
    @include('companies._onboarding-prompt')
    <div class="card bg-base-100 shadow-xl">
        <div class="card-body">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex items-center gap-1">
                    <h1 class="card-title">{{ __('Companies') }}</h1>
                    <x-user-guide-link source="management/system/companies/getting-started-fiscal-year.md" />
                </div>
                <div class="card-actions">
                    @can('companies.create')
                        <a href="{{ route('companies.create') }}" class="btn btn-primary">{{ __('Create Company') }}</a>
                    @endcan
                </div>
            </div>
            <div class="overflow-auto">
                <table class="table w-full mt-4">
                    <thead>
                        <tr>
                            <th class="px-4 py-2">{{ __('Name') }}</th>
                            <th class="px-4 py-2">{{ __('Year') }}</th>
                            <th class="px-4 py-2">{{ __('Economical Code') }}</th>
                            <th class="px-4 py-2">{{ __('Address') }}</th>
                            <th class="px-4 py-2">{{ __('Currency') }}</th>
                            <th class="px-4 py-2">{{ __('Close at') }}</th>
                            <th class="px-4 py-2">{{ __('Close by') }}</th>
                            <th class="px-4 py-2">{{ __('Action') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($fiscalYears as $fiscalYear)
                            <tr>
                                <td class="px-4 py-2">{{ $fiscalYear->name }}</td>
                                <td class="px-4 py-2">{{ $fiscalYear->fiscal_year }}</td>
                                <td class="px-4 py-2">{{ $fiscalYear->economical_code }}</td>
                                <td class="px-4 py-2">{{ $fiscalYear->address }}</td>
                                <td class="px-4 py-2">{{ $fiscalYear->currency }}</td>
                                <td class="px-4 py-2">{{ formatDate($fiscalYear->closed_at) }}</td>
                                <td class="px-4 py-2">{{ $fiscalYear->closedBy ? $fiscalYear->closedBy->name : '' }}</td>
                                <td class="px-4 py-2">
                                    <div class="inline-flex gap-2">
                                        @can('companies.edit')
                                            <a href="{{ route('companies.edit', $fiscalYear->company_id) }}" class="btn btn-sm btn-info">{{ __('Edit') }}</a>
                                        @endcan
                                        @can('companies.close-fiscal-year')
                                            <a href="{{ route('companies.closing-wizard', $fiscalYear) }}"
                                                @class([
                                                    'btn btn-sm',
                                                    'btn-warning' => !$fiscalYear->closed_at,
                                                    'btn-info btn-outline' => $fiscalYear->closed_at,
                                                ])>
                                                {{ $fiscalYear->closed_at ? __('Review Fiscal Year Closing') : __('Close Fiscal Year') }}
                                            </a>
                                        @endcan
                                        @can('companies.destroy')
                                            <form action="{{ route('companies.destroy', $fiscalYear) }}" method="POST" class="inline-block"
                                                onsubmit="return confirm('{{ __('Are you sure you want to delete this company?') }}');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" @disabled($fiscalYear->closed_at) title="{{ $fiscalYear->closed_at ? __('This fiscal year is already closed.') : __('Delete') }}" class="btn btn-sm btn-error">{{ __('Delete') }}</button>
                                            </form>
                                        @endcan
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            {!! $fiscalYears->links() !!}
        </div>
    </div>
</x-app-layout>
