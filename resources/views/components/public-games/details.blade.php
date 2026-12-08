@props(['game'])

@php($start = $game->localStart()->locale('ru'))

<dl class="w-full space-y-2 text-sm leading-6 wrap-break-word text-slate-700 sm:text-base">
    <div>
        <dt class="sr-only">Дата и время</dt>
        <dd>
            <time datetime="{{ $start->toIso8601String() }}" class="font-semibold text-violet-800">
                {{ $start->isoFormat('D MMMM, dddd') }} · {{ $start->format('H:i') }}
            </time>
        </dd>
    </div>
    <div>
        <dt class="sr-only">Площадка</dt>
        <dd>
            {{ $game->venueName() ?? 'Площадка уточняется' }}
            @if ($game->venueRecord?->address)
                <span class="block text-slate-600">{{ $game->venueRecord->address }}</span>
            @endif
        </dd>
    </div>
    <div>
        <dt class="sr-only">Стоимость участия</dt>
        <dd>
            @if ($game->cost === null)
                Стоимость уточняется
            @elseif ((float) $game->cost === 0.0)
                Бесплатно
            @else
                {{ number_format((float) $game->cost, str_ends_with($game->cost, '.00') ? 0 : 2, ',', ' ') }} ₽ с человека
            @endif
        </dd>
    </div>
</dl>
