@use('App\Models\TeamAccessRequest')

@php
    $accessErrors = $errors->getBag('teamAccess');
@endphp
<details class="mt-4 border-t border-slate-200 pt-4" @if ($teamSearch !== '' || request()->query('team_action') === 'search' || $accessErrors->any()) open @endif>
    <summary class="min-h-11 cursor-pointer py-3 font-semibold text-violet-800">Найти команду</summary>
    <form method="GET" action="{{ route('play.account') }}" class="mt-2 space-y-3">
        <input type="hidden" name="section" value="teams">
        @if ($returnGame)
            <input type="hidden" name="game" value="{{ $returnGame->id }}">
        @endif
        <label for="team-name-search" class="block text-sm font-semibold">Полное название команды</label>
        <input id="team-name-search" name="team_name" value="{{ $teamSearch }}" maxlength="255" required
            class="min-h-11 w-full rounded-lg border border-slate-300 px-3">
        <button class="min-h-11 rounded-lg border border-violet-200 px-4 font-semibold text-violet-800 hover:bg-violet-50">Найти</button>
    </form>

    @if ($error = $accessErrors->first('name'))
        <p role="alert" class="mt-3 text-sm text-red-700">{{ $error }}</p>
    @endif

    @if ($teamSearch !== '')
        <ul class="mt-3 divide-y divide-slate-200">
            @forelse ($matchingTeams as $result)
                @php
                    $ownTeam = $teams->find($result->id);
                    $claim = $result->captain_participant_id === null;
                    $kind = $claim ? TeamAccessRequest::CLAIM : TeamAccessRequest::JOIN;
                    $pending = $pendingSearchRequests->first(fn ($access) => $access->kind === $kind
                        && ($access->team_id === $result->id
                            || ($claim && $access->name_key === \App\Models\Team::nameFingerprint($result->current_name))));
                    $oldForm = old('kind') === $kind && (old('team_id') == $result->id || ! old('team_id'));
                @endphp
                <li class="space-y-2 py-3" id="team-result-{{ $result->id }}">
                    <p class="font-semibold wrap-break-word">{{ $result->current_name }}</p>
                    @if ($matchingTeams->count() > 1)
                        <p class="text-sm text-slate-600">Команда №{{ $result->id }}{{ $result->last_game_at ? ' · последняя игра '.$result->last_game_at->format('d.m.Y') : '' }}</p>
                    @endif
                    @if ($ownTeam)
                        <a class="inline-flex min-h-11 items-center gap-2 font-semibold text-violet-800 hover:underline" href="#my-team-{{ $ownTeam->id }}">
                            Открыть мою команду · {{ $ownTeam->captain_participant_id === $participant->id ? 'Капитан' : 'Участник' }}
                        </a>
                    @elseif ($pending)
                        <p class="text-sm text-slate-700">На рассмотрении с {{ $pending->created_at->copy()->setTimezone(config('games.timezone'))->format('d.m.Y') }}</p>
                    @else
                        <details @if ($oldForm && $accessErrors->any()) open @endif>
                            <summary class="min-h-11 cursor-pointer py-3 font-semibold text-violet-800">{{ $claim ? 'Это моя команда' : 'Присоединиться к команде' }}</summary>
                            <form method="POST" action="{{ route('play.team-access.store') }}" class="space-y-3">
                                @csrf
                                <input type="hidden" name="name" value="{{ $result->current_name }}">
                                <input type="hidden" name="team_id" value="{{ $result->id }}">
                                <input type="hidden" name="kind" value="{{ $kind }}">
                                <input type="hidden" name="from_search" value="1">
                                @if ($returnGame)
                                    <input type="hidden" name="game_id" value="{{ $returnGame->id }}">
                                @endif
                                <label for="team-explanation-{{ $result->id }}" class="block text-sm font-semibold">{{ $claim ? 'Как нам понять, что это ваша команда?' : 'Сообщение капитану (необязательно)' }}</label>
                                <textarea id="team-explanation-{{ $result->id }}" name="explanation" rows="3" maxlength="500" @required($claim)
                                    class="w-full rounded-lg border border-slate-300 px-3 py-2">{{ $oldForm ? old('explanation') : '' }}</textarea>
                                @if ($claim)
                                    <p class="text-sm text-slate-600">Укажите, например, на какой игре вы были или кто вёл команду. Запрос проверит сотрудник.</p>
                                @endif
                                @if ($oldForm)
                                    @foreach ($accessErrors->all() as $error)
                                        @unless ($error === $accessErrors->first('name'))
                                            <p role="alert" class="text-sm text-red-700">{{ $error }}</p>
                                        @endunless
                                    @endforeach
                                @endif
                                <button class="min-h-11 rounded-lg bg-violet-700 px-5 font-semibold text-white">{{ $claim ? 'Запросить капитанство' : 'Запросить вступление' }}</button>
                            </form>
                        </details>
                    @endif
                </li>
            @empty
                <li class="py-3 text-sm text-slate-700">Команд с таким названием нет. Уточните название или создайте команду с этим названием.</li>
            @endforelse
        </ul>
    @endif
</details>
