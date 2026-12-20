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
                    <h4 class="mb-1 text-xs font-semibold text-white">Core-X CLI & SDK v0.1.2</h4>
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
                    <span class="hover:text-core-cyan cursor-pointer" @click="navigateTo('overview')">Docs</span><span>/</span>
                    <span class="text-slate-400" x-text="currentCategoryName"></span><span>/</span>
                    <span class="text-core-cyan" x-text="currentDocTitle"></span>
                </div>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'overview'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Developer guide</span>
                        <h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Build for Core X</h1>
                        <p class="max-w-3xl text-sm leading-6 text-slate-400">Core X is a browser-based operating system for business workspaces. Apps use a published namespace, the Core X CLI package, and versioned Laravel API services. This guide documents routes and package behavior confirmed in source.</p>
                    </div>
                    <div class="grid gap-4 md:grid-cols-3">
                        <article class="glass-panel border-core-border rounded-xl border p-5"><p class="text-core-cyan font-mono text-xs uppercase">1 · Register</p><h2 class="mb-2 mt-2 font-semibold text-white">Create an app in XDev</h2><p class="text-xs leading-5 text-slate-400">Register a namespace you control. New developer apps are drafts; com.almaxcloud.* is reserved for system apps.</p></article>
                        <article class="glass-panel border-core-border rounded-xl border p-5"><p class="text-core-cyan font-mono text-xs uppercase">2 · Boot</p><h2 class="mb-2 mt-2 font-semibold text-white">Initialize X-Engine</h2><p class="text-xs leading-5 text-slate-400">Pass the published namespace and issued app token to new_app(), then call auth_check() for session restore or Core X sign in.</p></article>
                        <article class="glass-panel border-core-border rounded-xl border p-5"><p class="text-core-cyan font-mono text-xs uppercase">3 · Request</p><h2 class="mb-2 mt-2 font-semibold text-white">Use authorized services</h2><p class="text-xs leading-5 text-slate-400">Signed-in requests use a Sanctum bearer token. OS services also check app installation, consent, workspace access, and license as required.</p></article>
                    </div>
                    <div class="glass-panel border-core-border rounded-xl border p-5">
                        <h2 class="mb-2 text-lg font-bold text-white">API base URL</h2>
                        <p class="text-sm leading-6 text-slate-300">Paths use <code class="text-core-cyan">/api/v1</code>. The CLI defaults to <code class="text-core-cyan">http://127.0.0.1:8000</code> on localhost and <code class="text-core-cyan">https://api.almaxcloud.net</code> otherwise. Core X network configuration can override the API base URL. Use HTTPS outside localhost.</p>
                    </div>
                    <div class="border-core-border flex justify-end border-t pt-6"><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('quickstart')">Start with the quickstart →</button></div>
                </section>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'quickstart'">
                    <div class="border-core-border border-b pb-6"><span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Getting started</span><h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Quickstart</h1><p class="text-sm text-slate-400">Install the browser package, boot a published app, then let Core X manage the account session.</p></div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-3 font-semibold text-white">Install</h2><pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs text-emerald-300">npm install @almaxcloud/core-x</pre></div>
                    <div class="glass-panel border-core-border rounded-xl border p-5">
                        <h2 class="mb-3 font-semibold text-white">Boot and authenticate</h2>
                        <pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-6 text-slate-200"><code>import XEngine from "@almaxcloud/core-x";

const corex = XEngine();
const boot = await corex.new_app(
  "com.example.inventory",
  "APP_TOKEN_FROM_XDEV"
);
if (!boot.success) throw new Error("Core X app boot failed");

// Restores the saved session or opens the Core X sign-in flow.
await corex.auth_check();

