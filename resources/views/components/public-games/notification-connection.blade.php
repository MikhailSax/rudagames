@if (session('play_notification_status'))
    <p role="status" class="mb-5 rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm text-slate-800">{{ session('play_notification_status') }}</p>
@endif

@if ($telegramLink = session('play_telegram_link'))
    <section aria-label="Подключение в Telegram" class="mb-5 rounded-xl border border-violet-200 bg-violet-50 px-4 py-4 text-sm text-slate-800">
        <p><a class="font-semibold text-violet-800 underline" href="{{ $telegramLink }}" target="_blank" rel="noopener noreferrer">Откройте Telegram и нажмите «Запустить»</a>. Затем обновите страницу.</p>
    </section>
@endif

@if ($vkLink = session('play_vk_link'))
    <section aria-label="Подключение ВКонтакте" class="mb-5 space-y-3 rounded-xl border border-violet-200 bg-violet-50 px-4 py-4 text-sm text-slate-800">
        <p>Откройте <a class="font-semibold text-violet-800 underline" href="{{ $vkLink['url'] }}" target="_blank" rel="noopener noreferrer">диалог с организатором</a> и отправьте этот код. Затем обновите страницу.</p>
        <input aria-label="Одноразовый код для ВКонтакте" readonly value="{{ $vkLink['code'] }}" class="w-full max-w-sm rounded border border-slate-300 bg-white px-2 py-1 font-mono">
    </section>
@endif
