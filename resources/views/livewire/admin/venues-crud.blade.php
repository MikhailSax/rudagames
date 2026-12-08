<div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">Площадки</flux:heading>
        <flux:button wire:click="openForm" variant="primary" icon="plus">Добавить площадку</flux:button>
    </div>

    <flux:error name="delete" />

    <flux:table>
        <flux:table.columns>
            <flux:table.column>Название</flux:table.column>
            <flux:table.column>Адрес</flux:table.column>
            <flux:table.column>Игры</flux:table.column>
            <flux:table.column><span class="sr-only">Действия</span></flux:table.column>
        </flux:table.columns>

        <flux:table.rows>
            @forelse ($this->venues as $venue)
                <flux:table.row wire:key="venue-{{ $venue->id }}">
                    <flux:table.cell>{{ $venue->name }}</flux:table.cell>
                    <flux:table.cell>{{ $venue->address ?? '—' }}</flux:table.cell>
                    <flux:table.cell>{{ $venue->games_count }}</flux:table.cell>
                    <flux:table.cell>
                        <div class="flex justify-end gap-2">
                            <flux:button size="sm" variant="ghost" wire:click="openForm({{ $venue->id }})">Изменить</flux:button>
                            <flux:button size="sm" variant="ghost" wire:click="delete({{ $venue->id }})" wire:confirm="Удалить площадку «{{ $venue->name }}»?">
                                Удалить
                            </flux:button>
                        </div>
                    </flux:table.cell>
                </flux:table.row>
            @empty
                <flux:table.row>
                    <flux:table.cell colspan="4">Площадок пока нет.</flux:table.cell>
                </flux:table.row>
            @endforelse
        </flux:table.rows>
    </flux:table>

    <flux:modal name="venue-form" class="w-full max-w-lg">
        <form wire:submit="save" class="space-y-4">
            <flux:heading size="lg">{{ $editingId ? 'Изменить площадку' : 'Добавить площадку' }}</flux:heading>
            <flux:input wire:model="name" label="Название" maxlength="255" required />
            <flux:input wire:model="address" label="Адрес" maxlength="255" />
            <div class="flex justify-end">
                <flux:button type="submit" variant="primary">Сохранить</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