// Signed-in account endpoint.
const account = await corex.post("api/v1/auth/me");
console.log(account);</code></pre>
                        <p class="mt-3 text-xs leading-5 text-slate-400">The boot route requires a published namespace, a non-empty xtoken, and an active developer account. X-Engine stores app boot and session values in IndexedDB. Protect user bearer tokens and private developer credentials.</p>
                    </div>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('overview')">Previous: Overview</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('auth')">Next: Authentication</button></div>
                </section>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'auth'">
                    <div class="border-core-border border-b pb-6"><span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Identity and access</span><h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Authentication and app consent</h1><p class="text-sm leading-6 text-slate-400">Core X sign in issues a Sanctum bearer token. The SDK stores the session and sends app headers on requests.</p></div>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <article class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-2 font-semibold text-white">Headers used by the SDK</h2><ul class="space-y-2 text-xs leading-5 text-slate-300"><li><code class="text-core-cyan">Authorization: Bearer &lt;session-token&gt;</code> authenticates user-session routes.</li><li><code class="text-core-cyan">XSource: &lt;app-namespace&gt;</code> identifies the app on authentication requests.</li><li><code class="text-core-cyan">X-Authorization: Bearer &lt;app-token&gt;</code> is sent when an app token is configured.</li><li>JSON uses <code class="text-core-cyan">Accept: application/json</code> and <code class="text-core-cyan">Content-Type: application/json</code>.</li></ul></article>
                        <article class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-2 font-semibold text-white">Session lifecycle</h2><ol class="list-inside list-decimal space-y-2 text-xs leading-5 text-slate-300"><li><code class="text-core-cyan">new_app(namespace, xtoken)</code> boots a published app.</li><li><code class="text-core-cyan">auth_check()</code> restores the session or opens sign in.</li><li><code class="text-core-cyan">auth_check(true)</code> checks quietly without opening the sign-in modal.</li><li><code class="text-core-cyan">logout()</code> clears local auth and asks the API to revoke the token.</li></ol></article>
                    </div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-3 font-semibold text-white">Install and consent</h2><p class="mb-3 text-xs leading-5 text-slate-300">Core X loads the signed-in catalog with <code class="text-core-cyan">GET /api/v1/os/apps/bootstrap</code>. Accept the Core X policy and optionally install recommended system apps with <code class="text-core-cyan">POST /api/v1/os/apps/consent</code>. Uninstall uses <code class="text-core-cyan">DELETE /api/v1/os/apps/{appId}/installation</code>; Core X itself is protected.</p><pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-6 text-slate-200"><code>await corex.post("api/v1/os/apps/consent", {
  accept_corex: true,
  recommended_app_ids: [12, 18]
});</code></pre><p class="mt-3 text-xs leading-5 text-slate-400">Recommended apps must be published system apps. Installing them requires a licensed active workspace; app services check installation and current consent.</p></div>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('quickstart')">Previous: Quickstart</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('oauth')">Next: Continue with Core-X</button></div>
                </section>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'oauth'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Identity · OAuth 2.0</span>
                        <h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Continue with Core-X</h1>
                        <p class="max-w-3xl text-sm leading-6 text-slate-400">Core-X is the OAuth 2.0 authorization server for shared account sign-in. Integrations use Authorization Code with PKCE S256, explicit user consent, short-lived access tokens, and scoped user information. Password and implicit grants are not supported.</p>
                    </div>
                    <div class="glass-panel border-core-border rounded-xl border p-5">
                        <h2 class="mb-3 font-semibold text-white">Register an OAuth client</h2>
                        <p class="mb-3 text-xs leading-5 text-slate-300">Publish your app in XDev, then configure OAuth while signed in with the developer account that owns it and has XDev installed. Register exact redirect URIs. Public clients may use HTTPS, localhost HTTP for development, or an app-owned native scheme. Confidential clients must use HTTPS.</p>
                        <pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-6 text-slate-200"><code>PUT /api/v1/os/developer/apps/{appId}/oauth
Authorization: Bearer &lt;core-x-session-token&gt;
Content-Type: application/json

{
  "client_type": "public",
  "redirect_uris": ["https://app.example.com/oauth/callback"],
  "allowed_scopes": ["profile", "email"],
  "webhook_url": "https://app.example.com/hooks/core-x",
  "webhook_events": ["user.authorized"]
}</code></pre>
                        <p class="mt-3 text-xs leading-5 text-slate-400">The response includes client_id and, when configured, a webhook signing secret. Save each secret when returned; Core-X never returns stored secrets again. The client secret is returned only when creating a confidential client. To rotate client credentials, disable the integration and register it again. Use GET on the same route to read non-secret settings, POST /api/v1/os/developer/apps/{appId}/oauth/webhook-secret to rotate the webhook secret, and DELETE that route to revoke the client.</p>
                    </div>
                    <div class="glass-panel border-core-border overflow-hidden rounded-xl border">
                        <div class="border-core-border border-b bg-slate-950 px-4 py-3"><h2 class="font-semibold text-white">Authorization and account endpoints</h2></div>
                        <div class="overflow-x-auto">
                            <table class="w-full min-w-[680px] text-left text-xs">
                                <thead class="border-core-border border-b font-mono text-slate-400"><tr><th class="p-3">Method</th><th class="p-3">Path</th><th class="p-3">Purpose</th></tr></thead>
                                <tbody class="divide-core-border divide-y text-slate-300">
                                    <tr><td class="p-3 text-sky-400">GET</td><td class="p-3 font-mono text-core-cyan">/oauth/authorize</td><td class="p-3">Interactive sign-in and consent. Requires response_type=code and PKCE S256.</td></tr>
                                    <tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/oauth/token</td><td class="p-3">Exchange an authorization code or refresh token. Use form encoding.</td></tr>
                                    <tr><td class="p-3 text-sky-400">GET</td><td class="p-3 font-mono text-core-cyan">/api/v1/oauth/userinfo</td><td class="p-3">Read only claims granted by the access token scopes.</td></tr>
                                    <tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/api/v1/oauth/revoke</td><td class="p-3">Revoke the current access token and its refresh token.</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <article class="glass-panel border-core-border rounded-xl border p-5">
                            <h2 class="mb-2 font-semibold text-white">Public browser app</h2>
                            <p class="mb-3 text-xs leading-5 text-slate-300">Do not ship a client secret to a browser. Generate state and a verifier with the SDK, redirect the user, then validate state and exchange the returned code.</p>
                            <pre class="overflow-x-auto rounded-lg bg-slate-950 p-3 font-mono text-xs leading-6 text-slate-200"><code>import { CoreXOAuthClient } from "@almaxcloud/core-x/oauth";

