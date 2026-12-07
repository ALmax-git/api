<!DOCTYPE html>
<html class="dark" lang="en">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Core-X Developer Documentation | ALmax Cloud</title>

        <!-- SEO Meta Tags -->
        <meta name="description" content="Core-X Developer Documentation — comprehensive guides, API references, and examples for building on the ALmax Cloud platform.">
        <meta name="keywords" content="ALmax Cloud, Core-X, developer documentation, API, SDK, guides, tutorials, cloud platform">
        <meta name="author" content="ALmax Cloud">
        <meta name="robots" content="index, follow">
        <link href="https://api.almaxcloud.com/" rel="canonical" />

        <link type="image/x-icon" href="/apple-touch-icon.png" rel="shortcut icon">
        <!-- Open Graph / Facebook -->
        <meta property="og:type" content="website">
        <meta property="og:title" content="Core-X Developer Documentation | ALmax Cloud">
        <meta property="og:description" content="Comprehensive developer documentation for Core-X on ALmax Cloud — API references, quickstart guides, and examples.">
        <meta property="og:url" content="https://api.almaxcloud.com/">
        <meta property="og:site_name" content="ALmax Cloud">
        <meta property="og:image" content="https://api.almaxcloud.com/og-image.png">

        <!-- Twitter -->
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:site" content="@almaxcloud">
        <meta name="twitter:title" content="Core-X Developer Documentation | ALmax Cloud">
        <meta name="twitter:description" content="API references, guides and examples for building on ALmax Cloud's Core-X platform.">
        <meta name="twitter:image" content="https://api.almaxcloud.com/og-image.png">

        <style>
            body {
                background-color: #020408;
                color: #f8fafc;
                font-family: 'Inter', sans-serif;
            }

            .bg-grid {
                background-size: 40px 40px;
                background-image:
                    linear-gradient(to right, rgba(0, 240, 255, 0.03) 1px, transparent 1px),
                    linear-gradient(to bottom, rgba(0, 240, 255, 0.03) 1px, transparent 1px);
            }

            .glow-cyan {
                box-shadow: 0 0 25px rgba(0, 240, 255, 0.15);
            }

            .glow-cyan-lg {
                box-shadow: 0 0 50px rgba(0, 240, 255, 0.25);
            }

            .glass-panel {
                background: rgba(13, 19, 34, 0.75);
                backdrop-filter: blur(12px);
                -webkit-backdrop-filter: blur(12px);
                border: 1px solid rgba(0, 240, 255, 0.15);
            }

            /* Custom scrollbar */
            ::-webkit-scrollbar {
                width: 6px;
                height: 6px;
            }

            ::-webkit-scrollbar-track {
                background: #020408;
            }

            ::-webkit-scrollbar-thumb {
                background: #1e293b;
                border-radius: 3px;
            }

            ::-webkit-scrollbar-thumb:hover {
                background: #00f0ff;
            }
        </style>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
    </head>

    <body class="bg-grid bg-core-bg selection:bg-core-cyan min-h-screen overflow-x-hidden selection:text-black" x-data="coreDocsApp()" @keydown.window.prevent.ctrl.k="searchOpen = true" @keydown.window.prevent.meta.k="searchOpen = true" @keydown.escape.window="searchOpen = false">

        <div class="fixed inset-0 z-50 flex flex-col items-center justify-center overflow-hidden bg-[black]" x-show="is_loading" x-transition:leave="transition ease-in duration-700" x-transition:leave-start="opacity-100 scale-100 filter blur-none" x-transition:leave-end="opacity-0 scale-110 filter blur-xl">

            <div class="scanlines"></div>

            <!-- Loader Content -->
            <div class="relative z-10 flex flex-col items-center">
                <!-- Glitching Logo -->
                <div class="glitch-text mb-8" data-text="Core-X">Core-X</div>

                <!-- Rotating Rings -->
                <div class="relative flex h-32 w-32 items-center justify-center">
                    <div class="loader-ring absolute inset-0 opacity-80"></div>
                    <div class="loader-ring border-t-cyber-pink absolute inset-2 border-l-[#00f0ff] opacity-60" style="animation-direction: reverse; animation-duration: 2s;"></div>
                    <div class="absolute inset-4 rounded-full border border-[#00f0ff]/30"></div>
                    <!-- Central Icon -->
                    <div class="ph-fill h-12 w-12 animate-pulse text-4xl text-[#00f0ff]" style="background-image: url('/logo.png'); background-repeat: no-repeat; background-size: cover;"></div>
                </div>

                <!-- Boot Sequence Text -->
                <div class="mt-12 flex h-16 flex-col items-center justify-end text-center font-mono text-sm tracking-widest text-[#00f0ff]/80">
                    {{-- <span class="animate-pulse" x-text="currentBootText"></span> --}}
                    <div class="mt-2 h-[2px] w-48 overflow-hidden rounded-full bg-white/10">
                        <div class="h-full bg-white transition-all duration-300 ease-out" :style="`width: ${loading_progress}%`"></div>
                    </div>
                </div>
            </div>
        </div>
        <div class="fixed bottom-6 right-6 z-50 transform transition-all duration-300" x-show="toastVisible" x-transition:enter="translate-y-2 opacity-0" x-transition:enter-end="translate-y-0 opacity-100" x-transition:leave="opacity-0">
            <div class="glass-panel glow-cyan border-core-cyan/40 text-core-cyan flex items-center space-x-3 rounded-lg border px-4 py-3">
                <svg class="text-core-cyan h-5 w-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                </svg>
                <span class="text-sm font-medium text-white" x-text="toastMessage"></span>
            </div>
        </div>

        <div class="fixed inset-0 z-50 flex items-start justify-center bg-black/80 px-4 pt-20 backdrop-blur-md" x-show="searchOpen && !is_loading" x-transition.opacity @click.self="searchOpen = false">
            <div class="glass-panel glow-cyan-lg border-core-cyan/40 w-full max-w-2xl overflow-hidden rounded-xl border shadow-2xl" @click.stop>
                <div class="border-core-border flex items-center border-b px-4 py-3">
                    <svg class="text-core-cyan mr-3 h-5 w-5 shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                    </svg>
                    <input class="w-full bg-transparent text-sm font-medium text-white placeholder-slate-500 focus:outline-none" type="text" x-model="searchQuery" placeholder="Search documentation, APIs, SDKs, or error codes..." autofocus x-ref="searchInput">
                    <span class="border-core-border rounded border bg-slate-900 px-2 py-1 text-xs text-slate-500">ESC</span>
                </div>
                <div class="max-h-96 space-y-1 overflow-y-auto p-2">
                    <template x-for="result in filteredSearchResults" :key="result.id">
                        <button class="group flex w-full items-center justify-between rounded-lg px-3 py-2.5 text-left transition-colors hover:bg-cyan-500/10" @click="navigateTo(result.id); searchOpen = false; searchQuery=''">
                            <div>
                                <div class="group-hover:text-core-cyan flex items-center space-x-2 text-sm font-medium text-white">
                                    <span class="border-core-border rounded border bg-slate-800 px-1.5 py-0.5 text-xs text-slate-400" x-text="result.category"></span>
                                    <span x-text="result.title"></span>
                                </div>
                                <p class="mt-0.5 max-w-lg truncate text-xs text-slate-400" x-text="result.excerpt"></p>
                            </div>
                            <svg class="group-hover:text-core-cyan h-4 w-4 shrink-0 text-slate-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                            </svg>
                        </button>
                    </template>
                    <div class="py-8 text-center text-sm text-slate-500" x-show="filteredSearchResults.length === 0">
                        No matching documentation found for "<span x-text="searchQuery"></span>"
                    </div>
                </div>
                <div class="border-core-border flex items-center justify-between border-t bg-slate-950/80 px-4 py-2 text-xs text-slate-500">
                    <span>Tip: Use <kbd class="rounded bg-slate-800 px-1 py-0.5 text-slate-300">↑</kbd> <kbd class="rounded bg-slate-800 px-1 py-0.5 text-slate-300">↓</kbd> to navigate</span>
                    <span class="text-core-cyan font-mono">X-Engine v1.0</span>
                </div>
            </div>
        </div>

        <header class="glass-panel border-core-border sticky top-0 z-40 w-full border-b backdrop-blur-xl">
            <div class="mx-auto flex h-16 max-w-7xl items-center justify-between px-4 sm:px-6 lg:px-8">
                <!-- Brand & Logo -->
                <div class="flex items-center space-x-4">
                    <button class="hover:text-core-cyan p-1 text-slate-400 md:hidden" @click="mobileSidebarOpen = !mobileSidebarOpen">
                        <svg class="h-6 w-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"></path>
                        </svg>
                    </button>
                    <div class="flex cursor-pointer items-center space-x-3" @click="navigateTo('overview')">
                        <div class="glow-cyan flex h-9 w-9 items-center justify-center rounded-lg bg-gradient-to-br from-cyan-400 to-blue-600" style="background-image: url('/favicon.svg'); background-size: cover; background-repeat: no-repeat;">
                            {{-- <span class="text-lg font-extrabold text-black">CX</span> --}}
                        </div>
                        <div>
                            <div class="flex items-center space-x-2">
                                <span class="text-base font-bold tracking-wider text-white">X-Engine</span>
                                <span class="border-core-cyan/30 text-core-cyan hidden rounded border bg-cyan-500/10 px-1.5 py-0.5 font-mono text-[10px] uppercase md:block">Docs</span>
                            </div>
                            <p class="font-mono text-[10px] tracking-tight text-slate-400">ALmax Cloud</p>
                        </div>
                    </div>
                </div>

                <!-- Search bar trigger & Version selector -->
                <div class="flex items-center space-x-4">
                    <button class="border-core-border hover:border-core-cyan/50 hidden w-64 items-center space-x-3 rounded-lg border bg-slate-900/80 px-3 py-1.5 text-xs text-slate-400 transition-all sm:flex" @click="searchOpen = true">
                        <svg class="h-4 w-4 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"></path>
                        </svg>
                        <span class="flex-1 text-left">Search docs...</span>
                        <kbd class="rounded border border-slate-700 bg-slate-800 px-1.5 py-0.5 text-[10px] text-slate-400">⌘K</kbd>
                    </button>

                    <!-- Version Selector -->
                    <div class="relative" x-data="{ open: false }">
                        <button class="border-core-border hover:border-core-cyan/40 flex items-center space-x-2 rounded-lg border bg-slate-900/80 px-3 py-1.5 font-mono text-xs text-slate-300" @click="open = !open">
                            <span class="h-2 w-2 animate-pulse rounded-full bg-emerald-400"></span>
                            <span>v1.0</span>
                            <svg class="h-3.5 w-3.5 text-slate-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path>
                            </svg>
                        </button>
                        <div class="glass-panel border-core-border absolute right-0 z-50 mt-2 w-48 rounded-lg border py-1 text-xs shadow-xl" x-show="open" @click.outside="open = false">
                            <a class="text-core-cyan block px-4 py-2 font-mono hover:bg-cyan-500/10" href="#" @click.prevent="open = false; showToast('Switched to v1.0')">v1.0 (Stable)</a>
                            {{-- <a class="block px-4 py-2 font-mono text-slate-300 hover:bg-cyan-500/10" href="#" @click.prevent="open = false; showToast('Switched to v2.6.0-BETA')">v2.6.0-BETA</a> --}}
                            {{-- <a class="block px-4 py-2 font-mono text-slate-300 hover:bg-cyan-500/10" href="#" @click.prevent="open = false; showToast('Switched to v2.4.2')">v2.4.2 (Legacy)</a> --}}
                        </div>
                    </div>

                    <a class="bg-core-cyan hidden items-center rounded-lg px-3 py-1.5 text-xs font-semibold text-white shadow-[0_0_15px_rgba(0,240,255,0.3)] transition-colors hover:bg-cyan-400 md:inline-flex" href="#playground" @click.prevent="navigateTo('api-playground')">
                        API Playground
                    </a>
                </div>
            </div>
        </header>

        <div class="mx-auto flex max-w-7xl px-4 py-8 sm:px-6 lg:px-8">

            <!-- Mobile Sidebar Backdrop -->
            <div class="fixed inset-0 z-40 bg-black/70 backdrop-blur-sm md:hidden" x-show="mobileSidebarOpen" @click="mobileSidebarOpen = false"></div>

            <aside class="border-core-border bg-core-bg fixed bottom-0 left-0 top-16 z-50 w-72 shrink-0 space-y-6 overflow-y-auto border-r p-6 transition-transform duration-300 md:top-auto md:z-0 md:translate-x-0 md:border-0 md:bg-transparent" :class="mobileSidebarOpen ? 'translate-x-0' : '-translate-x-full'">

                <!-- Quick Navigation Menu -->
                <div class="space-y-6">
                    <template x-for="category in categories" :key="category.name">
                        <div>
                            <h3 class="mb-2 flex items-center justify-between font-mono text-xs uppercase tracking-wider text-slate-400">
                                <span x-text="category.name"></span>
                                <span class="bg-core-cyan/40 h-1.5 w-1.5 rounded-full"></span>
                            </h3>
                            <ul class="border-core-border/60 ml-1 space-y-1 border-l pl-3">
                                <template x-for="item in category.items" :key="item.id">
                                    <li>
                                        <button class="group flex w-full items-center justify-between rounded px-2 py-1.5 text-left text-xs transition-all" @click="navigateTo(item.id); mobileSidebarOpen = false" :class="activeDocId === item.id ? 'text-core-cyan font-semibold bg-cyan-500/10 border-l-2 border-core-cyan -ml-[13px] pl-[11px]' : 'text-slate-400 hover:text-white hover:bg-slate-900/50'">
                                            <span x-text="item.title"></span>
                                            <span class="py-0.2 rounded border border-slate-700 bg-slate-800 px-1 font-mono text-[9px] text-slate-300" x-show="item.badge" x-text="item.badge"></span>
                                        </button>
                                    </li>
                                </template>
                            </ul>
                        </div>
                    </template>
                </div>

                <!-- SDK Download Banner in Sidebar -->
                <div class="glass-panel border-core-cyan/30 relative overflow-hidden rounded-xl border p-4 text-left">
                    <div class="absolute -bottom-6 -right-6 h-24 w-24 rounded-full bg-cyan-500/10 blur-xl"></div>
                    <h4 class="mb-1 text-xs font-semibold text-white">Core-X CLI & SDK v0.1.0</h4>
                    <p class="mb-3 text-[11px] text-slate-400">Install the browser SDK or run the interactive X-Engine terminal.</p>
                    <div class="border-core-border text-core-cyan flex items-center justify-between rounded border bg-black/80 p-2 font-mono text-[10px]">
                        <span>npm i @almaxcloud/core-x</span>
                        <button class="text-slate-400 hover:text-white" @click="copyText('npm i @almaxcloud/core-x')">
                            <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path>
                            </svg>
                        </button>
                    </div>
                </div>
            </aside>

            <main class="min-w-0 flex-1 md:ml-8 lg:ml-12">

                <!-- Breadcrumbs -->
                <div class="mb-6 flex items-center space-x-2 font-mono text-xs text-slate-500">
                    <span class="hover:text-core-cyan cursor-pointer" @click="navigateTo('overview')">Docs</span>
                    <span>/</span>
                    <span class="text-slate-400" x-text="currentCategoryName"></span>
                    <span>/</span>
                    <span class="text-core-cyan" x-text="currentDocTitle"></span>
                </div>
                           <div class="animate-fadeIn space-y-8" style="display: none;" x-show="activeDocId === 'window-context_menu'">

                    <!-- Endpoint Parameters Table -->
                    <div class="space-y-6 text-sm text-slate-300">
                        <div class="glass-panel border-core-border rounded-xl border p-5">
                            <h3 class="mb-3 text-lg font-bold text-white">Context Menu</h3>
                            <p class="text-xs leading-relaxed text-slate-400">Snippet for context menu.</p>
                        </div>

                        <div class="glass-panel border-core-border overflow-hidden rounded-xl border">
                            <div class="border-core-border flex items-center justify-between border-b bg-slate-950 px-4 py-3">
                                <div class="flex items-center space-x-2">
                                    <span class="h-3 w-3 rounded-full bg-rose-500/80"></span>
                                    <span class="h-3 w-3 rounded-full bg-amber-500/80"></span>
                                    <span class="h-3 w-3 rounded-full bg-emerald-500/80"></span>
                                    <span class="ml-2 font-mono text-xs text-slate-400">index.html</span>
                                </div>
                            </div>
                            <div class="bg-black/90 p-4 font-mono text-xs text-slate-300">
                                <textarea class="w-full bg-black/90 p-4 font-mono text-xs text-slate-300" rows="50">
