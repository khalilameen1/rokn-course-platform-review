<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <title>@yield('auth.title') · رُكن</title>
    @filamentStyles
    {{ filament()->getTheme()->getHtml() }}
    {{ filament()->getFontHtml() }}
</head>
<body class="fi-body">
    <div class="fi-simple-layout"><div class="fi-simple-main-ctn">
        <main class="fi-simple-main fi-width-lg">
            <div class="fi-simple-page">
                <x-filament-panels::header.simple>
                    <x-slot name="heading">@yield('auth.title')</x-slot>
                    <x-slot name="subheading">@yield('auth.description')</x-slot>
                </x-filament-panels::header.simple>
                @yield('content')
            </div>
        </main>
    </div></div>
    @filamentScripts
    @livewireScripts
    @yield('scripts')
</body>
</html>
