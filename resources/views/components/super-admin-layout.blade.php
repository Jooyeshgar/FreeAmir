@props(['title' => __('Super-Admin Panel')])

@php
    $user = auth()->user();
    $isRtl = app()->getLocale() === 'fa';
    $hasWorkspace = $user->fiscalYears()->exists();
    $navigation = [
        [
            __('Dashboard'),
            route('management.dashboard'),
            request()->routeIs('management.dashboard'),
            'M4 13h6V4H4v9Zm0 7h6v-4H4v4Zm10 0h6v-9h-6v9Zm0-16v4h6V4h-6Z',
        ],
        [
            __('Companies'),
            route('companies.index'),
            request()->routeIs('companies.*'),
            'M3 21h18M6 21V7l6-4 6 4v14M9 10h1m4 0h1M9 14h1m4 0h1',
        ],
        [
            __('Fiscal years'),
            route('fiscal-years.index'),
            request()->routeIs('fiscal-years.*'),
            'M3 5h18v16H3V5Zm4-3v6m10-6v6M3 11h18',
        ],
        [
            __('Users'),
            route('users.index'),
            request()->routeIs('users.*'),
            'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8Zm13 10v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75',
        ],
        [
            __('Roles'),
            route('roles.index'),
            request()->routeIs('roles.*'),
            'M12 3 4 7v5c0 5 3.4 8 8 9 4.6-1 8-4 8-9V7l-8-4Zm-3 9 2 2 4-4',
        ],
        [
            __('Permissions'),
            route('permissions.index'),
            request()->routeIs('permissions.*'),
            'M15 7a4 4 0 1 0-7.9 1H3v4h3v3h3v-3h2.1A4 4 0 0 0 15 7Z',
        ],
        [
            __('Activity log'),
            route('management.activity-logs.index'),
            request()->routeIs('management.activity-logs.*'),
            'M4 19V9m5 10V5m5 14v-7m5 7V3',
        ],
        [
            __('Settings'),
            route('management.settings'),
            request()->routeIs('management.settings'),
            'M12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM19 12h2M3 12h2m7-9v2m0 14v2m6.36-2.64-1.42-1.42M7.05 7.05 5.64 5.64m12.72 0-1.42 1.42M7.05 16.95l-1.41 1.41',
        ],
        [
            __('AI Settings'),
            route('management.ai-settings.index'),
            request()->routeIs('management.ai-settings.*'),
            'M9.813 15.904 9 18.75l-.813-2.846a4.5 4.5 0 0 0-3.09-3.09L2.25 12l2.846-.813a4.5 4.5 0 0 0 3.09-3.09L9 5.25l.813 2.846a4.5 4.5 0 0 0 3.09 3.09L15.75 12l-2.846.813a4.5 4.5 0 0 0-3.09 3.09Z',
        ],
        [
            __('External MCP Servers'),
            route('management.external-mcp.index'),
            request()->routeIs('management.external-mcp.*'),
            'M4 5h16v6H4V5Zm0 8h16v6H4v-6Zm3-5h.01M7 16h.01M11 8h6m-6 8h6',
        ],
        [
            __('AI Usage & Conversations'),
            route('management.ai-usage.index'),
            request()->routeIs('management.ai-usage.*'),
            'M7.5 8.25h9m-9 3H12m-9.75 1.51c0 1.6 1.123 2.994 2.707 3.227 1.129.166 2.27.293 3.423.379.35.026.67.21.865.501L12 21l2.755-4.133a1.14 1.14 0 0 1 .865-.501 48.172 48.172 0 0 0 3.423-.379c1.584-.233 2.707-1.626 2.707-3.228V6.741c0-1.602-1.123-2.995-2.707-3.228A48.394 48.394 0 0 0 12 3c-2.392 0-4.744.175-7.043.513C3.373 3.746 2.25 5.14 2.25 6.741v6.018Z',
        ],
        [
            __('AI Memory'),
            route('management.ai-memory.index'),
            request()->routeIs('management.ai-memory.*'),
            'M12 6.042A8.967 8.967 0 0 0 6 3.75c-1.052 0-2.062.18-3 .512v14.25A8.987 8.987 0 0 1 6 18c2.305 0 4.408.867 6 2.292m0-14.25a8.966 8.966 0 0 1 6-2.292c1.052 0 2.062.18 3 .512v14.25A8.987 8.987 0 0 0 18 18a8.967 8.967 0 0 0-6 2.292m0-14.25v14.25',
        ],
    ];