<style>
#cm {
    display: none;
    position: absolute;
    z-index: 101;
    border-radius: 10px;
    border: 1.5px solid #6f6f6f30;
    background: var(--cm);
    backdrop-filter: blur(25px) saturate(2);
    min-width: 200px;
    overflow: hidden;
    padding: 0px 6px;
    max-height: 0;
    width: max-content;
    transition: 110ms, max-height 200ms ease-in-out, top 100ms, left 100ms, padding 200ms ease-in-out, box-shadow 700ms;
    opacity: 0;
}

#cm.show {
    max-height: 100%;
    padding: 6px;
    box-shadow: 3px 3px 25px 0px var(--sd);
    opacity: 1;
}

#cm>list {
    transform: translate(0, -50%);
    opacity: 0;
    transition: transform 200ms ease-in-out, opacity 150ms 50ms;
}

#cm.show>list {
    opacity: 1;
    transform: none;
}

#cm.show-begin {
    display: block;
}

#cm>list>a {
    padding: 4.5px 12px;
    margin: 1px 0;
    border-radius: 6px;
    font-size: 15px;
    display: flex;
    line-height: 19px;
}

#cm>list>a>.bi {
    font-size: 17px;
    margin-right: 10px;
    display: block;
}

#cm>list>a>info {
    float: right;
    text-align: end;
    color: #888;
    flex-grow: 1;
}

