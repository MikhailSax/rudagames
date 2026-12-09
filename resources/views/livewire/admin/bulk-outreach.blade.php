<div class="space-y-6">
    <flux:heading size="xl">Рассылка</flux:heading>

    @if ($queuedCount !== null)
        <flux:callout variant="success" icon="check-circle">
            <flux:callout.heading>В очереди: {{ $queuedCount }}</flux:callout.heading>
            <flux:callout.text>Результат отправки появится в диалоге каждого капитана.</flux:callout.text>
            <x-slot name="actions"><flux:button wire:click="resetOutreach">Новая рассылка</flux:button></x-slot>
        </flux:callout>
    @else
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <flux:select wire:model.live="lifecycleFilter" label="Стадия жизненного цикла">
                <flux:select.option value="">Все стадии</flux:select.option>
                @foreach (['новая', 'развивающаяся', 'постоянная', 'ядро сообщества'] as $stage)
                    <flux:select.option value="{{ $stage }}">{{ mb_ucfirst($stage) }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="activityFilter" label="Активность">
                <flux:select.option value="">Все статусы</flux:select.option>
                @foreach (['активная', 'остывающая', 'спящая', 'потерянная'] as $activity)
                    <flux:select.option value="{{ $activity }}">{{ mb_ucfirst($activity) }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="favoriteProductFilter" label="Любимый продукт">
                <flux:select.option value="">Любой</flux:select.option>
                @foreach ($this->products as $product)
                    <flux:select.option value="{{ $product->id }}">{{ $product->name }}</flux:select.option>
                @endforeach
            </flux:select>
            <flux:select wire:model.live="channel" label="Канал отправки">
                <flux:select.option value="">ВКонтакте и Telegram</flux:select.option>
                <flux:select.option value="vk">ВКонтакте</flux:select.option>
                <flux:select.option value="telegram">Telegram</flux:select.option>
            </flux:select>
        </div>

        <flux:card class="space-y-4">
            <div class="flex flex-wrap items-center gap-3">
                <flux:button size="sm" wire:click="selectAll">Выбрать весь сегмент</flux:button>
                <flux:button size="sm" wire:click="clearSelection">Снять выбор</flux:button>
                <flux:text>Отмечено {{ count($selected) }} из {{ $this->segmentTeams->total() }} команд · Доступно для отправки в мессенджеры {{ $this->selectedCount }}</flux:text>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm">
                    <thead class="border-b border-zinc-300 dark:border-zinc-700"><tr>
                        <th class="p-2"><span class="sr-only">Выбор</span></th><th class="p-2">Команда</th>
                        <th class="p-2">Капитан</th><th class="p-2">Телефон</th>
                        <th class="p-2">Канал</th><th class="p-2">Доступность в мессенджере</th>
                    </tr></thead>
                    <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                        @forelse ($this->segmentTeams as $team)
                            @php($reason = $this->reason($team))
                            @php($phone = $this->phoneFor($team))
                            @php($isSelected = array_key_exists($team->id, $selected))
                            <tr wire:key="campaign-team-{{ $team->id }}">
                                <td class="p-2"><input type="checkbox" aria-label="Выбрать {{ $team->current_name }}" wire:click="toggle({{ $team->id }})" @checked($isSelected) @disabled(! $isSelected && $phone === null && $reason !== null)></td>
                                <td class="p-2 font-semibold">{{ $team->current_name }}</td>
                                <td class="p-2">{{ $team->captainParticipant?->name ?? $team->captain_name ?? '—' }}</td>
                                <td class="p-2 whitespace-nowrap">{{ $phone ?? '—' }}</td>
                                <td class="p-2">{{ $team->captainParticipant?->provider->label() ?? '—' }}</td>
                                <td class="p-2">{{ $reason ?? 'Доступен' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-3">В этом сегменте нет команд.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            {{ $this->segmentTeams->links() }}
        </flux:card>
    @endif

    <div wire:key="outreach-phones-{{ sha1($this->selectedPhoneList) }}">
        @include('livewire.admin.partials.copy-game-phones', [
            'phones' => $this->selectedPhoneList,
            'showWhenEmpty' => true,
        ])
    </div>

    @if ($queuedCount === null)
        <form wire:submit="send" class="space-y-3">
            <flux:textarea wire:model="messageText" label="Текст сообщения" description="Подстановка {team} вставляет название команды." rows="4" maxlength="3000" />
            @error('selected') <flux:text class="text-red-600">{{ $message }}</flux:text> @enderror
            <flux:button type="submit" variant="primary" :disabled="$this->selectedCount === 0"
                wire:confirm="Поставить в очередь {{ $this->selectedCount }} сообщений?">Отправить выбранным · {{ $this->selectedCount }}</flux:button>
        </form>
    @endif
</div>
