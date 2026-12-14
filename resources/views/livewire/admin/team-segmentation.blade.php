<div class="mx-auto flex max-w-5xl flex-col gap-5">
    <flux:heading size="xl">Сегментация команд</flux:heading>

    @if ($notice)
        <p role="status" class="rounded-lg bg-green-50 p-3 text-green-900 dark:bg-green-950 dark:text-green-200">{{ $notice }}</p>
    @endif

    @if ($version === 0)
        <p class="rounded-lg bg-amber-50 p-3 text-amber-950 dark:bg-amber-950 dark:text-amber-100">
            Первое применение обновит правила учёта участия. Сверьте исторические участия и проверьте предпросмотр перед сохранением.
        </p>
    @endif

    <div class="grid gap-4 lg:grid-cols-2">
        <flux:card class="space-y-4">
            <flux:heading size="lg">Жизненный цикл</flux:heading>
            <flux:text>Учитываются завершённые игры с фактическим участием.</flux:text>
            @foreach (\App\Livewire\Admin\TeamSegmentation::LIFECYCLE_FIELDS as $field => $label)
                <flux:input wire:model.live.debounce.300ms="thresholds.{{ $field }}" :label="$label" type="number" min="1" step="1" />
            @endforeach
            @if ($lifecycle)
                <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 text-sm">
                    <dt>Новая</dt><dd>0–{{ $lifecycle[0] - 1 }}</dd>
                    <dt>Развивающаяся</dt><dd>{{ $lifecycle[0] }}–{{ $lifecycle[1] - 1 }}</dd>
                    <dt>Постоянная</dt><dd>{{ $lifecycle[1] }}–{{ $lifecycle[2] - 1 }}</dd>
                    <dt>Ядро сообщества</dt><dd>{{ $lifecycle[2] }} и более</dd>
                </dl>
            @endif
        </flux:card>

        <flux:card class="space-y-4">
            <flux:heading size="lg">Активность</flux:heading>
            <flux:text>Будущая действующая запись сразу делает команду активной. Без игр и будущей записи активность не определена.</flux:text>
            @foreach (\App\Livewire\Admin\TeamSegmentation::ACTIVITY_FIELDS as $field => $label)
                <flux:input wire:model.live.debounce.300ms="thresholds.{{ $field }}" :label="$label" type="number" min="1" step="1" />
            @endforeach
            @if ($activity)
                <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 text-sm">
                    <dt>Активная</dt><dd>До {{ $activity[0] }} включительно</dd>
                    <dt>Остывающая</dt><dd>Более {{ $activity[0] }}, до {{ $activity[1] }} включительно</dd>
                    <dt>Спящая</dt><dd>Более {{ $activity[1] }}, до {{ $activity[2] }} включительно</dd>
                    <dt>Потерянная</dt><dd>Более {{ $activity[2] }}</dd>
                </dl>
            @endif
        </flux:card>
    </div>

    <div class="flex flex-wrap gap-2">
        <flux:button wire:click="calculatePreview" wire:loading.attr="disabled">Предпросмотр</flux:button>
        <flux:button wire:click="cancel" wire:loading.attr="disabled" variant="ghost">Отменить</flux:button>
        <flux:button wire:click="restoreDefaults" wire:loading.attr="disabled" variant="ghost">Вернуть исходные значения</flux:button>
    </div>

    @if ($preview !== null)
        <flux:card class="space-y-4">
            <flux:heading size="lg">Предпросмотр</flux:heading>
            <flux:text>Неархивных команд, у которых изменится хотя бы один сегмент — {{ $preview['changed'] }}.</flux:text>
            <div class="grid gap-5 lg:grid-cols-2">
                @foreach (['lifecycle_stage' => 'Жизненный цикл', 'activity_status' => 'Активность'] as $field => $title)
                    <flux:table>
                        <flux:table.columns>
                            <flux:table.column>{{ $title }}</flux:table.column>
                            <flux:table.column>Сейчас</flux:table.column>
                            <flux:table.column>После</flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($preview['before'][$field] as $segment => $count)
                                <flux:table.row wire:key="{{ $field }}-{{ $loop->index }}">
                                    <flux:table.cell>{{ $segment === '' ? 'Не определено' : mb_ucfirst($segment) }}</flux:table.cell>
                                    <flux:table.cell>{{ $count }}</flux:table.cell>
                                    <flux:table.cell>{{ $preview['after'][$field][$segment] }}</flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                @endforeach
            </div>
            <flux:text>Пересчёт охватит и архивные команды. Маркетинговые команды при следующем запуске будут использовать новые статусы.</flux:text>
            <flux:button wire:click="save" wire:loading.attr="disabled" wire:confirm="Сохранить правила и пересчитать сегменты всех команд?" variant="primary">
                Сохранить и пересчитать
            </flux:button>
        </flux:card>
    @endif

    <flux:error name="version" />
    <flux:error name="preview" />
    <flux:error name="save" />
</div>