#cm>list>*:not(hr):hover {
    background-color: var(--hover-b);
}

input.foc {
    display: block;
    height: 0;
    width: 0;
    opacity: 0;
    padding: 0;
    margin: 0;
    border: none;
    outline: none;
    background: none;
} 
</style>
 <div id="cm" tabindex="-1" x-data="contextMenu()" x-show="open" :class="{ 'show-begin': showBegin, 'show': showMenu }" :style="`top: ${y}px; left: ${x}px;`" @click.away="close" @blur.capture="close">

    <input class="foc" disabled x-ref="foc" @blur="close">

    <list class="new">
        <template x-for="item in items">
            <template x-if="item.type === 'link'">
                <a class="a" @mousedown.prevent="executeAction(item.action)" x-html="item.label"></a>
            </template>
            <template x-if="item.type === 'html'">
                <div x-html="item.html"></div>
            </template>
        </template>
    </list>
</div>

</textarea>
                            </div>
                        </div>
                    </div>
                    <div class="border-core-border flex items-center justify-between border-t pt-6">
                        <button class="flex items-center space-x-1 text-xs text-slate-400 hover:text-white" @click="navigateTo('auth')">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                            </svg>
                            <span>Previous: Authentication</span>
                        </button>
                        <button class="text-core-cyan flex items-center space-x-1 text-xs font-semibold hover:underline" @click="navigateTo('api-playground')">
                            <span>Next: Interactive API Playground</span>
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="animate-fadeIn space-y-8" x-show="activeDocId === 'overview'">
                    <div class="border-core-border border-b pb-6">
                        <div class="border-core-cyan/30 text-core-cyan mb-4 inline-flex items-center space-x-2 rounded-full border bg-cyan-500/10 px-2.5 py-1 font-mono text-xs">
                            <span class="bg-core-cyan h-1.5 w-1.5 animate-ping rounded-full"></span>
                            <span>Core-X Web OS: Business/Enterprise management tools.</span>
                        </div>
                        <h1 class="mb-3 text-3xl font-extrabold tracking-tight text-white sm:text-4xl">Core-X Developer Documentation</h1>
                        <p class="text-sm leading-relaxed text-slate-400 sm:text-base">
                            Welcome to the official developer portal for <strong>Core-X</strong>, ALmax Cloud's proprietary Web OS for business operations. Build immersive business applications, daemon services, windowed applets, and real-time state synchronization modules on top of our secure kernel architecture.
                        </p>
                    </div>

                    <!-- Feature Grid -->
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div class="glass-panel border-core-border hover:border-core-cyan/50 group cursor-pointer rounded-xl border p-5 transition-all" @click="navigateTo('quickstart')">
                            <div class="border-core-cyan/30 text-core-cyan mb-4 flex h-10 w-10 items-center justify-center rounded-lg border bg-cyan-500/10 transition-transform group-hover:scale-110">
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                                </svg>
                            </div>
                            <h3 class="group-hover:text-core-cyan mb-1 text-base font-bold text-white transition-colors">Quickstart with X-Engine</h3>
                            <p class="text-xs text-slate-400">Install the SDK, boot a registered app namespace, and authenticate a user.</p>
                        </div>
                        <div class="glass-panel border-core-border hover:border-core-cyan/50 group cursor-pointer rounded-xl border p-5 transition-all" @click="navigateTo('windows-api')">
                            <div class="mb-4 flex h-10 w-10 items-center justify-center rounded-lg border border-blue-500/30 bg-blue-500/10 text-blue-400 transition-transform group-hover:scale-110">
                                <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                                </svg>
                            </div>
                            <h3 class="group-hover:text-core-cyan mb-1 text-base font-bold text-white transition-colors">Available REST API</h3>
                            <p class="text-xs text-slate-400">Explore the authentication, user, product, sales, staff, file, and store endpoints currently implemented in `/api/v1`.</p>
                        </div>
                    </div>

         
                    <!-- Code Example Box -->
                    <div class="glass-panel border-core-border overflow-hidden rounded-xl border">
                        <div class="border-core-border flex items-center justify-between border-b bg-slate-950 px-4 py-3">
                            <div class="flex items-center space-x-2">
                                <span class="h-3 w-3 rounded-full bg-rose-500/80"></span>
                                <span class="h-3 w-3 rounded-full bg-amber-500/80"></span>
                                <span class="h-3 w-3 rounded-full bg-emerald-500/80"></span>
                                <span class="ml-2 font-mono text-xs text-slate-400">xengine.js</span>
                            </div>
                            <div class="flex space-x-1">
                                <button class="rounded px-2.5 py-1 font-mono text-[11px] transition-colors" @click="selectedLanguage = 'javascript'" :class="selectedLanguage === 'javascript' ? 'bg-core-cyan text-black font-semibold' : 'bg-slate-900 text-slate-400 hover:text-white'">JS/TS</button>
                                <button class="rounded px-2.5 py-1 font-mono text-[11px] transition-colors" @click="selectedLanguage = 'curl'" :class="selectedLanguage === 'curl' ? 'bg-core-cyan text-black font-semibold' : 'bg-slate-900 text-slate-400 hover:text-white'">cURL</button>
                            </div>
                        </div>
                        <div class="group relative overflow-x-auto bg-black/90 p-4 font-mono text-xs text-slate-300">
                            <button class="absolute right-3 top-3 flex items-center space-x-1.5 rounded border border-slate-700 bg-slate-800 px-2.5 py-1 text-[10px] text-slate-300 transition-colors hover:bg-slate-700" @click="copySnippet()">
                                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"></path>
                                </svg>
                                <span>Copy</span>
                            </button>
                            <pre x-show="selectedLanguage === 'javascript'"><span class="text-purple-400">import</span> XEngine, { Products, Sales, Staffs } <span class="text-purple-400">from</span> <span class="text-emerald-300">"@almaxcloud/core-x"</span>;