const oauth = new CoreXOAuthClient({
  baseUrl: "https://api.example.com",
  clientId: "PUBLIC_CLIENT_ID",
  redirectUri: "https://app.example.com/oauth/callback",
  scopes: ["profile", "email"]
});

// Start sign-in from a user action.
await oauth.authorize();

// Run on the registered callback page.
const { user } = await oauth.handleCallback();
console.log(user.sub, user.email);</code></pre>
                            <p class="mt-3 text-xs leading-5 text-slate-400">Browser tokens remain in memory. The SDK keeps only short-lived state and the PKCE verifier in sessionStorage during the redirect. Token and userinfo endpoints allow CORS; restrict production origins with COREX_OAUTH_ALLOWED_ORIGINS when your deployment has a fixed set.</p>
                        </article>
                        <article class="glass-panel border-core-border rounded-xl border p-5">
                            <h2 class="mb-2 font-semibold text-white">Confidential server app</h2>
                            <p class="mb-3 text-xs leading-5 text-slate-300">Keep client_secret in server environment variables. Store state and codeVerifier in the user's server-side session, then exchange the code on the server.</p>
                            <pre class="overflow-x-auto rounded-lg bg-slate-950 p-3 font-mono text-xs leading-6 text-slate-200"><code>import { createCoreXOAuthServerClient } from "@almaxcloud/core-x/oauth/server";

const oauth = createCoreXOAuthServerClient({
  baseUrl: process.env.COREX_OAUTH_BASE_URL,
  clientId: process.env.COREX_OAUTH_CLIENT_ID,
  clientSecret: process.env.COREX_OAUTH_CLIENT_SECRET,
  redirectUri: process.env.COREX_OAUTH_REDIRECT_URI
});

const pending = oauth.createAuthorizationRequest();
session.corexOAuth = pending;
response.redirect(pending.authorizationUrl);

// In the callback route, compare state and use the saved verifier.
const tokens = await oauth.exchangeCode({
  code: query.code,
  state: query.state,
  expectedState: session.corexOAuth.state,
  codeVerifier: session.corexOAuth.codeVerifier
});
delete session.corexOAuth;
const account = await oauth.getUserInfo(tokens.access_token);</code></pre>
                        </article>
                    </div>
                    <div class="glass-panel border-core-border rounded-xl border p-5">
                        <h2 class="mb-3 font-semibold text-white">Scopes and webhooks</h2>
                        <ul class="space-y-2 text-xs leading-5 text-slate-300">
                            <li><code class="text-core-cyan">profile</code> returns a pairwise opaque sub, name, preferred_username, and picture.</li>
                            <li><code class="text-core-cyan">email</code> returns email and email_verified.</li>
                            <li><code class="text-core-cyan">phone</code> returns phone_number.</li>
                        </ul>
                        <p class="mt-3 text-xs leading-5 text-slate-300">The user.authorized webhook is queued after a successful authorization-code exchange. It contains a stable pairwise subject, client ID, granted scopes, delivery ID, and timestamp; access tokens and passwords are never included. Delivery uses HTTPS, rejects private/reserved DNS results, pins the resolved address, disables redirects, and retries transient failures. Keep an API queue worker running to deliver webhooks.</p>
                        <pre class="mt-3 overflow-x-auto rounded-lg bg-slate-950 p-3 font-mono text-xs leading-6 text-slate-200"><code>// Verify against the exact raw request body.
const expected = createHmac("sha256", webhookSecret)
  .update(timestamp + "." + rawBody)
  .digest("hex");
const received = Buffer.from(signature.replace(/^sha256=/, ""), "hex");
const expectedBytes = Buffer.from(expected, "hex");
const timestampSeconds = Number(timestamp);
const fresh = Number.isFinite(timestampSeconds)
  && Math.abs(Date.now() / 1000 - timestampSeconds) &lt;= 300;
const valid = fresh && received.length === expectedBytes.length
  && timingSafeEqual(received, expectedBytes);</code></pre>
                        <p class="mt-3 text-xs leading-5 text-slate-400">Reject stale timestamps and duplicate delivery IDs in your webhook handler. The webhook secret is shown only when it is created or rotated.</p>
                    </div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-2 font-semibold text-white">Prepare an API environment</h2><p class="text-xs leading-5 text-slate-300">Apply the new Passport and OAuth application migrations to the API database, then run <code class="text-core-cyan">php artisan passport:keys</code> once per environment. Keep the private key persistent and private across deployments. Configure COREX_OAUTH_ALLOWED_ORIGINS for the trusted browser origins before production.</p><pre class="mt-3 overflow-x-auto rounded-lg bg-slate-950 p-3 font-mono text-xs text-slate-200"><code>php artisan migrate
