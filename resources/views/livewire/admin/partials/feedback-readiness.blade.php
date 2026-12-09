@php
    $readiness = $this->readiness;
@endphp

<flux:card class="min-w-0 space-y-4">
    <flux:heading size="lg">История и отзывы</flux:heading>
    <div class="grid gap-3 text-sm sm:grid-cols-2">
        <div>
            <p class="font-medium">Начало игры</p>
            <flux:text>{{ $game->localStart()->format('d.m.Y H:i:s') }} · {{ config('games.timezone') }}</flux:text>
            @if ($game->cancelled_at)
                <flux:badge color="red">Игра отменена</flux:badge>
            @endif
        </div>
        <div>
            <p class="font-medium">История и отзывы доступны с</p>
            <flux:text>{{ config('games.feedback_starts_at') ?: 'Дата включения не указана' }}</flux:text>
        </div>
        <div>
            <p class="font-medium">Итоговый отчёт</p>
            <flux:text>{{ $game->report_ready_at ? 'Подтверждён '.$game->report_ready_at->copy()->setTimezone(config('games.timezone'))->format('d.m.Y H:i') : 'Отчёт ещё не подтверждён' }}</flux:text>
            @if (! $game->isUpcoming() && ! $game->cancelled_at)
                <flux:link href="#attendance-report">{{ $game->report_ready_at ? 'Открыть отчёт' : 'Перейти к подтверждению' }}</flux:link>
            @endif
        </div>
        @if ($error = $readiness['history_problem'])
            <div>
                <p class="font-medium">Доступ в кабинет</p>
                <flux:text>{{ $error }}</flux:text>
            </div>
        @endif
    </div>

    @if ($this->readinessScenarios->isNotEmpty())
        <flux:select wire:change="selectReadinessScenario($event.target.value)" label="Послеигровой сценарий" class="max-w-sm">
            @foreach ($this->readinessScenarios as $scenario)
                <option value="{{ $scenario->id }}" @selected($readiness['scenario_id'] === $scenario->id)>{{ $scenario->name }}{{ $scenario->enabled ? '' : ' · выключен' }}</option>
            @endforeach
        </flux:select>
    @endif
    @if ($readiness['due'])
        <flux:text>Отправка по сценарию с {{ $readiness['due']->copy()->setTimezone(config('games.timezone'))->format('d.m.Y H:i') }}.</flux:text>
    @endif
    @if ($readiness['queue_problem'])
        <flux:text>{{ $readiness['queue_problem'] }}</flux:text>
    @endif

    @forelse ($readiness['teams'] as $teamReadiness)
        @php
            $row = $teamReadiness['row'];
        @endphp
        <section wire:key="feedback-readiness-{{ $row->id }}" class="space-y-2 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div class="min-w-0">
                    <flux:heading class="wrap-anywhere">{{ $row->team_name_at_time }} · {{ $row->players_count }} чел.</flux:heading>
                    <flux:text>Видят игру в кабинете: {{ $teamReadiness['history_count'] }}</flux:text>
                    @if ($teamReadiness['history_problem'] && $teamReadiness['history_problem'] !== $readiness['history_problem'])
                        <flux:text>{{ $teamReadiness['history_problem'] }}</flux:text>
                    @endif
                    <flux:text>Можно поставить в очередь: {{ $teamReadiness['queue_count'] }}</flux:text>
                    @if ($teamReadiness['queue_reason'] && $teamReadiness['queue_reason'] !== $readiness['queue_problem'])
                        <flux:text>{{ $teamReadiness['queue_reason'] }}</flux:text>
                    @endif
                    @if ($teamReadiness['automatic_problem'])
                        <flux:text>Автоматическая отправка пропущена. {{ $teamReadiness['automatic_problem'] }}</flux:text>
                    @endif
                    @foreach ($teamReadiness['delivery'] as $status => $count)
                        <flux:badge>{{ $status }} · {{ $count }}</flux:badge>
                    @endforeach
                </div>
                <flux:button size="sm" wire:click="toggleReadinessDetails({{ $row->id }})" :aria-expanded="$readinessRowId === $row->id ? 'true' : 'false'">
                    {{ $readinessRowId === $row->id ? 'Скрыть участников' : 'Проверить участников' }}
                </flux:button>
            </div>
            @if ($readinessRowId === $row->id)
                @forelse ($teamReadiness['details'] as $detail)
                    @php
                        $account = $detail['participant'];
                    @endphp
                    <div wire:key="readiness-{{ $row->id }}-{{ $account->id }}" class="border-t border-zinc-200 pt-2 dark:border-zinc-700">
                        <flux:link :href="route('admin.client-chat', ['contact' => $account->id])" wire:navigate>{{ $account->name ?: 'Без имени' }} · {{ $account->provider->label() }} · №{{ $account->id }}</flux:link>
                        <flux:text>{{ $detail['history'] }}</flux:text>
                        <flux:text>{{ $detail['readiness'] }}</flux:text>
                        @if ($message = $detail['message'])
                            <flux:badge>{{ $message->statusLabel() }}{{ $message->sent_at ? ' · '.$message->sent_at->copy()->setTimezone(config('games.timezone'))->format('d.m.Y H:i') : '' }}</flux:badge>
                        @endif
                    </div>
                @empty
                    <flux:text>Аккаунты этой команды не найдены.</flux:text>
                @endforelse
            @endif
        </section>
    @empty
        @if ($game->report_ready_at)
            <flux:text>В отчёте нет подтверждённых команд.</flux:text>
        @endif
    @endforelse
</flux:card>
