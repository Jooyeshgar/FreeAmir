<div class="grid grid-cols-1 sm:grid-cols-2 gap-6">
    <div class="col-span-2 md:col-span-1">
        @php
            $initialGroupId = old('group', $product->group ?? null);
            $initialSelectedValue = $initialGroupId ? "group-$initialGroupId" : null;
            $hint = '<a class="link text-blue-500" href="' . route('product-groups.create') . '">اضافه کردن گروه محصول</a>';
        @endphp
        <div class="h-full flex flex-wrap items-end" x-data="{ group_id: '{{ $initialGroupId }}', selectedValue: '{{ $initialSelectedValue }}' }">
            <span class="label">{{ __('Product group') }}</span>

            <x-select-box url="{{ route('products.search-product-group') }}" :options="[['headerGroup' => 'group', 'options' => $groups]]" x-model="selectedValue"
                x-init="if (!selectedValue && group_id) { selectedValue = 'group-' + group_id; }" placeholder="{{ __('Select Product group') }}" hint='{!! $hint !!}'
                @selected="group_id = $event.detail.id;" />

            <x-input x-bind:value="group_id" name="group" hidden />
        </div>
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="code" id="code" title="{{ __('Code') }}" :value="old('code', $product->code ?? '')"
            placeholder="{{ __('Please insert the code') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="name" id="name" title="{{ __('Product name') }}" :value="old('name', $product->name ?? '')"
            placeholder="{{ __('Please enter the product name') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="sstid" id="sstid" title="{{ __('Product SSTID') }}" :value="old(
            'sstid',
            isset($product) ? ($product->sstid ?: $groups->find($product->group)->sstid ?? '') : '',
        )"
            placeholder="{{ __('Please enter the product SSTID') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="measurement_unit" id="measurement_unit" title="{{ __('Measurement unit') }}"
            :value="old('measurement_unit', $product->measurement_unit ?? '')" placeholder="{{ __('For example: piece, kilogram, hour') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input @input="$event.target.value = $store.utils.formatNumber($event.target.value)" name="selling_price"
            id="selling_price" title="{{ __('Selling price') }}" :value="old('selling_price', $product->selling_price ?? '')"
            placeholder="{{ __('Please insert Selling price') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="vat" id="vat" title="{{ __('VAT') }}" :value="old('vat', $product->vat ?? '')" placeholder="0" />
    </div>

    <div class="col-span-2">
        <x-textarea name="notes" id="notes" title="{{ __('Description') }}" :value="old('description', $product->description ?? '')"
            placeholder="{{ __('Please insert description') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="location" id="location" title="{{ __('Location in warehouse') }}" :value="old('location', $product->location ?? '')"
            placeholder="{{ __('Please insert the location in warehouse') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <div class="discount-formula-input">
            <x-input name="discount_formula" id="discount_formula" title="{{ __('Discount formula') }}" :value="old('discount_formula', $product->discount_formula ?? '')"
            placeholder="{{ __('Please enter the discount formula') }}" />
            <div class="mt-1 flex flex-col items-start gap-1 text-xs leading-tight">
                <span class="w-full break-words label">{{ __('(From amount) - (To amount) : Discount amount') }}</span>
                <span class="w-full break-words label">{{ __('For example:') . ' 1-30:400, 30-100:360.7' }}</span>
            </div>
        </div>
    </div>

    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div>
            <input type="hidden" name="oversell" value="0">
            <x-checkbox title="{{ __('Oversell') }}" name="oversell" id="oversell" value="1" :checked="(int) old('oversell', $product->oversell ?? false) === 1" />
        </div>
        <div class="md:col-span-2">
            <x-input @input="$event.target.value = $store.utils.formatNumber($event.target.value)"
                name="quantity_warning" id="quantity_warning" title="{{ __('Quantity warning') }}" :value="old('quantity_warning', $product->quantity_warning ?? '')"
                placeholder="{{ __('Please insert quantity warning') }}" />
        </div>
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input @input="$event.target.value = $store.utils.formatNumber($event.target.value)" name="quantity"
            id="quantity" title="{{ __('Quantity') }}" :disabled="isset($product)" :value="$product->quantity ?? old('quantity', '')"
            placeholder="{{ __('Please insert quantity') }}" />
    </div>

    <div class="col-span-2 md:col-span-1">
        <x-input name="weight" id="weight" title="{{ __('Unit weight (kg)') }}"
            :value="old('weight', $product->weight ?? 0)" placeholder="0" />
    </div>

    @include('products.websites.form', ['websites' => isset($product) ? $product->productWebsites : []])

</div>