php artisan passport:keys</code></pre></div>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('auth')">Previous: Authentication</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('windows-api')">Next: API reference</button></div>
                </section>
                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'windows-api'">
                    <div class="border-core-border border-b pb-6"><span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Laravel API · v1</span><h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Confirmed API endpoints</h1><p class="text-sm leading-6 text-slate-400">Paths below are relative to <code class="text-core-cyan">/api/v1</code>. User-session routes require Sanctum bearer auth. OS app services additionally check Core X source, app installation and consent, workspace access, and license where specified.</p></div>
                    <div class="glass-panel border-core-border overflow-hidden rounded-xl border"><div class="border-core-border border-b bg-slate-950 px-4 py-3"><h2 class="font-semibold text-white">Public boot and account</h2></div><div class="overflow-x-auto"><table class="w-full min-w-[650px] text-left text-xs"><thead class="border-core-border border-b font-mono text-slate-400"><tr><th class="p-3">Method</th><th class="p-3">Path</th><th class="p-3">Purpose</th></tr></thead><tbody class="divide-core-border divide-y text-slate-300"><tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/app/boot/{xnamespace}</td><td class="p-3">Boot published app; body requires xtoken. 10 requests/minute throttle.</td></tr><tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/apps/data/{xnamespace}</td><td class="p-3">Read published app profile data.</td></tr><tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/auth/login</td><td class="p-3">Email/password; XSource must identify a published app. Throttled.</td></tr><tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/auth/register</td><td class="p-3">Name, email, password; XSource must identify a published app. System app registration is restricted to Core X. Throttled.</td></tr><tr><td class="p-3 text-emerald-400">GET</td><td class="p-3 font-mono text-core-cyan">/geo/all</td><td class="p-3">Country, state, and city data.</td></tr></tbody></table></div></div>
                    <div class="glass-panel border-core-border overflow-hidden rounded-xl border"><div class="border-core-border border-b bg-slate-950 px-4 py-3"><h2 class="font-semibold text-white">Core X account, setup, and app catalog</h2></div><div class="overflow-x-auto"><table class="w-full min-w-[650px] text-left text-xs"><thead class="border-core-border border-b font-mono text-slate-400"><tr><th class="p-3">Method</th><th class="p-3">Path</th><th class="p-3">Purpose / access</th></tr></thead><tbody class="divide-core-border divide-y text-slate-300"><tr><td class="p-3 text-sky-400">POST</td><td class="p-3 font-mono text-core-cyan">/auth/me · /auth/logout</td><td class="p-3">Read account or revoke current token; user session.</td></tr><tr><td class="p-3 text-sky-400">GET</td><td class="p-3 font-mono text-core-cyan">/os/apps/bootstrap</td><td class="p-3">Load app catalog and this user’s installation/consent state.</td></tr><tr><td class="p-3 text-sky-400">POST</td><td class="p-3 font-mono text-core-cyan">/os/apps/consent</td><td class="p-3">Accept Core X and optionally install recommended apps.</td></tr><tr><td class="p-3 text-rose-400">DELETE</td><td class="p-3 font-mono text-core-cyan">/os/apps/{appId}/installation</td><td class="p-3">Uninstall app from this account; Core X cannot be removed.</td></tr><tr><td class="p-3 text-sky-400">GET</td><td class="p-3 font-mono text-core-cyan">/os/setup</td><td class="p-3">Core X installed and consented; inspect workspaces and license state.</td></tr><tr><td class="p-3 text-sky-400">POST</td><td class="p-3 font-mono text-core-cyan">/os/setup/clients</td><td class="p-3">Create a client/workspace.</td></tr><tr><td class="p-3 text-sky-400">POST</td><td class="p-3 font-mono text-core-cyan">/os/setup/client/switch</td><td class="p-3">Switch to an accessible client.</td></tr><tr><td class="p-3 text-sky-400">POST</td><td class="p-3 font-mono text-core-cyan">/os/setup/license/activate</td><td class="p-3">Activate a valid, unexpired key for the active workspace.</td></tr><tr><td class="p-3 text-sky-400">POST</td><td class="p-3 font-mono text-core-cyan">/os/setup/license/purchase</td><td class="p-3">Initialize Paystack checkout for eligible workspace owner.</td></tr></tbody></table></div><p class="border-core-border border-t p-4 text-xs leading-5 text-slate-400">Core X app services require <code class="text-core-cyan">XSource: com.almaxcloud.corex</code>. Non-Core X apps additionally require Core X consent, accessible active workspace, active Core X license, and target app installation/current consent.</p></div>
                    <div class="glass-panel border-core-border overflow-hidden rounded-xl border"><div class="border-core-border border-b bg-slate-950 px-4 py-3"><h2 class="font-semibold text-white">XDev and Files</h2></div><div class="overflow-x-auto"><table class="w-full min-w-[650px] text-left text-xs"><thead class="border-core-border border-b font-mono text-slate-400"><tr><th class="p-3">Method</th><th class="p-3">Path</th><th class="p-3">Purpose / access</th></tr></thead><tbody class="divide-core-border divide-y text-slate-300"><tr><td class="p-3 text-sky-400">GET / POST</td><td class="p-3 font-mono text-core-cyan">/os/developer/</td><td class="p-3">XDev installed and consented; inspect or create developer profile.</td></tr><tr><td class="p-3 text-emerald-400">POST / PUT</td><td class="p-3 font-mono text-core-cyan">/os/developer/apps[/{appId}]</td><td class="p-3">Create a draft app or update an owned app.</td></tr><tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/os/developer/apps/{appId}/policies</td><td class="p-3">Create app consent policy. com.almaxcloud.* is reserved.</td></tr><tr><td class="p-3 text-sky-400">GET</td><td class="p-3 font-mono text-core-cyan">/os/files?parent_id=&amp;page= · /os/folders · /os/trash</td><td class="p-3">Files app installed and consented; list folders or trash.</td></tr><tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/os/files/folders · /os/files/text · /os/files</td><td class="p-3">Create folder, create text file, or upload multipart file.</td></tr><tr><td class="p-3 text-sky-400">GET / PUT</td><td class="p-3 font-mono text-core-cyan">/os/files/{item}/content</td><td class="p-3">Read or write text content.</td></tr><tr><td class="p-3 text-sky-400">GET</td><td class="p-3 font-mono text-core-cyan">/os/files/{item}/download</td><td class="p-3">Download an owned file.</td></tr><tr><td class="p-3 text-sky-400">PUT / POST / DELETE</td><td class="p-3 font-mono text-core-cyan">/os/files/{item} · /copy · /os/trash/{item}/restore · /os/trash/{item}</td><td class="p-3">Rename/move, copy, trash, restore, or permanently purge.</td></tr></tbody></table></div></div>
                    <div class="glass-panel border-core-border overflow-hidden rounded-xl border"><div class="border-core-border border-b bg-slate-950 px-4 py-3"><h2 class="font-semibold text-white">XStore</h2></div><div class="overflow-x-auto"><table class="w-full min-w-[650px] text-left text-xs"><thead class="border-core-border border-b font-mono text-slate-400"><tr><th class="p-3">Method</th><th class="p-3">Path</th><th class="p-3">Purpose</th></tr></thead><tbody class="divide-core-border divide-y text-slate-300"><tr><td class="p-3 text-sky-400">GET</td><td class="p-3 font-mono text-core-cyan">/os/store/bootstrap</td><td class="p-3">Load store setup data.</td></tr><tr><td class="p-3 text-sky-400">GET</td><td class="p-3 font-mono text-core-cyan">/os/store/analytics</td><td class="p-3">Load store analytics.</td></tr><tr><td class="p-3 text-sky-400">GET</td><td class="p-3 font-mono text-core-cyan">/os/store/products</td><td class="p-3">List products for the active client workspace.</td></tr><tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/os/store/products</td><td class="p-3">Create product; available stock is server-managed.</td></tr><tr><td class="p-3 text-sky-400">GET / PUT / DELETE</td><td class="p-3 font-mono text-core-cyan">/os/store/products/{product}</td><td class="p-3">Read, update, or archive a product.</td></tr><tr><td class="p-3 text-emerald-400">POST / DELETE</td><td class="p-3 font-mono text-core-cyan">/os/store/products/{product}/media[/{media}]</td><td class="p-3">Upload or remove product media.</td></tr><tr><td class="p-3 text-emerald-400">POST</td><td class="p-3 font-mono text-core-cyan">/os/store/categories</td><td class="p-3">Create a category.</td></tr><tr><td class="p-3 text-sky-400">GET / POST</td><td class="p-3 font-mono text-core-cyan">/os/store/procurements[/{stock}/receive] · /expenditures</td><td class="p-3">Manage procurement, receive stock, or list/create expenditure journals.</td></tr></tbody></table></div><p class="border-core-border border-t p-4 text-xs leading-5 text-slate-400">XStore routes require the installed and consented XStore app, signed-in Core X session, active workspace, and active Core X license. Record quantities through procurement/stock workflows.</p></div>
                    <p class="text-xs leading-5 text-slate-500">Other authenticated route families include staff, sales, roles, devices, signatures, and profile resolution. Use the Laravel route table and controller validation for the complete deployed surface and payload rules.</p>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('auth')">Previous: Authentication</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('api-playground')">Next: Request examples</button></div>
                </section>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'api-playground'">
                    <div class="border-core-border border-b pb-6"><span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Request examples</span><h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Call the API with X-Engine</h1><p class="text-sm leading-6 text-slate-400">These examples show implemented SDK methods and request shapes. This page does not send live API requests.</p></div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-3 font-semibold text-white">SDK request helpers</h2><pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-6 text-slate-200"><code>// Authenticated catalog endpoint.
