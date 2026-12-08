<flux:select wire:model="venue_id" label="Площадка" :required="$venueRequired">
    <flux:select.option value="">{{ $venueRequired ? 'Выберите площадку' : ($venueFallback ?? 'Площадка уточняется') }}</flux:select.option>
    @foreach ($this->venues as $venueOption)
        <flux:select.option :value="$venueOption->id">
            {{ $venueOption->name }}{{ $venueOption->address ? ' · '.$venueOption->address : '' }}
        </flux:select.option>
    @endforeach
</flux:select>
