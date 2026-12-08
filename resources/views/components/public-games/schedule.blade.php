@props(['games', 'activeRegistrations' => []])

@if ($games->isEmpty())
    <p class="mt-5 rounded-2xl border border-slate-200 bg-white px-6 py-7 text-slate-700">Пока нет предстоящих игр.</p>
@else
    <ul class="mt-5 grid gap-4 sm:grid-cols-2 sm:gap-5">
        @foreach ($games as $game)
            @php
                $entries = $activeRegistrations[$game->id] ?? collect();
                $action = $entries->isNotEmpty() ? 'Моя заявка' : (config('games.registration_enabled') ? 'Записаться' : 'Подробнее');
            @endphp
            <li class="flex min-w-0 flex-col items-start gap-4 rounded-2xl border border-slate-200 bg-white p-5 sm:p-6">
                <h2 class="w-full text-2xl font-bold tracking-tight wrap-break-word">{{ $game->name }}</h2>

                <x-public-games.details :game="$game" />

                @if ($entries->isNotEmpty())
                    <div class="text-sm text-slate-700">
                        <p class="font-bold text-emerald-800">Вы записаны</p>
                        @foreach ($entries as $entry)
                            <p>{{ $entry->team_name }} · Игроков {{ $entry->players_count }}</p>
                        @endforeach
                    </div>
                @endif
                <a href="{{ route('games.show', $game->id) }}" aria-label="{{ $action }} — {{ $game->name }}" class="mt-auto inline-flex min-h-11 items-center rounded-lg border border-violet-200 px-4 font-semibold text-violet-800 hover:border-violet-400 hover:bg-violet-50 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-700">
                    {{ $action }} <span aria-hidden="true" class="ml-2">→</span>
                </a>
            </li>
        @endforeach
    </ul>
@endif