const catalog = await corex.get("api/v1/os/apps/bootstrap");

// Setup and XStore routes require Core X service context.
const created = await corex.post("api/v1/os/setup/clients", {
  name: "Example Workspace"
});
const updated = await corex.put("api/v1/os/store/products/42", {
  sale_price: 25
});
await corex.delete("api/v1/os/store/products/42");</code></pre><p class="mt-3 text-xs leading-5 text-slate-400">get(), getBlob(), post(), put(), and delete() accept paths and optional fetch options. POST/PUT take a payload. Responses are parsed as JSON, Blob, or null; non-2xx responses throw with status and status text.</p></div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-3 font-semibold text-white">Raw HTTP login example</h2><pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-6 text-slate-200"><code>curl -X POST "http://127.0.0.1:8000/api/v1/auth/login" \
  -H "Accept: application/json" \
  -H "Content-Type: application/json" \
  -H "XSource: com.example.inventory" \
  -d '{"email":"person@example.com","password":"YOUR_PASSWORD"}'</code></pre><p class="mt-3 text-xs leading-5 text-slate-400">Use the deployed HTTPS API origin in production. Login requires XSource to name a published app.</p></div>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('windows-api')">Previous: API reference</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('database')">Next: Browser storage</button></div>
                </section>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'xconnect'">
                    <div class="border-core-border border-b pb-6">
                        <span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Messaging and calls</span>
                        <h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">X-Connect API</h1>
                        <p class="text-sm leading-6 text-slate-400">Routes are under <code class="text-core-cyan">/api/v1/os/connect</code>. They require an authenticated Core X session, valid X-Connect license, installed and consented X-Connect app, and Core X source context. The route group applies throttles. Use the X-Engine request helpers for authenticated calls.</p>
                    </div>
                    <div class="glass-panel border-core-border rounded-xl border p-5">
                        <h2 class="mb-3 text-lg font-semibold text-white">Persisted direct messages and files</h2>
                        <ul class="space-y-2 text-xs leading-5 text-slate-300">
                            <li><code class="text-core-cyan">GET /messages</code> lists recent direct conversations. <code class="text-core-cyan">GET /messages/{recipient}?page=&amp;per_page=</code> loads history (per_page max 100).</li>
                            <li><code class="text-core-cyan">GET /files?q=&amp;per_page=</code> lists the signed-in user's visible files (per_page max 50). Returned file IDs can be attached to messages.</li>
                            <li><code class="text-core-cyan">POST /messages</code> accepts recipient, optional text, and optional file_ids (up to 10). Text or a file is required; the recipient must have public visibility.</li>
                            <li><code class="text-core-cyan">GET /files/{item}/download</code> downloads an owned file. <code class="text-core-cyan">GET /files/shared/{token}/download</code> downloads a recipient's shared file; the token is checked against the authenticated user's FileShare.</li>
                        </ul>
                        <p class="my-3 text-xs leading-5 text-slate-400">Messages persist as Message records, attachments as ChatAttachment records, and recipient read access as FileShare records. Message history returns attachment metadata and download_url.</p>
                        <pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-6 text-slate-200"><code>const files = await corex.get("api/v1/os/connect/files?per_page=50");
