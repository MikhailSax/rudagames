@props(['gameId' => null, 'section' => null])

<dialog id="game-notification-choice" open aria-labelledby="game-notification-title" aria-describedby="game-notification-description"
    class="fixed inset-0 z-30 m-auto max-h-[calc(100%-2rem)] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-2xl border border-slate-200 bg-white p-5 text-slate-950 shadow-xl backdrop:bg-slate-950/60 sm:p-7">
    <h2 id="game-notification-title" class="text-2xl font-bold tracking-tight">Получать сообщения об играх?</h2>
    <p id="game-notification-description" class="mt-3 text-sm leading-6 text-slate-700">
        Пришлём подтверждение записи и напомним об игре в мессенджере, через который вы вошли.
    </p>
    <form method="POST" action="{{ route('play.notifications.onboarding') }}" class="mt-5 space-y-5">
        @csrf
        @if ($gameId)
            <input type="hidden" name="game_id" value="{{ $gameId }}">
        @endif
        @if ($section)
            <input type="hidden" name="section" value="{{ $section }}">
        @endif
        <input type="hidden" name="marketing" value="0">
        <label class="flex items-start gap-2 text-sm leading-6 text-slate-800">
            <input type="checkbox" name="marketing" value="1" class="mt-1 size-4 accent-violet-700" @checked(old('marketing', true))>
            Присылать анонсы следующих игр
        </label>
        <div class="flex flex-wrap gap-2">
            <button type="submit" name="decision" value="allow" class="min-h-11 rounded-lg bg-violet-700 px-4 font-semibold text-white hover:bg-violet-800">Разрешить сообщения</button>
            <button type="submit" name="decision" value="decline" autofocus class="min-h-11 rounded-lg border border-slate-300 px-4 font-semibold text-slate-800 hover:bg-slate-50">Нет, спасибо</button>
        </div>
    </form>
</dialog>
<script>
    (() => {
        const dialog = document.getElementById('game-notification-choice');
        if (typeof dialog.showModal !== 'function') return;

        dialog.removeAttribute('open');
        dialog.showModal();
        dialog.addEventListener('cancel', (event) => {
            event.preventDefault();
            const decline = dialog.querySelector('button[value="decline"]');
            decline.form.requestSubmit(decline);
        });
    })();
</script>
