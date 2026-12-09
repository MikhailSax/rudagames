@use('App\Support\RussianPhone')

@if ($captain = $team?->archived_at === null ? $team?->captainParticipant : null)
    <flux:link :href="route('admin.client-chat', ['contact' => $captain->id])" wire:navigate>{{ $captain->name ?: 'Участник №'.$captain->id }} · {{ $captain->provider->label() }}</flux:link>
    @if ($phone = RussianPhone::international($captain->phone))
        <a class="block hover:underline" href="tel:{{ $phone }}">{{ $phone }}</a>
    @else
        <flux:text size="sm">Телефон не указан</flux:text>
    @endif
@else
    <flux:text>Не указан</flux:text>
@endif