const sent = await corex.post("api/v1/os/connect/messages", {
  recipient: "@USER_UUID",
  text: "Here is the document",
  file_ids: [files.data.files[0].id]
});
const message = sent.data.message;
const fileBlob = await corex.getBlob(message.attachments[0].download_url);</code></pre>
                        <p class="text-xs leading-5 text-slate-500">X-Engine get()/post() return parsed JSON; getBlob() returns a Blob using the saved authorization headers.</p>
                    </div>
                    <div class="glass-panel border-core-border rounded-xl border p-5">
                        <h2 class="mb-3 text-lg font-semibold text-white">Audio, video, and group calls</h2>
                        <ul class="space-y-2 text-xs leading-5 text-slate-300">
                            <li><code class="text-core-cyan">POST /calls/invite</code> accepts recipient and mode (audio or video); response includes call_id and expires_at.</li>
                            <li><code class="text-core-cyan">POST /calls/{callId}/signals</code> accepts type (offer, answer, ice-candidate, reject, hangup) and payload. SDP is nested under payload.sdp.</li>
                            <li><code class="text-core-cyan">POST /calls/groups</code> accepts recipient_ids (2–7 distinct invitees) and mode (audio or video).</li>
                            <li><code class="text-core-cyan">POST /calls/groups/{callId}/join</code>, <code class="text-core-cyan">/leave</code>, and <code class="text-core-cyan">/heartbeat</code> accept an empty JSON body to join/accept, leave/decline, or renew a joined participant's call lease.</li>
                            <li><code class="text-core-cyan">POST /calls/groups/{callId}/signals</code> accepts target, type (offer, answer, ice-candidate), and payload for joined participants.</li>
                        </ul>
                        <p class="my-3 text-xs leading-5 text-slate-400">WebRTC media is negotiated client-side; the API creates call sessions and relays validated signals. Participants must be online and reachable; group creation also requires an active licensed workspace. GET /bootstrap returns Reverb configuration and ICE servers.</p>
                        <pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-6 text-slate-200"><code>const invite = await corex.post("api/v1/os/connect/calls/invite", {
  recipient: "@USER_UUID",
  mode: "video"
});
const callId = invite.data.call_id;

await corex.post(
  "api/v1/os/connect/calls/" + encodeURIComponent(callId) + "/signals",
  { type: "offer", payload: { sdp: localDescription.toJSON() } }
);

