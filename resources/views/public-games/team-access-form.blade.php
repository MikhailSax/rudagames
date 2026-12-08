@php
    $claims = $matchingTeams->whereNull('captain_participant_id');
    $joins = $matchingTeams->whereNotNull('captain_participant_id');
    $accessErrors = session('errors')?->getBag('teamAccess');
@endphp

<div class="mt-4 space-y-3 border-t border-slate-200 pt-4">
    @if ($error = $accessErrors?->first('name'))
        <p role="alert" class="text-sm text-red-700">{{ $error }}</p>
    @endif
    @if ($claims->isNotEmpty())
        <details @if (old('kind') === 'claim') open @endif>
            <summary class="min-h-11 cursor-pointer py-3 font-semibold text-violet-800">Это моя команда</summary>
            <form method="POST" action="{{ route('play.team-access.store') }}" class="mt-3 space-y-3">
                @csrf
                <input type="hidden" name="name" value="{{ $claims->first()->current_name }}">
                <input type="hidden" name="kind" value="claim">
                @if ($returnGame)
                    <input type="hidden" name="game_id" value="{{ $returnGame->id }}">
                @endif
                <p class="text-sm text-slate-700">Администратор проверит запрос на капитанство для команды «{{ $claims->first()->current_name }}».</p>
                <label for="claim-explanation" class="block text-sm font-semibold">Как нам понять, что это ваша команда?</label>
                <textarea id="claim-explanation" name="explanation" rows="3" required maxlength="500" aria-describedby="claim-hint" class="w-full rounded-lg border border-slate-300 px-3 py-2">{{ old('kind') === 'claim' ? old('explanation') : '' }}</textarea>
                <p id="claim-hint" class="text-sm text-slate-600">Укажите, например, на какой игре вы были или кто раньше вёл команду.</p>
                @if (old('kind') === 'claim')
                    @foreach (['explanation', 'game_id'] as $field)
                        @if ($error = $accessErrors?->first($field))
                            <p role="alert" class="text-sm text-red-700">{{ $error }}</p>
                        @endif
                    @endforeach
                @endif
                <button class="min-h-11 rounded-lg bg-violet-700 px-5 font-semibold text-white">Отправить запрос на капитанство</button>
            </form>
        </details>
    @endif
    @if ($joins->isNotEmpty())
        <details @if (old('kind') === 'join') open @endif>
            <summary class="min-h-11 cursor-pointer py-3 font-semibold text-violet-800">Присоединиться к команде</summary>
            <form method="POST" action="{{ route('play.team-access.store') }}" class="mt-3 space-y-3">
                @csrf
                <input type="hidden" name="name" value="{{ $joins->first()->current_name }}">
                <input type="hidden" name="kind" value="join">
                @if ($returnGame)
                    <input type="hidden" name="game_id" value="{{ $returnGame->id }}">
                @endif
                @if ($joins->count() === 1)
                    <input type="hidden" name="team_id" value="{{ $joins->first()->id }}">
                    <p class="text-sm text-slate-700">Запрос получит капитан команды «{{ $joins->first()->current_name }}».</p>
                @else
                    <label class="block text-sm font-semibold" for="join-team">Команда</label>
                    <select id="join-team" name="team_id" required class="min-h-11 w-full rounded-lg border border-slate-300 px-3">
                        <option value="">Выберите команду</option>
                        @foreach ($joins as $team)
                            <option value="{{ $team->id }}" @selected(old('team_id') == $team->id)>{{ $team->current_name }} · №{{ $team->id }}{{ $team->last_game_at ? ' · последняя игра '.$team->last_game_at->format('d.m.Y') : '' }}</option>
                        @endforeach
                    </select>
                @endif
                <label for="join-explanation" class="block text-sm font-semibold">Сообщение капитану (необязательно)</label>
                <textarea id="join-explanation" name="explanation" rows="3" maxlength="500" class="w-full rounded-lg border border-slate-300 px-3 py-2">{{ old('kind') === 'join' ? old('explanation') : '' }}</textarea>
                @if (old('kind') === 'join')
                    @foreach (['explanation', 'team_id', 'game_id'] as $field)
                        @if ($error = $accessErrors?->first($field))
                            <p role="alert" class="text-sm text-red-700">{{ $error }}</p>
                        @endif
                    @endforeach
                @endif
                <button class="min-h-11 rounded-lg bg-violet-700 px-5 font-semibold text-white">Отправить запрос на вступление</button>
            </form>
        </details>
    @endif
</div>
