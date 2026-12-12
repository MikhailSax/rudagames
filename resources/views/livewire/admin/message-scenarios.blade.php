<div class="space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">Автоматические сообщения</flux:heading>
        <flux:button variant="primary" wire:click="create">Создать сценарий</flux:button>
    </div>

    @if ($editing)
        <flux:card>
            <form wire:submit="save" class="space-y-4">
                @php($standardReminder = $this->scenarios->firstWhere('id', $scenarioId)?->isStandardReminder())
                <flux:input wire:model="name" label="Название сценария" maxlength="255" />
                <div class="grid gap-3 sm:grid-cols-2">
                    <flux:select wire:model.live="event" label="Событие">
                        @foreach (\App\Models\MessageScenario::EVENTS as $value => $label)
                            @if ($scenarioId === null || ! $this->scenarios->firstWhere('id', $scenarioId)?->default_key || $event === $value)
                                <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                            @endif
                        @endforeach
                    </flux:select>
                    @if ($standardReminder)
                        <flux:text>{{ $this->scenarios->firstWhere('id', $scenarioId)->default_key === 'reminder' ? 'Накануне в 19:00' : 'В день игры в 12:00' }} · Улан-Удэ</flux:text>
                    @else
                    <flux:select wire:model.live="timing" label="Время отправки">
                        @if ($event !== 'reminder')
                            <flux:select.option value="immediate">{{ $event === 'after_game' ? 'После подтверждения отчёта' : 'Сразу после записи' }}</flux:select.option>
                        @endif
                        @if ($event !== 'confirmation')
                            <flux:select.option value="minutes">{{ $event === 'reminder' ? 'За указанное число минут до начала' : 'Через указанное число минут после начала' }}</flux:select.option>
                            <flux:select.option value="calendar">В заданный час календарного дня</flux:select.option>
                        @endif
                    </flux:select>
                    @endif
                </div>
                <flux:text>{{ $event === 'after_game' ? 'Аудитория · участники команд из итогового отчёта с подключёнными сообщениями' : 'Аудитория · заявитель и капитан записанной команды' }}</flux:text>
                @if (! $standardReminder && $timing === 'minutes')
                    <flux:input wire:model="offset" type="number" min="1" max="43200" label="Число минут" />
                @elseif (! $standardReminder && $timing === 'calendar')
                    <div class="grid gap-3 sm:grid-cols-2">
                        <flux:input wire:model="offset" type="number" min="0" max="30" :label="$event === 'reminder' ? 'Дней до игры (0 — день игры)' : 'Дней после игры (0 — день игры)'" />
                        <flux:input wire:model="localTime" type="time" label="Местное время игры" />
                    </div>
                @endif
                <flux:textarea wire:model="template" label="Текст сообщения" rows="5" maxlength="2500" />
                <flux:text>Подстановки: {{ implode(' · ', array_map(fn ($name) => '{'.$name.'}', $this->allowedPlaceholders)) }}</flux:text>
                <flux:checkbox wire:model="enabled" label="Включён" />
                <div class="flex gap-2">
                    <flux:button type="submit" variant="primary">Сохранить</flux:button>
                    <flux:button wire:click="$set('editing', false)">Отмена</flux:button>
                </div>
            </form>
        </flux:card>
    @endif

    <div class="divide-y divide-zinc-200 rounded-xl border border-zinc-300 dark:divide-zinc-700 dark:border-zinc-700">
        @foreach ($this->scenarios as $scenario)
            <div wire:key="scenario-{{ $scenario->id }}" class="flex flex-wrap items-center justify-between gap-3 p-4">
                <div>
                    <flux:heading>{{ $scenario->name }}</flux:heading>
                    <flux:text>{{ \App\Models\MessageScenario::EVENTS[$scenario->event] }} · {{ $scenario->enabled ? 'Включён' : 'Выключен' }}</flux:text>
                </div>
                <div class="flex gap-2">
                    <flux:button size="sm" wire:click="edit({{ $scenario->id }})">Редактировать</flux:button>
                    <flux:button size="sm" wire:click="toggle({{ $scenario->id }})">{{ $scenario->enabled ? 'Выключить' : 'Включить' }}</flux:button>
                </div>
            </div>
        @endforeach
    </div>
</div>
