@props(['title'])

<!DOCTYPE html>
<html lang="ru">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ $title }} — {{ config('app.name') }}</title>
        <link rel="icon" href="data:,">
        @vite('resources/css/app.css')
    </head>
    <body class="min-h-screen bg-slate-50 text-slate-950 antialiased">
        <header class="border-b border-slate-200 bg-white">
            <div class="mx-auto flex max-w-5xl items-center justify-between gap-3 px-5 py-3 sm:px-8">
                <a href="{{ route('home') }}" class="inline-block rounded text-lg font-black tracking-tight focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-violet-700 sm:text-xl">
                    {{ config('app.name') }}
                </a>
                @auth('participant')
                    @unless (request()->routeIs('play.account'))
                        <a href="{{ route('play.account') }}" class="inline-flex min-h-11 items-center rounded-lg border border-violet-200 px-3 text-sm font-semibold text-violet-800 hover:bg-violet-50 focus-visible:outline-2 focus-visible:outline-violet-700">Личный кабинет</a>
                    @endunless
                @else
                    @auth('web')
                        <a href="{{ route('admin.analytics') }}" class="inline-flex min-h-11 items-center rounded-lg bg-violet-700 px-4 text-sm font-semibold text-white hover:bg-violet-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-700">Панель</a>
                    @else
                        @unless (request()->routeIs('play.login'))
                            <a href="{{ route('play.login') }}" class="inline-flex min-h-11 items-center rounded-lg bg-violet-700 px-4 text-sm font-semibold text-white hover:bg-violet-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-700">Войти</a>
                        @endunless
                    @endauth
                @endauth
            </div>
        </header>

        <main class="mx-auto max-w-5xl px-5 pt-9 pb-16 sm:px-8 sm:pt-14">
            @auth('participant')
                <x-public-games.notification-connection />
            @endauth
            {{ $slot }}
        </main>
        @auth('participant')
            @if (request()->routeIs('play.account', 'games.show') && auth('participant')->user()->needsNotificationChoice())
                <x-public-games.notification-choice
                    :game-id="request()->routeIs('games.show') ? request()->route('game') : request()->integer('game')"
                    :section="request()->routeIs('play.account') ? request()->query('section', 'games') : null" />
            @endif
        @endauth
    </body>
</html>
