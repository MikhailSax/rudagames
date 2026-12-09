<div class="flex min-w-0 flex-col gap-6">
    <flux:heading size="xl">Обмен данными с rudagames.com</flux:heading>

    @if ($review = $this->review)
        @php
            $applied = $review['applied'];
            $labels = [
                'read' => 'Прочитано', 'new' => 'Новые', 'different' => 'Расхождения',
                'created' => 'Создано', 'updated' => 'Исправлено', 'matched' => 'Совпало',
                'unselected' => 'Не выбрано', 'error' => 'Ошибки',
            ];
            $fields = $applied ? ['read', 'created', 'updated', 'matched', 'unselected', 'error'] : ['read', 'new', 'different', 'matched', 'error'];
            $selectedCount = count(array_filter($selected));
        @endphp

        <flux:card class="space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <flux:heading size="lg">{{ $applied ? 'Результаты импорта' : 'Предпросмотр импорта' }}</flux:heading>
                <flux:button wire:click="resetImport">Загрузить другой файл</flux:button>
            </div>
            <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                @foreach ($fields as $field)
                    <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                        <dt>{{ $labels[$field] }}</dt>
                        <dd class="text-xl font-semibold">{{ $review['stats'][$field] }}</dd>
                    </div>
                @endforeach
            </dl>

            <form wire:submit="apply" class="space-y-4">
                <flux:error name="apply" />
                @if (! $applied)
                    <div class="flex flex-wrap gap-2">
                        <flux:button wire:click="selectNew" :disabled="! $review['stats']['new']">Выбрать новые</flux:button>
                        <flux:button type="submit" variant="primary" :disabled="! $selectedCount" wire:loading.attr="disabled" wire:target="apply">
                            Применить выбранные ({{ $selectedCount }})
                        </flux:button>
                    </div>
                @endif
                @if ($review['stats']['matched'] > 0)
                    <flux:button wire:click="$toggle('showMatched')" :aria-expanded="$showMatched ? 'true' : 'false'">
                        {{ $showMatched ? 'Скрыть совпавшие' : 'Показать совпавшие' }} ({{ $review['stats']['matched'] }})
                    </flux:button>
                @endif
                <div class="max-w-full overflow-x-auto">
                    <table class="w-full text-start text-sm">
                        <thead>
                            <tr class="text-left">
                                <th scope="col" class="px-2 py-2">Строка</th>
                                <th scope="col" class="px-2 py-2">Игра и команда</th>
                                <th scope="col" class="px-2 py-2">Результат сверки</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($review['rows'] as $row)
                                @continue(! $showMatched && $row['status'] === 'matched')
                                @php($applicable = ! $applied && in_array($row['status'], ['new', 'different'], true))
                                <tr wire:key="import-row-{{ $row['row'] }}" class="border-t border-zinc-200 align-top dark:border-zinc-700">
                                    <td class="whitespace-nowrap px-2 py-3">
                                        @if ($applicable)
                                            <input type="checkbox" class="me-1" aria-label="Выбрать строку {{ $row['row'] }}" wire:model.live="selected.{{ $row['row'] }}">
                                        @endif
                                        {{ $row['row'] }}
                                    </td>
                                    <td class="min-w-36 px-2 py-3 wrap-anywhere">
                                        @if ($row['game_id'] ?? null)
                                            <flux:link :href="route('admin.games.show', $row['game_id'])">{{ $row['game'] }}</flux:link>
                                        @else
                                            <span class="font-semibold">{{ $row['game'] ?: 'Без названия' }}</span>
                                        @endif
                                        @isset($row['played_at']) <div>{{ $row['played_at'] }}</div> @endisset
                                        <div>{{ $row['team'] }}</div>
                                    </td>
                                    <td class="min-w-40 px-2 py-3 wrap-anywhere">
                                        @if ($row['status'] === 'error')
                                            <p class="text-red-700 dark:text-red-400">{{ $row['reason'] }}</p>
                                            @isset($row['column'])
                                                <p>{{ $row['column'] }}{{ isset($row['value']) ? ' · '.($row['value'] === '' ? '(пусто)' : '«'.$row['value'].'»') : '' }}</p>
                                            @endisset
                                            @isset($row['current'])
                                                <p>Текущее участие: {{ $row['current']['before'] ? $row['current']['before']['players'].' чел., '.$row['current']['before']['revenue'].' ₽' : 'по этой дате и команде отсутствует' }}</p>
                                            @endisset
                                        @else
                                            <div class="font-medium">{{ $labels[$row['status']] }}</div>
                                            @if ($row['before'] && $row['status'] !== 'matched')
                                                <div>{{ $row['before']['players'] }} → {{ $row['players'] }} игроков</div>
                                                <div>{{ $row['before']['revenue'] }} → {{ $row['revenue'] }} ₽</div>
                                            @else
                                                <div>{{ $row['players'] }} чел. · {{ $row['revenue'] }} ₽</div>
                                            @endif
                                            @if ($applicable && $row['confirm_attendance'])
                                                <label class="mt-2 block font-medium text-amber-800 dark:text-amber-300">
                                                    <input type="checkbox" wire:model="confirmed.{{ $row['row'] }}">
                                                    Подтверждаю явку в итоговом отчёте
                                                    ({{ $row['before']['players'] ?? 'нет участия' }} → {{ $row['players'] }} чел.)
                                                    @if (($row['before']['players'] ?? null) === 0 || $row['players'] === 0)
                                                        ({{ $row['players'] === 0 ? 'неявка' : 'вместо неявки' }})
                                                    @endif
                                                </label>
                                            @endif
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </form>
        </flux:card>
    @else
        <flux:card>
            @if ($batch)
                <flux:text class="mb-4">Сверка недоступна или срок её хранения истёк. Загрузите файл заново.</flux:text>
            @endif
            <form wire:submit="preview" class="space-y-4">
                <flux:input wire:model="file" type="file" label="Отчёт по мероприятиям"
                    description="XLS или XLSX до 10 МБ. Укажите местное время для каждой даты игры." accept=".xls,.xlsx" />
                <flux:button type="submit" variant="primary" wire:loading.attr="disabled" wire:target="file,preview">
                    Проверить файл
                </flux:button>
            </form>
        </flux:card>
    @endif
</div>