@endphp

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="light">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf_token" content="{{ csrf_token() }}">
    <script>
        try {
            document.documentElement.setAttribute('data-theme', localStorage.getItem('theme') === 'dark' ? 'dark' : 'light')
        } catch (e) {}
    </script>
    <title>{{ $title }} | {{ __(config('app.name')) }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>

<body
    class="admin-shell min-h-screen overflow-x-hidden bg-[#f5f7f6] text-[#172033] antialiased dark:bg-slate-950 dark:text-slate-100"
    dir="{{ app()->getLocale() === 'fa' ? 'rtl' : 'ltr' }}">
    <div class="drawer md:drawer-open">
        <input id="management-drawer" type="checkbox" class="drawer-toggle">
        <div class="drawer-content min-h-screen">
            <header
                class="sticky top-0 z-30 border-b border-slate-200/80 bg-[#f5f7f6]/90 backdrop-blur-xl dark:border-slate-800 dark:bg-slate-900/90">
                <div class="flex h-14 items-center gap-1.5 px-2 sm:h-16 sm:gap-2 sm:px-4 lg:h-20 lg:px-6 xl:px-8">
                    <label for="management-drawer"
                        class="drawer-button grid h-8 w-8 shrink-0 place-items-center rounded-lg border border-slate-200 text-slate-600 sm:h-9 sm:w-9 sm:rounded-xl md:hidden dark:border-slate-700"
                        aria-controls="management-sidebar" aria-label="{{ __('Menu') }}"><svg class="h-4 w-4 sm:h-5 sm:w-5"
                            fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" d="M4 7h16M4 12h16M4 17h16" />
                        </svg>
                    </label>
                    <div class="min-w-0 flex-1 md:w-48 md:flex-none">
                        <p class="text-[8px] text-slate-400 sm:text-[9px] lg:text-[10px]">{{ __('Management') }} /
                            {{ $title }}</p>
                        <h1 class="mt-0.5 truncate text-xs font-bold text-slate-800 sm:text-sm lg:text-base dark:text-white">
                            {{ $title }}</h1>
                    </div>
                    <form method="GET" action="{{ route('users.index') }}" role="search"
                        class="mx-auto hidden w-full max-w-md lg:block">
                        <label class="relative block">
                            <span
                                class="pointer-events-none absolute inset-y-0 start-3 grid place-items-center text-slate-400">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <circle cx="11" cy="11" r="7" stroke-width="1.8" />
                                    <path stroke-linecap="round" stroke-width="1.8" d="m20 20-4-4" />
                                </svg></span>
                            <input type="search" name="search"
                                value="{{ request()->routeIs('users.index') ? request('search') : '' }}"
                                placeholder="{{ __('Search users, companies, and records...') }}"
                                class="h-11 w-full rounded-2xl border border-slate-200 bg-white ps-10 pe-4 text-xs outline-none transition placeholder:text-slate-400 focus:border-[#16a394] focus:ring-4 focus:ring-[#16a394]/10 dark:border-slate-700 dark:bg-slate-800 dark:focus:border-[#16a394]">
                        </label>
                    </form>
                    <div class="ms-auto flex shrink-0 items-center gap-1 sm:gap-1.5 lg:gap-2">
                        <label
                            class="swap swap-rotate grid h-8 w-8 cursor-pointer place-items-center rounded-lg border border-slate-200 text-slate-500 sm:h-9 sm:w-9 sm:rounded-xl lg:h-10 lg:w-10 dark:border-slate-700"
                            aria-label="{{ __('Dark mode') }}">
                            <input type="checkbox" value="dark" class="theme-controller">
                            <svg class="swap-off h-4 w-4 lg:h-5 lg:w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path d="M12 18a6 6 0 1 0 0-12 6 6 0 0 0 0 12Zm0-16v2m0 16v2M2 12h2m16 0h2" />
                            </svg>
                            <svg class="swap-on h-4 w-4 fill-current lg:h-5 lg:w-5" viewBox="0 0 24 24">
                                <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79Z" />
                            </svg>
                        </label>
                        <details class="dropdown dropdown-end">
                            <summary
                                class="flex h-8 cursor-pointer list-none items-center rounded-lg border border-slate-200 px-2 text-[10px] sm:h-9 sm:rounded-xl sm:text-[11px] lg:h-10 lg:px-3 lg:text-xs dark:border-slate-700">
                                {{ app()->isLocale('fa') ? 'FA' : 'EN' }}
                            </summary>
                            <div
                                class="dropdown-content z-50 mt-2 w-32 rounded-xl border border-slate-200 bg-white p-1.5 shadow-xl sm:w-36 lg:w-40 lg:p-2 dark:border-slate-700 dark:bg-slate-900">
                                @foreach (['fa' => __('Farsi'), 'en' => __('English')] as $locale => $label)
                                    <form id="management-locale-{{ $locale }}-form" method="POST"
                                        action="{{ route('locale') }}">
                                        @csrf
                                        <input type="hidden" name="locale" value="{{ $locale }}">
                                        <button
                                            class="w-full rounded-lg px-2 py-1.5 text-start text-[10px] sm:text-[11px] lg:px-3 lg:py-2 lg:text-xs hover:bg-slate-100 dark:hover:bg-slate-800">
                                            {{ $label }}
                                        </button>
                                    </form>
                                @endforeach
                            </div>
                        </details>
                        <details class="dropdown dropdown-end">
                            <summary
                                class="flex cursor-pointer list-none items-center gap-1 rounded-lg p-1 hover:bg-slate-50 sm:gap-1.5 sm:rounded-xl lg:gap-2 lg:p-1.5 dark:hover:bg-slate-800">
                                <span
                                    class="grid h-7 w-7 place-items-center rounded-lg bg-[#19a394] text-xs font-bold text-white sm:h-8 sm:w-8 sm:rounded-xl lg:h-9 lg:w-9 lg:text-sm">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span><span
                                    class="hidden max-w-24 truncate text-[10px] font-bold sm:block md:text-[11px] lg:max-w-28 lg:text-xs">{{ $user->name }}</span>
                            </summary>
                            <ul
                                class="dropdown-content menu z-50 mt-2 rounded-xl border border-slate-200 bg-white p-1.5 text-[10px] shadow-xl sm:text-[11px] lg:p-2 lg:text-xs dark:border-slate-700 dark:bg-slate-900">
                                <li class="menu-title"><span
                                        class="truncate font-normal text-slate-400">{{ $user->email }}</span>
                                </li>
                                <li><a href="{{ route('management.settings') }}">{{ __('Settings') }}</a></li>
                                <li><a href="{{ route('logout') }}" class="text-error">{{ __('Logout') }}</a>
                                </li>
                            </ul>
                        </details>
                    </div>
                </div>
                <x-impersonation-banner within-sticky-header />
            </header>
            <main class="relative w-full min-w-0 px-6 pb-7 pt-6 sm:px-6 sm:pt-10 lg:px-8 xl:px-10 xl:pb-10
                max-lg:[&_.table]:text-[0.875rem]! max-lg:[&_.table_:where(thead,tfoot)]:text-[0.875rem]!
                max-lg:[&_.table_:is(.text-base,.sm\:text-base,.md\:text-base)]:text-[1rem]!
                max-lg:[&_.table_:is(.text-sm,.sm\:text-sm,.md\:text-sm)]:text-[0.875rem]!
                max-lg:[&_.table_:is(.text-xs,.sm\:text-xs,.md\:text-xs)]:text-[0.75rem]!
                max-lg:[&_.table_.btn]:text-[0.875rem]!
                max-lg:[&_.table_.btn:not(.btn-sm)]:h-10! max-lg:[&_.table_.btn:not(.btn-sm)]:min-h-10! max-lg:[&_.table_.btn:not(.btn-sm)]:px-4!
                max-lg:[&_.table_.btn-sm]:h-8! max-lg:[&_.table_.btn-sm]:min-h-8! max-lg:[&_.table_.btn-sm]:px-3!">
                {{ $slot }}</main>
            <footer
                class="flex w-full flex-wrap justify-between gap-2 border-t border-slate-200 px-4 py-5 text-[10px] text-slate-400 sm:px-6 xl:px-8 dark:border-slate-800">
                <span>{{ __(config('app.name')) }} · {{ __('Version') }}
                    {{ localizeNumber(config('app.version')) }}</span><span>{{ __('Super-Admin Panel') }}</span>
            </footer>
        </div>
        <div class="drawer-side z-50">
            <label for="management-drawer" aria-label="{{ __('Close') }}" class="drawer-overlay"></label>
            <aside id="management-sidebar" class="relative flex min-h-full w-[min(18rem,calc(100vw-1rem))] flex-col overflow-y-auto bg-[#15263b] text-slate-300 shadow-2xl md:w-56 lg:w-72"
                aria-label="{{ __('Super-Admin navigation') }}">
                <div class="grid-paper pointer-events-none absolute inset-0 opacity-70"></div>
                <div class="relative flex h-20 items-center gap-3 border-b border-white/10 mr-1">
                    <a href="{{ route('management.dashboard') }}" class="flex min-w-0 flex-1 items-center gap-3 mt-2">
                        <span class="grid h-11 w-11 shrink-0 place-items-center rounded-2xl bg-[#16a394] shadow-lg shadow-emerald-950/30">
                            <img src="/images/logo.png" alt="" class="h-7 w-7 object-contain brightness-0 invert">
                        </span>
                        <span class="min-w-0">
                            <strong class="block truncate text-xl font-extrabold text-white">{{ __(config('app.name')) }}</strong>
                            <span class="mt-0.5 block text-[11px] text-slate-400">{{ __('Super-Admin Panel') }}</span>
                        </span>
                    </a>
                    <label for="management-drawer" class="grid h-9 w-9 place-items-center rounded-lg text-slate-400 hover:bg-white/10 md:hidden" aria-controls="management-sidebar" aria-label="{{ __('Close') }}">
                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" d="m6 6 12 12M18 6 6 18" />
                        </svg>
                    </label>
                </div>
                <nav class="scrollbar relative flex-1 px-4" aria-label="{{ __('Super-Admin navigation') }}">
                    <ul class="space-y-1.5 mt-2">
                        @foreach ($navigation as [$label, $url, $active, $icon])
                            <li><a href="{{ $url }}" @class([
                                'relative mb-1 flex min-h-12 items-center gap-3 rounded-xl px-3 text-sm font-medium transition before:absolute before:-start-4 before:h-7 before:w-1 before:rounded-e-full',
                                'bg-white/10 text-white before:bg-[#16a394]' => $active,
                                'text-slate-400 before:bg-transparent hover:bg-white/5 hover:text-white' => !$active,
                            ]) @if ($active) aria-current="page" @endif>
                                    <svg class="h-5 w-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" d="{{ $icon }}" />
                                    </svg><span>{{ $label }}</span>
                                </a></li>
                        @endforeach
                    </ul>
                </nav>
                <div class="relative m-4 rounded-2xl border border-white/10 bg-white/5 p-4">
                    <div class="mb-3 flex items-center justify-between text-xs">
                        <span class="text-slate-400">{{ __('Service health') }}</span>
                        <span class="flex items-center gap-1.5 text-emerald-300"><i class="h-2 w-2 rounded-full bg-emerald-400"></i>{{ __('Stable') }}</span>
                    </div>
                    <a href="{{ $hasWorkspace ? route('home') : route('management.dashboard') }}" class="flex items-center gap-3 border-t border-white/10 pt-3 transition" data-testid="go-to-workspace">
                        <span class="grid h-10 w-10 shrink-0 place-items-center rounded-xl bg-white/10 text-sm font-bold text-white">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                        <span class="min-w-0 flex-1"><strong class="block truncate text-xs text-white">{{ $user->name }}</strong><span class="mt-1 block text-[10px] text-slate-500">{{ __('Go to workspace') }}</span></span>
                        <svg class="h-4 w-4 text-slate-500 rtl:rotate-180" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" d="m9 18 6-6-6-6" />
                        </svg>
                    </a>
                </div>
            </aside>
        </div>
    </div>
    @stack('scripts')
    @stack('footer')
</body>

</html>
