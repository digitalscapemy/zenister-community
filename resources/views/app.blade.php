<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Zenister has a single dark theme; this matches --background in app.css --}}
        <style>
            html {
                background-color: #0d0e12;
            }
        </style>

        <link rel="icon" href="/favicon.ico" sizes="any">
        <link rel="icon" href="/favicon-96.png" type="image/png" sizes="96x96">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        @fonts

        @viteReactRefresh
        {{-- A page of the cloud edition (cloud/resources/js/pages) or of the app. --}}
        @php($pageFile = is_file(base_path("cloud/resources/js/pages/{$page['component']}.tsx")) ? "cloud/resources/js/pages/{$page['component']}.tsx" : "resources/js/pages/{$page['component']}.tsx")
        @vite(['resources/css/app.css', 'resources/js/app.tsx', $pageFile])
        {{-- Public pages send their head tags as the `seo` prop; app screens have none. --}}
        @php($seo = is_array($page['props']['seo'] ?? null) ? $page['props']['seo'] : null)
        <x-inertia::head>
            <title>{{ $seo && class_exists(\Zenister\Cloud\Site\Seo::class) ? \Zenister\Cloud\Site\Seo::documentTitle($seo['title']) : config('app.name', 'Zenister') }}</title>
        </x-inertia::head>
        @if ($seo && view()->exists('cloud::seo'))
            @include('cloud::seo', ['seo' => $seo])
        @else
            {{-- Sign-in pages and app screens: never in search results. --}}
            <meta name="robots" content="noindex, follow">
        @endif
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
