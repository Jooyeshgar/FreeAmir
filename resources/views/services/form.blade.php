<div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
    <div class="col-span-2 md:col-span-1">
        @php
            $initialGroupId = old('group', $service->group ?? null);
            $initialSelectedValue = $initialGroupId ? "group-$initialGroupId" : null;
            $hint =
                '<a class="link text-blue-500" href="' . route('service-groups.create') . '">اضافه کردن گروه خدمات</a>';
        @endphp
        <div class="h-full flex flex-wrap items-end" x-data="{ group_id: '{{ $initialGroupId }}', selectedValue: '{{ $initialSelectedValue }}' }">
            <span class="label">{{ __('Service group') }}</span>

            <x-select-box url="{{ route('services.search-service-group') }}" :options="[['headerGroup' => 'group', 'options' => $groups]]" x-model="selectedValue"
                x-init="if (!selectedValue && group_id) { selectedValue = 'group-' + group_id; }" placeholder="{{ __('Select Service group') }}" hint='{!! $hint !!}'
                @selected="group_id = $event.detail.id;" />

            <x-input x-bind:value="group_id" name="group" hidden />
        </div>
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="code" id="code" title="{{ __('Code') }}" :value="old('code', $service->code ?? '')"
            placeholder="{{ __('Please insert the code') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="name" id="name" title="{{ __('Service name') }}" :value="old('name', $service->name ?? '')"
            placeholder="{{ __('Please enter the service name') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="sstid" id="sstid" title="{{ __('Service SSTID') }}" :value="old('sstid',
            isset($service) ? ($service->sstid ?: ($groups->find($service->group)->sstid ?? '')) : '')"
            placeholder="{{ __('Please enter the service SSTID') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="measurement_unit" id="measurement_unit" title="{{ __('Measurement unit') }}"
            :value="old('measurement_unit', $service->measurement_unit ?? '')" placeholder="{{ __('For example: piece, kilogram, hour') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input @input="$event.target.value = $store.utils.formatNumber($event.target.value)" name="selling_price"
            id="selling_price" title="{{ __('Selling price') }}" :value="old('selling_price', $service->selling_price ?? '')" placeholder="{{ __('Please insert Selling price') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="vat" id="vat" title="{{ __('VAT') }}" :value="old('vat', $service->vat ?? '')"
            placeholder="0" />
    </div>    
</div>
