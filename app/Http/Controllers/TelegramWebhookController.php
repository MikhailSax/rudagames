<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Services\ClientCommunications\ClientInbox;
use App\Services\ParticipantAuth\Provider;
use App\Services\RegistrationNotifications\NotificationChannel;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramWebhookController
{
    public function __invoke(Request $request, NotificationChannel $notifications, ClientInbox $inbox): Response
    {
        $expectedSecret = config('services.telegram.webhook_secret');

        if ($expectedSecret && $request->header('X-Telegram-Bot-Api-Secret-Token') !== $expectedSecret) {
            abort(403);
        }

        $membership = $request->input('my_chat_member');
        $memberChatId = data_get($membership, 'chat.id');
        $memberStatus = data_get($membership, 'new_chat_member.status');
        if ($expectedSecret && data_get($membership, 'chat.type') === 'private'
            && is_int($memberChatId) && $memberChatId > 0 && in_array($memberStatus, ['member', 'left', 'kicked'], true)) {
            $date = data_get($membership, 'date');
            $inbox->setPermission(Provider::Telegram, (string) $memberChatId, $memberStatus === 'member', is_int($date) ? $date : null);

            return response()->noContent();
        }

        $message = $request->input('message');
        $chatId = $message['chat']['id'] ?? null;
        $text = is_string($message['text'] ?? null) ? trim($message['text']) : '';
        $private = $expectedSecret && ($message['chat']['type'] ?? null) === 'private'
            && is_int($chatId) && $chatId > 0 && $chatId === ($message['from']['id'] ?? null);

        $website = $message['connected_website'] ?? null;
        $connectedHere = is_string($website) && $website === parse_url((string) config('app.url'), PHP_URL_HOST);
        if ($private && ($connectedHere || is_array($message['write_access_allowed'] ?? null) || in_array($text, ['/start', '/start organizer'], true))) {
            $date = $message['date'] ?? null;
            $inbox->setPermission(Provider::Telegram, (string) $chatId, true, is_int($date) ? $date : null, websiteGrant: $connectedHere);
            if ($text === '/start') {
                $this->reply((string) $chatId, 'Бот запущен. Если вы записываетесь на игру, вернитесь к форме на сайте.');
            }
        } elseif (preg_match('/^\/start (play_(?:r_)?[A-Za-z0-9]{32})$/D', $text, $match)) {
            if ($private) {
                $linked = $notifications->confirmLink(Provider::Telegram, $match[1], (string) $chatId);
                $this->reply((string) $chatId, $linked
                    ? 'Чат подключён. Вернитесь на сайт, чтобы продолжить.'
                    : 'Вернитесь на сайт. Если он всё ещё ждёт подключения, откройте новую ссылку из того же аккаунта Telegram, с которым вы вошли на сайт.');
            }
        } elseif ($private && is_int($message['message_id'] ?? null) && ! str_starts_with($text, '/start ')) {
            $photos = is_array($message['photo'] ?? null) ? $message['photo'] : [];
            $photo = data_get(end($photos), 'file_id');
            $body = $text === '' && is_string($message['caption'] ?? null) ? trim($message['caption']) : $text;
            $inbox->receive(Provider::Telegram, (string) $chatId, (string) $message['message_id'], $body,
                is_string($photo) ? [['type' => 'telegram', 'file' => $photo]] : [],
                is_int($message['date'] ?? null) ? $message['date'] : null);
        } elseif ($chatId && str_starts_with($text, '/start')) {
            $this->handleStart((string) $chatId, $text);
        }

        return response()->noContent();
    }

    private function handleStart(string $chatId, string $text): void
    {
        [, $token] = array_pad(explode(' ', $text, 2), 2, null);

        if (! $token) {
            $this->reply($chatId, 'Привет! Чтобы получать уведомления об играх, перейдите по персональной ссылке из личного кабинета.');

            return;
        }

        $team = Team::where('telegram_link_token', $token)->first();

        if (! $team) {
            $this->reply($chatId, 'Эта ссылка недействительна или устарела. Попросите новую у организатора.');

            return;
        }

        $team->update([
            'telegram_chat_id' => $chatId,
            'telegram_linked_at' => now(),
        ]);

        $this->reply($chatId, "Готово! Команда «{$team->current_name}» подключена — теперь напоминания и новости будем присылать сюда.");
    }

    private function reply(string $chatId, string $text): void
    {
        $botToken = config('services.telegram.bot_token');

        if (! $botToken) {
            return;
        }

        try {
            $response = Http::connectTimeout(2)->timeout(4)->post("https://api.telegram.org/bot{$botToken}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $text,
            ]);
        } catch (ConnectionException) {
            Log::warning('[Telegram webhook] Истекло время соединения при ответе пользователю');

            return;
        }

        if (! $response->successful()) {
            Log::warning('[Telegram webhook] Не удалось ответить пользователю', [
                'chat_id' => $chatId,
                'status' => $response->status(),
            ]);
        }
    }
}
