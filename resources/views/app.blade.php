<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="reverb-app-key" content="{{ config('reverb.apps.apps.0.key') }}">
        <meta name="theme-color" content="#0F1020">
        <meta name="description" content="Meet someone new in real time with live video, pixel-mask mode, shared doodle & trivia, and zero-pressure vibes.">

        <!-- OpenGraph / Social Share Preview -->
        <meta property="og:type" content="website">
        <meta property="og:site_name" content="Emiringkay">
        <meta property="og:title" content="Emiringkay — Say hi to someone new">
        <meta property="og:description" content="Jump into instant live video, pixel-masked chats, shared doodle boards, and trivia duels. No swiping, no profiles.">
        <meta property="og:url" content="{{ url()->current() }}">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="Emiringkay — Say hi to someone new">
        <meta name="twitter:description" content="Instant live video, pixel-masked chats, doodle boards, and trivia duels.">

        <title inertia>{{ config('app.name', 'Emiringkay') }}</title>

        <!-- Fonts (Sora & Inter per 07-theme.md) -->
        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&family=Sora:wght@600;700&display=swap" rel="stylesheet">

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.ts'])
        @inertiaHead
    </head>
    <body class="bg-bg text-text-base font-body antialiased selection:bg-primary selection:text-white">
        @inertia
    </body>
</html>
