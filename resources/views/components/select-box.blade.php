<div {{ $attributes->except(['url', 'options', 'placeholder', 'selectableGroups', 'disabled', 'hint', 'hint2', 'class'])->merge(['class' => 'relative w-full ' . $class]) }}
    x-data="searchSelect({
        url: '{{ $url }}',
        options: @js($finalLocalOptions),
        placeholder: '{{ $placeholder }}',
        selectableGroups: @js($selectableGroups),
        disabled: @js($disabled)
    })" @click.outside="close()">
    {{-- Trigger Button --}}
    <button type="button" @click="toggle()" :disabled="disabled" :class="{ 'opacity-60 cursor-not-allowed': disabled }"
        class="input rounded-md border-slate-400 h-10 min-h-10 w-full text-left flex items-center justify-between px-4 bg-base-100 focus:outline-none focus:border-primary">

        <span x-text="selectedLabel ? selectedLabel : placeholder"
            :class="{ 'text-base-content': selectedLabel, 'text-gray-400': !selectedLabel }"
            class="block truncate"></span>

        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 transition-transform duration-200"
            :class="{ 'rotate-180': open }" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-5 5-5-5" />
        </svg>
    </button>

    {{-- Dropdown Menu --}}
    <div x-show="open" x-transition.opacity.duration.200ms
        class="absolute z-[100] w-full mt-1 bg-base-100 border border-base-300 rounded-box shadow-xl max-h-60 flex flex-col overflow-hidden">

        {{-- Search Input --}}
        <div class="p-2 bg-base-100 border-b border-base-200 sticky top-0 z-10">
            <input x-ref="searchInput" x-model="search" @input.debounce.300ms="handleSearch()"
                @keydown="onKeydown($event)" type="text" class="input input-sm w-full"
                placeholder="{{ __('Search') }}">
        </div>

        {{-- Options List --}}
        <ul class="flex flex-col menu-compact w-full overflow-y-auto p-1 scroll-p-2" x-ref="optionsList">

            {{-- Loading State --}}
            <li x-show="isLoading" class="pointer-events-none p-4 text-center">
                <span class="loading loading-spinner loading-xs text-primary"></span>
                <span class="text-xs text-gray-500 ml-2">{{ __('Loading') }}</span>
            </li>

            {{-- No Results State --}}
            <li x-show="!isLoading && isEmpty" class="pointer-events-none p-4 text-center">
                <span class="text-gray-500 italic text-sm" x-text="emptyText"></span>
            </li>

            {{-- Results --}}
            <template x-for="(groupBlock, blockIndex) in filteredOptions" :key="groupBlock.id || blockIndex">
                <div class="contents">
                    <!-- Header Group -->
                    <template x-if="groupBlock.headerGroup && hasOptionsInBlock(groupBlock)">
                        <li class="mt-2 first:mt-0 bg-base-200/50">
                            <span class="menu-title text-xs font-bold uppercase tracking-wider opacity-70 px-4 py-1"
                                x-text="@js($headerLabel) || groupBlock.headerGroup"></span>
                        </li>
                    </template>

                    <!-- Iterating over Object -->
                    <template x-for="(groupItems, groupId) in groupBlock.options" :key="groupId">
                        <div class="contents">
                            <!-- Group Name -->
                            <li class="px-4 py-1 text-[10px] font-semibold text-gray-400 mt-1">
                                <span
                                    x-html="groupItems[0].groupNameHighlighted ? groupItems[0].groupNameHighlighted : groupItems[0].groupName"></span>
                            </li>

                            <!-- Actual Options -->
                            <template x-for="opt in groupItems" :key="opt.id + '-' + opt.groupId">
                                <li @click="selectOption(opt)"
                                    :class="{
                                        'bg-primary text-primary-content': selectedValue === optionKey(opt),
                                        'bg-base-200': focusedOptionKey === optionKey(opt)
                                    }"
                                    class="px-6 py-2 cursor-pointer hover:bg-base-200 rounded-btn transition-colors text-sm">
                                    <span x-html="opt.highlighted ? opt.highlighted : opt.text"></span>
                                </li>
                            </template>
                        </div>
                    </template>
                </div>
            </template>
        </ul>
        <div class='label'>
            <span class="text-xs mr-3">{!! $hint !!}</span>
            <span class="text-xs ml-3">{!! $hint2 !!}</span>
        </div>
    </div>
</div>

