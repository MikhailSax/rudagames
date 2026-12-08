<details class="w-full rounded-lg bg-slate-50 px-3" @if ($requests->isNotEmpty()) open @endif>
    <summary class="min-h-11 cursor-pointer py-3 text-sm font-semibold">
        Участники ({{ $team->members->count() }}) @if ($requests->isNotEmpty()) · Запросы ({{ $requests->count() }}) @endif
    </summary>
    @if ($requests->isNotEmpty())
        <h3 class="mt-1 text-sm font-semibold">Запросы на вступление</h3>
        <ul class="divide-y divide-slate-200">
            @foreach ($requests as $access)
                <li class="py-2">
                    <p class="font-medium wrap-anywhere">{{ $access->participant->name ?: 'Участник №'.$access->participant_id }}</p>
                    @if ($access->explanation)
                        <p class="whitespace-pre-wrap wrap-anywhere text-sm text-slate-700">{{ $access->explanation }}</p>
                    @endif
                    <form method="POST" action="{{ route('play.team-access.review', $access) }}" class="mt-1 flex flex-wrap gap-2">
                        @csrf
                        <button name="approve" value="1" class="min-h-11 rounded-lg px-3 font-semibold text-violet-800 hover:bg-violet-50">Принять</button>
                        <button name="approve" value="0" class="min-h-11 rounded-lg px-3 font-semibold text-slate-700 hover:bg-slate-100">Отклонить</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @endif
    @if ($team->members->isNotEmpty())
        <ul class="divide-y divide-slate-200">
            @foreach ($team->members as $member)
                <li class="flex flex-wrap items-center justify-between gap-2 py-1">
                    <span class="text-sm wrap-anywhere">{{ $member->name ?: 'Участник №'.$member->id }}</span>
                    <form method="POST" action="{{ route('play.teams.members.remove', $team) }}">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="member_id" value="{{ $member->id }}">
                        <button class="min-h-11 rounded-lg px-3 text-sm font-semibold text-red-700 hover:bg-red-50" onclick="return confirm('Удалить участника из команды?')">Удалить участника</button>
                    </form>
                </li>
            @endforeach
        </ul>
    @elseif ($requests->isEmpty())
        <p class="pb-3 text-sm text-slate-600">В команде пока только капитан.</p>
    @endif
</details>