const group = await corex.post("api/v1/os/connect/calls/groups", {
  recipient_ids: ["@USER_UUID_1", "@USER_UUID_2"],
  mode: "video"
});</code></pre>
                    </div>
                    <div class="glass-panel border-core-border rounded-xl border p-5">
                        <h2 class="mb-2 font-semibold text-white">Realtime delivery</h2>
                        <p class="text-xs leading-5 text-slate-300">GET /bootstrap returns Reverb settings and <code class="text-core-cyan">/api/broadcasting/auth</code>. The client listens on private channel <code class="text-core-cyan">xconnect.user.{user_uuid}</code>; <code class="text-core-cyan">.xconnect.signal</code> carries call signals and <code class="text-core-cyan">.xconnect.message</code> carries direct-message notifications. Use the CLI API object's <code class="text-core-cyan">authorizationHeaders()</code> for private-channel auth.</p>
                    </div>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('windows-api')">Previous: API reference</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('database')">Next: Browser storage</button></div>
                </section>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'database'">
                    <div class="border-core-border border-b pb-6"><span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Browser SDK</span><h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">X-Engine browser storage</h1><p class="text-sm leading-6 text-slate-400">The package uses IndexedDB database xengine for app boot and session state.</p></div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-3 font-semibold text-white">Storage helpers</h2><pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-6 text-slate-200"><code>const namespace = await corex.db_get("xnamespace");
await corex.db_set("is_booted", true, "bool");
await corex.db_delete("bearer");</code></pre><p class="mt-3 text-xs leading-5 text-slate-400">The current key allowlist includes xnamespace, xtoken, is_booted, x-source, session, bearer, and auth. Use the SDK auth flow rather than manually changing session values.</p></div>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('api-playground')">Previous: Request examples</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('window-context_menu')">Next: SDK helpers</button></div>
                </section>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'window-context_menu'">
                    <div class="border-core-border border-b pb-6"><span class="text-core-cyan font-mono text-xs uppercase tracking-wider">SDK helpers</span><h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Auth and app helpers</h1><p class="text-sm leading-6 text-slate-400">XEngine() combines boot, API, and Auth() methods. Helpers() exposes access filtering, geo data, guarded actions, and profile resolution.</p></div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-2 font-semibold text-white">Auth()</h2><p class="text-xs leading-5 text-slate-300">Exports auth state (including auth.wallet), auth_check(safe), logout(), and refresh_user(). auth_check() restores the saved user or opens sign in; logout() clears local state and requests server token revocation.</p></div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-3 font-semibold text-white">Helpers()</h2><pre class="overflow-x-auto rounded-lg bg-slate-950 p-4 font-mono text-xs leading-6 text-slate-200"><code>import XEngine, { Helpers } from "@almaxcloud/core-x";

const app = { ...XEngine(), ...Helpers() };
await app.use_geo_services();
app.boot_user_access();
await app.pin_guard(async () =&gt; {
  await saveSensitiveChange();
});
await app.check_for_x();</code></pre><p class="mt-3 text-xs leading-5 text-slate-400">Helpers() is exported separately and can be mixed into an app object. After auth_check(), expose app.auth.user as app.user for helpers that read user state. pin_guard(callback) checks or creates the user's PIN before running the callback. guard(type, callback) supports pin, password, or otp. boot_user_access() reads this.user.user_access and removes elements whose data-access value is absent.</p></div>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('database')">Previous: Browser storage</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('webhooks')">Next: CLI package</button></div>
                </section>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'webhooks'">
                    <div class="border-core-border border-b pb-6"><span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Package reference</span><h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Core X CLI package</h1><p class="text-sm leading-6 text-slate-400">Package @almaxcloud/core-x (v0.1.2) has default export XEngine, its existing browser services, and OAuth browser and Node server clients under the /oauth and /oauth/server package subpaths.</p></div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <article class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-2 font-semibold text-white">Request functions</h2><p class="mb-3 text-xs leading-5 text-slate-300">api() exposes request(), get(), getBlob(), post(), put(), delete(), and authorizationHeaders(). Helpers().api_req_post(path, payload) is a POST convenience method.</p><pre class="overflow-x-auto rounded-lg bg-slate-950 p-3 font-mono text-xs text-slate-200"><code>import { Helpers } from "@almaxcloud/core-x";

const helpers = Helpers();
const result = await helpers.api_req_post(
  "api/v1/client/public/index.json",
  {}
);</code></pre></article>
                        <article class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-2 font-semibold text-white">Product() and Products()</h2><pre class="overflow-x-auto rounded-lg bg-slate-950 p-3 font-mono text-xs leading-6 text-slate-200"><code>import { Product, Products } from "@almaxcloud/core-x";

const products = Products();
await products.load_store_products();