@pushOnce('scripts')
    <script>
        function searchSelect({
            url,
            options,
            placeholder,
            selectableGroups,
            disabled
        }) {
            const allowedTypes = new Set(options.map(block => block.type));

            return {
                open: false,
                search: '',
                initialOptions: options,
                filteredOptions: options,
                selectedValue: '',
                selectedLabel: '',
                focusedOptionKey: null,
                isLoading: false,
                emptyText: 'نتیجه‌ای یافت نشد',
                placeholder,
                selectableGroups,
                disabled,
                url,

                get isEmpty() {
                    return !this.filteredOptions || this.filteredOptions.every(b => !b.options || Object.keys(b.options)
                        .length === 0);
                },

                init() {
                    this.$nextTick(() => {
                        this.setLabelFromOptions(this.initialOptions);
                        if (this.selectedValue && !this.selectedLabel && this.url) {
                            this.fetchSelectedLabel();
                        }
                    });
                    this.setLabelFromOptions(this.initialOptions);

                    if (this.selectedValue && !this.selectedLabel && this.url) {
                        this.fetchSelectedLabel();
                    }

                    this.$watch('selectedValue', (newValue, oldValue) => {
                        if (newValue) {
                            this.setLabelFromOptions(this.initialOptions);
                            if (!this.selectedLabel && this.url) {
                                this.fetchSelectedLabel();
                            }
                        } else {
                            this.selectedLabel = '';
                        }
                    });
                },

                parseSelectedValue() {
                    if (!this.selectedValue) return {
                        type: null,
                        id: null
                    };

                    const parts = this.selectedValue.split('-');
                    if (parts.length !== 2) return {
                        type: null,
                        id: null
                    };

                    return {
                        type: parts[0],
                        id: parts[1]
                    };
                },

                hasOptionsInBlock(block) {
                    for (let gid in block.options) {
                        if (block.options[gid].length > 0) {
                            return true;
                        }
                    }
                    return false;
                },

                fetchSelectedLabel() {
                    this.isLoading = true;
                    fetch(`${this.url}?q=${this.selectedValue}`)
                        .then(r => r.json())
                        .then(data => {
                            this.setLabelFromOptions(data);
                            this.isLoading = false;
                        })
                        .catch(() => {
                            this.isLoading = false;
                        });
                },

                setLabelFromOptions(list) {
                    if (!list) return;

                    const {
                        type,
                        id
                    } = this.parseSelectedValue();

                    if (!id || !type) return;

                    // Extract numeric ID from formats
                    let searchId = this.selectedValue;
                    let searchType = null;


                    for (let block of list) {
                        for (let gid in block.options) {
                            const found = block.options[gid].find(o => o.id == id && o.type == type);
                            if (found) {
                                this.selectedLabel = found.text;
                                return;
                            }
                        }
                    }
                },

                toggle() {
                    if (this.disabled) return;
                    this.open = !this.open;
                    if (this.open) {
                        this.$nextTick(() => this.$refs.searchInput.focus());
                    }
                },

                close() {
                    this.open = false;
                    this.focusedOptionKey = null;
                },

                async handleSearch() {
                    const query = this.search.trim().toLowerCase();
                    this.isLoading = false;
                    if (!query) {
                        this.filteredOptions = this.initialOptions;
                        return;
                    }

                    const local = this.matchingOptions(this.initialOptions, query);
                    this.filteredOptions = local;

                    // A local name match can also hide a group outside the initial page.
                    const grouped = local.some(block => Object.values(block.options).some(items => items[0].groupName));
                    if (!this.url || (local.length && !grouped)) return;

                    this.isLoading = true;
                    try {
                        const response = await fetch(`${this.url}?q=${encodeURIComponent(query)}`);
                        const remote = await response.json();
                        if (this.search.trim().toLowerCase() === query) {
                            this.filteredOptions = this.matchingOptions([...this.initialOptions, ...remote], query);
                        }
                    } catch {
                        // Keep local matches available if the request fails.
                    } finally {
                        if (this.search.trim().toLowerCase() === query) this.isLoading = false;
                    }
                },

                optionKey(item) {
                    return `${item.type}-${item.id}`;
                },

                matchingOptions(blocks, query) {
                    const results = new Map();
                    const seen = new Set();

                    for (const block of blocks) {
                        for (const [groupId, items] of Object.entries(block.options)) {
                            if (!items.length) continue;
                            const groupMatch = items[0].groupName.toLowerCase().includes(query);

                            for (const item of items) {
                                if (!allowedTypes.has(item.type)) continue;
                                if (!groupMatch && !item.text.toLowerCase().includes(query)) continue;
                                const key = this.optionKey(item);
                                if (seen.has(key)) continue;
                                seen.add(key);

                                if (!results.has(item.type)) {
                                    results.set(item.type, { ...block, options: {} });
                                }
                                const groups = results.get(item.type).options;
                                groups[groupId] ??= [];
                                groups[groupId].push({
                                    ...item,
                                    groupNameHighlighted: groupMatch ? this.highlight(item.groupName, query) : null,
                                    highlighted: groupMatch ? null : this.highlight(item.text, query)
                                });
                            }
                        }
                    }

                    return [...results.values()];
                },

                highlight(text, query) {
                    const literal = query.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
                    const regex = new RegExp(`(${literal})`, 'ig');
                    return text.replace(regex, '<span class="bg-yellow-200 dark:bg-blue-500">$1</span>');
                },

                selectOption(opt) {
                    // Keep selectedValue format consistent with parent
                    this.selectedValue = this.optionKey(opt);
                    this.selectedLabel = opt.text;
                    this.close();
                    this.isLoading = false;
                    this.search = '';
                    this.filteredOptions = this.initialOptions;

                    this.$dispatch('selected', {
                        id: opt.id,
                        type: opt.type,
                        text: opt.text,
                        customer_id: opt.customer_id ?? null
                    });
                },

                onKeydown(e) {
                    if (!this.open) return;

                    const all = [];
                    this.filteredOptions.forEach(b => {
                        Object.values(b.options).forEach(list => list.forEach(o => all.push(o)));
                    });

                    if (!all.length) return;

                    const idx = all.findIndex(o => this.optionKey(o) === this.focusedOptionKey);

                    switch (e.key) {
                        case 'ArrowDown':
                            e.preventDefault();
                            this.focusedOptionKey = this.optionKey(all[(idx + 1) % all.length]);
                            break;

                        case 'ArrowUp':
                            e.preventDefault();
                            this.focusedOptionKey = this.optionKey(all[(idx - 1 + all.length) % all.length]);
                            break;

                        case 'Enter':
                            e.preventDefault();
                            if (idx !== -1) this.selectOption(all[idx]);
                            break;

                        case 'Escape':
                            this.close();
                            break;
                    }
                }
            };
        }
    </script>
@endPushOnce
