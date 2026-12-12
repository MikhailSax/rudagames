<dialog id="registration-connection" aria-labelledby="registration-connection-title"
    class="m-auto w-[calc(100%-2rem)] max-w-lg space-y-4 rounded-2xl bg-white p-6 text-slate-900 shadow-xl backdrop:bg-slate-900/50">
    <h2 id="registration-connection-title" class="text-xl font-bold">Подключить сообщения о моей игре</h2>
    <p class="text-sm leading-6">В личку придут подтверждение записи, напоминания, изменения времени или площадки и сообщение об отмене игры.</p>
    <label class="flex items-start gap-2 text-sm">
        <input type="checkbox" data-marketing class="mt-1 size-4 accent-violet-700" @checked($connection['marketing'])>
        <span>Хочу получать анонсы новых игр и специальные предложения</span>
    </label>
    <input type="hidden" name="marketing" disabled>
    @if (! $connection['ready'])
        @if ($link = $connection['link'])
            @if ($participant->provider === \App\Services\ParticipantAuth\Provider::VK)
                <div id="vk-registration-permission"></div>
                <p class="text-sm leading-6">Можно также <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" class="font-semibold text-violet-800 underline">открыть диалог ВКонтакте</a>
                    и отправить код <code class="select-all break-all">{{ $link['code'] }}</code>.</p>
                @if (config('services.participant_notifications.vk.group_token'))
                    <script src="https://vk.com/js/api/openapi.js?169" async
                        onload="window.VK?.Widgets?.AllowMessagesFromCommunity('vk-registration-permission', {key: @js($link['code'])}, @js((string) config('services.participant_notifications.vk.group_id')))"></script>
                @endif
            @else
                <a href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center rounded-lg border border-violet-200 px-3 text-sm font-semibold text-violet-800">Открыть Telegram</a>
                <p class="text-sm">Откройте Telegram с аккаунта, которым вы вошли на сайт. Нажмите «Запустить» и вернитесь в это окно — запись завершится автоматически.</p>
            @endif
            <p data-channel-status role="status" class="text-sm text-slate-600">Ждём подтверждения из мессенджера.</p>
        @else
            <p data-channel-status role="status" class="text-sm text-slate-600">Подключение пока недоступно. Закройте окно и попробуйте снова.</p>
        @endif
    @endif
    <div class="flex flex-wrap gap-2">
        @if ($connection['ready'])
            <button type="button" data-confirm class="min-h-11 rounded-lg bg-violet-700 px-4 text-sm font-semibold text-white">Включить сообщения и записать команду</button>
        @endif
        <button type="button" data-close class="min-h-11 rounded-lg border border-slate-300 px-4 text-sm font-semibold">Закрыть</button>
    </div>
</dialog>
<script>
    (() => {
        const dialog = document.getElementById('registration-connection');
        const form = dialog.closest('form');
        const marketing = dialog.querySelector('[name="marketing"]');
        let checking = false;
        let submitting = false;

        const submit = () => {
            if (!dialog.open || submitting || !form.reportValidity()) return;
            submitting = true;
            marketing.disabled = false;
            marketing.value = dialog.querySelector('[data-marketing]').checked ? '1' : '0';
            form.requestSubmit();
        };
        const poll = async () => {
            if (!dialog.open || checking || submitting || document.hidden) return;
            checking = true;
            try {
                const response = await fetch(@js(route('games.registrations.channel', $game)), {
                    headers: {'Accept': 'application/json'}, cache: 'no-store',
                });
                if (!response.ok || !dialog.open) return;
                const status = await response.json();
                if (!status.open) {
                    dialog.querySelector('[data-channel-status]').textContent = 'Запись на эту игру закрыта.';
                    pause();
                } else if (status.connected) {
                    submit();
                }
            } catch {
                // The next check also covers temporary connection loss.
            } finally {
                checking = false;
            }
        };
        let timer;
        const pause = () => {
            clearInterval(timer);
            window.removeEventListener('focus', poll);
            document.removeEventListener('visibilitychange', poll);
        };
        dialog.querySelector('[data-close]').addEventListener('click', () => dialog.close());
        dialog.querySelector('[data-confirm]')?.addEventListener('click', submit);
        dialog.addEventListener('close', pause, {once: true});
        window.addEventListener('pagehide', () => dialog.close(), {once: true});
        dialog.showModal();
        if (@js(! $connection['ready'])) {
            timer = setInterval(poll, 4000);
            window.addEventListener('focus', poll);
            document.addEventListener('visibilitychange', poll);
            poll();
        }
    })();
</script>
