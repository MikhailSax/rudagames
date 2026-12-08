<x-layouts.public-games :title="$row->game->name">
    <div class="mx-auto max-w-2xl space-y-6">
        <a href="{{ route('play.account', ['section' => 'played']) }}" class="text-sm font-semibold text-violet-800 hover:underline">← Сыгранные игры</a>
        <header class="space-y-2">
            <h1 class="text-3xl font-black sm:text-4xl">{{ $row->game->name }}</h1>
            <p class="text-slate-600">{{ $row->game->localStart()->format('d.m.Y H:i') }} · {{ $row->game->venueName() ?: 'Площадка не указана' }} · {{ $row->team_name_at_time }}</p>
        </header>
        @if (session('play_status'))
            <p role="status" class="rounded-lg bg-violet-50 p-3 text-violet-900">{{ session('play_status') }}</p>
        @endif
        <x-public-games.notification-connection />
        @if ($telegramLink = session('play_telegram_feedback_link'))
            <p class="rounded-lg bg-violet-50 p-3 text-sm text-violet-900">
                <a class="font-semibold underline" href="{{ $telegramLink }}" target="_blank" rel="noopener noreferrer">Откройте бота в Telegram</a> и нажмите «Запустить». Затем обновите эту страницу.
            </p>
        @endif
        <section class="rounded-2xl border border-slate-200 bg-white p-5">
            <h2 class="text-xl font-bold">{{ $feedback ? 'Ваш отзыв' : 'Оставить отзыв' }}</h2>
            <form method="POST" action="{{ route('play.feedback.store', $row) }}" class="mt-4 space-y-4">
                @csrf
                <div>
                    <label class="block text-sm font-semibold" for="rating">Оценка от 1 до 5</label>
                    <select id="rating" name="rating" @required($problem === null) class="mt-1 rounded-lg border border-slate-300 px-3 py-2">
                        <option value="">Выберите оценку</option>
                        @foreach (range(1, 5) as $rating)
                            <option value="{{ $rating }}" @selected((string) old('rating', $draft['rating'] ?? $feedback?->rating) === (string) $rating)>{{ $rating }}</option>
                        @endforeach
                    </select>
                    @error('rating') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label class="block text-sm font-semibold" for="comment">Что понравилось или что стоит изменить? (по желанию)</label>
                    <textarea id="comment" name="comment" maxlength="2000" rows="4" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">{{ old('comment', array_key_exists('comment', $draft) ? $draft['comment'] : $feedback?->comment) }}</textarea>
                    @error('comment') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
                </div>
                @if ($problem)
                    <p class="text-sm text-slate-700">Разрешите личные сообщения, чтобы организатор мог ответить на отзыв. {{ $problem }}.</p>
                @endif
                <button class="min-h-11 rounded-lg bg-violet-700 px-4 font-semibold text-white hover:bg-violet-800" type="submit">
                    {{ $problem ? 'Подключить сообщения' : ($feedback ? 'Сохранить изменения' : 'Отправить отзыв') }}
                </button>
            </form>
        </section>
        @if ($reviews !== null)
            <section class="space-y-3">
                <h2 class="text-xl font-bold">Отзывы команды</h2>
                @forelse ($reviews as $review)
                    <article class="rounded-xl border border-slate-200 bg-white p-4">
                        <p class="font-semibold">{{ $review->participant->name ?: 'Игрок' }} · {{ $review->rating }} из 5</p>
                        @if (filled($review->comment))
                            <p class="mt-2 wrap-break-word whitespace-pre-wrap text-slate-700">{{ $review->comment }}</p>
                        @endif
                    </article>
                @empty
                    <p class="text-slate-600">Отзывов пока нет.</p>
                @endforelse
                {{ $reviews->links() }}
            </section>
        @endif
    </div>
</x-layouts.public-games>
