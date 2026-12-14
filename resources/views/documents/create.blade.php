<x-app-layout :title="__('Registration of accounting document')">
    <div class="font-bold text-gray-600 dark:text-slate-200 py-6 text-2xl flex items-center gap-1">
        <span>
            {{ __('Registration of accounting document') }}
        </span>
        <x-user-guide-link :source="request()->boolean('opening') ? 'accounting/opening-document/opening-document.md' : 'accounting/create-document/documents.create.md'" />
    </div>
    <div>

        <form action="{{ route('documents.store') }}" method="POST" id="documentForm">
            <x-show-message-bags />
            @csrf
            @include('documents.form')



        </form>
    </div>
</x-app-layout>