<span class="text-purple-400">const</span> xengine = XEngine();
<span class="text-purple-400">await</span> xengine.new_app(
  <span class="text-emerald-300">"com.your.app.namespace"</span>,
  <span class="text-emerald-300">"APPLICATION_PUBLIC_KEY"</span>
);

<span class="text-purple-400">await</span> xengine.auth_check();
<span class="text-slate-500">// Opens the ALmax sign-in / registration modal when no session is stored.</span>

<span class="text-purple-400">const</span> products = Products();
<span class="text-purple-400">await</span> products.load_products();
<span class="text-slate-500">// GET or POST data through the authenticated API client.</span></pre>

                            <pre style="display: none;" x-show="selectedLanguage === 'curl'"><span class="text-slate-500"># Verify an authenticated Sanctum bearer token</span>
curl https://api.almaxcloud.com/api/v1/auth/verify \
  -H <span class="text-emerald-300">"Accept: application/json"</span> \
  -H <span class="text-emerald-300">"Authorization: Bearer YOUR_TOKEN"</span></pre>
                        </div>
                    </div>

                    <!-- Next Steps Footer -->
                    <div class="border-core-border flex items-center justify-between border-t pt-6">
                        <span class="text-xs text-slate-500">Last updated: October 2026</span>
                        <button class="text-core-cyan flex items-center space-x-2 text-xs font-semibold hover:underline" @click="navigateTo('quickstart')">
                            <span>Next: Quickstart Guide</span>
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="animate-fadeIn space-y-8" style="display: none;" x-show="activeDocId === 'quickstart'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Getting Started</span>
                        <h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Quickstart with X-Engine</h1>
                        <p class="text-sm text-slate-400">Install the SDK, boot a registered app namespace, and authenticate a user.</p>
                    </div>

                    <div class="space-y-6 text-sm text-slate-300">
                        <div class="flex items-start space-x-4">
                            <div class="border-core-cyan/40 text-core-cyan flex h-8 w-8 shrink-0 items-center justify-center rounded-full border bg-cyan-500/10 font-mono font-bold">1</div>
                            <div>
                                <h3 class="mb-1 font-bold text-white">Install the package</h3>
                                <p class="mb-3 text-xs text-slate-400">The npm package is `@almaxcloud/core-x`; Node.js 20 or newer is required.</p>
                                <div class="border-core-border text-core-cyan flex items-center justify-between rounded-lg border bg-black/90 p-3 font-mono text-xs">
                                    <span>npm install @almaxcloud/core-x</span>
                                    <button class="text-xs text-slate-400 hover:text-white" @click="copyText('npm install @almaxcloud/core-x')">Copy</button>
                                </div>
                            </div>
                        </div>

                        <div class="flex items-start space-x-4">
                            <div class="border-core-cyan/40 text-core-cyan flex h-8 w-8 shrink-0 items-center justify-center rounded-full border bg-cyan-500/10 font-mono font-bold">2</div>
                            <div>
                                <h3 class="mb-1 font-bold text-white">Boot an application namespace</h3>
                                <p class="mb-3 text-xs text-slate-400">Both the namespace and application public key are required.</p>
                                <div class="border-core-border rounded-lg border bg-black/90 p-4 font-mono text-xs text-slate-300">
                                    <span class="text-purple-400">import</span> XEngine <span class="text-purple-400">from</span> <span class="text-emerald-300">'@almaxcloud/core-x'</span>;<br><br>
                                    <span class="text-purple-400">const</span> xengine = XEngine();<br>
                                    <span class="text-purple-400">await</span> xengine.new_app(<span class="text-emerald-300">'com.your.app'</span>, <span class="text-emerald-300">'APPLICATION_PUBLIC_KEY'</span>);
                                </div>
                            </div>
                        </div>

                        <div class="flex items-start space-x-4">
                            <div class="border-core-cyan/40 text-core-cyan flex h-8 w-8 shrink-0 items-center justify-center rounded-full border bg-cyan-500/10 font-mono font-bold">3</div>
                            <div>
                                <h3 class="mb-1 font-bold text-white">Check authentication</h3>
                                <p class="mb-3 text-xs text-slate-400">`auth_check()` restores a browser session or opens X-Engine's sign-in and registration modal.</p>
                                <div class="border-core-border rounded-lg border bg-black/90 p-4 font-mono text-xs text-slate-300">
                                    <span class="text-purple-400">await</span> xengine.auth_check();<br>
                                    <span class="text-purple-400">await</span> xengine.logout();
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Footer navigation -->
                    <div class="border-core-border flex items-center justify-between border-t pt-6">
                        <button class="flex items-center space-x-1 text-xs text-slate-400 hover:text-white" @click="navigateTo('overview')">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                            </svg>
                            <span>Previous: Overview</span>
                        </button>
                        <button class="text-core-cyan flex items-center space-x-1 text-xs font-semibold hover:underline" @click="navigateTo('auth')">
                            <span>Next: Authentication & Security</span>
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="animate-fadeIn space-y-8" style="display: none;" x-show="activeDocId === 'auth'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Security</span>
                        <h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Authentication & X-Engine Sessions</h1>
                        <p class="text-sm text-slate-400">Core-X uses Laravel Sanctum bearer tokens for authenticated API resources.</p>
                    </div>

                    <div class="space-y-4 text-sm text-slate-300">
                        <h3 class="text-lg font-bold text-white">Login and registration</h3>
                        <p class="text-xs leading-relaxed text-slate-400">`POST /api/v1/auth/login` and `POST /api/v1/auth/register` require the `XSource` header containing the registered app namespace. Login accepts `email` and `password`; registration accepts `name`, `email`, `password`, and `password_confirmation`. Successful responses contain `data.token` and user profile data.</p>

                        <div class="border-core-border rounded-lg border bg-black/90 p-4 font-mono text-xs text-slate-300">
                            XSource: com.your.app.namespace<br>
                            Authorization: Bearer YOUR_SANCTUM_TOKEN
                        </div>

                        <h3 class="text-lg font-bold text-white">Authenticated session endpoints</h3>
                        <ul class="list-disc space-y-2 pl-5 text-xs text-slate-400">
                            <li>`GET /api/v1/auth/me` — current user and token details</li>
                            <li>`GET /api/v1/auth/verify` — lightweight authentication ping</li>
                            <li>`GET /api/v1/auth/devices` — active device sessions</li>
                            <li>`POST /api/v1/auth/logout` — revoke the current token</li>
                            <li>`DELETE /api/v1/auth/devices/{tokenId}` — revoke one device session</li>
                            <li>`POST /api/v1/auth/logout-all` — revoke every token for the user</li>
                        </ul>

                        <div class="glass-panel space-y-1 rounded-xl border border-amber-500/30 bg-amber-500/5 p-4 text-xs text-amber-200">
                            <div class="flex items-center space-x-2 font-bold"><span>Security Warning</span></div>
                            <p class="text-slate-300">Do not expose application public keys or bearer tokens in public source code. X-Engine stores browser session data in IndexedDB and sends bearer tokens only to the configured ALmax API client.</p>
                        </div>
                    </div>

                    <div class="border-core-border flex items-center justify-between border-t pt-6">
                        <button class="flex items-center space-x-1 text-xs text-slate-400 hover:text-white" @click="navigateTo('quickstart')"><span>Previous: Quickstart</span></button>
                        <button class="text-core-cyan flex items-center space-x-1 text-xs font-semibold hover:underline" @click="navigateTo('windows-api')"><span>Next: REST API</span></button>
                    </div>
                </div>

                <div class="animate-fadeIn space-y-8" style="display: none;" x-show="activeDocId === 'windows-api'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">REST API</span>
                        <h1 class="mb-2 text-3xl font-extrabold text-white">Available API Endpoints</h1>
                        <p class="text-sm text-slate-400">The current `/api/v1` surface is implemented in `routes/api.php`. Protected endpoints require `Authorization: Bearer {token}`.</p>
                    </div>

                    <div class="space-y-4">
                        <div class="glass-panel border-core-border overflow-hidden rounded-xl border">
                            <table class="w-full text-left text-xs">
                                <thead class="border-core-border border-b bg-slate-950 font-mono text-slate-400">
                                    <tr>
                                        <th class="p-3">Method</th>
                                        <th class="p-3">Endpoint</th>
                                        <th class="p-3">Purpose</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-core-border divide-y text-slate-300">
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/auth/login</td>
                                        <td class="p-3">Authenticate a namespace user</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/auth/register</td>
                                        <td class="p-3">Create a user for an app namespace</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/app/boot/{xnamespace}</td>
                                        <td class="p-3">Boot an application namespace</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/apps/data/{xnamespace}</td>
                                        <td class="p-3">Load public application data</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-sky-400">GET</td>
                                        <td class="text-core-cyan p-3 font-mono">/auth/me · /auth/verify</td>
                                        <td class="p-3">Read user context or verify a token</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/products/get/all</td>
                                        <td class="p-3">List authenticated product data</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/products/save/{uuid}</td>
                                        <td class="p-3">Create or update a product</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/products/find/{uuid}</td>
                                        <td class="p-3">Find a product</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/products/upload/media/{uuid}</td>
                                        <td class="p-3">Upload product media</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/client/store/{uuid}/devices/*</td>
                                        <td class="p-3">Create or list store devices</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/client/store/sales/{uuid}/all</td>
                                        <td class="p-3">List store sales</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-emerald-400">POST</td>
                                        <td class="text-core-cyan p-3 font-mono">/client/staffs/{uuid}/all</td>
                                        <td class="p-3">List store staff</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <p class="text-xs text-slate-400">Additional implemented routes cover journals, procurement, OSINT/profile resolution, signatures, bot/device management, and realtor media/profile actions. Use the route table as the source of truth while this documentation is expanded.</p>
                    </div>

                    <div class="border-core-border flex items-center justify-between border-t pt-6">
                        <button class="flex items-center space-x-1 text-xs text-slate-400 hover:text-white" @click="navigateTo('auth')"><span>Previous: Authentication</span></button>
                        <button class="text-core-cyan flex items-center space-x-1 text-xs font-semibold hover:underline" @click="navigateTo('api-playground')"><span>Next: API Playground</span></button>
                    </div>
                </div>

                <div class="animate-fadeIn space-y-8" id="playground" style="display: none;" x-show="activeDocId === 'api-playground'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Interactive Sandbox</span>
                        <h1 class="mb-2 mt-1 text-3xl font-extrabold text-white">Core-X API Playground</h1>
                        <p class="text-sm text-slate-400">Test Core-X OS endpoints in real-time. Simulated responses replicate live ALmax Cloud daemon behavior.</p>
                    </div>

                    <!-- Playground Interface Grid -->
                    <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                        <!-- Request Panel -->
                        <div class="glass-panel border-core-border space-y-4 rounded-xl border p-5">
                            <div class="flex items-center justify-between">
                                <h3 class="font-mono text-sm font-bold uppercase tracking-wider text-white">Request Configuration</h3>
                                <span class="rounded border border-emerald-500/30 bg-emerald-500/10 px-2 py-0.5 font-mono text-[10px] text-emerald-400">Mock Sandbox Active</span>
                            </div>

                            <!-- Method & URL Selector -->
                            <div class="flex space-x-2">
                                <select class="border-core-border text-core-cyan rounded-lg border bg-slate-900 px-3 py-2 font-mono text-xs focus:outline-none" x-model="playgroundMethod">
                                    <option>GET</option>
                                    <option>POST</option>
                                    <option>PUT</option>
                                    <option>DELETE</option>
                                </select>
                                <input class="border-core-border flex-1 rounded-lg border bg-slate-900 px-3 py-2 font-mono text-xs text-slate-200 focus:outline-none" type="text" x-model="playgroundUrl">
                            </div>

                            <!-- Payload JSON Editor -->
                            <div>
                                <label class="mb-1.5 block font-mono text-xs text-slate-400">Request Payload (JSON)</label>
                                <textarea class="border-core-border focus:border-core-cyan/50 w-full rounded-lg border bg-slate-950 p-3 font-mono text-xs text-slate-200 focus:outline-none" x-model="playgroundParams" rows="6"></textarea>
                            </div>

                            <!-- Send Request Button -->
                            <button class="bg-core-cyan flex w-full items-center justify-center space-x-2 rounded-lg py-2.5 text-xs font-semibold text-white shadow-[0_0_15px_rgba(0,240,255,0.3)] transition-colors hover:bg-cyan-400" @click="sendPlaygroundRequest()">
                                <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"></path>
                                </svg>
                                <span x-text="playgroundLoading ? 'Executing Daemon Request...' : 'Send API Request'"></span>
                            </button>
                        </div>

                        <!-- Response Panel -->
                        <div class="glass-panel border-core-border flex flex-col space-y-4 rounded-xl border p-5">
                            <div class="flex items-center justify-between">
                                <h3 class="font-mono text-sm font-bold uppercase tracking-wider text-white">Response Payload</h3>
                                <div class="flex items-center space-x-2 font-mono text-xs" x-show="playgroundResponse">
                                    <span class="text-emerald-400">200 OK</span>
                                    <span class="text-slate-500">•</span>
                                    <span class="text-slate-400">142ms</span>
                                </div>
                            </div>

                            <div class="border-core-border max-h-72 flex-1 overflow-y-auto rounded-lg border bg-slate-950 p-4 font-mono text-xs text-slate-300">
                                <template x-if="playgroundLoading">
                                    <div class="text-core-cyan flex items-center justify-center space-x-3 py-16">
                                        <svg class="h-5 w-5 animate-spin" fill="none" viewBox="0 0 24 24">
                                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                                        </svg>
                                        <span>Communicating with Core-X gateway...</span>
                                    </div>
                                </template>
                                <template x-if="!playgroundLoading && playgroundResponse">
                                    <pre class="text-core-cyan" x-text="JSON.stringify(playgroundResponse, null, 2)"></pre>
                                </template>
                                <template x-if="!playgroundLoading && !playgroundResponse">
                                    <div class="py-16 text-center text-slate-600">
                                        Click "Send API Request" to test endpoint execution.
                                    </div>
                                </template>
                            </div>
                        </div>
                    </div>

                    <!-- Feedback Control Widget -->
                    <div class="glass-panel border-core-border mt-8 flex flex-col items-center justify-between gap-4 rounded-xl border p-6 sm:flex-row">
                        <div>
                            <h4 class="mb-1 text-sm font-bold text-white">Was this documentation helpful?</h4>
                            <p class="text-xs text-slate-400">Help us improve the Core-X developer portal experience.</p>
                        </div>
                        <div class="flex items-center space-x-3">
                            <button class="border-core-border hover:border-core-cyan flex items-center space-x-2 rounded-lg border bg-slate-900 px-4 py-2 text-xs text-slate-300 transition-colors" @click="submitFeedback('positive')">
                                <svg class="h-4 w-4 text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 10h4.764a2 2 0 011.789 2.894l-3.5 7A2 2 0 0115.263 21h-4.017c-.163 0-.326-.02-.485-.06L7 20m7-10V5a2 2 0 00-2-2h-.095c-.5 0-.905.405-.905.905 0 .714-.211 1.412-.608 2.006L7 11v9m7-10h-2M7 20H5a2 2 0 01-2-2v-6a2 2 0 012-2h2.5"></path>
                                </svg>
                                <span>Yes, extremely</span>
                            </button>
                            <button class="border-core-border flex items-center space-x-2 rounded-lg border bg-slate-900 px-4 py-2 text-xs text-slate-300 transition-colors hover:border-rose-500/50" @click="submitFeedback('negative')">
                                <svg class="h-4 w-4 text-rose-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 14H5.236a2 2 0 01-1.789-2.894l3.5-7A2 2 0 018.736 3h4.018c.163 0 .326.02.485.06L17 4m-7 10v5a2 2 0 002 2h.095c.5 0 .905-.405.905-.905 0-.714.211-1.412.608-2.006L17 13V4m-7 10h2m5-10h2a2 2 0 012 2v6a2 2 0 01-2 2h-2.5"></path>
                                </svg>
                                <span>Needs improvement</span>
                            </button>
                        </div>
                    </div>
                </div>

                <div class="animate-fadeIn space-y-8" style="display: none;" x-show="activeDocId === 'database'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Storage</span>
                        <h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">X-Engine IndexedDB</h1>
                        <p class="text-sm text-slate-400">X-Engine persists boot and session state in an IndexedDB database named `xengine`.</p>
                    </div>
                    <div class="space-y-6 text-sm text-slate-300">
                        <div class="glass-panel border-core-border rounded-xl border p-5">
                            <h3 class="mb-3 text-lg font-bold text-white">Available engine keys</h3>
                            <p class="text-xs leading-relaxed text-slate-400">The SDK allowlist currently contains `xnamespace`, `xtoken`, `is_booted`, `x-source`, `session`, `bearer`, and `auth`. Supported formats are `string`, `number`, `bool`, and `array`.</p>
                        </div>
                        <div class="glass-panel border-core-border overflow-hidden rounded-xl border">
                            <div class="bg-black/90 p-4 font-mono text-xs text-slate-300">
                                <span class="text-purple-400">const</span> namespace = <span class="text-purple-400">await</span> xengine.db_get(<span class="text-emerald-300">"xnamespace"</span>);<br>
                                <span class="text-purple-400">await</span> xengine.db_set(<span class="text-emerald-300">"is_booted"</span>, <span class="text-purple-400">true</span>, <span class="text-emerald-300">"bool"</span>);<br>
                                <span class="text-purple-400">await</span> xengine.db_delete(<span class="text-emerald-300">"bearer"</span>);
                            </div>
                        </div>
                        <p class="text-xs text-slate-400">Do not store private secrets in browser storage. Use bearer tokens only for authorized browser/API flows.</p>
                    </div>

                    <div class="border-core-border flex items-center justify-between border-t pt-6">
                        <button class="flex items-center space-x-1 text-xs text-slate-400 hover:text-white" @click="navigateTo('api-playground')">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                            </svg>
                            <span>Previous: API Playground</span>
                        </button>
                        <button class="text-core-cyan flex items-center space-x-1 text-xs font-semibold hover:underline" @click="navigateTo('webhooks')">
                            <span>Next: Webhooks & Events</span>
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                            </svg>
                        </button>
                    </div>
                </div>

                <div class="animate-fadeIn space-y-8" style="display: none;" x-show="activeDocId === 'webhooks'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Terminal</span>
                        <h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Core-X CLI</h1>
                        <p class="text-sm text-slate-400">The package provides an interactive `xengine` terminal as well as browser SDK exports.</p>
                    </div>
                    <div class="space-y-4 text-sm text-slate-300">
                        <div class="border-core-border rounded-lg border bg-black/90 p-4 font-mono text-xs text-slate-300">
                            npx xengine<br>
                            npm install -g @almaxcloud/core-x
                        </div>
                        <p class="text-xs text-slate-400">The CLI restores a local session from `~/.config/core-x-cli/session.json`, supports interactive login, and stores the device ID and bearer session according to the remember-device option. Keep this file private because it contains the session token.</p>
                    </div>
                    <div class="border-core-border flex items-center justify-between border-t pt-6">
                        <button class="flex items-center space-x-1 text-xs text-slate-400 hover:text-white" @click="navigateTo('database')"><span>Previous: IndexedDB</span></button>
                        <button class="text-core-cyan hover-underline flex items-center space-x-1 text-xs font-semibold" @click="navigateTo('errors')"><span>Next: Error Handling</span></button>
                    </div>
                </div>

                <div class="animate-fadeIn space-y-8" style="display: none;" x-show="activeDocId === 'errors'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Operations</span>
                        <h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Sessions & Error Handling</h1>
                        <p class="text-sm text-slate-400">Understand the currently implemented authentication and HTTP behavior.</p>
                    </div>
                    <div class="space-y-6">
                        <div class="glass-panel border-core-border overflow-hidden rounded-xl border">
                            <table class="w-full text-left text-xs">
                                <thead class="border-core-border border-b bg-slate-950 font-mono text-slate-400">
                                    <tr>
                                        <th class="p-3">Status</th>
                                        <th class="p-3">Meaning</th>
                                        <th class="p-3">Current behavior</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-core-border divide-y text-slate-300">
                                    <tr>
                                        <td class="p-3 font-mono text-rose-400">401</td>
                                        <td class="p-3">Unauthenticated</td>
                                        <td class="p-3 text-slate-400">Missing or revoked Sanctum bearer token.</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-amber-400">419</td>
                                        <td class="p-3">Invalid namespace</td>
                                        <td class="p-3 text-slate-400">The app `XSource` namespace could not be resolved.</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-rose-400">422</td>
                                        <td class="p-3">Validation error</td>
                                        <td class="p-3 text-slate-400">Login or registration payload failed Laravel validation.</td>
                                    </tr>
                                    <tr>
                                        <td class="p-3 font-mono text-amber-400">429</td>
                                        <td class="p-3">Too many requests</td>
                                        <td class="p-3 text-slate-400">Public authentication routes use a 10 requests per minute throttle.</td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="border-core-border flex items-center justify-between border-t pt-6">
                        <button class="flex items-center space-x-1 text-xs text-slate-400 hover:text-white" @click="navigateTo('webhooks')">
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"></path>
                            </svg>
                            <span>Previous: Webhooks</span>
                        </button>
                        <button class="text-core-cyan flex items-center space-x-1 text-xs font-semibold hover:underline" @click="navigateTo('overview')">
                            <span>Back to Overview</span>
                            <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 10l7-7m0 0l7 7m-7-7v18"></path>
                            </svg>
                        </button>
                    </div>
                </div>

            </main>
        </div>

        @livewireScripts
        <script>
            function coreDocsApp() {
                return {
                    activeDocId: 'overview',
                    searchOpen: false,
                    searchQuery: '',
                    mobileSidebarOpen: false,
                    selectedLanguage: 'javascript',
                    toastMessage: '',
                    toastVisible: false,

                    // Playground State
                    playgroundMethod: 'POST',
                    playgroundUrl: 'https://api.almaxcloud.com/api/v1/auth/verify',
                    playgroundParams: '{}',
                    playgroundResponse: null,
                    playgroundLoading: false,

                    categories: [{
                            name: 'Getting Started',
                            items: [{
                                id: 'overview',
                                title: 'Overview',
                                badge: 'v1.0'
                            }, {
                                id: 'quickstart',
                                title: 'Quickstart Guide'
                            }, {
                                id: 'auth',
                                title: 'Authentication & X-Engine'
                            }]
                        },
                        {
                            name: 'Core-X APIs',
                            items: [{
                                id: 'windows-api',
                                title: 'Available REST API',
                                badge: 'API'
                            }, {
                                id: 'api-playground',
                                title: 'Interactive API Playground',
                                badge: 'Sandbox'
                            }]
                        },
                        {
                            name: 'Browser SDK',
                            items: [{
                                id: 'database',
                                title: 'X-Engine IndexedDB'
                            }, {
                                id: 'window-context_menu',
                                title: 'Context Menu'
                            }, {
                                id: 'webhooks',
                                title: 'Core-X CLI'
                            }]
                        },
                        {
                            name: 'Operations',
                            items: [{
                                id: 'errors',
                                title: 'Sessions & Error Handling'
                            }]
                        }
                    ],

                    booting: false,
                    bootDone: true,
                    is_loading: true,
                    loading_progress: 0,
                    currentBootText: "",
                    bootSequence: [
                        "",
                        "",
                        "ESTABLISHING SECURE CONNECTION...",
                        "",
                        "Booting...",
                        "",
                        "Starting Services",
                        "",
                        "SYSTEM ONLINE.",
                        "",
                    ],

                    get currentDocTitle() {
                        for (const cat of this.categories) {
                            for (const item of cat.items) {
                                if (item.id === this.activeDocId) return item.title;
                            }
                        }
                        return 'Overview';
                    },

                    get currentCategoryName() {
                        for (const cat of this.categories) {
                            for (const item of cat.items) {
                                if (item.id === this.activeDocId) return cat.name;
                            }
                        }
                        return 'Getting Started';
                    },

                    get filteredSearchResults() {
                        if (!this.searchQuery.trim()) {
                            return [{
                                    id: 'overview',
                                    category: 'Getting Started',
                                    title: 'Core-X Developer Overview',
                                    excerpt: 'Official developer portal for Core-X Web OS by ALmax Cloud.'
                                },
                                {
                                    id: 'quickstart',
                                    category: 'Getting Started',
                                    title: 'Quickstart Guide',
                                    excerpt: 'Install @almaxcloud/core-x, boot an app namespace, and authenticate.'
                                },
                                {
                                    id: 'windows-api',
                                    category: 'Core-X APIs',
                                    title: 'Available REST API',
                                    excerpt: 'Implemented authentication, product, sales, staff, store, and device routes.'
                                },
                                {
                                    id: 'api-playground',
                                    category: 'Sandbox',
                                    title: 'Interactive API Playground',
                                    excerpt: 'Test Core-X OS endpoints in real-time with simulated responses.'
                                }
                            ];
                        }
                        const q = this.searchQuery.toLowerCase();
                        const allDocs = [{
                                id: 'overview',
                                category: 'Getting Started',
                                title: 'Core-X Developer Overview',
                                excerpt: 'Official developer portal for Core-X Web OS by ALmax Cloud.'
                            },
                            {
                                id: 'quickstart',
                                category: 'Getting Started',
                                title: 'Quickstart Guide',
                                excerpt: 'Install @almaxcloud/core-x, boot an app namespace, and authenticate.'
                            },
                            {
                                id: 'auth',
                                category: 'Security',
                                title: 'Authentication & X-Engine',
                                excerpt: 'Sanctum bearer tokens, login, registration, device sessions, and logout.'
                            },
                            {
                                id: 'windows-api',
                                category: 'Core-X APIs',
                                title: 'Available REST API',
                                excerpt: 'Implemented routes in the Laravel API under /api/v1.'
                            },
                            {
                                id: 'api-playground',
                                category: 'Sandbox',
                                title: 'Interactive API Playground',
                                excerpt: 'Test Core-X OS endpoints in real-time with simulated responses.'
                            },
                            {
                                id: 'database',
                                category: 'Browser SDK',
                                title: 'X-Engine IndexedDB',
                                excerpt: 'IndexedDB boot and session keys used by the SDK.'
                            },
                            {
                                id: 'webhooks',
                                category: 'Terminal',
                                title: 'Core-X CLI',
                                excerpt: 'Interactive xengine login and session management.'
                            },
                            {
                                id: 'errors',
                                category: 'Troubleshooting',
                                title: 'Error Codes & Rate Limits',
                                excerpt: 'Understand Core-X API status codes and rate limit headers.'
                            }
                        ];
                        return allDocs.filter(d => d.title.toLowerCase().includes(q) || d.excerpt.toLowerCase().includes(q) || d.category.toLowerCase().includes(q));
                    },
                    async init() {
                        // Run Boot Sequence Logic
                        for (let i = 0; i < this.bootSequence.length; i++) {
                            this.currentBootText = this.bootSequence[i];
                            this.loading_progress = ((i + 1) / this.bootSequence.length) * 100;

                            // Random delay between lines for realism (300ms - 800ms)
                            const delay = Math.floor(Math.random() * 500) + 300;
                            await new Promise((r) => setTimeout(r, delay));

                        }
                        // Final dramatic pause before revealing the app
                        await new Promise((r) => setTimeout(r, 600));
                        this.is_loading = false;
                        let nav = localStorage.getItem("currentScreen");
                        console.log(this.activeDocId);
                        if (typeof nav != undefined && nav != "null" && nav && nav != null) {
                            this.navigateTo(nav);
                        } else {
                            this.navigateTo('overview');
                        }
                        this.activeDocId = this.activeDocId != null ? this.activeDocId : 'overview';

                    },

                    navigateTo(id) {
                        this.activeDocId = id;
                        localStorage.setItem("currentScreen", id);
                        window.scrollTo({
                            top: 0,
                            behavior: 'smooth'
                        });
                    },

                    showToast(msg) {
                        this.toastMessage = msg;
                        this.toastVisible = true;
                        setTimeout(() => {
                            this.toastVisible = false;
                        }, 3000);
                    },

                    copyText(text) {
                        const el = document.createElement('textarea');
                        el.value = text;
                        document.body.appendChild(el);
                        el.select();
                        document.execCommand('copy');
                        document.body.removeChild(el);
                        this.showToast('Copied to clipboard successfully!');
                    },

                    copySnippet() {
                        let code = "";
                        if (this.selectedLanguage === 'javascript') {
                            code = "import XEngine, { Products, Sales, Staffs } from '@almaxcloud/core-x';\n\nconst xengine = XEngine();\nawait xengine.new_app('com.your.app.namespace', 'APPLICATION_PUBLIC_KEY');\nawait xengine.auth_check();\nconst products = Products();\nawait products.load_products();";
                        } else {
                            code = "curl https://api.almaxcloud.com/api/v1/auth/verify -H 'Accept: application/json' -H 'Authorization: Bearer YOUR_TOKEN'";
                        }
                        this.copyText(code);
                    },

                    sendPlaygroundRequest() {
                        this.playgroundLoading = true;
                        this.playgroundResponse = null;
                        setTimeout(() => {
                            this.playgroundLoading = false;
                            this.playgroundResponse = {
                                status: "success",
                                code: 200,
                                note: "Sandbox preview — this is not a live API response",
                                endpoint: this.playgroundUrl,
                                payload: (() => {
                                    try {
                                        return JSON.parse(this.playgroundParams);
                                    } catch (error) {
                                        return {
                                            error: "Invalid JSON"
                                        };
                                    }
                                })()
                            };
                            this.showToast('Sandbox response generated (no live request sent)');
                        }, 650);
                    },

                    submitFeedback(rating) {
                        this.showToast(rating === 'positive' ? 'Thank you! Your feedback has been recorded.' : 'Thank you! Feedback sent to the ALmax docs team.');
                    }
                }
            }
        </script>
    </body>

</html>