const product = new Product({
  name: "Notebook",
  sale_price: 12,
  stock_price: 7
});
await product.save();</code></pre><p class="mt-3 text-xs leading-5 text-slate-400">Product.list(), find(id), save(), upload_media(), delete_media(), and delete() are implemented. Product writes use XStore. Stock balances are server-managed through stock workflows.</p></article>
                    </div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-2 font-semibold text-white">Interactive terminal</h2><p class="text-xs leading-5 text-slate-300">The package also ships the xengine command-line program. Its interactive terminal uses a separate command interface from the browser SDK methods described here.</p></div>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('window-context_menu')">Previous: SDK helpers</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('errors')">Next: Errors and limits</button></div>
                </section>

                <section class="animate-fadeIn space-y-8" x-show="activeDocId === 'errors'">
                    <div class="border-core-border border-b pb-6"><span class="text-core-cyan font-mono text-xs uppercase tracking-wider">Operations</span><h1 class="mb-3 mt-1 text-3xl font-extrabold text-white">Errors and request limits</h1><p class="text-sm leading-6 text-slate-400">The API uses HTTP status codes. The CLI request helper throws for non-2xx responses.</p></div>
                    <div class="glass-panel border-core-border overflow-hidden rounded-xl border"><table class="w-full text-left text-xs"><thead class="border-core-border border-b bg-slate-950 font-mono text-slate-400"><tr><th class="p-3">Status</th><th class="p-3">Meaning</th><th class="p-3">Typical cause</th></tr></thead><tbody class="divide-core-border divide-y text-slate-300"><tr><td class="p-3 text-rose-400">401</td><td class="p-3">Unauthenticated</td><td class="p-3 text-slate-400">Missing/revoked session or missing app boot token.</td></tr><tr><td class="p-3 text-amber-400">403</td><td class="p-3">Forbidden</td><td class="p-3 text-slate-400">Missing app consent, workspace permission, developer access, or license.</td></tr><tr><td class="p-3 text-amber-400">409</td><td class="p-3">Conflict</td><td class="p-3 text-slate-400">Required workspace or setup state is incomplete.</td></tr><tr><td class="p-3 text-amber-400">419</td><td class="p-3">Invalid namespace</td><td class="p-3 text-slate-400">XSource does not resolve to a published app.</td></tr><tr><td class="p-3 text-amber-400">422</td><td class="p-3">Validation error</td><td class="p-3 text-slate-400">Payload or license key failed validation.</td></tr><tr><td class="p-3 text-amber-400">429</td><td class="p-3">Rate limited</td><td class="p-3 text-slate-400">Route limit exceeded; public auth routes use 10/minute.</td></tr></tbody></table></div>
                    <div class="glass-panel border-core-border rounded-xl border p-5"><h2 class="mb-2 font-semibold text-white">Confirm deployed routes</h2><p class="text-xs leading-5 text-slate-300">Routes may differ by deployment. In the API Laravel project, run <code class="text-core-cyan">php artisan route:list --path=api/v1</code> and inspect controller validation before depending on fields or response details.</p></div>
                    <div class="border-core-border flex justify-between border-t pt-6"><button class="text-xs text-slate-400 hover:text-white" @click="navigateTo('webhooks')">Previous: CLI package</button><button class="text-core-cyan text-xs font-semibold hover:underline" @click="navigateTo('overview')">Back to Overview</button></div>
                </section>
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
                            name: 'Identity and OAuth',
                            items: [{
                                id: 'oauth',
                                title: 'Continue with Core-X',
                                badge: 'OAuth'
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
                                title: 'Request examples',
                                badge: 'Examples'
                            }]
                        },
                        {
                            name: 'Communication',
                            items: [{
                                id: 'xconnect',
                                title: 'X-Connect calls and files',
                                badge: 'API'
                            }]
                        },
                        {
                            name: 'Browser SDK',
                            items: [{
                                id: 'database',
                                title: 'Browser storage'
                            }, {
                                id: 'window-context_menu',
                                title: 'SDK helpers'
                            }, {
                                id: 'webhooks',
                                title: 'Core-X CLI'
                            }]
                        },
                        {
                            name: 'Operations',
                            items: [{
                                id: 'errors',
                                title: 'Errors and request limits'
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
                                    category: 'Examples',
                                    title: 'Request examples',
                                    excerpt: 'Use X-Engine request helpers with documented API endpoints.'
                                },
                                {
                                    id: 'xconnect',
                                    category: 'Communication',
                                    title: 'X-Connect calls and files',
                                    excerpt: 'Video/group-call signaling, direct-message history, and file attachments.'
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
                                category: 'Examples',
                                title: 'Request examples',
                                excerpt: 'Use X-Engine request helpers with documented API endpoints.'
                            },
                            {
                                id: 'xconnect',
                                category: 'Communication',
                                title: 'X-Connect calls and files',
                                excerpt: 'Video/group-call signaling, direct-message history, and file attachments.'
                            },
                            {
                                id: 'database',
                                category: 'Browser SDK',
                                title: 'Browser storage',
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
                            code = "import XEngine, { Helpers } from '@almaxcloud/core-x';\n\nconst app = { ...XEngine(), ...Helpers() };\nawait app.new_app('com.example.inventory', 'APP_TOKEN_FROM_XDEV');\nawait app.auth_check();\nconst setup = await app.get('api/v1/os/setup');";
                        } else {
                            code = "curl -X POST http://127.0.0.1:8000/api/v1/auth/login -H 'Accept: application/json' -H 'Content-Type: application/json' -H 'XSource: com.example.inventory' -d '{\"email\":\"person@example.com\",\"password\":\"YOUR_PASSWORD\"}'";
                        }
                        this.copyText(code);
                    },

                    submitFeedback(rating) {
                        this.showToast(rating === 'positive' ? 'Thank you! Your feedback has been recorded.' : 'Thank you! Feedback sent to the ALmax docs team.');
                    }
                }
            }
        </script>
    </body>

</html>
