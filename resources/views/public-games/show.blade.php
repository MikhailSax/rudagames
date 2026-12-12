@use('App\Models\GameRegistration')
@use('App\Models\Participant')
@use('App\Models\RegistrationDelivery')
@use('App\Support\RussianPhone')

<x-layouts.public-games :title="$game->name">
    <a href="{{ route('home') }}" class="inline-flex min-h-11 items-center rounded font-semibold text-violet-800 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-700">
        <span aria-hidden="true" class="mr-2">←</span> К расписанию
    </a>

    <article class="mt-4 max-w-2xl space-y-5 rounded-2xl border border-slate-200 bg-white p-6 sm:p-9">
        <h1 class="text-3xl font-black tracking-tight wrap-break-word sm:text-4xl">{{ $game->name }}</h1>

        <x-public-games.details :game="$game" />

        <div class="border-t border-slate-200 pt-4">
            @if (session('play_status'))
                <p role="status" class="mb-4 text-sm text-slate-700">{{ session('play_status') }}</p>
            @endif
            @foreach ($registrations as $registration)
                @if ($registration->cancelled_at && $game->isOpenForRegistration())
                    @if ($registration->participant_id === $participant->id)
                        <p class="mb-3 text-sm text-slate-600">Заявка отменена.</p>
                    @endif
                    @continue
                @endif
                @php($canManage = $registration->canManage($participant))
                <section class="mb-5">
                    <h2 class="text-xl font-bold {{ $game->cancelled_at || $registration->cancelled_at ? 'text-slate-900' : 'text-emerald-800' }}">
                        {{ $game->cancelled_at ? 'Игра отменена' : ($registration->cancelled_at ? 'Заявка отменена' : 'Команда записана') }}
                    </h2>
                    <dl class="mt-3 space-y-2 text-sm leading-6 text-slate-700 sm:text-base">
                        <div class="flex flex-wrap gap-x-2">
                            <dt>Команда</dt><dd class="min-w-0 font-semibold wrap-break-word text-slate-900">{{ $registration->team_name }}</dd>
                        </div>
                        <div class="flex flex-wrap gap-x-2">
                            <dt>Игроков</dt><dd class="font-semibold text-slate-900">{{ $registration->players_count }}</dd>
                        </div>
                        <div class="flex flex-wrap gap-x-2">
                            <dt>Вход через</dt><dd class="font-semibold text-slate-900">{{ $participant->provider->label() }}</dd>
                        </div>
                    </dl>
                    @if ($canManage && ! $registration->cancelled_at && $game->isOpenForRegistration())
                        <form method="POST" action="{{ route('games.registrations.update', $game) }}" class="mt-4 flex flex-wrap items-end gap-3">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="registration_id" value="{{ $registration->id }}">
                            <div class="w-40">
                                <x-public-games.registration-field name="players_count" label="Число игроков" type="number" min="1" :max="GameRegistration::MAX_PLAYERS" :value="$registration->players_count" :field-id="'players-'.$registration->id" :use-old="(int) old('registration_id') === $registration->id" />
                            </div>
                            <button name="action" value="players" class="min-h-11 rounded-lg border border-violet-200 px-4 font-semibold text-violet-800">Сохранить</button>
                            <button name="action" value="cancel" formnovalidate class="min-h-11 rounded-lg px-4 font-semibold text-red-700" onclick="return confirm('Отменить запись на эту игру?')">Отменить заявку</button>
                        </form>
                        <form method="POST" action="{{ route('games.registrations.update', $game) }}" class="mt-4 space-y-2">
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="registration_id" value="{{ $registration->id }}">
                            <input type="hidden" name="action" value="comment">
                            <x-public-games.registration-comment :value="$registration->comment" :field-id="'comment-'.$registration->id" :use-old="(int) old('registration_id') === $registration->id" />
                            <button type="submit" class="min-h-11 rounded-lg border border-violet-200 px-4 font-semibold text-violet-800">Сохранить комментарий</button>
                        </form>
                    @elseif ($canManage && $registration->comment !== null)
                        <dl class="mt-4 text-sm">
                            <dt class="font-semibold text-slate-800">Комментарий для организатора</dt>
                            <dd class="whitespace-pre-wrap wrap-anywhere text-slate-700">{{ $registration->comment }}</dd>
                        </dl>
                    @endif
                    @if ($participant->notification_status === Participant::ENABLED && $game->isOpenForRegistration() && $registration->cancelled_at === null)
                        @foreach ($registration->deliveries->where('registration_revision', $registration->revision)->where('status', '!=', 'skipped') as $delivery)
                            @continue(($delivery->recipient_id ?? $registration->participant_id) !== $participant->id)
                            <p class="mt-2 text-sm text-slate-700">{{ $delivery->scenario?->name ?? ($delivery->type === RegistrationDelivery::CONFIRMATION ? 'Подтверждение' : 'Напоминание') }} · {{ $delivery->statusLabel() }}</p>
                        @endforeach
                    @endif
                </section>
            @endforeach
            @if ($registrations->whereNull('cancelled_at')->isNotEmpty())
                @if ($game->isOpenForRegistration())
                    <x-public-games.notifications :participant="$participant" :game-id="$game->id" />
                @endif
                <form method="POST" action="{{ route('games.contact', $game) }}" class="my-3">
                    @csrf
                    <button class="min-h-11 rounded-lg border border-violet-200 px-4 font-semibold text-violet-800">Написать организатору</button>
                </form>
            @endif
            @if (! config('games.registration_enabled') || ! $game->isOpenForRegistration())
                @if ($registrations->isEmpty())
                    <p class="font-semibold text-slate-900">{{ $game->cancelled_at ? 'Игра отменена. Запись закрыта.' : 'Запись закрыта.' }}</p>
                @endif
            @elseif ($participant)
                @if ($canRegister && ($teams->isNotEmpty() || $registrations->whereNull('cancelled_at')->isEmpty()))
                    <h2 class="mb-4 text-xl font-bold">Записать команду</h2>
                    @if ($teams->isNotEmpty())
                    <form method="POST" action="{{ route('games.registrations.store', $game->id) }}" class="space-y-4" id="team-registration-form">
                        @csrf
                        <div>
                            <label for="team-id" class="mb-1.5 block text-sm font-semibold">Команда</label>
                            <select id="team-id" name="team_id" required class="min-h-11 w-full rounded-lg border border-slate-300 bg-white px-3">
                                <option value="">Выберите команду</option>
                                @foreach ($teams as $team)
                                    <option value="{{ $team->id }}" @selected(old('team_id', request()->integer('team', $draft['team_id'] ?? ($teams->count() === 1 ? $team->id : 0))) == $team->id)>{{ $team->current_name }}</option>
                                @endforeach
                            </select>
                            @error('team_id') <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
                        </div>
                        <x-public-games.registration-field name="players_count" label="Число игроков" type="number" inputmode="numeric" min="1" :max="GameRegistration::MAX_PLAYERS" step="1" :value="$draft['players_count'] ?? ''" :use-old="! old('registration_id')" />
                        <x-public-games.registration-field name="captain_name" label="Ваше имя" :value="$draft['captain_name'] ?? $participant->name" autocomplete="name" maxlength="255" />
                        @if ($phone = RussianPhone::formatted($participant->phone))
                            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-slate-50 px-3 py-2">
                                <div>
                                    <p class="text-sm font-semibold text-slate-800">Ваш телефон для связи</p>
                                    <p class="font-medium tabular-nums">{{ $phone }}</p>
                                </div>
                                <a href="{{ route('play.account', ['section' => 'profile', 'game' => $game->id, 'edit_phone' => 1]) }}"
                                    class="inline-flex min-h-11 items-center px-2 text-sm font-semibold text-violet-800 hover:underline">Изменить телефон</a>
                            </div>
                        @else
                            <div>
                                <x-public-games.registration-field name="captain_phone" label="Ваш телефон для связи" type="tel" :value="RussianPhone::formatted($draft['captain_phone'] ?? null)" autocomplete="tel" placeholder="+7 900 123-45-67" maxlength="40" />
                                <p class="mt-1 text-sm text-slate-600">Номер сохранится в личном кабинете после записи.</p>
                            </div>
                        @endif

                        <x-public-games.registration-comment :value="$draft['comment'] ?? null" :use-old="! old('registration_id')" />
                        <p class="text-sm leading-6 text-slate-600">Организатор увидит название команды, число игроков, ваши имя и телефон, а также комментарий. Запись появится в кабинете участников команды.</p>
                        @if ($policy = config('games.privacy_url'))
                            <a href="{{ $policy }}" class="text-sm font-semibold text-violet-800 underline">Политика обработки данных</a>
                        @endif
                        <button type="submit" class="min-h-11 rounded-lg bg-violet-700 px-5 text-sm font-semibold text-white hover:bg-violet-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-violet-700">Записать команду</button>
                        @php($connection = session('registration_connection'))
                        @if (($connection['game'] ?? null) === $game->id && ($connection['participant'] ?? null) === $participant->id)
                            @include('public-games.registration-connection')
                        @endif
                    </form>
                    @endif
                @elseif ($errors->has('team_id'))
                    <p role="alert" class="text-sm text-red-700">{{ $errors->first('team_id') }}</p>
                @endif
                <div class="mt-4 flex flex-wrap gap-3">
                    @foreach (['create' => 'Создать команду', 'search' => 'Найти команду'] as $action => $label)
                        <a href="{{ route('play.account', ['section' => 'teams', 'game' => $game->id, 'team_action' => $action]) }}"
                            class="inline-flex min-h-11 items-center rounded-lg border border-violet-200 px-4 font-semibold text-violet-800 hover:bg-violet-50">{{ $label }}</a>
                    @endforeach
                </div>
            @else
                <h2 class="mb-3 text-xl font-bold">Войдите, чтобы записать команду</h2>
                <x-public-games.social-login :game="$game" />
            @endif
        </div>
    </article>
</x-layouts.public-games>
