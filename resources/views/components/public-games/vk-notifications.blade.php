@props(['participant'])
@use('App\Models\Participant')
@use('App\Services\ParticipantAuth\Provider')

@if ($participant->provider === Provider::VK
    && in_array($participant->notification_status, [Participant::UNCONFIRMED, Participant::AWAITING_CHANNEL], true)
    && config('services.participant_notifications.vk.group_id')
    && config('services.participant_notifications.vk.group_token')
    && config('services.participant_notifications.vk.callback_secret')
    && ! session('play_vk_link'))
    <section class="my-4 space-y-2 rounded-xl border border-slate-200 bg-white p-3 text-sm"
        data-vk-notifications="{{ route('play.notifications.vk') }}">
        <p data-vk-status role="status">Разрешите ВКонтакте присылать подтверждения и напоминания об играх.</p>
        <div id="vk-game-notifications"></div>
        <a data-vk-fallback href="https://vk.me/club{{ config('services.participant_notifications.vk.group_id') }}"
            target="_blank" rel="noopener noreferrer" class="inline-flex py-2 font-semibold text-violet-800 underline">Открыть диалог ВКонтакте</a>
    </section>
    <script>
        (() => {
            const section = document.currentScript.previousElementSibling;
            const url = section.dataset.vkNotifications;
            const status = section.querySelector('[data-vk-status]');
            const fallback = section.querySelector('[data-vk-fallback]');
            const widget = section.querySelector('#vk-game-notifications');
            const connected = () => {
                status.textContent = 'Уведомления ВКонтакте включены.';
                fallback.classList.add('hidden');
                widget.hidden = true;
            };
            const request = async (method) => {
                const response = await fetch(url, {
                    method,
                    headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': @js(csrf_token())},
                    cache: 'no-store',
                });
                return response.ok ? response.json() : null;
            };
            request('POST').then((data) => {
                if (data?.connected) return connected();
                if (!data?.key) return;
                const render = () => {
                    window.VK?.Widgets?.AllowMessagesFromCommunity(widget.id, {key: data.key}, data.group);
                };
                if (window.VK?.Widgets?.AllowMessagesFromCommunity) {
                    render();
                } else {
                    const script = document.createElement('script');
                    script.src = 'https://vk.com/js/api/openapi.js?169';
                    script.onload = render;
                    document.head.append(script);
                }
                let remaining = 20;
                const poll = async () => {
                    const current = await request('GET').catch(() => null);
                    if (current?.connected) {
                        connected();
                    } else if (--remaining > 0) {
                        setTimeout(poll, 8000);
                    }
                };
                setTimeout(poll, 4000);
            }).catch(() => {});
        })();
    </script>
@endif
