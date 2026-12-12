<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}"  @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script>
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style>
            html {
                background-color: oklch(1 0 0);
            }

            html.dark {
                background-color: oklch(0.145 0 0);
            }
        </style>

        @if (empty($seo['favicon']))
            <link rel="icon" href="/favicon.ico" sizes="any">
            <link rel="icon" href="/favicon.svg" type="image/svg+xml">
        @endif
        <link rel="apple-touch-icon" href="/apple-touch-icon.png">

        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600&display=swap" rel="stylesheet" />

        @if (! isset($seo))
            <meta name="description" content="A powerful, modern API development environment designed to streamline building, testing, and monitoring your APIs with ease." />
            <meta property="og:title" content="{{ config('app.name', 'InstaRequest') }}" />
            <meta property="og:description" content="A powerful, modern API development environment designed to streamline building, testing, and monitoring your APIs with ease." />
            <meta property="og:type" content="website" />
            <meta property="og:url" content="{{ request()->url() }}" />
            <meta property="og:image" content="{{ asset('og-image.png') }}" />
            <meta property="og:site_name" content="{{ config('app.name', 'InstaRequest') }}" />
        @endif

        @vite(['resources/css/app.css', 'resources/js/app.ts', "resources/js/pages/{$page['component']}.vue"])
        <x-inertia::head>
            @if (isset($seo))
                <title data-inertia="">{{ $seo['fullTitle'] }}</title>
                <meta data-inertia="description" name="description" content="{{ $seo['description'] }}" />
                <meta data-inertia="robots" name="robots" content="{{ $seo['robots'] }}" />
                <link data-inertia="canonical" rel="canonical" href="{{ $seo['canonical'] }}" />
                <meta data-inertia="og:title" property="og:title" content="{{ $seo['ogTitle'] }}" />
                <meta data-inertia="og:description" property="og:description" content="{{ $seo['ogDescription'] }}" />
                <meta data-inertia="og:type" property="og:type" content="{{ $seo['ogType'] }}" />
                <meta data-inertia="og:url" property="og:url" content="{{ $seo['ogUrl'] }}" />
                <meta data-inertia="og:image" property="og:image" content="{{ $seo['ogImage'] }}" />
                <meta data-inertia="og:site_name" property="og:site_name" content="{{ $seo['siteName'] }}" />
                <meta data-inertia="twitter:card" name="twitter:card" content="{{ $seo['twitterCard'] }}" />
                <meta data-inertia="twitter:title" name="twitter:title" content="{{ $seo['ogTitle'] }}" />
                <meta data-inertia="twitter:description" name="twitter:description" content="{{ $seo['ogDescription'] }}" />
                <meta data-inertia="twitter:image" name="twitter:image" content="{{ $seo['ogImage'] }}" />
                @if (! empty($seo['favicon']))
                    <link data-inertia="icon" rel="icon" href="{{ $seo['favicon'] }}" />
                @endif
                @if (! empty($seo['openApiUrl']))
                    <link data-inertia="openapi-spec" rel="alternate" type="application/openapi+json" href="{{ $seo['openApiUrl'] }}" title="OpenAPI 3.0 Specification" />
                @endif
                @if (! empty($seo['jsonLdScript']))
                    <script data-inertia="jsonld" type="application/ld+json">{!! $seo['jsonLdScript'] !!}</script>
                @endif
            @else
                <title>{{ config('app.name', 'InstaRequest') }}</title>
            @endif
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
        @if (! empty($crawlerHtml))
            <noscript>
                {!! $crawlerHtml !!}
            </noscript>
        @endif
    </body>
</html>
