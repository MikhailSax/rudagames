<x-layouts::app title="Обратная связь">
    <div class="space-y-5">
        <flux:heading size="xl">Обратная связь</flux:heading>
        @isset($entry)
            <flux:link :href="route('admin.feedback.index')" wire:navigate>← Все отзывы</flux:link>
            <flux:card class="max-w-3xl space-y-4">
                <div>
                    <flux:heading size="lg">{{ $entry->game->name }} · {{ $entry->team->current_name }}</flux:heading>
                    <flux:text>{{ $entry->game->localStart()->format('d.m.Y H:i') }} · {{ $entry->participant->name ?: 'Игрок' }}</flux:text>
                </div>
                <div class="flex flex-wrap gap-2">
                    <flux:badge>{{ $entry->rating }} из 5</flux:badge>
                    <flux:badge color="green">Обработано</flux:badge>
                </div>
                @if (filled($entry->comment))
                    <p class="wrap-break-word whitespace-pre-wrap">{{ $entry->comment }}</p>
                @endif
                @if ($problem)
                    <flux:text>{{ $problem }}</flux:text>
                @endif
                <flux:button :href="route('admin.client-chat', ['contact' => $entry->participant_id])" wire:navigate>Написать автору</flux:button>
            </flux:card>
        @else
            <div class="divide-y divide-zinc-200 rounded-xl border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                @forelse ($entries as $review)
                    <a href="{{ route('admin.feedback.show', $review) }}" class="flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-zinc-100 dark:hover:bg-zinc-800">
                        <div>
                            <flux:heading>{{ $review->game->name }} · {{ $review->team->current_name }}</flux:heading>
                            <flux:text>{{ $review->game->localStart()->format('d.m.Y H:i') }} · {{ $review->participant->name ?: 'Игрок' }} · {{ $review->rating }} из 5</flux:text>
                        </div>
                        <flux:badge :color="$review->processed_at ? 'green' : 'amber'">
                            {{ $review->processed_at ? 'Обработано' : ($review->edited ? 'Изменён' : 'Новый') }}
                        </flux:badge>
                    </a>
                @empty
                    <flux:text class="p-4">Отзывов пока нет.</flux:text>
                @endforelse
            </div>
            {{ $entries->links() }}
        @endisset
    </div>
</x-layouts::app>
