@if ($this->pendingClaims->isNotEmpty() || $this->pendingClaims->hasPages())
    <section aria-labelledby="team-claim-requests" class="space-y-3 rounded-xl border border-amber-300 p-4 dark:border-amber-800">
        <h2 id="team-claim-requests" class="font-semibold">Запросы на капитанство</h2>
        <flux:error name="claimTeam" />
        <ul class="divide-y divide-zinc-200 dark:divide-zinc-700">
            @foreach ($this->pendingClaims as $claim)
                @php($candidates = $this->claimCandidates($claim->team_name))
                <li wire:key="team-claim-{{ $claim->id }}" class="space-y-3 py-3">
                    <p class="font-semibold wrap-anywhere">{{ $claim->team_name }}</p>
                    <flux:text>
                        <flux:link href="{{ route('admin.client-chat', ['contact' => $claim->participant_id]) }}" wire:navigate>
                            {{ $claim->participant->name ?: 'Участник №'.$claim->participant_id }} · {{ $claim->participant->provider->label() }}
                        </flux:link>
                        @if ($claim->participant->phone) · {{ $claim->participant->phone }} @endif
                    </flux:text>
                    <p class="whitespace-pre-wrap wrap-anywhere text-sm">{{ $claim->explanation }}</p>
                    @if ($candidates->isNotEmpty())
                        <ul class="space-y-1 text-sm">
                            @foreach ($candidates as $team)
                                <li>
                                    Команда №{{ $team->id }} · {{ $team->captain_name ?: 'Капитан в CRM не указан' }}{{ $team->phone ? ' · '.$team->phone : '' }}
                                    @if ($team->games->isNotEmpty())
                                        <span class="block">Последние игры: {{ $team->games->map(fn ($game) => $game->name.' ('.$game->localStart()->format('d.m.Y').')')->join(', ') }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <flux:text>Свободных карточек команды с таким названием больше нет.</flux:text>
                    @endif
                    @if ($candidates->count() > 1)
                        <flux:select wire:model="claimTeams.{{ $claim->id }}" label="Карточка команды">
                            <flux:select.option value="">Выберите команду</flux:select.option>
                            @foreach ($candidates as $team)
                                <flux:select.option value="{{ $team->id }}">{{ $team->current_name }} · №{{ $team->id }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                    <flux:input wire:model="claimNotes.{{ $claim->id }}" label="Причина отклонения (необязательно, видна заявителю)" maxlength="500" />
                    <div class="flex flex-wrap gap-2">
                        <flux:button size="sm" wire:click="reviewClaim({{ $claim->id }}, false)">Отклонить</flux:button>
                        @if ($candidates->isNotEmpty())
                            <flux:button size="sm" variant="primary" wire:click="reviewClaim({{ $claim->id }}, true)">Подтвердить капитана</flux:button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
        {{ $this->pendingClaims->links() }}
    </section>
@endif
