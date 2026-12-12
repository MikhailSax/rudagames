<?php

namespace App\Http\Controllers;

use App\Models\Game;
use App\Models\Participant;
use App\Services\ClientCommunications\ClientInbox;
use App\Services\ParticipantAuth\Provider;
use App\Services\RegistrationNotifications\Messenger;
use App\Services\RegistrationNotifications\NotificationChannel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class ParticipantNotificationController
{
    public function vkWidget(Request $request, NotificationChannel $channel, Messenger $messenger): JsonResponse
    {
        $participant = $request->user('participant');
        abort_unless($participant instanceof Participant && $participant->provider === Provider::VK, 403);
        abort_unless($messenger->configured(Provider::VK) && config('services.participant_notifications.vk.callback_secret'), 503);

        $result = DB::transaction(function () use ($participant, $channel, $request): array {
            $locked = Participant::query()->lockForUpdate()->findOrFail($participant->id);
            if ($locked->notification_status === Participant::ENABLED && $locked->hasAvailableMessengerChat()) {
                return ['connected' => true];
            }

            if ($request->isMethod('GET') || ! in_array($locked->notification_status, [Participant::UNCONFIRMED, Participant::AWAITING_CHANNEL], true)) {
                return ['connected' => false];
            }

            $link = $channel->connect($locked);

            return ['connected' => false, 'key' => $link['code'] ?? null, 'group' => (string) config('services.participant_notifications.vk.group_id')];
        }, attempts: 3);

        return response()->json($result)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, NotificationChannel $channel): RedirectResponse
    {
        $participant = $request->user('participant');
        if (! $participant instanceof Participant) {
            return redirect()->route('play.login');
        }

        $data = $request->validate([
            'action' => 'required|in:connect,enable,disable',
            'game_id' => 'nullable|integer',
        ]);
        $gameId = $data['game_id'] ?? null;
        $target = $gameId !== null && Game::query()->whereKey($gameId)->exists()
            ? redirect()->route('games.show', $gameId)
            : redirect()->route('play.account', ['section' => 'profile']);

        if ($data['action'] === 'connect') {
            return $this->connectionResponse($target, $participant->provider, $channel->connect($participant));
        }

        if ($data['action'] === 'enable' && ! $participant->hasAvailableMessengerChat()) {
            return $target->with('play_notification_status', 'Сначала подключите личный диалог с организатором.');
        }

        DB::transaction(function () use ($participant, $channel, $data): void {
            $locked = Participant::query()->lockForUpdate()->findOrFail($participant->id);
            $channel->setConsent($locked, $data['action'] === 'enable');
        }, attempts: 3);

        return $target;
    }

    public function onboarding(Request $request, NotificationChannel $channel): RedirectResponse
    {
        $participant = $request->user('participant');
        if (! $participant instanceof Participant) {
            return redirect()->route('play.login');
        }

        $data = $request->validate([
            'decision' => 'required|in:allow,decline',
            'marketing' => 'sometimes|boolean',
            'game_id' => 'nullable|integer',
        ]);
        $section = $request->input('section');
        if ($section !== null && (! is_string($section) || ! isset(PublicGameController::ACCOUNT_SECTIONS[$section]))) {
            $section = 'games';
        }
        $gameId = isset($data['game_id']) ? Game::query()->whereKey($data['game_id'])->value('id') : null;
        $target = $section === null && $gameId !== null
            ? redirect()->route('games.show', $gameId)
            : redirect()->route('play.account', ['section' => $section ?? 'games', 'game' => $gameId]);

        return DB::transaction(function () use ($participant, $channel, $data, $target): RedirectResponse {
            $locked = Participant::query()->lockForUpdate()->findOrFail($participant->id);
            if (! $locked->needsNotificationChoice()) {
                return $target;
            }

            $allow = $data['decision'] === 'allow';
            if (array_key_exists('marketing', $data)) {
                $locked->setMarketingChoice($allow && (bool) $data['marketing']);
            }

            if (! $allow || $locked->hasAvailableMessengerChat()) {
                $channel->setConsent($locked, $allow);

                return $target->with('play_notification_status', $allow ? 'Уведомления включены.' : 'Уведомления и анонсы выключены.');
            }

            $locked->forceFill([
                'notification_status' => Participant::AWAITING_CHANNEL,
                'notification_status_at' => now('UTC'),
            ])->save();

            $link = $channel->connect($locked);
            if ($link !== null && $locked->provider === Provider::Telegram) {
                return $target->with('play_telegram_link', $link['url']);
            }

            return $this->connectionResponse($target, $locked->provider, $link);
        }, attempts: 3);
    }

    private function connectionResponse(RedirectResponse $target, Provider $provider, ?array $link): RedirectResponse
    {
        if ($link === null) {
            return $target->with('play_notification_status', 'Подключение в мессенджере пока недоступно.');
        }

        return $provider === Provider::VK
            ? $target->with('play_vk_link', $link)
            : redirect()->away($link['url'])->withHeaders(['Referrer-Policy' => 'no-referrer']);
    }

    public function vkCallback(Request $request, NotificationChannel $channel, ClientInbox $inbox): Response
    {
        $secret = (string) config('services.participant_notifications.vk.callback_secret');
        $group = (string) config('services.participant_notifications.vk.group_id');
        $provided = $request->input('secret');
        $groupId = $request->input('group_id');
        abort_unless($secret !== '' && is_string($provided) && hash_equals($secret, $provided)
            && $group !== '' && (is_int($groupId) || is_string($groupId)) && (string) $groupId === $group, 403);

        $type = $request->input('type');
        if ($type === 'confirmation') {
            $confirmation = (string) config('services.participant_notifications.vk.callback_confirmation');
            abort_if($confirmation === '', 404);

            return response($confirmation)->header('Content-Type', 'text/plain');
        }

        if ($type === 'message_new') {
            $sender = $request->input('object.message.from_id');
            $peer = $request->input('object.message.peer_id');
            $body = $request->input('object.message.text');
            $messageId = $request->input('object.message.conversation_message_id') ?? $request->input('object.message.id');
            if (is_int($sender) && $sender > 0 && $sender === $peer) {
                $body = is_string($body) ? trim($body) : '';
                if (preg_match('/^play_(?:r_)?[A-Za-z0-9]{32}$/D', $body)) {
                    $channel->confirmLink(Provider::VK, $body, (string) $sender);
                } elseif (is_int($messageId) && $messageId > 0) {
                    $photos = collect($request->input('object.message.attachments', []))
                        ->where('type', 'photo')->take(10)->map(function (array $attachment): ?array {
                            $url = collect(data_get($attachment, 'photo.sizes', []))->sortByDesc('width')->first()['url'] ?? null;

                            return is_string($url) && str_starts_with($url, 'https://') ? ['type' => 'vk', 'url' => $url] : null;
                        })->filter()->values()->all();
                    $timestamp = $request->input('object.message.date');
                    $inbox->receive(Provider::VK, (string) $sender, (string) $messageId, $body, $photos, is_int($timestamp) ? $timestamp : null);
                }
            }
        } elseif ($type === 'message_deny' || $type === 'message_allow') {
            $sender = $request->input('object.user_id');
            $key = $request->input('object.key');
            if (is_int($sender) && $sender > 0) {
                if ($type === 'message_allow' && is_string($key) && str_starts_with($key, 'play_')) {
                    $channel->confirmLink(Provider::VK, $key, (string) $sender, vkWidget: true);
                } else {
                    $inbox->setPermission(Provider::VK, (string) $sender, $type === 'message_allow');
                }
            }
        }

        return response('ok')->header('Content-Type', 'text/plain');
    }
}
