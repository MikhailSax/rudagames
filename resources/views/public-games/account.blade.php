@use('App\Support\RussianPhone')
@use('App\Models\TeamAccessRequest')

<x-layouts.public-games title="Личный кабинет">
    <div class="flex flex-wrap items-start justify-between gap-4">
        <div>
            <h1 class="text-4xl font-black tracking-tight sm:text-5xl">Личный кабинет</h1>
            @if ($participant->name)
                <p class="mt-2 text-sm text-slate-600">{{ $participant->name }}</p>
            @endif
        </div>
        <form method="POST" action="{{ route('play.logout') }}">
            @csrf
            <button type="submit" class="min-h-11 rounded-lg border border-slate-300 px-4 text-sm font-semibold hover:bg-white">Выйти</button>
        </form>
    </div>

    <nav aria-label="Разделы кабинета" class="mt-6 flex flex-wrap gap-2 border-b border-slate-200 pb-4">
        @foreach ($sections as $tab => $label)
            <a href="{{ route('play.account', ['section' => $tab]) }}" @if ($section === $tab) aria-current="page" @endif
                @class(['inline-flex min-h-11 items-center gap-2 rounded-lg px-4 font-semibold', 'bg-violet-700 text-white' => $section === $tab, 'text-violet-800 hover:bg-violet-50' => $section !== $tab])>
                {{ $label }}
                @if ($tab === 'teams' && $pendingJoinCount)
                    <span class="rounded-full bg-amber-100 px-2 text-sm text-amber-950" aria-label="Запросов на вступление: {{ $pendingJoinCount }}">{{ $pendingJoinCount }}</span>
                @endif
            </a>
        @endforeach
    </nav>

    @if ($section === 'games')
        <x-public-games.vk-notifications :participant="$participant" />
    @endif

    @if (session('play_status'))
        <p role="status" class="mt-4 text-sm font-semibold text-slate-700">{{ session('play_status') }}</p>
    @endif

    @if ($section === 'played')
        <section class="mt-6 space-y-4">
            <h2 class="text-2xl font-bold">Сыгранные игры</h2>
            @forelse ($played as $row)
                <article class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4">
                    <div>
                        <h3 class="font-bold">{{ $row->game->name }}</h3>
                        <p class="mt-1 text-sm text-slate-600">{{ $row->game->localStart()->format('d.m.Y H:i') }} · {{ $row->game->venueName() ?: 'Площадка не указана' }} · {{ $row->team_name_at_time }}</p>
                    </div>
                    <a class="rounded-lg border border-violet-200 px-4 py-2 text-sm font-semibold text-violet-800 hover:bg-violet-50" href="{{ route('play.feedback.show', $row) }}">Игра и отзывы</a>
                </article>
            @empty
                <p class="text-slate-600">Здесь появятся игры после подтверждения участия вашей команды.</p>
            @endforelse
            {{ $played->links() }}
        </section>
    @elseif ($section === 'profile')
        <section class="mt-6 max-w-xl rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
            <h2 class="text-2xl font-bold">Персональные данные</h2>
            <p class="mt-2 text-sm text-slate-600">Вход через {{ $participant->provider->label() }}{{ $participant->name ? ' · '.$participant->name : '' }}</p>
            @php
                $phone = RussianPhone::formatted($participant->phone);
            @endphp
            <details class="group mt-5 border-t border-slate-200 pt-4" @if (request()->boolean('edit_phone') || $errors->has('phone')) open @endif>
                <summary class="flex cursor-pointer list-none flex-wrap items-center justify-between gap-3 rounded-lg focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-700 [&::-webkit-details-marker]:hidden">
                    <span>
                        <span class="block text-sm font-semibold">Телефон</span>
                        @if ($phone)
                            <span class="mt-1 block font-medium tabular-nums">{{ $phone }}</span>
                        @else
                            <span class="mt-1 block text-sm text-slate-600">Нужен для записи на игру</span>
                        @endif
                    </span>
                    <span class="inline-flex min-h-11 items-center rounded-lg border border-violet-200 px-4 text-sm font-semibold text-violet-800 hover:bg-violet-50">{{ $phone ? 'Изменить' : 'Добавить телефон' }}</span>
                </summary>
                <form method="POST" action="{{ route('play.profile') }}" class="mt-4 space-y-3">
                    @csrf
                    @if ($returnGame)
                        <input type="hidden" name="game_id" value="{{ $returnGame->id }}">
                    @endif
                    <x-public-games.registration-field name="phone" label="Номер телефона" type="tel" autocomplete="tel" :value="$phone ?? ''" placeholder="+7 900 123-45-67" maxlength="40" />
                    <button type="submit" class="min-h-11 rounded-lg bg-violet-700 px-5 font-semibold text-white hover:bg-violet-800">Сохранить телефон</button>
                </form>
            </details>
            <form method="POST" action="{{ route('play.profile') }}" class="mt-5 space-y-3 border-t border-slate-200 pt-4">
                @csrf
                <input type="hidden" name="marketing" value="0">
                <label class="flex items-start gap-2 text-sm leading-6 text-slate-700">
                    <input type="checkbox" name="marketing" value="1" class="mt-1" @checked(old('marketing', $participant->marketing_consent_at !== null))>
                    Получать новости и предложения в {{ $participant->provider->label() }}
                </label>
                <button type="submit" class="min-h-11 rounded-lg border border-slate-300 px-4 text-sm font-semibold hover:bg-slate-50">Сохранить настройки</button>
            </form>
        </section>
        <x-public-games.notifications :participant="$participant" />
    @elseif ($section === 'teams')
        <section class="mt-6 max-w-xl rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
            <h2 class="text-2xl font-bold">Мои команды</h2>
            @if ($returnGame)
                <a class="inline-flex min-h-11 items-center font-semibold text-violet-800 hover:underline" href="{{ route('games.show', $returnGame) }}">Вернуться к игре {{ $returnGame->name }}</a>
            @endif
            @if ($teams->isNotEmpty())
                <ul class="mt-3 divide-y divide-slate-200">
                    @foreach ($teams as $team)
                        @php
                            $deletion = $team->latestDeletionRequest;
                            $captain = $team->captain_participant_id === $participant->id;
                            $renameError = session('team_rename_error.team') === $team->id ? session('team_rename_error.message') : null;
                        @endphp
                        <li id="my-team-{{ $team->id }}" class="flex scroll-mt-4 flex-wrap items-center justify-between gap-2 py-3 target:bg-violet-50">
                            <div class="min-w-0">
                                <p class="font-semibold wrap-break-word">{{ $team->current_name }}</p>
                                <p class="text-sm text-slate-600">{{ $captain ? 'Капитан' : 'Участник' }}</p>
                                @if ($teamNameCounts[\App\Models\Team::nameKey($team->current_name)] > 1)
                                    <p class="mt-1 text-sm text-slate-600">Команда №{{ $team->id }} · совпадает название</p>
                                @endif
                                @if ($captain && $deletion?->decision === \App\Models\TeamDeletionRequest::DECLINED)
                                    <p class="mt-1 text-sm text-slate-600">Администратор отклонил удаление.</p>
                                @endif
                                @if ($captain)
                                    <details class="mt-1" @if ($renameError) open @endif>
                                        <summary class="w-fit cursor-pointer py-2 text-sm font-semibold text-violet-800 hover:underline"
                                            aria-label="Переименовать команду {{ $team->current_name }}">Переименовать</summary>
                                        <form method="POST" action="{{ route('play.teams.rename', $team) }}" class="mt-2 space-y-3">
                                            @csrf
                                            @method('PATCH')
                                            @if ($returnGame)
                                                <input type="hidden" name="game_id" value="{{ $returnGame->id }}">
                                            @endif
                                            <x-public-games.registration-field name="rename_name" label="Название команды"
                                                :field-id="'rename-team-'.$team->id" :value="$team->current_name" :use-old="$renameError !== null"
                                                :error="$renameError" maxlength="255" />
                                            <div class="flex flex-wrap gap-2">
                                                <button type="submit" class="min-h-11 rounded-lg bg-violet-700 px-4 font-semibold text-white hover:bg-violet-800">Сохранить</button>
                                                <button type="button" class="min-h-11 rounded-lg border border-slate-300 px-4 font-semibold"
                                                    onclick="this.form.reset(); this.closest('details').open = false; this.closest('details').querySelector('summary').focus()">Отмена</button>
                                            </div>
                                        </form>
                                    </details>
                                @endif
                            </div>
                            @if (! $captain)
                                <form method="POST" action="{{ route('play.teams.members.remove', $team) }}">
                                    @csrf
                                    @method('DELETE')
                                    <input type="hidden" name="member_id" value="{{ $participant->id }}">
                                    <button class="min-h-11 rounded-lg px-3 text-sm font-semibold text-red-700 hover:bg-red-50" onclick="return confirm('Выйти из команды?')">Выйти из команды</button>
                                </form>
                            @elseif ($deletion && $deletion->decision === null)
                                <span class="rounded-full bg-amber-50 px-3 py-1 text-sm font-medium text-amber-900">Ожидает подтверждения</span>
                            @else
                                <button type="button" aria-haspopup="dialog" onclick="document.getElementById('delete-team-{{ $team->id }}').showModal()"
                                    aria-label="Удалить команду {{ $team->current_name }}"
                                    class="min-h-11 rounded-lg px-3 text-sm font-semibold text-red-700 hover:bg-red-50 focus-visible:outline-2 focus-visible:outline-red-700">Удалить</button>
                                <dialog id="delete-team-{{ $team->id }}" aria-labelledby="delete-title-{{ $team->id }}"
                                    class="fixed inset-0 m-auto w-[calc(100%-2rem)] max-w-sm rounded-2xl border border-slate-200 bg-white p-5 text-slate-950 shadow-xl backdrop:bg-slate-950/45">
                                    <h3 id="delete-title-{{ $team->id }}" class="text-lg font-bold wrap-break-word">Удалить команду «{{ $team->current_name }}»?</h3>
                                    <p class="mt-2 text-sm text-slate-700">Команда будет удалена из кабинета после подтверждения администратором.</p>
                                    <form method="POST" action="{{ route('play.teams.request-deletion', $team) }}" class="mt-4 flex flex-wrap justify-end gap-2">
                                        @csrf
                                        @if ($returnGame)
                                            <input type="hidden" name="game_id" value="{{ $returnGame->id }}">
                                        @endif
                                        <button type="button" autofocus onclick="this.closest('dialog').close()" class="min-h-11 rounded-lg border border-slate-300 px-4 font-semibold">Отмена</button>
                                        <button type="submit" class="min-h-11 rounded-lg bg-red-700 px-4 font-semibold text-white hover:bg-red-800">Отправить запрос</button>
                                    </form>
                                </dialog>
                            @endif
                            @if ($captain)
                                @include('public-games.team-roster', ['requests' => $joinRequests->get($team->id, collect())])
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
            <details class="group mt-4" @if (request()->query('team_action') === 'create' || $errors->hasAny(['name', 'game_id']) || ($teamSearch !== '' && $matchingTeams->isEmpty())) open @endif>
                <summary class="inline-flex min-h-11 w-fit cursor-pointer list-none items-center gap-2 rounded-lg bg-violet-700 px-4 font-semibold text-white hover:bg-violet-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-700 group-open:bg-violet-50 group-open:text-violet-800 group-open:hover:bg-violet-100 [&::-webkit-details-marker]:hidden">
                    <span aria-hidden="true" class="group-open:hidden">+</span>
                    <span aria-hidden="true" class="hidden group-open:inline">−</span>
                    Создать команду
                </summary>
                <form method="POST" action="{{ route('play.teams.store') }}" class="mt-4 space-y-4">
                    @csrf
                    @if ($returnGame)
                        <input type="hidden" name="game_id" value="{{ $returnGame->id }}">
                        <p class="text-sm text-slate-600">После добавления команды вы сможете записать её на игру «{{ $returnGame->name }}».</p>
                    @endif
                    <x-public-games.registration-field name="name" label="Название команды" :value="$teamSearch" maxlength="255" />
                    <button type="submit" class="min-h-11 rounded-lg bg-violet-700 px-5 font-semibold text-white hover:bg-violet-800">Создать команду</button>
                </form>
            </details>
            @include('public-games.team-access-form')
        </section>
        @if ($accessRequests->isNotEmpty() || $accessRequests->hasPages())
            <section class="mt-6 max-w-xl rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
                <h2 class="text-xl font-bold">Мои запросы в команды</h2>
                <ul class="mt-2 divide-y divide-slate-200">
                    @foreach ($accessRequests as $access)
                        <li class="space-y-1 py-3">
                            <p class="font-semibold wrap-break-word">{{ $access->team_name }}</p>
                            <p class="text-sm text-slate-700">
                                {{ match ($access->kind) {
                                    TeamAccessRequest::CLAIM => 'Капитанство',
                                    TeamAccessRequest::JOIN => 'Вступление',
                                    default => 'Назначение капитаном',
                                } }} · {{ match ($access->decision) {
                                    TeamAccessRequest::APPROVED => 'Одобрено',
                                    TeamAccessRequest::DECLINED => 'Отклонено',
                                    default => $access->team?->archived_at || ($access->team === null && $access->kind !== TeamAccessRequest::CLAIM)
                                        ? 'Команда недоступна' : 'На рассмотрении',
                                } }}
                            </p>
                            @if ($access->decision_note)
                                <p class="text-sm text-slate-700 wrap-anywhere">{{ $access->decision_note }}</p>
                            @endif
                            @if ($access->decision === TeamAccessRequest::APPROVED && $access->game?->isOpenForRegistration() && $teams->contains('id', $access->team_id))
                                <a class="inline-flex min-h-11 items-center font-semibold text-violet-800 hover:underline" href="{{ route('games.show', ['game' => $access->game_id, 'team' => $access->team_id]) }}">Вернуться к игре {{ $access->game->name }}</a>
                            @endif
                        </li>
                    @endforeach
                </ul>
                {{ $accessRequests->links() }}
            </section>
        @endif
    @else
        <section class="mt-6" aria-labelledby="upcoming-games">
            <h2 id="upcoming-games" class="text-2xl font-bold tracking-tight">Ближайшие игры</h2>
            <x-public-games.schedule :games="$games" :active-registrations="$activeRegistrations" />
        </section>

        @if ($history->isNotEmpty())
            <section class="mt-8" aria-labelledby="registration-history">
                <h2 id="registration-history" class="text-2xl font-bold tracking-tight">История заявок</h2>
                <ul class="mt-4 divide-y divide-slate-200 rounded-2xl border border-slate-200 bg-white">
                    @foreach ($history as $registration)
                        <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-4">
                            <div>
                                <a href="{{ route('games.show', $registration->game_id) }}" class="font-semibold text-violet-800 hover:underline">{{ $registration->game->name }}</a>
                                <p class="mt-1 text-sm text-slate-600">{{ $registration->game->localStart()->format('d.m.Y H:i') }} · {{ $registration->team_name }} · Игроков {{ $registration->players_count }}</p>
                            </div>
                            <span class="text-sm text-slate-700">{{ $registration->game->cancelled_at ? 'Игра отменена' : ($registration->cancelled_at ? 'Заявка отменена' : 'Игра уже началась') }}</span>
                        </li>
                    @endforeach
                </ul>
                <div class="mt-4">{{ $history->links() }}</div>
            </section>
        @endif
    @endif
</x-layouts.public-games>
