{{--
    Sticky bottom bar of a detail page: back link, an "Other actions" menu and the visible buttons.
    Put <x-action-menu-item> rows in the `menu` slot; the menu hides itself when the user has none.
--}}
@props(['backUrl', 'menu' => null])

<div {{ $attributes->class('sticky bottom-0 z-20 flex justify-between gap-2 rounded-b-2xl border-t border-base-300 bg-base-100 px-4 py-3 max-sm:items-start max-sm:[direction:rtl] sm:flex-wrap sm:items-center sm:px-5 lg:px-6') }} data-action-bar>
    <a href="{{ $backUrl }}" class="btn btn-sm lg:btn-md btn-ghost gap-2 max-sm:btn-square max-sm:shrink-0">
        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 ltr:rotate-180 lg:h-5 lg:w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 12h14m0 0-6-6m6 6-6 6" />
        </svg>
        <span class="max-sm:sr-only">{{ __('Back') }}</span>
    </a>

    <div class="gap-2 sm:flex sm:flex-wrap sm:items-center max-sm:grid max-sm:min-w-0 max-sm:flex-1 max-sm:grid-cols-[repeat(2,minmax(0,1fr))] max-sm:[direction:ltr] max-sm:[&>:dir(rtl)]:[direction:rtl] max-sm:[&_.btn:not(dialog_*)]:w-full max-sm:[&_.btn:not(dialog_*)]:whitespace-nowrap max-sm:[&_.btn:not(dialog_*)]:gap-1 max-sm:[&_.btn:not(dialog_*)]:px-1.5">
        <div class="[&:not(:has(li))]:hidden" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false">
            <button type="button" class="btn btn-sm lg:btn-md btn-outline gap-2" @click="open = ! open" :aria-expanded="open.toString()" aria-expanded="false">
                {{ __('Other actions') }}
                <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4 shrink-0 transition-transform" :class="open && 'rotate-180'" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m6 15 6-6 6 6" />
                </svg>
            </button>
            <ul x-show="open" x-cloak @click="open = false" class="absolute bottom-full end-4 mb-2 max-h-[70vh] w-72 max-w-[calc(100vw-5rem)] sm:end-5 lg:end-6 overflow-y-auto rounded-xl border border-base-300 bg-base-100 p-1.5 shadow-xl">
                {{ $menu }}
            </ul>
        </div>

        {{ $slot }}
    </div>
</div>
