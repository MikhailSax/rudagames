<flux:card id="attendance-report" class="scroll-mt-4 space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <flux:heading size="lg">Итоговый отчёт и сообщения после игры</flux:heading>
            <flux:text>{{ $game->report_ready_at ? 'Отчёт подтверждён '.$game->report_ready_at->copy()->setTimezone(config('games.timezone'))->format('d.m.Y H:i') : 'Итоговый отчёт ещё не подтверждён.' }}</flux:text>
        </div>
        <flux:button size="sm" class="h-auto! min-h-8 max-w-full py-1.5 whitespace-normal!" wire:click="confirmAttendance"
            wire:confirm="Подтвердить численность команд из списка участников игры? Ноль игроков означает неявку.">
            {{ $game->report_ready_at ? 'Подтвердить обновлённый отчёт' : 'Подтвердить отчёт' }}
        </flux:button>
    </div>
    @if ($attendanceStatus)
        <p role="status" class="text-sm">{{ $attendanceStatus }}</p>
    @endif
    @if ($game->report_ready_at)
        <div class="space-y-2">
            @foreach ($this->reportRows as $row)
                <div wire:key="report-team-{{ $row->id }}" class="grid items-center gap-2 rounded-lg border border-zinc-200 p-3 sm:grid-cols-2 dark:border-zinc-700">
                    <div class="min-w-0">
                        <p class="font-semibold wrap-break-word">{{ $row->team_name_at_time }} · {{ $row->players_count }} чел.</p>
                        @if ($row->players_count === 0)
                            <flux:text>Подтверждённая неявка</flux:text>
                        @elseif (! $row->websiteRegistration && ! $row->team?->captainParticipant)
                            <flux:text>Нужно сопоставить с заявкой, если она есть.</flux:text>
                        @endif
                    </div>
                    <flux:select wire:change="matchReportRow({{ $row->id }}, $event.target.value)" aria-label="Заявка на игру для команды {{ $row->team_name_at_time }}">
                        <flux:select.option value="">Без сопоставленной заявки</flux:select.option>
                        @foreach ($this->websiteRegistrations->whereNull('cancelled_at') as $registration)
                            <option value="{{ $registration->id }}" @selected($row->website_registration_id === $registration->id)>{{ $registration->team_name }} · {{ $registration->captain_name }}</option>
                        @endforeach
                    </flux:select>
                </div>
            @endforeach
            @if ($this->reportRows->isEmpty())
                <flux:text>В отчёте нет данных о численности команд.</flux:text>
            @endif
            @error('report_match') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror
        </div>
        @if ($this->reportRows->contains(fn ($row) => $row->players_count > 0))
            <div class="flex flex-wrap gap-2">
                @foreach ($this->afterGameScenarios as $scenario)
                    <flux:button size="sm" class="h-auto! min-h-8 max-w-full py-1.5 whitespace-normal! wrap-anywhere"
                        wire:click="queueAfterGame({{ $scenario->id }})" wire:confirm="Поставить пропущенные сообщения по этому сценарию в очередь?">
                        Отправить пропущенное · {{ $scenario->name }}
                    </flux:button>
                @endforeach
            </div>
        @endif
    @endif
</flux:card>
