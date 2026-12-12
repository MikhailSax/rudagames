@props(['game' => null])
@use('App\Services\ParticipantAuth\Provider')

@if (session('play_auth_error'))
    <p role="alert" class="mb-4 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">{{ session('play_auth_error') }}</p>
@endif

<div class="grid gap-3 sm:grid-cols-2">
    @foreach (Provider::cases() as $provider)
        @if ($provider->isConfigured())
            <a href="{{ route('play.auth.redirect', ['provider' => $provider->value, 'game' => $game?->id]) }}" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-violet-700 px-4 text-center text-sm font-semibold text-white hover:bg-violet-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-700">
                {{ $provider->loginLabel() }}
            </a>
        @else
            <button type="button" disabled class="min-h-11 rounded-lg border border-slate-200 bg-slate-50 px-4 text-sm font-semibold text-slate-600">
                {{ $provider->loginLabel() }}
            </button>
        @endif
    @endforeach
</div>

@if (Provider::Telegram->isConfigured())
    <p class="mt-3 text-sm text-slate-600">При входе через Telegram разрешите боту присылать сообщения. Так вы получите подтверждение записи и напоминания об игре. Подключить бота можно и во время записи.</p>
@elseif (Provider::VK->isConfigured())
    <p class="mt-3 text-sm text-slate-600">Если разрешите сообщения, в выбранный мессенджер придут подтверждение записи и напоминание. Ответить организатору можно прямо в переписке.</p>
@endif

@if (! Provider::Telegram->isConfigured() || ! Provider::VK->isConfigured())
    <p class="mt-3 text-sm text-slate-600">{{ Provider::Telegram->isConfigured() || Provider::VK->isConfigured() ? 'Один из способов входа пока недоступен.' : 'Вход через соцсети пока недоступен.' }}</p>
@endif
