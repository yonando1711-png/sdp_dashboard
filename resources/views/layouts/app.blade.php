<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('title', 'HARENT Dashboard')</title>
    <link rel="icon" href="{{ asset('images/logo.png') }}">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Outfit:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <style>
        body {
            font-family: 'Outfit', sans-serif;
        }

        [x-cloak] {
            display: none !important;
        }

        .glass {
            background: rgba(255, 255, 255, 0.7);
            backdrop-filter: blur(10px);
            -webkit-backdrop-filter: blur(10px);
            border: 1px solid rgba(255, 255, 255, 0.18);
        }

        .dark .glass {
            background: rgba(15, 23, 42, 0.7);
            border: 1px solid rgba(255, 255, 255, 0.05);
        }

        .sidebar-link.active {
            background: linear-gradient(90deg, rgba(99, 102, 241, 0.1) 0%, rgba(99, 102, 241, 0.05) 100%);
            color: #4f46e5;
            border-right: 3px solid #4f46e5;
        }

        .dark .sidebar-link.active {
            background: linear-gradient(90deg, rgba(99, 102, 241, 0.2) 0%, rgba(99, 102, 241, 0.05) 100%);
            color: #818cf8;
            border-right: 3px solid #818cf8;
        }

        /* Dark Mode Transitions */
        .theme-transition {
            transition: background-color 0.3s ease, border-color 0.3s ease, color 0.3s ease;
        }

        /* Force Search Placeholder Visibility */
        input[name="q"]::placeholder,
        input[x-model="search"]::placeholder {
            color: #0f172a !important;
            /* slate-900 */
            opacity: 1 !important;
        }

        .dark input[name="q"]::placeholder,
        .dark input[x-model="search"]::placeholder {
            color: #cbd5e1 !important;
            /* slate-300 */
        }
    </style>
    <script>
        // On page load or when changing themes, best to add inline in `head` to avoid FOUC
        if (localStorage.theme === 'dark' || (!('theme' in localStorage) && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
            document.documentElement.classList.add('dark')
        } else {
            document.documentElement.classList.remove('dark')
        }
    </script>
</head>

<body class="bg-slate-50 dark:bg-slate-950 text-slate-800 dark:text-slate-100 antialiased theme-transition" x-data="{ 
        sidebarOpen: false, 
        sidebarCollapsed: false,
        showUploadModal: false,
        isUploading: false,
        isDark: document.documentElement.classList.contains('dark'),
        toggleTheme() {
            if (this.isDark) {
                document.documentElement.classList.remove('dark');
                localStorage.theme = 'light';
                this.isDark = false;
            } else {
                document.documentElement.classList.add('dark');
                localStorage.theme = 'dark';
                this.isDark = true;
            }
        },
        init() {
            this.$watch('isDark', value => {
                // Ensure consistency
                if (value) document.documentElement.classList.add('dark');
                else document.documentElement.classList.remove('dark');
            });
        }
      }" x-init="init()">

    <!-- Mobile Header -->
    <header class="lg:hidden flex items-center justify-between p-4 glass sticky top-0 z-50">
        <a href="{{ route('dashboard') }}" class="flex items-center gap-2">
            <img src="{{ asset('images/logo.png') }}" alt="HARENT Stock" class="h-10 w-auto object-contain">
        </a>
        <div class="flex items-center gap-2">
            <button @click="toggleTheme()"
                class="p-2 rounded-lg bg-white dark:bg-slate-800 shadow-sm text-slate-600 dark:text-slate-300 hover:text-indigo-600 dark:hover:text-indigo-400 focus:outline-none transition-colors">
                <svg x-show="!isDark" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z">
                    </path>
                </svg>
                <svg x-show="isDark" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M12 3v1m0 16v1m9-9h-1M4 9h-1m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z">
                    </path>
                </svg>
            </button>
            <button @click="sidebarOpen = !sidebarOpen"
                class="p-2 rounded-lg bg-white dark:bg-slate-800 shadow-sm text-slate-600 dark:text-slate-300 hover:text-indigo-600 dark:hover:text-indigo-400 focus:outline-none transition-colors">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16">
                    </path>
                </svg>
            </button>
        </div>
    </header>

    <div class="flex min-h-screen">
        <!-- Sidebar -->
        <aside
            :class="{ 'translate-x-0': sidebarOpen, '-translate-x-full lg:translate-x-0': !sidebarOpen, 'lg:w-20': sidebarCollapsed, 'lg:w-64': !sidebarCollapsed }"
            class="fixed inset-y-0 left-0 z-40 bg-white dark:bg-slate-900 border-r border-slate-300 dark:border-slate-700 transition-all duration-300 lg:static transform flex flex-col w-64 h-screen lg:h-auto overflow-hidden">

            <!-- Sidebar Header -->
            <div class="h-20 flex items-center justify-center border-b border-slate-300 dark:border-slate-700 flex-shrink-0"
                :class="sidebarCollapsed ? 'px-0' : 'px-6 justify-start'">
                <img src="{{ asset('images/logo.png') }}" alt="HARENT Dashboard"
                    class="transition-all duration-300 object-contain"
                    :class="sidebarCollapsed ? 'h-8 w-8' : 'h-12 w-auto'" />
            </div>

            <!-- Scrollable Nav -->
            <nav class="p-4 space-y-1 flex-1 overflow-y-auto overflow-x-hidden custom-scrollbar">
                @if(auth()->check() && (auth()->user()->hasMenuPermission('dashboard') || auth()->user()->canViewStockNasional() || auth()->user()->hasMenuPermission('rental-pairs') || auth()->user()->hasMenuPermission('total-stock') || auth()->user()->hasMenuPermission('crm') || auth()->user()->hasMenuPermission('lor') || auth()->user()->canAccessSmd() || auth()->user()->hasMenuPermission('surat-kuasa') || auth()->user()->hasMenuPermission('disposal') || auth()->user()->canAccessAccountingReport() || auth()->user()->hasMenuPermission('history-mobil')))
                <div class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-2 mt-4 px-2 whitespace-nowrap overflow-hidden transition-all duration-300"
                    :class="sidebarCollapsed ? 'text-center' : 'px-4'">
                    <span x-show="!sidebarCollapsed">Overview</span>
                    <span x-show="sidebarCollapsed" class="block w-full border-b border-slate-200"></span>
                </div>
                @endif

                @if(auth()->check() && (auth()->user()->hasMenuPermission('dashboard') || auth()->user()->canViewStockNasional()))
                    @if(auth()->user()->canViewStockNasional())
                    <div x-data="{ open: {{ (request()->routeIs('dashboard') || request()->routeIs('stock-nasional*')) ? 'true' : 'false' }} }" class="space-y-1">
                        <button type="button" @click="open = !open"
                            class="sidebar-link w-full flex items-center justify-between px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ (request()->routeIs('dashboard') || request()->routeIs('stock-nasional*')) ? 'active' : '' }}"
                            title="Dashboard">
                            <div class="flex items-center gap-3">
                                <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                                    stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z">
                                    </path>
                                </svg>
                                <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                                    :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Dashboard</span>
                            </div>
                            <svg x-show="!sidebarCollapsed" class="w-4 h-4 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </button>
                        <div x-show="open && !sidebarCollapsed" x-transition class="pl-11 space-y-1">
                            @if(auth()->user()->hasMenuPermission('dashboard'))
                            <a href="{{ route('dashboard') }}"
                                class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('dashboard') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                                Dashboard
                            </a>
                            @endif
                            <a href="{{ route('stock-nasional') }}"
                                class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('stock-nasional*') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                                Stock Nasional
                            </a>
                        </div>
                    </div>
                    @else
                    <a href="{{ route('dashboard') }}"
                        class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 hover:bg-slate-50 hover:text-indigo-600 transition-all group {{ request()->routeIs('dashboard') ? 'active' : '' }}"
                        title="Dashboard">
                        <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                            stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z">
                            </path>
                        </svg>
                        <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                            :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Dashboard</span>
                    </a>
                    @endif
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('rental-pairs'))
                <a href="{{ route('rental.pairs') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 hover:bg-slate-50 hover:text-indigo-600 transition-all group {{ request()->routeIs('rental.pairs') ? 'active' : '' }}"
                    title="Rental Pairs">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Rental Pairs</span>
                </a>
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('total-stock'))
                <a href="{{ route('total.stock') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 hover:bg-slate-50 hover:text-indigo-600 transition-all group {{ request()->routeIs('total.stock') ? 'active' : '' }}"
                    title="Total Stock">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10">
                        </path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Total Stock</span>
                </a>
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('crm'))
                <a href="{{ route('crm.index') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 hover:bg-slate-50 hover:text-indigo-600 transition-all group {{ request()->routeIs('crm.index') ? 'active' : '' }}"
                    title="CRM">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z">
                        </path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">CRM</span>
                </a>
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('lor'))
                <a href="{{ route('lor.index') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('lor.index') ? 'active' : '' }}"
                    title="LoR (List of Rented)">
                    <!-- LoR Icon -->
                    <svg class="w-6 h-6 shrink-0 transition-transform duration-300 group-hover:scale-110" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4">
                        </path>
                    </svg>
                    <span
                        class="font-medium tracking-wide whitespace-nowrap transition-all duration-300 transform origin-left"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">LoR (List of Rented)</span>
                </a>
                @endif

                @if(auth()->check() && auth()->user()->canAccessSmd())
                    @if(auth()->user()->canViewEtReport() || auth()->user()->canViewCadanganBiaya() || auth()->user()->canViewListSo())
                    <div x-data="{ open: {{ (request()->routeIs('lor.smd') || request()->routeIs('lor.et-report*') || request()->routeIs('lor.cadangan-biaya*') || request()->routeIs('lor.list-so*')) ? 'true' : 'false' }} }" class="space-y-1">
                        <button type="button" @click="open = !open"
                            class="sidebar-link w-full flex items-center justify-between px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ (request()->routeIs('lor.smd') || request()->routeIs('lor.et-report*') || request()->routeIs('lor.cadangan-biaya*') || request()->routeIs('lor.list-so*')) ? 'active' : '' }}"
                            title="LoR (SMD)">
                            <div class="flex items-center gap-3">
                                <!-- LoR SMD Briefcase/Sales Icon -->
                                <svg class="w-6 h-6 shrink-0 transition-transform duration-300 group-hover:scale-110" fill="none"
                                    stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2 2v2m4 6h.01M5 20h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z">
                                    </path>
                                </svg>
                                <span class="font-medium tracking-wide whitespace-nowrap transition-all duration-300 transform origin-left"
                                    :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">LoR (SMD)</span>
                            </div>
                            <svg x-show="!sidebarCollapsed" class="w-4 h-4 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </button>
                        <div x-show="open && !sidebarCollapsed" x-transition class="pl-11 space-y-1">
                            <a href="{{ route('lor.smd') }}"
                                class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('lor.smd') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                                LoR (SMD)
                            </a>
                            @if(auth()->user()->canViewEtReport())
                            <a href="{{ route('lor.et-report') }}"
                                class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('lor.et-report*') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                                ET Report
                            </a>
                            @endif
                            @if(auth()->user()->canViewCadanganBiaya())
                            <a href="{{ route('lor.cadangan-biaya') }}"
                                class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('lor.cadangan-biaya*') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                                Cadangan Biaya
                            </a>
                            @endif
                            @if(auth()->user()->canViewListSo())
                            <a href="{{ route('lor.list-so') }}"
                                class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('lor.list-so*') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                                List SO
                            </a>
                            @endif
                        </div>
                    </div>
                    @else
                    <a href="{{ route('lor.smd') }}"
                        class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('lor.smd') ? 'active' : '' }}"
                        title="LoR (SMD)">
                        <!-- LoR SMD Briefcase/Sales Icon -->
                        <svg class="w-6 h-6 shrink-0 transition-transform duration-300 group-hover:scale-110" fill="none"
                            stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2 2v2m4 6h.01M5 20h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z">
                            </path>
                        </svg>
                        <span
                            class="font-medium tracking-wide whitespace-nowrap transition-all duration-300 transform origin-left"
                            :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">LoR (SMD)</span>
                    </a>
                    @endif
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('disposal'))
                <a href="{{ route('disposal.index') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('disposal.*') ? 'active' : '' }}"
                    title="Disposal">
                    <svg class="w-6 h-6 shrink-0 transition-transform duration-300 group-hover:scale-110" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z">
                        </path>
                    </svg>
                    <span
                        class="font-medium tracking-wide whitespace-nowrap transition-all duration-300 transform origin-left"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Disposal</span>
                </a>
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('surat-kuasa'))
                <div x-data="{ open: {{ request()->routeIs('surat-kuasa.*') ? 'true' : 'false' }} }" class="space-y-1">
                    <button type="button" @click="open = !open"
                        class="sidebar-link w-full flex items-center justify-between px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('surat-kuasa.*') ? 'active' : '' }}"
                        title="Surat Kuasa">
                        <div class="flex items-center gap-3">
                            <svg class="w-6 h-6 shrink-0 transition-transform duration-300 group-hover:scale-110" fill="none"
                                stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z">
                                </path>
                            </svg>
                            <span class="font-medium tracking-wide whitespace-nowrap transition-all duration-300 transform origin-left"
                                :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Surat Kuasa</span>
                        </div>
                        <svg x-show="!sidebarCollapsed" class="w-4 h-4 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                        </svg>
                    </button>
                    <div x-show="open && !sidebarCollapsed" x-transition class="pl-11 space-y-1">
                        <a href="{{ route('surat-kuasa.index') }}"
                            class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('surat-kuasa.index') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                            Surat Kuasa
                        </a>
                        <a href="{{ route('surat-kuasa.report') }}"
                            class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('surat-kuasa.report') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                            SK Report
                        </a>
                        @if(auth()->check() && auth()->user()->isItAdmin())
                        <a href="{{ route('surat-kuasa.logs') }}"
                            class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('surat-kuasa.logs') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                            <div class="flex items-center justify-between">
                                <span>SK Log</span>
                                <span class="px-1.5 py-0.2 rounded text-[9px] font-bold bg-indigo-500/10 text-indigo-500 border border-indigo-500/20">IT</span>
                            </div>
                        </a>
                        @endif
                    </div>
                </div>
                @endif

                @if(auth()->check() && (auth()->user()->canAccessAccountingReport() || auth()->user()->isItAdmin()))
                <div x-data="{ open: {{ request()->routeIs('accounting.*') || request()->routeIs('uc.report.*') ? 'true' : 'false' }} }" class="space-y-1">
                    <button type="button" @click="open = !open"
                        class="sidebar-link w-full flex items-center justify-between px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('accounting.*') || request()->routeIs('uc.report.*') ? 'active' : '' }}"
                        title="Accounting Report">
                        <div class="flex items-center gap-3">
                            <svg class="w-6 h-6 shrink-0 transition-transform duration-300 group-hover:scale-110" fill="none"
                                stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z">
                                </path>
                            </svg>
                            <span class="font-medium tracking-wide whitespace-nowrap transition-all duration-300 transform origin-left"
                                :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Accounting Report</span>
                        </div>
                        <svg x-show="!sidebarCollapsed" class="w-4 h-4 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                        </svg>
                    </button>
                    <div x-show="open && !sidebarCollapsed" x-transition class="pl-11 space-y-1">
                        @if(auth()->user()->canViewSummaryRentedVehicle())
                        <a href="{{ route('accounting.summary-rented-vehicle') }}"
                            class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('accounting.summary-rented-vehicle*') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                            Summary Rented Vehicle
                        </a>
                        @endif

                        @if(auth()->user()->canViewUninvoicedAccounting())
                        <a href="{{ route('accounting.uninvoiced') }}"
                            class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('accounting.uninvoiced*') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                            Uninvoiced Accounting
                        </a>
                        @endif

                        @if(auth()->user()->canViewUncoveredCost())
                        <a href="{{ route('uc.report.index') }}"
                            class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('uc.report.*') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                            Uncovered Cost
                        </a>
                        @endif
                    </div>
                </div>
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('history-mobil'))
                <div x-data="{ open: {{ request()->routeIs('warehouse.*') ? 'true' : 'false' }} }" class="space-y-1">
                    <button type="button" @click="open = !open"
                        class="sidebar-link w-full flex items-center justify-between px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('warehouse.*') ? 'active' : '' }}"
                        title="Warehouse">
                        <div class="flex items-center gap-3">
                            <svg class="w-6 h-6 shrink-0 transition-transform duration-300 group-hover:scale-110" fill="none"
                                stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                    d="M3 10l9-6 9 6v9a1 1 0 01-1 1h-4v-6H8v6H4a1 1 0 01-1-1v-9z">
                                </path>
                            </svg>
                            <span class="font-medium tracking-wide whitespace-nowrap transition-all duration-300 transform origin-left"
                                :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Warehouse</span>
                        </div>
                        <svg x-show="!sidebarCollapsed" class="w-4 h-4 transition-transform duration-200" :class="open ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                        </svg>
                    </button>
                    <div x-show="open && !sidebarCollapsed" x-transition class="pl-11 space-y-1">
                        <a href="{{ route('warehouse.history-mobil') }}"
                            class="block px-3 py-2 rounded-lg text-xs font-semibold text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:bg-slate-100 dark:hover:bg-slate-800/50 transition-colors {{ request()->routeIs('warehouse.history-mobil*') ? 'text-indigo-600 dark:text-indigo-400 font-bold bg-indigo-50/50 dark:bg-indigo-950/30' : '' }}">
                            History Mobil
                        </a>
                    </div>
                </div>
                @endif

                @if(auth()->check() && (auth()->user()->hasMenuPermission('in-stock') || auth()->user()->hasMenuPermission('active-rentals') || auth()->user()->hasMenuPermission('in-service')))
                <div class="text-xs font-semibold text-slate-400 uppercase tracking-wider mb-2 mt-6 px-2 whitespace-nowrap overflow-hidden transition-all duration-300"
                    :class="sidebarCollapsed ? 'text-center' : 'px-4'">
                    <span x-show="!sidebarCollapsed">Inventory</span>
                    <span x-show="sidebarCollapsed" class="block w-full border-b border-slate-200 dark:border-slate-800"></span>
                </div>
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('in-stock'))
                <a href="{{ route('details', ['category' => 'in_stock']) }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->input('category') == 'in_stock' ? 'active' : '' }}"
                    title="In Stock">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">In Stock</span>
                </a>
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('active-rentals'))
                <a href="{{ route('details', ['category' => 'active_rentals']) }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->input('category') == 'active_rentals' ? 'active' : '' }}"
                    title="Active Rental">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z">
                        </path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Active Rental</span>
                </a>
                @endif

                @if(auth()->check() && auth()->user()->hasMenuPermission('in-service'))
                <a href="{{ route('details', ['category' => 'in_service']) }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->input('category') == 'in_service' ? 'active' : '' }}"
                    title="In Service">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z">
                        </path>
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">In Service</span>
                </a>
                @endif

                @if(auth()->check() && auth()->user()->isItAdmin())
                <div class="text-xs font-semibold text-slate-400 dark:text-slate-500 uppercase tracking-wider mb-2 mt-6 px-2 whitespace-nowrap overflow-hidden transition-all duration-300"
                    :class="sidebarCollapsed ? 'text-center' : 'px-4'">
                    <span x-show="!sidebarCollapsed">Utilities</span>
                    <span x-show="sidebarCollapsed"
                        class="block w-full border-b border-slate-200 dark:border-slate-800"></span>
                </div>

                <a href="{{ route('users.index') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('users.index') ? 'active' : '' }}"
                    title="User Management">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z"></path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">User Management</span>
                </a>

                <a href="{{ route('import') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('import') ? 'active' : '' }}"
                    title="Import Data">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"></path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Import Data</span>
                </a>

                <a href="{{ route('uc.import.index') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('uc.import.*') ? 'active' : '' }}"
                    title="Rentcar Import (UC)">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Rentcar Import (UC)</span>
                </a>

                <a href="{{ route('uc.sync.index') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('uc.sync.*') ? 'active' : '' }}"
                    title="Odoo Sync (UC)">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"></path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Odoo Sync (UC)</span>
                </a>

                <a href="{{ route('help') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('help') ? 'active' : '' }}"
                    title="Help & Guide">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z">
                        </path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Help & Guide</span>
                </a>

                <a href="{{ route('settings') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('settings') ? 'active' : '' }}"
                    title="Settings">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z">
                        </path>
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Settings</span>
                </a>

                <a href="{{ route('backups.index') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('backups.*') ? 'active' : '' }}"
                    title="Database Backup">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4m0 5c0 2.21-3.582 4-8 4s-8-1.79-8-4">
                        </path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">Database Backup</span>
                </a>

                <a href="{{ route('cutover.index') }}"
                    class="sidebar-link flex items-center gap-3 px-4 py-3 rounded-xl text-slate-600 dark:text-slate-400 hover:bg-slate-50 dark:hover:bg-slate-800 hover:text-indigo-600 dark:hover:text-indigo-400 transition-all group {{ request()->routeIs('cutover.*') ? 'active' : '' }}"
                    title="Migration / Cutover">
                    <svg class="w-5 h-5 group-hover:scale-110 transition-transform flex-shrink-0" fill="none"
                        stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z">
                        </path>
                    </svg>
                    <span class="font-medium whitespace-nowrap overflow-hidden transition-all duration-300 flex items-center gap-2"
                        :class="sidebarCollapsed ? 'w-0 opacity-0' : 'w-auto opacity-100'">
                        <span>Migration / Cutover</span>
                        @if(\App\Support\CutoverControl::hasAnyActive())
                            <span class="inline-block w-2 h-2 rounded-full bg-rose-500 animate-pulse"></span>
                        @endif
                    </span>
                </a>
                @endif

            </nav>

            <!-- Sidebar Footer -->
            <div class="p-4 border-t border-slate-300 dark:border-slate-700 bg-slate-50 dark:bg-slate-900 whitespace-nowrap overflow-hidden transition-all duration-300 flex-shrink-0"
                 :class="sidebarCollapsed ? 'items-center justify-center p-2' : ''">
                @if(auth()->check())
                <div class="flex items-center gap-3" :class="sidebarCollapsed ? 'justify-center' : ''">
                    <div class="w-8 h-8 rounded-full bg-indigo-500 text-white font-bold text-xs flex items-center justify-center flex-shrink-0 shadow-sm">
                        {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                    </div>
                    <div :class="sidebarCollapsed ? 'hidden' : 'block'" class="overflow-hidden">
                        <div class="text-xs font-bold text-slate-700 dark:text-slate-200 truncate">{{ auth()->user()->name }}</div>
                        <div class="text-[10px] font-semibold text-indigo-600 dark:text-indigo-400">
                            @if(auth()->user()->isItAdmin())
                                👑 IT Admin
                            @elseif(auth()->user()->isNationwide())
                                🌐 Jakarta HQ
                            @else
                                🏢 {{ auth()->user()->branch }}
                            @endif
                        </div>
                    </div>
                </div>
                @endif
            </div>
        </aside>

        <!-- Overlay -->
        <div x-show="sidebarOpen" @click="sidebarOpen = false" class="fixed inset-0 z-30 bg-black/20 backdrop-blur-sm lg:hidden" style="display: none;"></div>

        <!-- Main Content -->
        <main class="flex-1 min-w-0 overflow-hidden bg-slate-50/50 dark:bg-slate-950 flex flex-col theme-transition">
            @if(auth()->check() && auth()->user()->isItAdmin() && \App\Support\CutoverControl::hasAnyActive())
            <div class="bg-amber-600 text-white px-4 py-2 text-xs font-semibold flex flex-wrap items-center justify-between gap-2">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="font-extrabold uppercase tracking-wider">Cutover Mode Aktif (IT Admin View):</span>
                    @if(\App\Support\CutoverControl::isMaintenanceMode())
                        <span class="px-2 py-0.5 rounded bg-black/25">Maintenance Mode ON</span>
                    @endif
                    @if(\App\Support\CutoverControl::isSyncFrozen())
                        <span class="px-2 py-0.5 rounded bg-black/25">Sync &amp; Auto SK Frozen ON</span>
                    @endif
                    @if(\App\Support\CutoverControl::isRedirectEnabled())
                        <span class="px-2 py-0.5 rounded bg-black/25">Auto-Redirect ON &rarr; {{ \App\Support\CutoverControl::redirectUrl() }}</span>
                    @endif
                </div>
                <a href="{{ route('cutover.index') }}" class="underline font-bold hover:text-amber-100">Kelola Cutover &rarr;</a>
            </div>
            @endif
            <!-- Desktop Top Bar -->
            <div class="bg-white dark:bg-slate-900 border-b border-slate-300 dark:border-slate-700 p-4 hidden lg:flex items-center gap-4 sticky top-0 z-40">
                <button @click="sidebarCollapsed = !sidebarCollapsed" class="p-2 text-slate-500 hover:text-indigo-600 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-800 transition-colors">
                     <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h7"></path></svg>
                </button>
                @if(auth()->check() && request()->routeIs('dashboard', 'rental.pairs', 'total.stock*', 'details', 'active-rentals.*', 'summary'))
                <div class="flex-1 px-4 flex items-center" x-data="{
                    query: '',
                    suggestions: [],
                    selectedIndex: -1,
                    showSuggestions: false,
                    isLoading: false,
                    async fetchSuggestions() {
                        const trimmed = this.query.trim();
                        if (trimmed.length < 2) {
                            this.suggestions = [];
                            this.showSuggestions = false;
                            return;
                        }
                        this.isLoading = true;
                        try {
                            const res = await fetch(`/api/suggestions?q=${encodeURIComponent(trimmed)}`);
                            const data = await res.json();
                            this.suggestions = data;
                            this.showSuggestions = data.length > 0;
                            this.selectedIndex = -1;
                        } catch (e) {
                            console.error('Navbar search error:', e);
                        } finally {
                            this.isLoading = false;
                        }
                    },
                    selectSuggestion(index) {
                        if (index >= 0 && index < this.suggestions.length) {
                            const item = this.suggestions[index];
                            const val = item.value || item.lot_number;
                            this.query = val;
                            this.showSuggestions = false;
                            window.location.href = `/details?category=search&q=${encodeURIComponent(val)}`;
                        }
                    },
                    handleSubmit() {
                        if (this.selectedIndex >= 0 && this.selectedIndex < this.suggestions.length) {
                            this.selectSuggestion(this.selectedIndex);
                        } else if (this.query.trim().length > 0) {
                            window.location.href = `/details?category=search&q=${encodeURIComponent(this.query.trim())}`;
                        }
                    }
                }" @click.outside="showSuggestions = false">
                    <form action="{{ route('details') }}" method="GET" class="w-full max-w-lg flex items-center gap-2" @submit.prevent="handleSubmit()">
                        <input type="hidden" name="category" value="search">
                        
                        <div class="relative flex-1">
                            <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none">
                                <svg class="w-5 h-5 text-slate-400 dark:text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path></svg>
                            </div>
                            <input type="text" name="q" x-model="query" 
                                   @input.debounce.300ms="fetchSuggestions()"
                                   @keydown.arrow-down.prevent="if (suggestions.length) { selectedIndex = Math.min(selectedIndex + 1, suggestions.length - 1); showSuggestions = true; }"
                                   @keydown.arrow-up.prevent="if (suggestions.length) { selectedIndex = Math.max(selectedIndex - 1, -1); showSuggestions = true; }"
                                   @keydown.escape="showSuggestions = false"
                                   @focus="if (suggestions.length > 0) showSuggestions = true"
                                   autocomplete="off"
                                   class="w-full pl-10 pr-9 py-2 rounded-xl border border-slate-400 dark:border-slate-500 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:border-transparent transition-all bg-slate-50 dark:bg-slate-800 focus:bg-white dark:focus:bg-slate-700 placeholder:text-slate-900 placeholder:opacity-100 dark:placeholder:text-slate-300 text-sm" 
                                   placeholder="Global Search (Lot, Customer, Product, Location)...">

                            <!-- Loading Indicator -->
                            <div x-show="isLoading" class="absolute right-3 top-2.5" x-cloak style="display: none;">
                                <svg class="animate-spin h-4 w-4 text-slate-400" fill="none" viewBox="0 0 24 24">
                                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
                                </svg>
                            </div>

                            <!-- Recommendations Dropdown -->
                            <div x-show="showSuggestions && suggestions.length > 0" x-cloak style="display: none;"
                                 class="absolute left-0 w-full min-w-[340px] sm:min-w-[480px] md:min-w-[620px] max-w-[90vw] mt-2 bg-white dark:bg-slate-800 rounded-xl shadow-2xl border border-slate-300 dark:border-slate-600 overflow-hidden z-50 divide-y divide-slate-100 dark:divide-slate-700/60 max-h-[340px] overflow-y-auto custom-scrollbar">
                                <template x-for="(item, index) in suggestions" :key="index">
                                    <div @click="selectSuggestion(index)"
                                         @mouseenter="selectedIndex = index"
                                         :class="{'bg-indigo-50 dark:bg-indigo-900/30': selectedIndex === index, 'border-indigo-500': selectedIndex === index}"
                                         class="px-3.5 py-2.5 cursor-pointer border-l-4 border-transparent hover:bg-indigo-50 dark:hover:bg-indigo-900/30 transition-all flex items-center justify-between gap-3">
                                        <div class="flex flex-col min-w-0 flex-1">
                                            <div class="flex items-start justify-between gap-2">
                                                <span class="text-xs font-bold text-slate-800 dark:text-slate-100 break-words whitespace-normal leading-snug" x-text="item.title || item.lot_number"></span>
                                                <span x-show="item.type === 'customer'" class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-purple-100 dark:bg-purple-950/60 text-purple-700 dark:text-purple-300 border border-purple-200 dark:border-purple-800 shrink-0">
                                                    🏢 Customer
                                                </span>
                                                <span x-show="item.type === 'vehicle'" class="px-1.5 py-0.5 rounded text-[10px] font-semibold bg-blue-100 dark:bg-blue-950/60 text-blue-700 dark:text-blue-300 border border-blue-200 dark:border-blue-800 shrink-0">
                                                    🚗 Vehicle
                                                </span>
                                            </div>
                                            <span class="text-[11px] text-slate-500 dark:text-slate-400 break-words whitespace-normal mt-0.5" x-text="item.subtitle || item.product"></span>
                                        </div>
                                        <svg class="w-3.5 h-3.5 text-slate-400 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                                    </div>
                                </template>
                            </div>
                        </div>

                        <!-- Search Button -->
                        <button type="submit" 
                                class="px-5 py-2 bg-slate-800 dark:bg-indigo-600 hover:bg-slate-700 dark:hover:bg-indigo-700 text-white rounded-xl text-sm font-medium transition-colors shadow-md shadow-slate-200 dark:shadow-indigo-900/20 shrink-0 cursor-pointer">
                            Search
                        </button>
                    </form>
                </div>
                @else
                <div class="flex-1"></div>
                @endif

                @if(auth()->check() && auth()->user()->isNationwide() && !request()->routeIs('lor.*') && !request()->routeIs('surat-kuasa.*') && !request()->routeIs('disposal.*'))
                @php
                    $allOdooBranches = \App\Models\Item::withoutGlobalScope('exclude_order_only')
                        ->whereNotNull('warehouse')
                        ->where('warehouse', '!=', '')
                        ->distinct()
                        ->pluck('warehouse')
                        ->sort()
                        ->values();
                @endphp
                <!-- HQ Branch Switcher -->
                <form action="{{ route('hq.branch.switch') }}" method="POST" class="flex items-center gap-2">
                    @csrf
                    <span class="text-xs font-bold text-slate-400">View Branch:</span>
                    <select name="branch" onchange="this.form.submit()" class="px-2.5 py-1.5 rounded-xl bg-slate-100 dark:bg-slate-800 border border-slate-300 dark:border-slate-700 text-xs font-bold text-indigo-600 dark:text-indigo-400 focus:outline-none cursor-pointer">
                        <option value="ALL" {{ session('active_hq_branch') == 'ALL' || !session('active_hq_branch') ? 'selected' : '' }}>ALL (Nationwide View)</option>
                        @foreach($allOdooBranches as $b)
                            <option value="{{ $b }}" {{ (session('active_hq_branch') == $b || ($b == 'JAKARTA' && session('active_hq_branch') == 'JKT') || ($b == 'SURABAYA' && session('active_hq_branch') == 'SUB') || ($b == 'SEMARANG' && session('active_hq_branch') == 'SMG') || (in_array($b, ['BALI','DENPASAR']) && session('active_hq_branch') == 'DPS')) ? 'selected' : '' }}>
                                {{ $b }}
                            </option>
                        @endforeach
                    </select>
                </form>
                @endif

                <!-- Theme Toggle -->
                <button @click="toggleTheme()" class="p-2.5 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-500 dark:text-slate-400 hover:text-indigo-600 dark:hover:text-indigo-400 hover:border-indigo-100 dark:hover:border-indigo-900 transition-all shadow-sm">
                    <svg x-show="!isDark" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20.354 15.354A9 9 0 018.646 3.646 9.003 9.003 0 0012 21a9.003 9.003 0 008.354-5.646z"></path></svg>
                    <svg x-show="isDark" class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v1m0 16v1m9-9h-1M4 9h-1m15.364 6.364l-.707-.707M6.343 6.343l-.707-.707m12.728 0l-.707.707M6.343 17.657l-.707.707M16 12a4 4 0 11-8 0 4 4 0 018 0z"></path></svg>
                </button>

                @if(auth()->check())
                <!-- User Profile & Logout Menu -->
                <div class="relative" x-data="{ userMenu: false }">
                    <button type="button" @click="userMenu = !userMenu" class="flex items-center gap-2.5 px-3 py-1.5 rounded-xl border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700 transition-all shadow-sm">
                        <div class="w-7 h-7 rounded-full bg-gradient-to-br from-indigo-500 to-cyan-500 flex items-center justify-center text-white font-bold text-xs shadow-sm">
                            {{ strtoupper(substr(auth()->user()->name, 0, 1)) }}
                        </div>
                        <div class="text-left hidden sm:block">
                            <div class="text-xs font-bold leading-tight">{{ auth()->user()->name }}</div>
                            <div class="text-[10px] font-medium text-slate-500 dark:text-slate-400">
                                @if(auth()->user()->isItAdmin())
                                    👑 IT Admin
                                @elseif(auth()->user()->isNationwide())
                                    🌐 Jakarta HQ
                                @else
                                    🏢 {{ auth()->user()->branch }}
                                @endif
                            </div>
                        </div>
                        <svg class="w-4 h-4 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
                    </button>

                    <div x-show="userMenu" @click.away="userMenu = false" style="display: none;" class="absolute right-0 mt-2 w-48 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 rounded-xl shadow-xl py-1.5 z-50 text-xs font-medium" x-transition>
                        <div class="px-4 py-2 border-b border-slate-100 dark:border-slate-800">
                            <p class="font-bold text-slate-800 dark:text-slate-200">{{ auth()->user()->name }}</p>
                            <p class="text-[10px] text-slate-500 truncate">{{ auth()->user()->email }}</p>
                        </div>
                        @if(auth()->user()->isItAdmin())
                            <a href="{{ route('users.index') }}" class="block px-4 py-2 text-slate-700 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800">User Management</a>
                            <a href="{{ route('settings') }}" class="block px-4 py-2 text-slate-700 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800">System Settings</a>
                            <a href="{{ route('backups.index') }}" class="block px-4 py-2 text-slate-700 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800">Database Backup</a>
                        @endif
                        <form action="{{ route('logout') }}" method="POST">
                            @csrf
                            <button type="submit" class="w-full text-left px-4 py-2 text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/50 font-bold transition-colors">
                                Log Out
                            </button>
                        </form>
                    </div>
                </div>
                @endif
            </div>

            <div class="flex-1 overflow-y-auto">
                <div class="w-full mx-auto px-4 sm:px-6 lg:px-8 py-8">
                    @if(session('success'))
                        <div x-data="{ show: true }" x-show="show"
                            class="mb-6 p-4 rounded-xl bg-green-50 border border-green-200 text-green-700 flex items-center justify-between shadow-sm">
                            <div class="flex items-center gap-2">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                                <span class="font-medium">{{ session('success') }}</span>
                            </div>
                            <button @click="show = false" class="text-green-500 hover:text-green-700"><svg class="w-4 h-4"
                                    fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M6 18L18 6M6 6l12 12"></path>
                                </svg></button>
                        </div>
                    @endif

                    @yield('content')
                </div>
            </div>
        </main>
    </div>


    <!-- Upload Modal (Alpine.js) -->
    <div x-show="showUploadModal" x-cloak class="fixed inset-0 z-50 overflow-y-auto" aria-labelledby="modal-title"
        role="dialog" aria-modal="true">

        <div class="flex items-end justify-center min-h-screen pt-4 px-4 pb-20 text-center sm:block sm:p-0">
            <!-- Backdrop -->
            <div x-show="showUploadModal" x-transition:enter="ease-out duration-300"
                x-transition:enter-start="opacity-0" x-transition:enter-end="opacity-100"
                x-transition:leave="ease-in duration-200" x-transition:leave-start="opacity-100"
                x-transition:leave-end="opacity-0" class="fixed inset-0 bg-slate-900/75 transition-opacity"
                @click="showUploadModal = false" aria-hidden="true"></div>

            <span class="hidden sm:inline-block sm:align-middle sm:h-screen" aria-hidden="true">&#8203;</span>

            <!-- Modal Panel -->
            <div x-show="showUploadModal" x-transition:enter="ease-out duration-300"
                x-transition:enter-start="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                x-transition:enter-end="opacity-100 translate-y-0 sm:scale-100"
                x-transition:leave="ease-in duration-200"
                x-transition:leave-start="opacity-100 translate-y-0 sm:scale-100"
                x-transition:leave-end="opacity-0 translate-y-4 sm:translate-y-0 sm:scale-95"
                class="relative z-50 inline-block align-bottom bg-white rounded-2xl text-left overflow-hidden shadow-xl transform transition-all sm:my-8 sm:align-middle sm:max-w-lg sm:w-full">

                <form action="{{ route('summary.generate') }}" method="POST" enctype="multipart/form-data"
                    @submit="isUploading = true">
                    @csrf
                    <div class="bg-white px-4 pt-5 pb-4 sm:p-6 sm:pb-4">
                        <div class="sm:flex sm:items-start">
                            <div
                                class="mx-auto flex-shrink-0 flex items-center justify-center h-12 w-12 rounded-full bg-indigo-100 sm:mx-0 sm:h-10 sm:w-10">
                                <svg class="h-6 w-6 text-indigo-600" fill="none" stroke="currentColor"
                                    viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                        d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12">
                                    </path>
                                </svg>
                            </div>
                            <div class="mt-3 text-center sm:mt-0 sm:ml-4 sm:text-left w-full">
                                <h3 class="text-lg leading-6 font-medium text-slate-900" id="modal-title">Import Data
                                </h3>
                                <div class="mt-2">
                                    <p class="text-sm text-slate-500 mb-4">Upload your Excel file to update the
                                        dashboard.</p>
                                    <input type="file" name="file" required class="block w-full text-sm text-slate-500
                                      file:mr-4 file:py-2 file:px-4
                                      file:rounded-full file:border-0
                                      file:text-sm file:font-semibold
                                      file:bg-indigo-50 file:text-indigo-700
                                      hover:file:bg-indigo-100
                                    " />
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="bg-slate-50 px-4 py-3 sm:px-6 sm:flex sm:flex-row-reverse">
                        <button type="submit"
                            class="w-full inline-flex justify-center rounded-xl border border-transparent shadow-sm px-4 py-2 bg-indigo-600 text-base font-medium text-white hover:bg-indigo-700 focus:outline-none sm:ml-3 sm:w-auto sm:text-sm disabled:opacity-50 disabled:cursor-not-allowed"
                            :disabled="isUploading">
                            <svg x-show="isUploading" class="animate-spin -ml-1 mr-3 h-5 w-5 text-white"
                                xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor"
                                    stroke-width="4"></circle>
                                <path class="opacity-75" fill="currentColor"
                                    d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z">
                                </path>
                            </svg>
                            <span x-text="isUploading ? 'Processing...' : 'Upload'"></span>
                        </button>
                        <button type="button"
                            class="mt-3 w-full inline-flex justify-center rounded-xl border border-slate-300 shadow-sm px-4 py-2 bg-white text-base font-medium text-slate-700 hover:bg-slate-50 focus:outline-none sm:mt-0 sm:ml-3 sm:w-auto sm:text-sm disabled:opacity-50"
                            @click="showUploadModal = false" :disabled="isUploading">
                            Cancel
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    @yield('scripts')
</body>

</html>