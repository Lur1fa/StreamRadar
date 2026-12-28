<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-color="{{ $page['props']['display']['color'] ?? 'violet' }}" data-design="{{ $page['props']['display']['design'] ?? 'expressive' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title inertia>StreamRadar</title>
    <link rel="icon" type="image/svg+xml" href="/favicon.svg">
    @vite(['resources/css/app.css', 'resources/js/app.ts'])
    @inertiaHead
    <script nonce="{{ Vite::cspNonce() }}">
        (function() {
            // The same keys as resources/js/utils/storage.ts.
            let theme = 'system';
            try { theme = JSON.parse(localStorage.getItem('sr.theme')) ?? localStorage.getItem('theme') ?? theme; } catch {}
            const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            if (theme === 'dark' || (theme === 'system' && prefersDark)) {
                document.documentElement.classList.add('dark');
            }
        })();
    </script>
</head>
<body class="font-sans antialiased bg-surface text-on-surface">
    @inertia
</body>
</html>
