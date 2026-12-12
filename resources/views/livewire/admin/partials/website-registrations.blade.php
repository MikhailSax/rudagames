@use('App\Models\GameRegistration')
@use('App\Models\ClientMessage')
@use('App\Models\RegistrationDelivery')
@use('App\Services\ClientCommunications\ClientOutbox')
@use('App\Support\RussianPhone')

<flux:card class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <flux:heading size="md">Заявки с сайта ({{ $this->websiteRegistrations->count() }})</flux:heading>
        <flux:text>Игроков в действующих заявках: {{ $this->websitePlayersCount }}</flux:text>
    </div>

    <flux:error name="websiteRegistration" />

    @if ($this->websiteRegistrations->isEmpty())
        <flux:text variant="subtle">Заявок с сайта пока нет.</flux:text>
    @else
        <flux:table container:class="min-w-0 max-w-full [&>ui-table-scroll-area]:relative [&>ui-table-scroll-area]:block">
            <flux:table.columns>
                <flux:table.column>Команда</flux:table.column>
                <flux:table.column>Игроков</flux:table.column>
                <flux:table.column>Контакт при записи</flux:table.column>
                <flux:table.column>Текущий капитан команды</flux:table.column>
                <flux:table.column>Вход и доставка</flux:table.column>
                <flux:table.column>Время записи</flux:table.column>
                <flux:table.column>Комментарий</flux:table.column>
                <flux:table.column><span class="sr-only">Действия</span></flux:table.column>
            </flux:table.columns>
            <flux:table.rows>
                @foreach ($this->websiteRegistrations as $registration)
                    <flux:table.row wire:key="website-registration-{{ $registration->id }}">
                        <flux:table.cell>
                            @if ($registration->team_id)
                                <flux:link :href="route('admin.teams', ['team' => $registration->team_id])" wire:navigate>{{ $registration->team_name }}</flux:link>
                            @else
                                {{ $registration->team_name }}
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>{{ $registration->players_count }}</flux:table.cell>
                        <flux:table.cell>
                            {{ $registration->captain_name ?: 'Не указан' }}
                            @if ($phone = RussianPhone::international($registration->captain_phone))
                                <a class="block hover:underline" href="tel:{{ $phone }}">{{ $phone }}</a>
                            @else
                                <flux:text size="sm">{{ $registration->captain_phone ?: 'Телефон не указан' }}</flux:text>
                            @endif
                        </flux:table.cell>
                        <flux:table.cell>
                            @include('livewire.admin.partials.registration-current-captain', ['team' => $registration->team])
                        </flux:table.cell>
                        <flux:table.cell>
                            @if ($registration->participant)
                                <flux:link :href="route('admin.client-chat', ['contact' => $registration->participant_id])" wire:navigate>{{ $registration->participant->provider->label() }} · заявитель</flux:link>
                            @else
                                <flux:text size="sm">Аккаунт заявителя удалён</flux:text>
                            @endif
                            <flux:text size="sm" variant="subtle">
                                @if ($registration->cancelled_at)
                                    Заявка отменена
                                @elseif ($game->cancelled_at)
                                    Игра отменена
                                @elseif ($registration->participant)
                                    {{ $registration->participant->notificationLabel() }}
                                @endif
                            </flux:text>
                            @if ($registration->cancelled_at === null)
                                @foreach ($registration->messageRecipients() as $recipient)
                                    @if ($reason = app(ClientOutbox::class)->problem($recipient, ClientMessage::GAME_NOTICE))
                                        <flux:text size="sm">{{ $recipient->name ?: 'Игрок №'.$recipient->id }} · {{ $reason }}</flux:text>
                                    @endif
                                @endforeach
                                @if ($registration->team?->captainParticipant === null)
                                    <flux:text size="sm">У капитана нет подключённого аккаунта.</flux:text>
                                @endif
                            @endif
                            @foreach ($registration->deliveries as $delivery)
                                <flux:text size="sm" variant="subtle">
                                    {{ $delivery->type === RegistrationDelivery::CONFIRMATION ? 'Подтверждение' : 'Напоминание · '.str($delivery->event_key)->afterLast(':') }}
                                    · {{ $delivery->statusLabel() }}
                                    · {{ ($delivery->recipient ?? $registration->participant)?->name ?: 'Участник №'.($delivery->recipient_id ?? $registration->participant_id) }}
                                    @if ($delivery->last_error && in_array($delivery->status, ['unknown', 'failed', 'pending'], true))
                                        <span class="block">{{ $delivery->last_error }}</span>
                                    @endif
                                </flux:text>
                            @endforeach
                        </flux:table.cell>
                        <flux:table.cell>{{ $registration->created_at?->copy()->setTimezone(config('games.timezone'))->format('d.m.Y H:i') }}</flux:table.cell>
                        <flux:table.cell>
                            <p class="min-w-32 max-w-xs whitespace-pre-wrap wrap-anywhere">{{ $registration->comment ?? '—' }}</p>
                        </flux:table.cell>
                        <flux:table.cell>
                            <div class="flex justify-end gap-2">
                                <flux:button size="sm" variant="ghost" wire:click="editWebsiteRegistration({{ $registration->id }})">Число игроков</flux:button>
                                @if ($registration->cancelled_at && $game->isOpenForRegistration())
                                    <flux:button size="sm" variant="ghost" wire:click="setWebsiteRegistrationCancelled({{ $registration->id }}, false)">Восстановить</flux:button>
                                @elseif (! $registration->cancelled_at && ! $game->cancelled_at)
                                    <flux:button size="sm" variant="ghost" wire:click="setWebsiteRegistrationCancelled({{ $registration->id }}, true)"
                                        wire:confirm="Отменить заявку команды «{{ $registration->team_name }}»?">Отменить</flux:button>
                                @endif
                            </div>
                        </flux:table.cell>
                    </flux:table.row>
                @endforeach
            </flux:table.rows>
        </flux:table>
    @endif
</flux:card>

<flux:modal name="edit-website-registration" class="w-full max-w-md">
    <form wire:submit="saveWebsiteRegistration" class="space-y-4">
        <flux:heading size="lg">Количество игроков</flux:heading>
        <flux:input wire:model="websiteRegistrationPlayers" label="Число игроков, включая капитана" type="number" min="1" :max="GameRegistration::MAX_PLAYERS" step="1" required />
        <flux:button type="submit" variant="primary">Сохранить</flux:button>
    </form>
</flux:modal>
