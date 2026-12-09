<x-layouts::app title="Обратная связь">
    <div class="space-y-5">
        <flux:heading size="xl">Обратная связь</flux:heading>
        @isset($entry)
            <flux:link :href="route('admin.feedback.index', $filters)" wire:navigate>← К списку отзывов</flux:link>
            <flux:card class="max-w-3xl space-y-4">
                <div>
                    <flux:heading size="lg">{{ $entry->game->name }} · {{ $entry->team->current_name }}</flux:heading>
                    <flux:text>{{ $entry->game->localStart()->format('d.m.Y H:i') }} · {{ $entry->participant->name ?: 'Игрок' }}</flux:text>
                </div>
                <div class="flex flex-wrap gap-2">
                    <flux:badge>{{ $entry->rating }} из 5</flux:badge>
                    <flux:badge color="green">Прочитано</flux:badge>
                    @if ($entry->needs_reply)
                        <flux:badge color="amber">Нужен ответ</flux:badge>
                    @endif
                </div>
                @if (filled($entry->comment))
                    <p class="wrap-break-word whitespace-pre-wrap">{{ $entry->comment }}</p>
                @endif
                @if ($problem)
                    <flux:text>{{ $problem }}</flux:text>
                @endif
                <div class="flex flex-wrap gap-2">
                    <flux:button :href="route('admin.client-chat', ['contact' => $entry->participant_id])" wire:navigate>Открыть чат с автором</flux:button>
                    <form method="POST" action="{{ route('admin.feedback.update', ['feedback' => $entry] + $filters) }}">
                        @csrf
                        @method('PATCH')
                        <input type="hidden" name="needs_reply" value="{{ $entry->needs_reply ? 0 : 1 }}">
                        <flux:button type="submit">{{ $entry->needs_reply ? 'Снять отметку «Нужен ответ»' : 'Отметить «Нужен ответ»' }}</flux:button>
                    </form>
                </div>
            </flux:card>
        @else
            <form method="GET" action="{{ route('admin.feedback.index') }}" class="flex flex-wrap items-end gap-3">
                <flux:select name="game_id" label="Игра" class="min-w-0 max-w-full sm:max-w-xs">
                    <option value="">Все игры</option>
                    @foreach ($games as $game)
                        <option value="{{ $game->id }}" @selected(($filters['game_id'] ?? null) === $game->id)>{{ $game->name }} · {{ $game->localStart()->format('d.m.Y H:i') }}</option>
                    @endforeach
                </flux:select>
                <flux:select name="rating" label="Оценка">
                    <option value="">Любая</option>
                    @for ($rating = 1; $rating <= 5; $rating++)
                        <option value="{{ $rating }}" @selected(($filters['rating'] ?? null) === $rating)>{{ $rating }} из 5</option>
                    @endfor
                </flux:select>
                <flux:select name="needs_reply" label="Нужен ответ">
                    <option value="">Все</option>
                    <option value="1" @selected(($filters['needs_reply'] ?? null) === 1)>Да</option>
                    <option value="0" @selected(($filters['needs_reply'] ?? null) === 0)>Нет</option>
                </flux:select>
                <flux:button type="submit" variant="primary">Применить</flux:button>
                @if ($filters)
                    <flux:button :href="route('admin.feedback.index')" wire:navigate>Сбросить</flux:button>
                @endif
            </form>
            <div class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                @forelse ($entries as $review)
                    <a href="{{ route('admin.feedback.show', ['feedback' => $review] + $filters) }}" class="flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-zinc-100 dark:hover:bg-zinc-800">
                        <div>
                            <flux:heading>{{ $review->game->name }} · {{ $review->team->current_name }}</flux:heading>
                            <flux:text>{{ $review->game->localStart()->format('d.m.Y H:i') }} · {{ $review->participant->name ?: 'Игрок' }} · {{ $review->rating }} из 5</flux:text>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <flux:badge :color="$review->processed_at ? 'green' : 'amber'">
                                {{ $review->processed_at ? 'Прочитано' : ($review->edited ? 'Изменён' : 'Новый') }}
                            </flux:badge>
                            @if ($review->needs_reply)
                                <flux:badge color="amber">Нужен ответ</flux:badge>
                            @endif
                        </div>
                    </a>
                @empty
                    <flux:text class="p-4">{{ $filters ? 'По выбранным фильтрам отзывов нет.' : 'Отзывов пока нет.' }}</flux:text>
                @endforelse
            </div>
            {{ $entries->links() }}
        @endisset
    </div>
</x-layouts::app>
