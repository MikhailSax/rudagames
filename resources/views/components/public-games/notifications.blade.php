@props(['participant', 'gameId' => null])
@use('App\Models\Participant')
@use('App\Services\ParticipantAuth\Provider')

<div class="mt-4 space-y-3 text-sm text-slate-700">
    <p>{{ $participant->notificationLabel() }} · {{ $participant->provider->label() }}</p>
    <p>Подтверждения записи, напоминания и сообщения после участия в играх.</p>
    <form method="POST" action="{{ route('play.notifications') }}" class="flex flex-wrap gap-2">
        @csrf
        @if ($gameId)
            <input type="hidden" name="game_id" value="{{ $gameId }}">
        @endif
        @if ($participant->notification_status === Participant::ENABLED)
            <button type="submit" name="action" value="disable" class="min-h-11 rounded-lg border border-slate-300 px-3 font-semibold hover:bg-slate-50">Выключить уведомления</button>
        @elseif ($participant->notification_status === Participant::AWAITING_CHANNEL)
            <button type="submit" name="action" value="connect" class="min-h-11 rounded-lg border border-slate-300 px-3 font-semibold hover:bg-slate-50">Подключить мессенджер</button>
            <button type="submit" name="action" value="disable" class="min-h-11 rounded-lg px-3 font-semibold text-violet-800 hover:underline">Отменить подключение</button>
        @else
            @php($openChat = $participant->provider === Provider::VK || $participant->notification_status === Participant::REVOKED)
            <button type="submit" name="action" value="{{ $openChat ? 'connect' : 'enable' }}" class="min-h-11 rounded-lg border border-slate-300 px-3 font-semibold hover:bg-slate-50">Подключить уведомления</button>
            @if ($openChat && $participant->messenger_id !== null)
                <button type="submit" name="action" value="enable" class="min-h-11 rounded-lg px-3 font-semibold text-violet-800 hover:underline">Я уже разрешил сообщения</button>
            @endif
        @endif
    </form>
</div>
